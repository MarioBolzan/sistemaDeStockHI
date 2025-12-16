<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();
require_role('ADMIN');

require_once __DIR__ . '/../app/config/database.php';
$pdo = db();

$errors = [];
$success = null;

// Items para mostrar
$items = $pdo->query("
  SELECT ItemId, ItemName, Unit, StockCurrent, StockMin
  FROM dbo.Items
  WHERE IsActive=1
  ORDER BY ItemName
")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $quantities = $_POST['qty'] ?? [];

  // Normalizar: solo ints >=0
  $toInsert = [];
  foreach ($items as $it) {
    $id = (int)$it['ItemId'];
    $raw = $quantities[$id] ?? '0';
    $q = (int)$raw;
    if ($q < 0) $q = 0;
    if ($q > 0) $toInsert[] = ['id' => $id, 'qty' => $q];
  }

  if (!$toInsert) {
    $errors[] = "Ingresá al menos una cantidad mayor a 0.";
  } else {
    try {
      $u = current_user();
      $userId = (int)($u['id'] ?? 0);

      $pdo->beginTransaction();

      // Crear movimiento IN
      $st = $pdo->prepare("
        INSERT INTO dbo.Movements (MovementType, CreatedByUserId, ZoneId, IncidentNumber)
        OUTPUT INSERTED.MovementId
        VALUES ('IN', ?, NULL, NULL)
      ");
      $st->execute([$userId]);
      $movementId = (int)$st->fetchColumn();

      if ($movementId <= 0) throw new RuntimeException("No se pudo crear el movimiento de ingreso.");

      // Insertar items + actualizar stock
      $stItem = $pdo->prepare("
        INSERT INTO dbo.MovementItems (MovementId, ItemId, Qty)
        VALUES (?, ?, ?)
      ");

      $stUpd = $pdo->prepare("
        UPDATE dbo.Items
        SET StockCurrent = StockCurrent + ?
        WHERE ItemId = ? AND IsActive=1
      ");

      foreach ($toInsert as $x) {
        $stItem->execute([$movementId, $x['id'], $x['qty']]);
        $stUpd->execute([$x['qty'], $x['id']]);
      }

      $pdo->commit();

      $success = "✅ Ingreso registrado. Movimiento #$movementId";
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      $errors[] = $e->getMessage();
    }
  }
}

$pageTitle = 'InsumosHI - Ingresos';
require_once __DIR__ . '/../views/partials/top.php';
?>

<div class="card hero">
  <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:12px; flex-wrap:wrap;">
    <div>
      <h2 style="margin:0;">Ingresos de insumos <span class="muted">(Admin)</span></h2>
      <p class="muted" style="margin-top:6px;">
        Cargá cantidades recibidas. Solo se registran los valores mayores a 0.
      </p>
    </div>
    <div class="actions" style="margin:0;">
      <a class="btn btn-soft" href="/insumosHI/public/index.php">← Volver</a>
    </div>
  </div>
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
  <h3 style="margin-top:0;">Carga de ingreso</h3>

  <form method="post" autocomplete="off">
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>Insumo</th>
            <th style="width:140px;">Unidad</th>
            <th style="width:140px;">Stock</th>
            <th style="width:140px;">Mínimo</th>
            <th style="width:220px;">Cantidad ingresada</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($items as $it): ?>
            <?php
              $stock = (int)$it['StockCurrent'];
              $min   = (int)$it['StockMin'];
              $isMin = ($min > 0 && $stock <= $min);
            ?>
            <tr>
              <td>
                <b><?= htmlspecialchars((string)$it['ItemName']) ?></b>
                <?php if ($isMin): ?>
                  <span class="badge badge-warn" style="margin-left:8px;">En mínimo</span>
                <?php endif; ?>
              </td>
              <td><span class="pill"><?= htmlspecialchars((string)($it['Unit'] ?? '-')) ?></span></td>
              <td><?= $stock ?></td>
              <td><?= $min ?></td>
              <td>
                <input class="input-qty"
                       type="number"
                       name="qty[<?= (int)$it['ItemId'] ?>]"
                       min="0"
                       value="0"
                       style="width:140px;">
              </td>
            </tr>
          <?php endforeach; ?>

          <?php if (count($items) === 0): ?>
            <tr><td colspan="5" class="muted">No hay insumos activos.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <div class="actions" style="margin-top:14px;">
      <button class="btn btn-primary" type="submit">Registrar ingreso</button>
      <a class="btn btn-soft" href="/insumosHI/public/income.php">Limpiar</a>
    </div>
  </form>
</div>

<?php require_once __DIR__ . '/../views/partials/bottom.php'; ?>
