<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$u = $_SESSION['user'] ?? null;
?>
<div class="topbar">
  <div class="topbar-inner container">
    <div class="brand">
      <div class="mark" aria-hidden="true"><span>HI</span></div>
      <div>
        InsumosHI
        <div class="muted" style="color:#cfe8ee;">Stock · Sistemas</div>
      </div>
    </div>

    <nav class="nav">
      <a href="/insumosHI/public/index.php">Inicio</a>
      <a href="/insumosHI/public/consumos.php">Reportes</a>
      <?php if ($u && ($u['role'] ?? '') === 'ADMIN'): ?>
        <a href="/insumosHI/public/admin_items.php">Insumos</a>
        <a href="/insumosHI/public/admin_zones.php">Zonas</a>
        <a href="/insumosHI/public/admin_users.php">Usuarios</a>
        <a href="/insumosHI/public/income.php">Ingresos</a>
      <?php endif; ?>
      <a href="/insumosHI/public/out.php">Egresos</a>
    </nav>

    <?php if ($u): ?>
      <div class="userbox">
        <div class="userpill">
          <span class="dot" title="Online"></span>
          <span><?= htmlspecialchars((string)$u['name']) ?></span>
          <span style="opacity:.85;">· <?= htmlspecialchars((string)$u['role']) ?></span>
        </div>
        <a class="btn-logout" href="/insumosHI/public/logout.php">Salir</a>
      </div>
    <?php endif; ?>
  </div>
</div>
