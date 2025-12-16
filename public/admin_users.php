<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();
require_role('ADMIN');

require_once __DIR__ . '/../app/config/database.php';
$pdo = db();

$error = null;

function post_str(string $k): string { return trim((string)($_POST[$k] ?? '')); }
function post_int(string $k): int { return (int)($_POST[$k] ?? 0); }

// Roles para combo
$roles = $pdo->query("SELECT RoleId, RoleName FROM dbo.Roles ORDER BY RoleName")->fetchAll(PDO::FETCH_ASSOC);
$roleMap = [];
foreach ($roles as $r) $roleMap[(int)$r['RoleId']] = (string)$r['RoleName'];

// POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = (string)($_POST['action'] ?? '');

  $userId   = post_int('UserId');
  $username = post_str('Username');
  $fullName = post_str('FullName');
  $roleId   = post_int('RoleId');
  $password = (string)($_POST['Password'] ?? '');
  $isActive = isset($_POST['IsActive']) ? 1 : 0;

  try {
    if (!isset($roleMap[$roleId])) throw new RuntimeException("Rol inválido.");

    if ($action === 'create') {
      if ($username === '' || $fullName === '') throw new RuntimeException("Username y nombre completo son obligatorios.");
      if (trim($password) === '') throw new RuntimeException("Contraseña obligatoria.");

      $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.Users WHERE Username = ?");
      $st->execute([$username]);
      if ((int)$st->fetchColumn() > 0) throw new RuntimeException("Ya existe un usuario con ese username.");

      $hash = password_hash($password, PASSWORD_DEFAULT);

      $st = $pdo->prepare("
        INSERT INTO dbo.Users (Username, PasswordHash, FullName, RoleId, IsActive)
        VALUES (?, ?, ?, ?, 1)
      ");
      $st->execute([$username, $hash, $fullName, $roleId]);

    } elseif ($action === 'update') {
      if ($userId <= 0) throw new RuntimeException("UserId inválido.");
      if ($username === '' || $fullName === '') throw new RuntimeException("Username y nombre completo son obligatorios.");

      $st = $pdo->prepare("SELECT COUNT(*) FROM dbo.Users WHERE Username = ? AND UserId <> ?");
      $st->execute([$username, $userId]);
      if ((int)$st->fetchColumn() > 0) throw new RuntimeException("Ese username ya está en uso por otro usuario.");

      if (trim($password) !== '') {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $st = $pdo->prepare("
          UPDATE dbo.Users
          SET Username=?, FullName=?, RoleId=?, PasswordHash=?, IsActive=?
          WHERE UserId=?
        ");
        $st->execute([$username, $fullName, $roleId, $hash, $isActive, $userId]);
      } else {
        $st = $pdo->prepare("
          UPDATE dbo.Users
          SET Username=?, FullName=?, RoleId=?, IsActive=?
          WHERE UserId=?
        ");
        $st->execute([$username, $fullName, $roleId, $isActive, $userId]);
      }

    } elseif ($action === 'toggle') {
      if ($userId <= 0) throw new RuntimeException("UserId inválido.");
      $st = $pdo->prepare("UPDATE dbo.Users SET IsActive = CASE WHEN IsActive=1 THEN 0 ELSE 1 END WHERE UserId=?");
      $st->execute([$userId]);
    }

    header("Location: /insumosHI/public/admin_users.php");
    exit;

  } catch (Throwable $e) {
    $error = $e->getMessage();
  }
}

// GET
$q = trim((string)($_GET['q'] ?? ''));

$sql = "
  SELECT u.UserId, u.Username, u.FullName, u.RoleId, u.IsActive, r.RoleName
  FROM dbo.Users u
  LEFT JOIN dbo.Roles r ON r.RoleId = u.RoleId
";
$params = [];
if ($q !== '') {
  $sql .= " WHERE u.Username LIKE ? OR u.FullName LIKE ?";
  $params = ["%$q%", "%$q%"];
}
$sql .= " ORDER BY u.FullName";

$st = $pdo->prepare($sql);
$st->execute($params);
$users = $st->fetchAll(PDO::FETCH_ASSOC);

// Edit
$editId = (int)($_GET['edit'] ?? 0);
$editUser = null;
if ($editId > 0) {
  foreach ($users as $u) {
    if ((int)$u['UserId'] === $editId) { $editUser = $u; break; }
  }
}
?>
<!doctype html>
<html lang="es">
<head>
  <link rel="stylesheet" href="/insumosHI/public/assets/styles.css">
  <meta charset="utf-8">
  <title>InsumosHI - Usuarios</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
</head>
<body>
<?php require_once __DIR__ . '/../views/partials/header.php'; ?>

<div class="container">

  <div class="card hero">
    <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:12px; flex-wrap:wrap;">
      <div>
        <h2 style="margin:0;">Usuarios <span class="muted">(Admin)</span></h2>
        <p class="muted" style="margin-top:6px;">ABMC de usuarios y roles.</p>
      </div>
      <div class="actions" style="margin:0;">
        <a class="btn btn-soft" href="/insumosHI/public/index.php">← Volver</a>
      </div>
    </div>
  </div>

  <?php if ($error): ?>
    <div class="card"><div class="notice error"><b>Error:</b> <?= htmlspecialchars($error) ?></div></div>
  <?php endif; ?>

  <div class="grid-2">

    <div class="card">
      <h3 style="margin-top:0;">Buscar</h3>
      <form method="get" class="stack">
        <label class="muted">Usuario o nombre</label>
        <input name="q" placeholder="Buscar usuario o nombre..." value="<?= htmlspecialchars($q) ?>">
        <div class="actions">
          <button class="btn btn-primary" type="submit">Buscar</button>
          <a class="btn btn-soft" href="/insumosHI/public/admin_users.php">Limpiar</a>
        </div>
      </form>
    </div>

    <div class="card">
      <?php $isEdit = ($editUser !== null); ?>
      <h3 style="margin-top:0;"><?= $isEdit ? 'Editar usuario' : 'Crear usuario' ?></h3>

      <form method="post" class="stack" autocomplete="off">
        <?php if ($isEdit): ?>
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="UserId" value="<?= (int)$editUser['UserId'] ?>">
        <?php else: ?>
          <input type="hidden" name="action" value="create">
        <?php endif; ?>

        <div class="row">
          <div>
            <label>Username</label>
            <input name="Username" required
                   value="<?= htmlspecialchars((string)($isEdit ? $editUser['Username'] : '')) ?>"
                   placeholder="ej: tecnico1">
          </div>

          <div>
            <label>Nombre completo</label>
            <input name="FullName" required
                   value="<?= htmlspecialchars((string)($isEdit ? $editUser['FullName'] : '')) ?>"
                   placeholder="Ej: Juan Pérez">
          </div>
        </div>

        <div class="row">
          <div>
            <label>Rol</label>
            <select name="RoleId" required>
              <?php $curRoleId = (int)($isEdit ? $editUser['RoleId'] : ($roles[0]['RoleId'] ?? 0)); ?>
              <?php foreach ($roles as $r): ?>
                <option value="<?= (int)$r['RoleId'] ?>" <?= ($curRoleId === (int)$r['RoleId']) ? 'selected' : '' ?>>
                  <?= htmlspecialchars((string)$r['RoleName']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div>
            <label><?= $isEdit ? 'Nueva contraseña (opcional)' : 'Contraseña' ?></label>
            <input name="Password" type="password" <?= $isEdit ? '' : 'required' ?>
                   placeholder="<?= $isEdit ? 'Dejar vacío para no cambiar' : '' ?>">
          </div>
        </div>

        <?php if ($isEdit): ?>
          <label style="display:flex; align-items:center; gap:8px;">
            <input type="checkbox" name="IsActive" <?= ((int)$editUser['IsActive'] === 1) ? 'checked' : '' ?>>
            Activo
          </label>
        <?php endif; ?>

        <div class="actions">
          <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Guardar cambios' : 'Crear' ?></button>
          <?php if ($isEdit): ?>
            <a class="btn btn-soft" href="/insumosHI/public/admin_users.php">Cancelar</a>
          <?php endif; ?>
        </div>
      </form>
    </div>

  </div>

  <div class="card">
    <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;">
      <h3 style="margin:0;">Listado</h3>
      <div class="muted">Total: <?= count($users) ?></div>
    </div>

    <div class="table-wrap" style="margin-top:12px;">
      <table class="table">
        <thead>
          <tr>
            <th style="width:80px;">ID</th>
            <th>Username</th>
            <th>Nombre</th>
            <th style="width:140px;">Rol</th>
            <th style="width:110px;">Activo</th>
            <th style="width:240px;">Acciones</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($users as $u): ?>
            <tr>
              <td>#<?= (int)$u['UserId'] ?></td>
              <td><?= htmlspecialchars((string)$u['Username']) ?></td>
              <td><?= htmlspecialchars((string)$u['FullName']) ?></td>
              <td><span class="pill"><?= htmlspecialchars((string)($u['RoleName'] ?? ('RoleId '.$u['RoleId']))) ?></span></td>
              <td>
                <?php if ((int)$u['IsActive'] === 1): ?>
                  <span class="badge badge-ok">Sí</span>
                <?php else: ?>
                  <span class="badge badge-warn">No</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="actions" style="margin:0;">
                  <a class="btn btn-soft" href="/insumosHI/public/admin_users.php?edit=<?= (int)$u['UserId'] ?>">Editar</a>
                  <form method="post" style="display:inline;">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="UserId" value="<?= (int)$u['UserId'] ?>">
                    <button class="btn" type="submit"
                            onclick="return confirm('¿Seguro que querés <?= ((int)$u['IsActive']===1)?'desactivar':'activar' ?> este usuario?');">
                      <?= ((int)$u['IsActive'] === 1) ? 'Desactivar' : 'Activar' ?>
                    </button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>

          <?php if (count($users) === 0): ?>
            <tr><td colspan="6" class="muted">No hay usuarios.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

</div>

</body>
</html>
