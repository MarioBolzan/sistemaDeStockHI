<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();

require_once __DIR__ . '/../app/config/database.php';
$pdo = db();

require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// ====== filtros (mismos que consumos.php) ======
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

// ====== helper: base SQL consumo con filtros ======
$baseSql = "
  FROM dbo.vw_Consumption
  WHERE CreatedAt >= ? AND CreatedAt < DATEADD(DAY, 1, ?)
";
$baseParams = [$from, $to];
if ($zoneId > 0) { $baseSql .= " AND ZoneId = ?"; $baseParams[] = $zoneId; }
if ($techId > 0) { $baseSql .= " AND TechUserId = ?"; $baseParams[] = $techId; }
if ($itemId > 0) { $baseSql .= " AND ItemId = ?"; $baseParams[] = $itemId; }

// ====== armar dataset según report ======
$title = '';
$headers = [];
$dataRows = [];

// 1) MINIMOS (global, no depende de fechas)
if ($report === 'min') {
    $title = 'Productos en mínimo';
    $headers = ['Insumo', 'Stock', 'Minimo'];

    $rows = $pdo->query("
      SELECT ItemName, StockCurrent, StockMin
      FROM dbo.Items
      WHERE IsActive=1 AND StockCurrent <= StockMin
      ORDER BY (StockMin - StockCurrent) DESC, ItemName
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $dataRows[] = [
            (string)$r['ItemName'],
            (int)$r['StockCurrent'],
            (int)$r['StockMin'],
        ];
    }
}
// 2) TOP
elseif ($report === 'top') {
    $title = 'Top insumos mas usados';
    $headers = ['Insumo', 'Total usado'];

    $sql = "SELECT ItemName, SUM(Qty) AS TotalQty $baseSql GROUP BY ItemName ORDER BY SUM(Qty) DESC, ItemName";
    $st = $pdo->prepare($sql);
    $st->execute($baseParams);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $dataRows[] = [(string)$r['ItemName'], (int)$r['TotalQty']];
    }
}
// 3) POR ZONA
elseif ($report === 'zone') {
    $title = 'Consumo por zona';
    $headers = ['Zona', 'Codigo', 'Total usado'];

    $sql = "SELECT ZoneName, ZoneCodeSnap, SUM(Qty) AS TotalQty $baseSql GROUP BY ZoneName, ZoneCodeSnap ORDER BY SUM(Qty) DESC, ZoneName";
    $st = $pdo->prepare($sql);
    $st->execute($baseParams);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $dataRows[] = [(string)$r['ZoneName'], (string)$r['ZoneCodeSnap'], (int)$r['TotalQty']];
    }
}

elseif ($report === 'loc') {
  $title = 'Consumo por ubicacion';
  $headers = ['Ubicacion', 'Codigo', 'Total usado'];

  $sql = "SELECT LocationName, LocationCode, SUM(Qty) AS TotalQty $baseSql GROUP BY LocationName, LocationCode ORDER BY SUM(Qty) DESC, LocationName";
  $st = $pdo->prepare($sql);
  $st->execute($baseParams);
  $rows = $st->fetchAll(PDO::FETCH_ASSOC);

  foreach ($rows as $r) {
    $dataRows[] = [(string)$r['LocationName'], (string)$r['LocationCode'], (int)$r['TotalQty']];
  }
}

// 4) ROTACION / PROYECCION
elseif ($report === 'rot') {
    $title = 'Rotacion y proyeccion Lun-Vie';
    $headers = ['Concepto', 'Valor'];

    // TotalQty del rango (detalle filtrado)
    $sqlTot = "SELECT SUM(Qty) AS TotalQty $baseSql";
    $st = $pdo->prepare($sqlTot);
    $st->execute($baseParams);
    $totalQty = (int)($st->fetchColumn() ?? 0);

    $businessDays = business_days($from, $to);
    $avg = ($businessDays > 0) ? ($totalQty / $businessDays) : 0.0;
    $projWeek = $avg * 5;
    $projMonth = $avg * 22;

    $dataRows[] = ['Desde', $from];
    $dataRows[] = ['Hasta', $to];
    $dataRows[] = ['Días hábiles', $businessDays];
    $dataRows[] = ['Total usado', $totalQty];
    $dataRows[] = ['Promedio por día hábil', round($avg, 2)];
    $dataRows[] = ['Proyección semanal (5 días)', round($projWeek, 2)];
    $dataRows[] = ['Proyección mensual (~22 días)', round($projMonth, 2)];
}
// 5) DIAS DE STOCK
elseif ($report === 'daysstock') {
    $title = 'Dias de stock por insumo';
    $headers = ['Estado', 'Insumo', 'Stock', 'Minimo', 'Usado en rango', 'Prom/dia habil', 'Dias de stock'];

    $businessDays = business_days($from, $to);

    // OJO: DaysStock respeta fechas + opcional zona/técnico (como en consumos.php), pero ignora item para comparar todos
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
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $totalUsed = (int)$r['TotalUsed'];
        $avgDay = ($businessDays > 0) ? ($totalUsed / $businessDays) : 0.0;
        $stockCur = (int)$r['StockCurrent'];
        $stockMin = (int)$r['StockMin'];
        $days = ($avgDay > 0.000001) ? ($stockCur / $avgDay) : null;

        $status = 'OK';
        if ($stockCur <= $stockMin) $status = 'MINIMO';
        if ($days !== null && $days <= 5) $status = 'CRITICO';
        if ($days !== null && $days > 5 && $days <= 10) $status = 'AVISO';

        $dataRows[] = [
            $status,
            (string)$r['ItemName'],
            $stockCur,
            $stockMin,
            $totalUsed,
            round($avgDay, 2),
            $days === null ? 'INF' : round($days, 1),
        ];
    }
}
// 6) DETAIL (default)
else {
    $title = 'Detalle de consumos';
    $headers = ['Fecha', 'Movimiento', 'Incidente', 'Zona', 'Codigo', 'Tecnico', 'Insumo', 'Cantidad'];

    $sql = "
      SELECT CreatedAt, MovementId, IncidentNumber, ZoneName, ZoneCodeSnap, TechName, ItemName, Qty
      $baseSql
      ORDER BY CreatedAt DESC, MovementId DESC
    ";
    $st = $pdo->prepare($sql);
    $st->execute($baseParams);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $dataRows[] = [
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

// ====== generar XLSX ======
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Reporte');

// Título
$sheet->setCellValue('A1', "InsumosHI - $title");
$sheet->mergeCells('A1:H1');

// Meta (filtros)
$sheet->setCellValue('A2', 'Desde');
$sheet->setCellValue('B2', $from);
$sheet->setCellValue('C2', 'Hasta');
$sheet->setCellValue('D2', $to);
$sheet->setCellValue('E2', 'Report');
$sheet->setCellValue('F2', $report);

// Headers desde fila 4
$row = 4;
$col = 1;
foreach ($headers as $h) {
    $sheet->setCellValue([$col, $row], $h);

    $col++;
}
$row++;

// Data
foreach ($dataRows as $dr) {
    $col = 1;
    foreach ($dr as $v) {
        $sheet->setCellValue([$col, $row], $v);

        $col++;
    }
    $row++;
}

// Descargar
$filename = 'InsumosHI_' . $report . '_' . date('Ymd_His') . '.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="'.$filename.'"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;
