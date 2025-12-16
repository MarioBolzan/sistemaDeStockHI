<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();

require_once __DIR__ . '/../app/config/database.php';
$pdo = db();

$u = current_user();
$role = (string)($u['role'] ?? '');
if (!in_array($role, ['ADMIN', 'TECNICO'], true)) {
  http_response_code(403);
  exit('No autorizado.');
}

function is_digits(string $s): bool {
  return $s !== '' && ctype_digit($s);
}

$errors = [];
$success = null;

// POST values
$incident    = trim((string)($_POST['incident'] ?? ''));
$locationId  = (int)($_POST['location_id'] ?? 0);
$itemId      = (int)($_POST['item_id'] ?? 0);
$qty         = (int)($_POST['qty'] ?? 0);

// Locations (servicios) + ZonesNew
$locations = $pdo->query("
  SELECT
    l.LocationId, l.LocationName, l.LocationCode,
    l.ZoneId,
    z.ZoneName AS ZoneName
  FROM dbo.Locations l
  JOIN dbo.ZonesNew z ON z.ZoneId = l.ZoneId
  WHERE l.IsActive=1
  ORDER BY l.LocationName
")->fetchAll(PDO::FETCH_ASSOC);

$items = $pdo->query("
  SELECT ItemId, ItemName, Unit, StockCurrent, StockMin
  FROM dbo.Items
  WHERE IsActive=1
  ORDER BY ItemName
")->fetchAll(PDO::FETCH_ASSOC);

// JS maps
$locMap = [];
foreach ($locations as $l) {
  $locMap[(int)$l['LocationId']] = [
    'name' => (string)$l['LocationName'],
    'code' => (string)$l['LocationCode'],
    'zoneId' => (int)$l['ZoneId'],
    'zoneName' => (string)$l['ZoneName'],
  ];
}

$itemsMap = [];
foreach ($items as $it) {
  $itemsMap[(int)$it['ItemId']] = [
    'name' => (string)$it['ItemName'],
    'unit' => (string)($it['Unit'] ?? ''),
    'stock' => (int)$it['StockCurrent'],
    'min' => (int)$it['StockMin'],
  ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  if (!is_digits($incident)) {
    $errors[] = "El número de incidente es obligatorio y solo puede contener números.";
  }
  if ($locationId <= 0 || !isset($locMap[$locationId])) {
    $errors[] = "Seleccioná una ubicación/servicio válido (usá el buscador y elegí una opción).";
  }
  if ($itemId <= 0 || !isset($itemsMap[$itemId])) {
    $errors[] = "Seleccioná un insumo válido.";
  }
  if ($qty <= 0) {
    $errors[] = "La cantidad debe ser mayor a 0.";
  }

  if (!$errors) {
    try {
      $pdo->beginTransaction();

      // Derivar zoneId desde la ubicación (para compatibilidad con Movements.ZoneId si lo seguís usando)
      $zoneId = (int)$locMap[$locationId]['zoneId'];

      // Bloqueo de stock (UPDLOCK)
      $st = $pdo->prepare("
        SELECT StockCurrent
        FROM dbo.Items WITH (UPDLOCK, ROWLOCK)
        WHERE ItemId = ? AND IsActive=1
      ");
      $st->execute([$itemId]);
      $stockCurrent = $st->fetchColumn();
      if ($stockCurrent === false) {
        throw new RuntimeException("El insumo no existe o está inactivo.");
      }
      $stockCurrent = (int)$stockCurrent;

      if ($stockCurrent < $qty) {
        throw new RuntimeException("Stock insuficiente. Stock actual: $stockCurrent. Intentaste egresar: $qty.");
      }

      // 1) Insert movement (1 sola vez) + obtener MovementId real
      $st = $pdo->prepare("
        INSERT INTO dbo.Movements (MovementType, CreatedByUserId, ZoneId, IncidentNumber, LocationId)
        OUTPUT INSERTED.MovementId
        VALUES ('OUT', ?, ?, ?, ?)
      ");
      $st->execute([(int)$u['id'], $zoneId, (int)$incident, $locationId]);
      $movementId = (int)$st->fetchColumn();

      if ($movementId <= 0) {
        throw new RuntimeException("No se pudo obtener el MovementId del egreso.");
      }

      // 2) Insert movement item (esto faltaba en tu código actual)
      $st = $pdo->prepare("
        INSERT INTO dbo.MovementItems (MovementId, ItemId, Qty)
        VALUES (?, ?, ?)
      ");
      $st->execute([$movementId, $itemId, $qty]);

      // 3) Update stock
      $st = $pdo->prepare("
        UPDATE dbo.Items
        SET StockCurrent = StockCurrent - ?
        WHERE ItemId = ?
      ");
      $st->execute([$qty, $itemId]);

      $pdo->commit();

      $success = "✅ Egreso registrado. Movimiento #$movementId";

      // reset form
      $incident = '';
      $locationId = 0;
      $itemId = 0;
      $qty = 1;

    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      $errors[] = $e->getMessage();
    }
  }
}

$pageTitle = 'InsumosHI - Egresos';
require_once __DIR__ . '/../views/partials/top.php';
?>

<div class="card hero">
  <h2>Egresos</h2>
  <p class="muted" style="margin-top:6px;">
    Registrar uso de insumo por incidente y servicio (<?= htmlspecialchars($role) ?>).
  </p>
</div>

<?php if ($success): ?>
  <div class="card">
    <div class="notice success"><?= htmlspecialchars($success) ?></div>
  </div>
<?php endif; ?>

<?php if ($errors): ?>
  <div class="card">
    <div class="notice error">
      <b>Se encontraron errores:</b>
      <ul style="margin:8px 0 0 18px;">
        <?php foreach ($errors as $e): ?>
          <li><?= htmlspecialchars((string)$e) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
<?php endif; ?>

<div class="card">
  <h3>Nuevo egreso</h3>

  <form method="post" autocomplete="off">
    <div class="row">
      <div>
        <label>Número de incidente</label>
        <input type="text" name="incident" inputmode="numeric" pattern="[0-9]*"
               value="<?= htmlspecialchars($incident) ?>" placeholder="Ej: 123456" required>
      </div>

      <div style="grid-column: 1 / -1;">
        <label>Servicio / Ubicación (buscador)</label>
        <input id="locSearch" list="locList" placeholder="Escribí para buscar (Guardia, Pediatría, ...)"
               value="<?= $locationId > 0 && isset($locMap[$locationId]) ? htmlspecialchars($locMap[$locationId]['name']) : '' ?>">
        <datalist id="locList">
          <?php foreach ($locations as $l): ?>
            <option value="<?= (int)$l['LocationId'] ?> | <?= htmlspecialchars((string)$l['LocationName']) ?> (<?= htmlspecialchars((string)$l['LocationCode']) ?>)"></option>
          <?php endforeach; ?>
        </datalist>
        <input type="hidden" id="locId" name="location_id" value="<?= (int)$locationId ?>">
      </div>

      <div>
        <label>Código</label>
        <input id="locCode" type="text" value="" readonly>
      </div>

      <div>
        <label>Zona</label>
        <input id="zoneName" type="text" value="" readonly>
      </div>

      <div>
        <label>Insumo</label>
        <select id="itemId" name="item_id" required>
          <option value="0">Seleccionar...</option>
          <?php foreach ($items as $it): ?>
            <option value="<?= (int)$it['ItemId'] ?>" <?= ($itemId === (int)$it['ItemId']) ? 'selected' : '' ?>>
              <?= htmlspecialchars((string)$it['ItemName']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label>Cantidad</label>
        <input type="number" name="qty" min="1" value="<?= $qty > 0 ? (int)$qty : 1 ?>" required>
      </div>

      <div>
        <label>Stock / Mínimo</label>
        <div class="kpi">
          <span class="pill">Stock: <span id="kpiStock">-</span></span>
          <span class="pill">Mín: <span id="kpiMin">-</span></span>
          <span class="pill">Unidad: <span id="kpiUnit">-</span></span>
        </div>
        <p class="muted" style="margin:8px 0 0 0;">Tip: si el stock no alcanza, el sistema bloquea el egreso.</p>
      </div>
    </div>

    <div class="actions" style="margin-top:14px;">
      <button class="btn btn-primary" type="submit">Registrar egreso</button>
      <a class="btn btn-soft" href="/insumosHI/public/out.php">Limpiar</a>
      <a class="btn" href="/insumosHI/public/consumos.php">Ver consumos</a>
    </div>
  </form>
</div>

<script>
  const locMap = <?= json_encode($locMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  const itemsMap = <?= json_encode($itemsMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

  const locSearch = document.getElementById('locSearch');
  const locIdEl = document.getElementById('locId');
  const locCode = document.getElementById('locCode');
  const zoneName = document.getElementById('zoneName');

  function syncLoc() {
    const v = (locSearch.value || '').trim();
    const parts = v.split('|');
    const id = parseInt((parts[0] || '').trim(), 10);

    if (!Number.isNaN(id) && locMap[id]) {
      locIdEl.value = String(id);
      locCode.value = locMap[id].code || '';
      zoneName.value = locMap[id].zoneName || '';
    } else {
      locIdEl.value = "0";
      locCode.value = '';
      zoneName.value = '';
    }
  }

  locSearch.addEventListener('change', syncLoc);
  locSearch.addEventListener('blur', syncLoc);

  const itemSel = document.getElementById('itemId');
  const kpiStock = document.getElementById('kpiStock');
  const kpiMin = document.getElementById('kpiMin');
  const kpiUnit = document.getElementById('kpiUnit');

  function syncItem() {
    const id = parseInt(itemSel.value, 10);
    if (!Number.isNaN(id) && itemsMap[id]) {
      kpiStock.textContent = itemsMap[id].stock;
      kpiMin.textContent = itemsMap[id].min;
      kpiUnit.textContent = itemsMap[id].unit || '-';
    } else {
      kpiStock.textContent = '-';
      kpiMin.textContent = '-';
      kpiUnit.textContent = '-';
    }
  }

  syncLoc();
  syncItem();
  itemSel.addEventListener('change', syncItem);
</script>

<?php require_once __DIR__ . '/../views/partials/bottom.php'; ?>
