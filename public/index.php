<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();

require_once __DIR__ . '/../app/config/database.php';

$pdo = db();
$u = current_user();
$isAdmin = (($u['role'] ?? '') === 'ADMIN');

// KPIs
$lowCount = (int)$pdo->query("
  SELECT COUNT(*)
  FROM dbo.Items
  WHERE IsActive=1 AND StockCurrent <= StockMin
")->fetchColumn();

$itemsCount = (int)$pdo->query("SELECT COUNT(*) FROM dbo.Items WHERE IsActive=1")->fetchColumn();
$zonesCount = (int)$pdo->query("SELECT COUNT(*) FROM dbo.Zones WHERE IsActive=1")->fetchColumn();

// Movimientos recientes
$recent = $pdo->query("
  SELECT TOP 10
    m.MovementId,
    m.MovementType,
    m.CreatedAt,
    m.IncidentNumber,
    z.ZoneName,
    u.FullName AS ByUser
  FROM dbo.Movements m
  LEFT JOIN dbo.Zones z ON z.ZoneId = m.ZoneId
  JOIN dbo.Users u ON u.UserId = m.CreatedByUserId
  ORDER BY m.CreatedAt DESC, m.MovementId DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Lista de mínimos (panel derecho)
$lowItems = $pdo->query("
  SELECT TOP 8 ItemName, StockCurrent, StockMin
  FROM dbo.Items
  WHERE IsActive=1 AND StockCurrent <= StockMin
  ORDER BY (StockMin - StockCurrent) DESC, ItemName
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <title>InsumosHI - Inicio</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="stylesheet" href="/insumosHI/public/assets/styles.css">
</head>
<body>
<?php require_once __DIR__ . '/../views/partials/header.php'; ?>

<div class="container">

  <div class="card hero">
    <h2>Panel · InsumosHI</h2>
    <p class="muted" style="margin-top:6px;">
      Hola, <b><?= htmlspecialchars((string)$u['name']) ?></b> (<?= htmlspecialchars((string)$u['role']) ?>).
      Acá tenés accesos rápidos y alertas.
    </p>
  </div>

  <div class="grid">

    <!-- IZQUIERDA -->
    <div>
      <div class="card">
        <h3>Mi perfil</h3>
        <p class="muted" style="margin-top:0;">
          Usuario: <b><?= htmlspecialchars((string)$u['username']) ?></b><br>
          Rol: <b><?= htmlspecialchars((string)$u['role']) ?></b>
        </p>

        <div class="actions">
          <a class="btn btn-primary" href="/insumosHI/public/out.php">Cargar egreso</a>
          <a class="btn btn-soft" href="/insumosHI/public/consumos.php">Ver reportes</a>
          <?php if ($isAdmin): ?>
            <a class="btn" href="/insumosHI/public/income.php">Ingresos</a>
          <?php endif; ?>
        </div>
      </div>

      <div class="card">
        <h3>Estado rápido</h3>
        <table class="table">
          <tbody>
            <tr><th>Insumos activos</th><td><?= (int)$itemsCount ?></td></tr>
            <tr><th>Zonas activas</th><td><?= (int)$zonesCount ?></td></tr>
            <tr>
              <th>En mínimo</th>
              <td>
                <?php if ($lowCount > 0): ?>
                  <span class="badge badge-min"><?= (int)$lowCount ?></span>
                <?php else: ?>
                  <span class="badge badge-ok">0</span>
                <?php endif; ?>
              </td>
            </tr>
          </tbody>
        </table>

        <?php if ($lowCount > 0): ?>
          <p class="muted" style="margin:10px 0 0 0;">
            Recomendación: revisar “Reportes → Mínimos” y planificar reposición.
          </p>
        <?php endif; ?>
      </div>
    </div>

    <!-- CENTRO -->
    <div>
      <div class="card">
        <h3>Accesos</h3>

        <div class="stack">
          <a class="tile tile-teal" href="/insumosHI/public/out.php">
            <h3>Cargar egreso</h3>
            <p>Registrar uso por incidente y zona.</p>
          </a>

          <a class="tile tile-teal-2" href="/insumosHI/public/consumos.php">
            <h3>Consumos & Reportes</h3>
            <p>Filtros, Excel/PDF y proyecciones.</p>
          </a>

          <?php if ($isAdmin): ?>
            <a class="tile" href="/insumosHI/public/income.php">
              <h3>Ingresos</h3>
              <p>Cargar entradas de stock.</p>
            </a>

            <a class="tile" href="/insumosHI/public/admin_items.php">
              <h3>ABMC Insumos</h3>
              <p>Altas, mínimos y stock actual.</p>
            </a>
          <?php endif; ?>
        </div>
      </div>

      <div class="card">
        <h3>Movimientos recientes</h3>
        <table class="table">
          <thead>
            <tr>
              <th>Fecha</th>
              <th>Tipo</th>
              <th>ID</th>
              <th>Incidente</th>
              <th>Zona</th>
              <th>Usuario</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recent as $r): ?>
              <tr>
                <td><?= htmlspecialchars((string)$r['CreatedAt']) ?></td>
                <td><?= htmlspecialchars((string)$r['MovementType']) ?></td>
                <td>#<?= (int)$r['MovementId'] ?></td>
                <td><?= $r['IncidentNumber'] === null ? '-' : (int)$r['IncidentNumber'] ?></td>
                <td><?= htmlspecialchars((string)($r['ZoneName'] ?? '-')) ?></td>
                <td><?= htmlspecialchars((string)$r['ByUser']) ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (count($recent) === 0): ?>
              <tr><td colspan="6">Sin movimientos aún.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- DERECHA -->
    <div>
      <div class="card">
        <h3>Alertas</h3>

        <?php if ($lowCount === 0): ?>
          <div class="notice success">✅ No hay insumos en mínimo.</div>
        <?php else: ?>
          <div class="notice error">⚠️ Hay <b><?= (int)$lowCount ?></b> insumos en mínimo.</div>

          <div style="margin-top:10px;">
            <table class="table">
              <thead>
                <tr><th>Insumo</th><th>Stock</th><th>Mín</th></tr>
              </thead>
              <tbody>
                <?php foreach ($lowItems as $li): ?>
                  <tr>
                    <td><?= htmlspecialchars((string)$li['ItemName']) ?></td>
                    <td><?= (int)$li['StockCurrent'] ?></td>
                    <td><?= (int)$li['StockMin'] ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>

            <div class="actions" style="margin-top:10px;">
              <a class="btn btn-primary" href="/insumosHI/public/consumos.php">Ir a reportes</a>
              <?php if ($isAdmin): ?>
                <a class="btn" href="/insumosHI/public/income.php">Cargar ingresos</a>
              <?php endif; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>

      <?php if ($isAdmin): ?>
        <div class="card">
          <h3>Administración</h3>
          <div class="actions">
            <a class="btn" href="/insumosHI/public/admin_users.php">Usuarios</a>
            <a class="btn" href="/insumosHI/public/admin_zones.php">Zonas</a>
            <a class="btn" href="/insumosHI/public/admin_items.php">Insumos</a>
          </div>
          <p class="muted" style="margin-top:10px;">
            Sugerencia: mantené mínimos y unidades actualizadas para que la proyección sea útil.
          </p>
        </div>
      <?php endif; ?>
    </div>

  </div>
</div>

</body>
</html>
