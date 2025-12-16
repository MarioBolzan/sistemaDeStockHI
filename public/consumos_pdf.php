<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();

require_once __DIR__ . '/../app/config/database.php';
$pdo = db();

require_once __DIR__ . '/../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

// ===== filtros =====
$from = trim((string)($_GET['from'] ?? ''));
$to   = trim((string)($_GET['to'] ?? ''));
$zoneId = (int)($_GET['zone_id'] ?? 0);
$techId = (int)($_GET['tech_id'] ?? 0);
$itemId = (int)($_GET['item_id'] ?? 0);

$report = strtolower(trim((string)($_GET['report'] ?? 'detail')));

function is_valid_date(string $d): bool {
    if ($d === '') return false;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}
if (!is_valid_date($from)) $from = (new DateTime('-7 days'))->format('Y-m-d');
if (!is_valid_date($to))   $to   = (new DateTime())->format('Y-m-d');

function business_days(string $from, string $to): int {
    $start = new DateTime($from);
    $end = new DateTime($to);
    if ($start > $end) return 0;
    $days = 0;
    while ($start <= $end) {
        $dow = (int)$start->format('N');
        if ($dow >= 1 && $dow <= 5) $days++;
        $start->modify('+1 day');
    }
    return $days;
}

// ===== base filtros consumo =====
$baseSql = "
  FROM dbo.vw_Consumption
  WHERE CreatedAt >= ? AND CreatedAt < DATEADD(DAY, 1, ?)
";
$baseParams = [$from, $to];
if ($zoneId > 0) { $baseSql .= " AND ZoneId = ?"; $baseParams[] = $zoneId; }
if ($techId > 0) { $baseSql .= " AND TechUserId = ?"; $baseParams[] = $techId; }
if ($itemId > 0) { $baseSql .= " AND ItemId = ?"; $baseParams[] = $itemId; }

// ===== dataset según report =====
$title = '';
$headers = [];
$rows = [];

