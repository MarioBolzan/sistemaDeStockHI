<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();

require_once __DIR__ . '/../app/config/database.php';
$pdo = db();

// Filtros
$from = trim((string)($_GET['from'] ?? ''));
$to   = trim((string)($_GET['to'] ?? ''));

$zoneId   = (int)($_GET['zone_id'] ?? 0);
$locationId  = (int)($_GET['location_id'] ?? 0);
$techId      = (int)($_GET['tech_id'] ?? 0);
$itemId      = (int)($_GET['item_id'] ?? 0);

function is_valid_date(string $d): bool {
    if ($d === '') return false;
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}
if (!is_valid_date($from)) $from = (new DateTime('-7 days'))->format('Y-m-d');
if (!is_valid_date($to))   $to   = (new DateTime())->format('Y-m-d');

// Combos
$zonesNew = $pdo->query("
  SELECT ZoneId, ZoneName
  FROM dbo.Zones
  WHERE IsActive=1
  ORDER BY ZoneName
")->fetchAll(PDO::FETCH_ASSOC);

$locations = $pdo->query("
  SELECT l.LocationId, l.LocationName, l.LocationCode, l.ZoneId, z.ZoneName
  FROM dbo.Locations l
  JOIN dbo.Zones z ON z.ZoneId = l.ZoneId
  WHERE l.IsActive=1
  ORDER BY l.LocationName
")->fetchAll(PDO::FETCH_ASSOC);

$items = $pdo->query("SELECT ItemId, ItemName FROM dbo.Items WHERE IsActive=1 ORDER BY ItemName")->fetchAll(PDO::FETCH_ASSOC);

$techs = $pdo->query("
    SELECT UserId, FullName, Username
    FROM dbo.Users
    WHERE IsActive=1
    ORDER BY FullName
")->fetchAll(PDO::FETCH_ASSOC);

// Base query (usa la vista)
$sql = "
    SELECT
        MovementId, CreatedAt, IncidentNumber,
        ZoneId, ZoneName,
        LocationId, LocationName, LocationCode,
        TechUserId, TechName,
        ItemId, ItemName, Qty
    FROM dbo.vw_Consumption
    WHERE CreatedAt >= ? AND CreatedAt < DATEADD(DAY, 1, ?)
";

$params = [$from, $to];

if ($zoneId > 0)  { $sql .= " AND ZoneId = ?"; $params[] = $zoneId; }
if ($locationId > 0) { $sql .= " AND LocationId = ?"; $params[] = $locationId; }
if ($techId > 0)     { $sql .= " AND TechUserId = ?"; $params[] = $techId; }
if ($itemId > 0)     { $sql .= " AND ItemId = ?"; $params[] = $itemId; }

$sql .= " ORDER BY CreatedAt DESC, MovementId DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Totales
$totalQty = 0;
foreach ($rows as $r) $totalQty += (int)$r['Qty'];

// ===== REPORTES =====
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

$businessDays = business_days($from, $to);
$avgPerBusinessDay = ($businessDays > 0) ? ($totalQty / $businessDays) : 0.0;
$projWeek  = $avgPerBusinessDay * 5;
$projMonth = $avgPerBusinessDay * 22;

// Base de reportes con filtros (reutilizable)
$base = "
  FROM dbo.vw_Consumption
  WHERE CreatedAt >= ? AND CreatedAt < DATEADD(DAY, 1, ?)
";
$baseParams = [$from, $to];
if ($zoneId > 0)  { $base .= " AND ZoneId = ?"; $baseParams[] = $zoneId; }
if ($locationId > 0) { $base .= " AND LocationId = ?"; $baseParams[] = $locationId; }
if ($techId > 0)     { $base .= " AND TechUserId = ?"; $baseParams[] = $techId; }
if ($itemId > 0)     { $base .= " AND ItemId = ?"; $baseParams[] = $itemId; }

// Top usados
$st = $pdo->prepare("SELECT TOP 10 ItemName, SUM(Qty) AS TotalQty $base GROUP BY ItemName ORDER BY SUM(Qty) DESC, ItemName");
$st->execute($baseParams);
$topItems = $st->fetchAll(PDO::FETCH_ASSOC);

// Por zona (nueva)
$st = $pdo->prepare("SELECT ZoneName, SUM(Qty) AS TotalQty $base GROUP BY ZoneName ORDER BY SUM(Qty) DESC, ZoneName");
$st->execute($baseParams);
$byZone = $st->fetchAll(PDO::FETCH_ASSOC);

// Por ubicación
$st = $pdo->prepare("SELECT LocationName, LocationCode, SUM(Qty) AS TotalQty $base GROUP BY LocationName, LocationCode ORDER BY SUM(Qty) DESC, LocationName");
$st->execute($baseParams);
$byLocation = $st->fetchAll(PDO::FETCH_ASSOC);

// Mínimos globales
$minItems = $pdo->query("
  SELECT TOP 20 ItemName, StockCurrent, StockMin
  FROM dbo.Items
  WHERE IsActive=1 AND StockCurrent <= StockMin
  ORDER BY (StockMin - StockCurrent) DESC, ItemName
")->fetchAll(PDO::FETCH_ASSOC);

// Días de stock (en base a consumo filtrado por zona/ubicación/técnico)
$dsParams = [$from, $to];
$dsWhere = "WHERE c.CreatedAt >= ? AND c.CreatedAt < DATEADD(DAY, 1, ?)";
if ($zoneId > 0)  { $dsWhere .= " AND c.ZoneId = ?"; $dsParams[] = $zoneId; }
if ($locationId > 0) { $dsWhere .= " AND c.LocationId = ?"; $dsParams[] = $locationId; }
if ($techId > 0)     { $dsWhere .= " AND c.TechUserId = ?"; $dsParams[] = $techId; }

$sqlDaysStock = "
  SELECT
    i.ItemName, i.StockCurrent, i.StockMin,
    ISNULL(x.TotalUsed, 0) AS TotalUsed
  FROM dbo.Items i
  LEFT JOIN (
    SELECT c.ItemId, SUM(c.Qty) AS TotalUsed
    FROM dbo.vw_Consumption c
    $dsWhere
    GROUP BY c.ItemId
  ) x ON x.ItemId = i.ItemId
  WHERE i.IsActive=1
  ORDER BY i.ItemName
";
$st = $pdo->prepare($sqlDaysStock);
$st->execute($dsParams);
$tmp = $st->fetchAll(PDO::FETCH_ASSOC);

$daysStockReport = [];
foreach ($tmp as $r) {
  $totalUsed = (int)$r['TotalUsed'];
  $avgDay = ($businessDays > 0) ? ($totalUsed / $businessDays) : 0.0;

  $stockCur = (int)$r['StockCurrent'];
  $stockMin = (int)$r['StockMin'];

  $days = ($avgDay > 0.000001) ? ($stockCur / $avgDay) : null;

  $status = 'OK';
  if ($stockCur <= $stockMin) $status = 'MINIMO';
  if ($days !== null && $days <= 5) $status = 'CRITICO';
  if ($days !== null && $days > 5 && $days <= 10) $status = 'AVISO';

  $daysStockReport[] = [
    'Status' => $status,
    'ItemName' => (string)$r['ItemName'],
    'StockCurrent' => $stockCur,
    'StockMin' => $stockMin,
    'TotalUsed' => $totalUsed,
    'AvgPerDay' => $avgDay,
    'DaysStock' => $days,
  ];
}

usort($daysStockReport, function($a, $b) {
  $prio = ['CRITICO'=>0,'MINIMO'=>1,'AVISO'=>2,'OK'=>3];
  $pa = $prio[$a['Status']] ?? 9;
  $pb = $prio[$b['Status']] ?? 9;
  if ($pa !== $pb) return $pa <=> $pb;
  $da=$a['DaysStock']; $db=$b['DaysStock'];
  if ($da===null && $db===null) return 0;
  if ($da===null) return 1;
  if ($db===null) return -1;
  return $da <=> $db;
});

$pageTitle = 'InsumosHI - Consumos';
require_once __DIR__ . '/../views/partials/top.php';
?>

<div class="card hero">
  <h2>Consumos</h2>
  <p class="muted" style="margin-top:6px;">Filtros + reportes + exportación (zona/ubicación).</p>
</div>

<div class="card">
  <form method="get">
    <div class="row">
      <div>
        <label>Desde</label>
        <input type="date" name="from" value="<?= htmlspecialchars($from) ?>">
      </div>
      <div>
        <label>Hasta</label>
        <input type="date" name="to" value="<?= htmlspecialchars($to) ?>">
      </div>

      <div>
        <label>Zona</label>
        <select name="zone_id">
          <option value="0">Todas</option>
          <?php foreach ($zonesNew as $z): ?>
            <option value="<?= (int)$z['ZoneId'] ?>" <?= ($zoneId === (int)$z['ZoneId']) ? 'selected' : '' ?>>
              <?= htmlspecialchars((string)$z['ZoneName']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label>Ubicación / Servicio</label>
        <select name="location_id">
          <option value="0">Todas</option>
          <?php foreach ($locations as $l): ?>
            <option value="<?= (int)$l['LocationId'] ?>" <?= ($locationId === (int)$l['LocationId']) ? 'selected' : '' ?>>
              <?= htmlspecialchars((string)$l['LocationName']) ?> (<?= htmlspecialchars((string)$l['LocationCode']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label>Técnico</label>
        <select name="tech_id">
          <option value="0">Todos</option>
          <?php foreach ($techs as $t): ?>
            <option value="<?= (int)$t['UserId'] ?>" <?= ($techId === (int)$t['UserId']) ? 'selected' : '' ?>>
              <?= htmlspecialchars((string)$t['FullName']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label>Insumo</label>
        <select name="item_id">
          <option value="0">Todos</option>
          <?php foreach ($items as $i): ?>
            <option value="<?= (int)$i['ItemId'] ?>" <?= ($itemId === (int)$i['ItemId']) ? 'selected' : '' ?>>
              <?= htmlspecialchars((string)$i['ItemName']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div class="actions" style="margin-top:12px;">
      <button class="btn btn-primary" type="submit">Filtrar</button>
      <a class="btn btn-soft" href="/insumosHI/public/consumos.php">Reset</a>

      <a id="btnExportExcel" class="btn"
         href="/insumosHI/public/consumos_excel.php?<?= htmlspecialchars(http_build_query($_GET + ['report'=>'detail'])) ?>">
         Export Excel
      </a>

      <a id="btnExportPdf" class="btn"
         href="/insumosHI/public/consumos_pdf.php?<?= htmlspecialchars(http_build_query($_GET + ['report'=>'detail'])) ?>">
         Export PDF
      </a>
    </div>
  </form>
</div>

<div class="card">
  <div class="actions" style="justify-content:space-between;">
    <div><b>Registros:</b> <?= count($rows) ?></div>
    <div><b>Total cantidades:</b> <?= (int)$totalQty ?></div>
    <div><b>Días hábiles:</b> <?= (int)$businessDays ?></div>
  </div>
</div>

<div class="card">
  <h3>Reportes</h3>

  <div class="tabs">
    <button type="button" class="tab-btn" data-tab="tab-min" onclick="showTab('tab-min')">Mínimos</button>
    <button type="button" class="tab-btn" data-tab="tab-top" onclick="showTab('tab-top')">Top usados</button>
    <button type="button" class="tab-btn" data-tab="tab-zone" onclick="showTab('tab-zone')">Por zona</button>
    <button type="button" class="tab-btn" data-tab="tab-loc" onclick="showTab('tab-loc')">Por ubicación</button>
    <button type="button" class="tab-btn" data-tab="tab-rot" onclick="showTab('tab-rot')">Rotación</button>
    <button type="button" class="tab-btn" data-tab="tab-daysstock" onclick="showTab('tab-daysstock')">Días de stock</button>
    <button type="button" class="tab-btn" data-tab="tab-detail" onclick="showTab('tab-detail')">Detalle</button>
  </div>

  <div id="tab-min" class="tab-panel">
    <h3>Productos en mínimo</h3>
    <table class="table">
      <thead><tr><th>Insumo</th><th>Stock</th><th>Mínimo</th></tr></thead>
      <tbody>
        <?php foreach ($minItems as $m): ?>
          <tr>
            <td><?= htmlspecialchars((string)$m['ItemName']) ?></td>
            <td><?= (int)$m['StockCurrent'] ?></td>
            <td><?= (int)$m['StockMin'] ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (count($minItems) === 0): ?><tr><td colspan="3">No hay productos en mínimo.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>

  <div id="tab-top" class="tab-panel">
    <h3>Top 10 insumos más usados</h3>
    <table class="table">
      <thead><tr><th>Insumo</th><th>Total usado</th></tr></thead>
      <tbody>
        <?php foreach ($topItems as $t): ?>
          <tr><td><?= htmlspecialchars((string)$t['ItemName']) ?></td><td><?= (int)$t['TotalQty'] ?></td></tr>
        <?php endforeach; ?>
        <?php if (count($topItems) === 0): ?><tr><td colspan="2">Sin datos.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>

  <div id="tab-zone" class="tab-panel">
    <h3>Consumo por zona</h3>
    <table class="table">
      <thead><tr><th>Zona</th><th>Total usado</th></tr></thead>
      <tbody>
        <?php foreach ($byZone as $z): ?>
          <tr><td><?= htmlspecialchars((string)$z['ZoneName']) ?></td><td><?= (int)$z['TotalQty'] ?></td></tr>
        <?php endforeach; ?>
        <?php if (count($byZone) === 0): ?><tr><td colspan="2">Sin datos.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>

  <div id="tab-loc" class="tab-panel">
    <h3>Consumo por ubicación</h3>
    <table class="table">
      <thead><tr><th>Ubicación</th><th>Código</th><th>Total usado</th></tr></thead>
      <tbody>
        <?php foreach ($byLocation as $l): ?>
          <tr>
            <td><?= htmlspecialchars((string)$l['LocationName']) ?></td>
            <td><?= htmlspecialchars((string)$l['LocationCode']) ?></td>
            <td><?= (int)$l['TotalQty'] ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (count($byLocation) === 0): ?><tr><td colspan="3">Sin datos.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>

  <div id="tab-rot" class="tab-panel">
    <h3>Rotación y proyección (Lun–Vie)</h3>
    <table class="table">
      <tbody>
        <tr><th>Días hábiles</th><td><?= (int)$businessDays ?></td></tr>
        <tr><th>Promedio por día hábil</th><td><?= number_format($avgPerBusinessDay, 2, '.', '') ?></td></tr>
        <tr><th>Proyección semanal (5 días)</th><td><?= number_format($projWeek, 2, '.', '') ?></td></tr>
        <tr><th>Proyección mensual (~22 días)</th><td><?= number_format($projMonth, 2, '.', '') ?></td></tr>
      </tbody>
    </table>
  </div>

  <div id="tab-daysstock" class="tab-panel">
    <h3>Días de stock estimados por insumo</h3>
    <table class="table">
      <thead>
        <tr>
          <th>Estado</th><th>Insumo</th><th>Stock</th><th>Mín</th><th>Usado</th><th>Prom/día</th><th>Días</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($daysStockReport as $d): ?>
          <tr>
            <td>
              <?php if ($d['Status'] === 'CRITICO'): ?>
                <span class="badge badge-crit">CRITICO</span>
              <?php elseif ($d['Status'] === 'MINIMO'): ?>
                <span class="badge badge-min">MINIMO</span>
              <?php elseif ($d['Status'] === 'AVISO'): ?>
                <span class="badge badge-warn">AVISO</span>
              <?php else: ?>
                <span class="badge badge-ok">OK</span>
              <?php endif; ?>
            </td>
            <td><?= htmlspecialchars($d['ItemName']) ?></td>
            <td><?= (int)$d['StockCurrent'] ?></td>
            <td><?= (int)$d['StockMin'] ?></td>
            <td><?= (int)$d['TotalUsed'] ?></td>
            <td><?= number_format((float)$d['AvgPerDay'], 2, '.', '') ?></td>
            <td><?= $d['DaysStock'] === null ? '∞' : number_format((float)$d['DaysStock'], 1, '.', '') ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (count($daysStockReport) === 0): ?><tr><td colspan="7">Sin datos.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>

  <div id="tab-detail" class="tab-panel">
    <h3>Detalle</h3>
    <table class="table">
      <thead>
        <tr>
          <th>Fecha</th><th>Mov</th><th>Incidente</th>
          <th>Zona</th><th>Ubicación</th><th>Código</th>
          <th>Técnico</th><th>Insumo</th><th>Cant.</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?= htmlspecialchars((string)$r['CreatedAt']) ?></td>
            <td>#<?= (int)$r['MovementId'] ?></td>
            <td><?= (int)$r['IncidentNumber'] ?></td>
            <td><?= htmlspecialchars((string)$r['ZoneName']) ?></td>
            <td><?= htmlspecialchars((string)$r['LocationName']) ?></td>
            <td><?= htmlspecialchars((string)$r['LocationCode']) ?></td>
            <td><?= htmlspecialchars((string)$r['TechName']) ?></td>
            <td><?= htmlspecialchars((string)$r['ItemName']) ?></td>
            <td><?= (int)$r['Qty'] ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (count($rows) === 0): ?><tr><td colspan="9">No hay consumos.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>

</div>

<script>
  function showTab(id) {
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    const btn = document.querySelector('[data-tab="'+id+'"]');
    const panel = document.getElementById(id);
    if (btn) btn.classList.add('active');
    if (panel) panel.classList.add('active');

    const map = {
      'tab-min':'min',
      'tab-top':'top',
      'tab-zone':'zone',
      'tab-loc':'loc',
      'tab-rot':'rot',
      'tab-daysstock':'daysstock',
      'tab-detail':'detail'
    };
    const report = map[id] || 'detail';

    const url = new URL(window.location.href);
    url.searchParams.set('report', report);

    const excel = document.getElementById('btnExportExcel');
    const pdf = document.getElementById('btnExportPdf');
    if (excel) excel.href = "/insumosHI/public/consumos_excel.php" + url.search;
    if (pdf) pdf.href = "/insumosHI/public/consumos_pdf.php" + url.search;
  }
  window.addEventListener('DOMContentLoaded', () => showTab('tab-detail'));
</script>

<?php require_once __DIR__ . '/../views/partials/bottom.php'; ?>
