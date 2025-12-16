<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();

require_once __DIR__ . '/../app/config/database.php';
$pdo = db();

$u = current_user();
if (($u['role'] ?? '') !== 'ADMIN') {
  http_response_code(403);
  exit('No autorizado.');
}

$errors = [];
$success = null;

function post_int(string $k, int $default=0): int {
  return (int)($_POST[$k] ?? $default);
}
function post_str(string $k): string {
  return trim((string)($_POST[$k] ?? ''));
}

// ---- acciones POST ----
$action = (string)($_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    if ($action === 'create') {
      $name = post_str('name');
      $unit = post_str('unit');
      $stockInit = post_int('stock_init', 0);
      $stockMin  = post_int('stock_min', 0);

      if ($name === '') $errors[] = 'Nombre: obligatorio.';
      if ($unit === '') $errors[] = 'Unidad: obligatorio (ej: u).';
      if ($stockInit < 0) $errors[] = 'Stock inicial no puede ser negativo.';
      if ($stockMin < 0) $errors[] = 'Stock mínimo no puede ser negativo.';

      if (!$errors) {
        $st = $pdo->prepare("
          INSERT INTO dbo.Items (ItemName, Unit, StockCurrent, StockMin, IsActive)
          VALUES (?, ?, ?, ?, 1)
        ");
        $st->execute([$name, $unit, $stockInit, $stockMin]);
        $success = "✅ Insumo creado.";
      }

    } elseif ($action === 'update') {
      $id = post_int('item_id', 0);
      $name = post_str('name');
      $unit = post_str('unit');
      $stockMin  = post_int('stock_min', 0);

      if ($id <= 0) $errors[] = 'ID inválido.';
      if ($name === '') $errors[] = 'Nombre: obligatorio.';
      if ($unit === '') $errors[] = 'Unidad: obligatorio.';
      if ($stockMin < 0) $errors[] = 'Stock mínimo no puede ser negativo.';

      if (!$errors) {
        $st = $pdo->prepare("
          UPDATE dbo.Items
          SET ItemName = ?, Unit = ?, StockMin = ?
          WHERE ItemId = ?
        ");
        $st->execute([$name, $unit, $stockMin, $id]);
        $success = "✅ Insumo actualizado.";
      }

    } elseif ($action === 'toggle') {
      $id = post_int('item_id', 0);
      if ($id <= 0) $errors[] = 'ID inválido.';

      if (!$errors) {
        $st = $pdo->prepare("
          UPDATE dbo.Items
          SET IsActive = CASE WHEN IsActive=1 THEN 0 ELSE 1 END
          WHERE ItemId = ?
        ");
        $st->execute([$id]);
        $success = "✅ Estado actualizado.";
      }
    }
  } catch (Throwable $e) {
    $errors[] = $e->getMessage();
  }
}

// ---- GET: búsqueda + edición ----
$q = trim((string)($_GET['q'] ?? ''));
$editId = (int)($_GET['edit'] ?? 0);

$params = [];
$sql = "SELECT ItemId, ItemName, Unit, StockCurrent, StockMin, IsActive FROM dbo.Items";
if ($q !== '') {
  $sql .= " WHERE ItemName LIKE ?";
  $params[] = "%$q%";
}
$sql .= " ORDER BY ItemName";

$st = $pdo->prepare($sql);
$st->execute($params);
$items = $st->fetchAll(PDO::FETCH_ASSOC);

$editItem = null;
if ($editId > 0) {
  $st = $pdo->prepare("SELECT ItemId, ItemName, Unit, StockCurrent, StockMin, IsActive FROM dbo.Items WHERE ItemId = ?");
  $st->execute([$editId]);
  $editItem = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

$pageTitle = 'InsumosHI - Insumos';
require_once __DIR__ . '/../views/partials/top.php';
?>

<div class="card hero">
  <h2>Insumos (Admin)</h2>
  <p class="muted" style="margin-top:6px;">ABMC de insumos, unidades, mínimos y estado activo.</p>
</div>

<?php if ($success): ?>
  <div class="card"><div class="notice success"><?= htmlspecialchars($success) ?></div></div>
<?php endif; ?>

<?php if ($errors): ?>
  <div class="card">
    <div class="notice error">
      <b>Se encontraron errores:</b>
      <ul style="margin:8px 0 0 18px;">
        <?php foreach ($errors as $e): ?><li><?= htmlspecialchars((string)$e) ?></li><?php endforeach; ?>
      </ul>
    </div>
  </div>
<?php endif; ?>

<div class="card">
  <form method="get" class="row" style="align-items:end;">
    <div style="grid-column: 1 / -1;">
      <label>Buscar</label>
      <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Buscar insumo...">
    </div>
    <div class="actions" style="margin-top:10px;">
      <button class="btn btn-primary" type="submit">Buscar</button>
      <a class="btn btn-soft" href="/insumosHI/public/admin_items.php">Limpiar</a>
      <a class="btn" href="/insumosHI/public/index.php">Volver</a>
    </div>
  </form>
</div>

<?php if ($editItem): ?>
  <div class="card">
    <h3>Editar insumo #<?= (int)$editItem['ItemId'] ?></h3>

    <form method="post">
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="item_id" value="<?= (int)$editItem['ItemId'] ?>">

      <div class="row">
        <div>
          <label>Nombre</label>
          <input name="name" value="<?= htmlspecialchars((string)$editItem['ItemName']) ?>" required>
        </div>
        <div>
          <label>Unidad</label>
          <input name="unit" value="<?= htmlspecialchars((string)$editItem['Unit']) ?>" required>
        </div>
        <div>
          <label>Stock actual</label>
          <input value="<?= (int)$editItem['StockCurrent'] ?>" readonly>
        </div>
        <div>
          <label>Stock mínimo</label>
          <input type="number" min="0" name="stock_min" value="<?= (int)$editItem['StockMin'] ?>" required>
        </div>
      </div>

      <div class="actions" style="margin-top:12px;">
        <button class="btn btn-primary" type="submit">Guardar cambios</button>
        <a class="btn btn-soft" href="/insumosHI/public/admin_items.php<?= $q !== '' ? '?q='.urlencode($q) : '' ?>">Cancelar</a>
      </div>
    </form>
  </div>
<?php endif; ?>

<div class="card">
  <h3>Crear insumo</h3>

  <form method="post">
    <input type="hidden" name="action" value="create">

    <div class="row">
      <div style="grid-column: 1 / -1;">
        <label>Nombre</label>
        <input name="name" placeholder="Ej: Toner HP 12A" required>
      </div>
      <div>
        <label>Unidad</label>
        <input name="unit" value="u" required>
      </div>
      <div>
        <label>Stock inicial</label>
        <input type="number" min="0" name="stock_init" value="0" required>
      </div>
      <div>
        <label>Stock mínimo</label>
        <input type="number" min="0" name="stock_min" value="0" required>
      </div>
    </div>

    <div class="actions" style="margin-top:12px;">
      <button class="btn btn-primary" type="submit">Crear</button>
    </div>
  </form>
</div>

<div class="card">
  <h3>Listado</h3>

  <table class="table">
    <thead>
      <tr>
        <th>ID</th>
        <th>Nombre</th>
        <th>Unidad</th>
        <th>Stock</th>
        <th>Mínimo</th>
        <th>Estado</th>
        <th>Activo</th>
        <th style="width:210px;">Acciones</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $it): ?>
        <?php
          $stock = (int)$it['StockCurrent'];
          $min = (int)$it['StockMin'];

          $estado = 'OK';
          $badgeClass = 'badge-ok';
          if ($stock <= $min) { $estado = 'MINIMO'; $badgeClass = 'badge-min'; }
          if ($stock <= 0) { $estado = 'CRITICO'; $badgeClass = 'badge-crit'; }
          $active = ((int)$it['IsActive'] === 1);
        ?>
        <tr>
          <td><?= (int)$it['ItemId'] ?></td>
          <td><?= htmlspecialchars((string)$it['ItemName']) ?></td>
          <td><?= htmlspecialchars((string)$it['Unit']) ?></td>
          <td><?= $stock ?></td>
          <td><?= $min ?></td>
          <td><span class="badge <?= $badgeClass ?>"><?= $estado ?></span></td>
          <td><?= $active ? 'Sí' : 'No' ?></td>
          <td>
            <a class="btn btn-soft" href="/insumosHI/public/admin_items.php?edit=<?= (int)$it['ItemId'] ?><?= $q!=='' ? '&q='.urlencode($q) : '' ?>">Editar</a>

            <form method="post" style="display:inline;">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="item_id" value="<?= (int)$it['ItemId'] ?>">
              <button class="btn" type="submit"><?= $active ? 'Desactivar' : 'Activar' ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>

      <?php if (count($items) === 0): ?>
        <tr><td colspan="8">No hay insumos.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php require_once __DIR__ . '/../views/partials/bottom.php'; ?>
