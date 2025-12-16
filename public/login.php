<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/repositories/UsersRepository.php';

session_start();

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    $user = find_user_by_username($username);

    if (!$user || !(bool)$user['IsActive']) {
        $error = "Usuario o contraseña inválidos.";
    } elseif (!password_verify($password, (string)$user['PasswordHash'])) {
        $error = "Usuario o contraseña inválidos.";
    } else {
        $_SESSION['user'] = [
            'id'       => (int)$user['UserId'],
            'username' => (string)$user['Username'],
            'name'     => (string)$user['FullName'],
            'role'     => (string)$user['RoleName'],
        ];
        header("Location: /insumosHI/public/index.php");
        exit;
    }
}
?>
<!doctype html>
<html lang="es">
<head>
  <link rel="stylesheet" href="/insumosHI/public/assets/styles.css">

  <meta charset="utf-8">
  <title>InsumosHI - Login</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
</head>
<body>
  <?php require_once __DIR__ . '/../views/partials/header.php'; ?>
  <div class="container">

  <h2>InsumosHI</h2>
  <?php if ($error): ?>
    <p style="color:red;"><?= htmlspecialchars($error) ?></p>
  <?php endif; ?>
  <form method="post">
    <label>Usuario</label><br>
    <input name="username" autocomplete="username" required><br><br>

    <label>Contraseña</label><br>
    <input type="password" name="password" autocomplete="current-password" required><br><br>

    <button type="submit">Entrar</button>
  </form>
  </div>

</body>
</html>