// MINIMOS (global)
if ($report === 'min') {
    $title = 'Productos en mínimo';
    $headers = ['Insumo', 'Stock', 'Mínimo'];

    $data = $pdo->query("
      SELECT ItemName, StockCurrent, StockMin
      FROM dbo.Items
      WHERE IsActive=1 AND StockCurrent <= StockMin
      ORDER BY (StockMin - StockCurrent) DESC, ItemName
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($data as $r) {
        $rows[] = [(string)$r['ItemName'], (int)$r['StockCurrent'], (int)$r['StockMin']];
    }
}
// TOP
elseif ($report === 'top') {
    $title = 'Top insumos más usados';
    $headers = ['Insumo', 'Total usado'];

    $sql = "SELECT ItemName, SUM(Qty) AS TotalQty $baseSql GROUP BY ItemName ORDER BY SUM(Qty) DESC, ItemName";
    $st = $pdo->prepare($sql);
    $st->execute($baseParams);
    $data = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($data as $r) {
        $rows[] = [(string)$r['ItemName'], (int)$r['TotalQty']];
    }
}
// ZONE
elseif ($report === 'zone') {
    $title = 'Consumo por zona';
    $headers = ['Zona', 'Código', 'Total usado'];

    $sql = "
        SELECT
            ZoneName,
            ZoneCodeSnap,
            SUM(Qty) AS TotalQty
        FROM dbo.vw_Consumption
        WHERE CreatedAt >= ? AND CreatedAt < DATEADD(DAY, 1, ?)
    ";

    $params = [$from, $to];

    if ($zoneId > 0) { $sql .= " AND ZoneId = ?"; $params[] = $zoneId; }
    if ($techId > 0) { $sql .= " AND TechUserId = ?"; $params[] = $techId; }
    if ($itemId > 0) { $sql .= " AND ItemId = ?"; $params[] = $itemId; }

    $sql .= "
        GROUP BY ZoneName, ZoneCodeSnap
        ORDER BY SUM(Qty) DESC, ZoneName
    ";

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $data = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($data as $r) {
        $rows[] = [
            (string)$r['ZoneName'],
            (string)$r['ZoneCodeSnap'],
            (int)$r['TotalQty']
        ];
    }
}



elseif ($report === 'loc') {
  $title = 'Consumo por ubicación';
  $headers = ['Ubicación', 'Código', 'Total usado'];

  $sql = "SELECT LocationName, LocationCode, SUM(Qty) AS TotalQty $baseSql GROUP BY LocationName, LocationCode ORDER BY SUM(Qty) DESC, LocationName";
  $st = $pdo->prepare($sql);
  $st->execute($baseParams);
  $data = $st->fetchAll(PDO::FETCH_ASSOC);

  foreach ($data as $r) {
    $rows[] = [(string)$r['LocationName'], (string)$r['LocationCode'], (int)$r['TotalQty']];
  }
}


// ROT
elseif ($report === 'rot') {
    $title = 'Rotación y proyección (Lun–Vie)';
    $headers = ['Concepto', 'Valor'];

    $sqlTot = "SELECT SUM(Qty) AS TotalQty $baseSql";
    $st = $pdo->prepare($sqlTot);
    $st->execute($baseParams);
    $totalQty = (int)($st->fetchColumn() ?? 0);

    $bd = business_days($from, $to);
    $avg = ($bd > 0) ? ($totalQty / $bd) : 0.0;

    $rows[] = ['Desde', $from];
    $rows[] = ['Hasta', $to];
    $rows[] = ['Días hábiles', $bd];
    $rows[] = ['Total usado', $totalQty];
    $rows[] = ['Promedio por día hábil', number_format($avg, 2, '.', '')];
    $rows[] = ['Proyección semanal (5 días)', number_format($avg * 5, 2, '.', '')];
    $rows[] = ['Proyección mensual (~22 días)', number_format($avg * 22, 2, '.', '')];
}
// DAYSSTOCK
elseif ($report === 'daysstock') {
    $title = 'Días de stock por insumo';
    $headers = ['Estado', 'Insumo', 'Stock', 'Mín', 'Usado', 'Prom/día hábil', 'Días stock'];

    $bd = business_days($from, $to);

    $stockParams = [$from, $to];
    $stockWhere = "WHERE c.CreatedAt >= ? AND c.CreatedAt < DATEADD(DAY, 1, ?)";
    if ($zoneId > 0) { $stockWhere .= " AND c.ZoneId = ?"; $stockParams[] = $zoneId; }
    if ($techId > 0) { $stockWhere .= " AND c.TechUserId = ?"; $stockParams[] = $techId; }

    $sql = "
      SELECT
        i.ItemName, i.StockCurrent, i.StockMin,
        ISNULL(x.TotalUsed, 0) AS TotalUsed
      FROM dbo.Items i
      LEFT JOIN (
        SELECT c.ItemId, SUM(c.Qty) AS TotalUsed
        FROM dbo.vw_Consumption c
        $stockWhere
        GROUP BY c.ItemId
      ) x ON x.ItemId = i.ItemId
      WHERE i.IsActive=1
      ORDER BY i.ItemName
    ";
    $st = $pdo->prepare($sql);
    $st->execute($stockParams);
    $data = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($data as $r) {
        $totalUsed = (int)$r['TotalUsed'];
        $avgDay = ($bd > 0) ? ($totalUsed / $bd) : 0.0;

        $stockCur = (int)$r['StockCurrent'];
        $stockMin = (int)$r['StockMin'];

        $days = ($avgDay > 0.000001) ? ($stockCur / $avgDay) : null;

        $status = 'OK';
        if ($stockCur <= $stockMin) $status = 'MINIMO';
        if ($days !== null && $days <= 5) $status = 'CRITICO';
        if ($days !== null && $days > 5 && $days <= 10) $status = 'AVISO';

        $rows[] = [
            $status,
            (string)$r['ItemName'],
            $stockCur,
            $stockMin,
            $totalUsed,
            number_format($avgDay, 2, '.', ''),
            $days === null ? 'INF' : number_format($days, 1, '.', ''),
        ];
    }
}
// DETAIL
else {
    $title = 'Detalle de consumos';
    $headers = ['Fecha', 'Mov', 'Incidente', 'Zona', 'Código', 'Técnico', 'Insumo', 'Cant.'];

    $sql = "
      SELECT CreatedAt, MovementId, IncidentNumber, ZoneName, ZoneCodeSnap, TechName, ItemName, Qty
      $baseSql
      ORDER BY CreatedAt DESC, MovementId DESC
    ";
    $st = $pdo->prepare($sql);
    $st->execute($baseParams);
    $data = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($data as $r) {
        $rows[] = [
            (string)$r['CreatedAt'],
            (int)$r['MovementId'],
            (int)$r['IncidentNumber'],
            (string)$r['ZoneName'],
            (string)$r['ZoneCodeSnap'],
            (string)$r['TechName'],
            (string)$r['ItemName'],
            (int)$r['Qty'],
        ];
    }
}

// ===== HTML a PDF =====
$meta = "Desde: $from · Hasta: $to · Report: $report";

$css = "
  body{ font-family: DejaVu Sans, sans-serif; font-size: 11px; color:#111827; }
  h1{ font-size: 16px; margin:0 0 6px 0; }
  .meta{ color:#6b7280; margin-bottom:10px; }
  table{ width:100%; border-collapse:collapse; }
  th, td{ border:1px solid #d1d5db; padding:6px; vertical-align:top; }
  th{ background:#f3f4f6; font-weight:bold; }
";

$html = "<html><head><style>$css</style></head><body>";
$html .= "<h1>InsumosHI - $title</h1>";
$html .= "<div class='meta'>$meta</div>";
$html .= "<table><thead><tr>";

foreach ($headers as $h) {
    $html .= "<th>" . htmlspecialchars($h) . "</th>";
}
$html .= "</tr></thead><tbody>";

if (count($rows) === 0) {
    $html .= "<tr><td colspan='".count($headers)."'>Sin datos.</td></tr>";
} else {
    foreach ($rows as $r) {
        $html .= "<tr>";
        foreach ($r as $cell) {
            $html .= "<td>" . htmlspecialchars((string)$cell) . "</td>";
        }
        $html .= "</tr>";
    }
}

$html .= "</tbody></table>";
$html .= "</body></html>";

$options = new Options();
$options->set('isRemoteEnabled', true);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'landscape'); // para que entren las tablas
$dompdf->render();

$filename = 'InsumosHI_' . $report . '_' . date('Ymd_His') . '.pdf';
$dompdf->stream($filename, ['Attachment' => true]);
exit;
