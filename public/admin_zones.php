<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/middleware/auth.php';
require_login();
require_role('ADMIN');

require_once __DIR__ . '/../app/config/database.php';
$pdo = db();

$error = null;

/** Helpers */
function post_str(string $k): string { return trim((string)($_POST[$k] ?? '')); }
function post_int(string $k): int { return (int)($_POST[$k] ?? 0); }

/** ============ ACCIONES (POST) ============ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $module = (string)($_POST['module'] ?? '');  // 'zones' | 'locations'
  $action = (string)($_POST['action'] ?? '');

  try {
    if ($module === 'zones') {
      $zoneId   = post_int('ZoneId');
      $zoneName = post_str('ZoneName');
      $zoneCode = post_str('ZoneCode');

      if ($action === 'create') {
        if ($zoneName === '') throw new RuntimeException("Nombre de zona obligatorio.");
        $st = $pdo->prepare("INSERT INTO dbo.ZonesNew (ZoneName, ZoneCode, IsActive) VALUES (?, NULLIF(?,''), 1)");
        $st->execute([$zoneName, $zoneCode]);

      } elseif ($action === 'update') {
        if ($zoneId <= 0) throw new RuntimeException("ZoneId inválido.");
        if ($zoneName === '') throw new RuntimeException("Nombre de zona obligatorio.");
        $isActive = isset($_POST['IsActive']) ? 1 : 0;
        $st = $pdo->prepare("UPDATE dbo.ZonesNew SET ZoneName=?, ZoneCode=NULLIF(?,''), IsActive=? WHERE ZoneId=?");
        $st->execute([$zoneName, $zoneCode, $isActive, $zoneId]);

      } elseif ($action === 'toggle') {
        if ($zoneId <= 0) throw new RuntimeException("ZoneId inválido.");
        $st = $pdo->prepare("UPDATE dbo.ZonesNew SET IsActive = CASE WHEN IsActive=1 THEN 0 ELSE 1 END WHERE ZoneId=?");
        $st->execute([$zoneId]);
      }

    } elseif ($module === 'locations') {
      $locId   = post_int('LocationId');
      $name    = post_str('LocationName');
      $code    = post_str('LocationCode');
      $zoneId  = post_int('ZoneId');

      if ($action === 'create') {
        if ($name === '' || $code === '') throw new RuntimeException("Nombre y código son obligatorios.");
        if ($zoneId <= 0) throw new RuntimeException("Elegí una zona válida.");
        $st = $pdo->prepare("INSERT INTO dbo.Locations (LocationName, LocationCode, ZoneId, IsActive) VALUES (?, ?, ?, 1)");
        $st->execute([$name, $code, $zoneId]);

      } elseif ($action === 'update') {
        if ($locId <= 0) throw new RuntimeException("LocationId inválido.");
        if ($name === '' || $code === '') throw new RuntimeException("Nombre y código son obligatorios.");
        if ($zoneId <= 0) throw new RuntimeException("Elegí una zona válida.");
        $isActive = isset($_POST['IsActive']) ? 1 : 0;

        $st = $pdo->prepare("UPDATE dbo.Locations SET LocationName=?, LocationCode=?, ZoneId=?, IsActive=? WHERE LocationId=?");
        $st->execute([$name, $code, $zoneId, $isActive, $locId]);

      } elseif ($action === 'toggle') {
        if ($locId <= 0) throw new RuntimeException("LocationId inválido.");
        $st = $pdo->prepare("UPDATE dbo.Locations SET IsActive = CASE WHEN IsActive=1 THEN 0 ELSE 1 END WHERE LocationId=?");
        $st->execute([$locId]);
      }
    }

    header("Location: /insumosHI/public/admin_zones.php");
    exit;

  } catch (Throwable $e) {
    $error = $e->getMessage();
  }
}

/** ============ DATA (GET) ============ */

// Zonas
$qz = trim((string)($_GET['qz'] ?? ''));
$sqlZ = "SELECT ZoneId, ZoneName, ZoneCode, IsActive FROM dbo.ZonesNew";
$paramsZ = [];
if ($qz !== '') {
  $sqlZ .= " WHERE ZoneName LIKE ? OR ISNULL(ZoneCode,'') LIKE ?";
  $paramsZ = ["%$qz%", "%$qz%"];
}
$sqlZ .= " ORDER BY ZoneName";
$st = $pdo->prepare($sqlZ);
$st->execute($paramsZ);
$zones = $st->fetchAll(PDO::FETCH_ASSOC);

// Para combos (solo activas)
$zonesActive = $pdo->query("SELECT ZoneId, ZoneName, ZoneCode FROM dbo.ZonesNew WHERE IsActive=1 ORDER BY ZoneName")
  ->fetchAll(PDO::FETCH_ASSOC);

// Edit zona
$editZoneId = (int)($_GET['edit_zone'] ?? 0);
$editZone = null;
if ($editZoneId > 0) {
  foreach ($zones as $z) {
    if ((int)$z['ZoneId'] === $editZoneId) { $editZone = $z; break; }
  }
}

// Locations
$ql = trim((string)($_GET['ql'] ?? ''));
$sqlL = "
  SELECT l.LocationId, l.LocationName, l.LocationCode, l.ZoneId, l.IsActive,
         z.ZoneName, z.ZoneCode
  FROM dbo.Locations l
  LEFT JOIN dbo.ZonesNew z ON z.ZoneId = l.ZoneId
";
$paramsL = [];
if ($ql !== '') {
  $sqlL .= " WHERE l.LocationName LIKE ? OR l.LocationCode LIKE ? OR ISNULL(z.ZoneName,'') LIKE ?";
  $paramsL = ["%$ql%", "%$ql%", "%$ql%"];
}
$sqlL .= " ORDER BY l.LocationName";
$st = $pdo->prepare($sqlL);
$st->execute($paramsL);
$locations = $st->fetchAll(PDO::FETCH_ASSOC);

// Edit location
$editLocId = (int)($_GET['edit_loc'] ?? 0);
$editLoc = null;
if ($editLocId > 0) {
  foreach ($locations as $l) {
    if ((int)$l['LocationId'] === $editLocId) { $editLoc = $l; break; }
  }
}
?>
<!doctype html>
<html lang="es">
<head>
  <link rel="stylesheet" href="/insumosHI/public/assets/styles.css">
  <meta charset="utf-8">
  <title>InsumosHI - Zonas y Servicios</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
</head>
<body>
<?php require_once __DIR__ . '/../views/partials/header.php'; ?>

<div class="container">

  <div class="card hero">
    <div style="display:flex; align-items:flex-start; justify-content:space-between; gap:12px; flex-wrap:wrap;">
      <div>
        <h2 style="margin:0;">Zonas y Servicios <span class="muted">(Admin)</span></h2>
        <p class="muted" style="margin-top:6px;">
          Zonas = estructura (ZONA 1, ZONA 1.1, ZONA 2). Servicios = lugares reales (Pediatría, Guardia) con su código.
        </p>
      </div>
      <div class="actions" style="margin:0;">
        <a class="btn btn-soft" href="/insumosHI/public/index.php">← Volver</a>
      </div>
    </div>
  </div>

  <?php if ($error): ?>
    <div class="card">
      <div class="notice error"><b>Error:</b> <?= htmlspecialchars($error) ?></div>
    </div>
  <?php endif; ?>

  <!-- ================= ZONAS ================= -->
  <div class="card">
    <h3 style="margin:0;">Zonas</h3>
    <p class="muted" style="margin:6px 0 0 0;">Se cargan muy pocas veces. No hay jerarquía: ZONA 1.1 es una zona aparte.</p>
  </div>

  <div class="grid-2">
    <div class="card">
      <h3 style="margin-top:0;">Buscar zonas</h3>
      <form method="get" class="stack">
        <label class="muted">Nombre o código</label>
        <input name="qz" placeholder="Buscar..." value="<?= htmlspecialchars($qz) ?>">
        <div class="actions">
          <button class="btn btn-primary" type="submit">Buscar</button>
          <a class="btn btn-soft" href="/insumosHI/public/admin_zones.php">Limpiar</a>
        </div>
      </form>
    </div>

    <div class="card">
      <?php $isEditZ = ($editZone !== null); ?>
      <h3 style="margin-top:0;"><?= $isEditZ ? 'Editar zona' : 'Crear zona' ?></h3>

      <form method="post" class="stack" autocomplete="off">
        <input type="hidden" name="module" value="zones">
        <?php if ($isEditZ): ?>
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="ZoneId" value="<?= (int)$editZone['ZoneId'] ?>">
        <?php else: ?>
          <input type="hidden" name="action" value="create">
        <?php endif; ?>

        <div class="row">
          <div>
            <label>Nombre</label>
            <input name="ZoneName" required
                   value="<?= htmlspecialchars((string)($isEditZ ? $editZone['ZoneName'] : '')) ?>"
                   placeholder="Ej: ZONA 1">
          </div>
          <div>
            <label>Código</label>
            <input name="ZoneCode"
                   value="<?= htmlspecialchars((string)($isEditZ ? ($editZone['ZoneCode'] ?? '') : '')) ?>"
                   placeholder="Ej: Z1">
            <p class="muted" style="margin:8px 0 0 0;">Opcional. Ej: Z1, Z1-1, Z2.</p>
          </div>
        </div>

        <?php if ($isEditZ): ?>
          <label style="display:flex; align-items:center; gap:8px;">
            <input type="checkbox" name="IsActive" <?= ((int)$editZone['IsActive'] === 1) ? 'checked' : '' ?>>
            Activa
          </label>
        <?php endif; ?>

        <div class="actions">
          <button class="btn btn-primary" type="submit"><?= $isEditZ ? 'Guardar cambios' : 'Crear' ?></button>
          <?php if ($isEditZ): ?>
            <a class="btn btn-soft" href="/insumosHI/public/admin_zones.php">Cancelar</a>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>

  <div class="card">
    <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;">
      <h3 style="margin:0;">Listado de zonas</h3>
      <div class="muted">Total: <?= count($zones) ?></div>
    </div>

    <div class="table-wrap" style="margin-top:12px;">
      <table class="table">
        <thead>
          <tr>
            <th style="width:80px;">ID</th>
            <th>Nombre</th>
            <th style="width:140px;">Código</th>
            <th style="width:110px;">Activa</th>
            <th style="width:240px;">Acciones</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($zones as $z): ?>
            <tr>
              <td>#<?= (int)$z['ZoneId'] ?></td>
              <td><?= htmlspecialchars((string)$z['ZoneName']) ?></td>
              <td><?= !empty($z['ZoneCode']) ? '<span class="pill">'.htmlspecialchars((string)$z['ZoneCode']).'</span>' : '<span class="muted">—</span>' ?></td>
              <td>
                <?php if ((int)$z['IsActive'] === 1): ?>
                  <span class="badge badge-ok">Sí</span>
                <?php else: ?>
                  <span class="badge badge-warn">No</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="actions" style="margin:0;">
                  <a class="btn btn-soft" href="/insumosHI/public/admin_zones.php?edit_zone=<?= (int)$z['ZoneId'] ?>">Editar</a>
                  <form method="post" style="display:inline;">
                    <input type="hidden" name="module" value="zones">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="ZoneId" value="<?= (int)$z['ZoneId'] ?>">
                    <button class="btn" type="submit"
                            onclick="return confirm('¿Seguro que querés <?= ((int)$z['IsActive']===1)?'desactivar':'activar' ?> esta zona?');">
                      <?= ((int)$z['IsActive'] === 1) ? 'Desactivar' : 'Activar' ?>
                    </button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (count($zones) === 0): ?>
            <tr><td colspan="5" class="muted">No hay zonas.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- ================= SERVICIOS / UBICACIONES ================= -->
  <div class="card" style="margin-top:16px;">
    <h3 style="margin:0;">Servicios / Ubicaciones</h3>
    <p class="muted" style="margin:6px 0 0 0;">
      Acá cargás “Pediatría”, “Guardia”, etc. Esto es lo que el técnico debería elegir al registrar un egreso.
    </p>
  </div>

  <div class="grid-2">
    <div class="card">
      <h3 style="margin-top:0;">Buscar servicios</h3>
      <form method="get" class="stack">
        <label class="muted">Nombre / código / zona</label>
        <input name="ql" placeholder="Buscar..." value="<?= htmlspecialchars($ql) ?>">
        <div class="actions">
          <button class="btn btn-primary" type="submit">Buscar</button>
          <a class="btn btn-soft" href="/insumosHI/public/admin_zones.php">Limpiar</a>
        </div>
      </form>
    </div>

    <div class="card">
      <?php $isEditL = ($editLoc !== null); ?>
      <h3 style="margin-top:0;"><?= $isEditL ? 'Editar servicio' : 'Crear servicio' ?></h3>

      <form method="post" class="stack" autocomplete="off">
        <input type="hidden" name="module" value="locations">
        <?php if ($isEditL): ?>
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="LocationId" value="<?= (int)$editLoc['LocationId'] ?>">
        <?php else: ?>
          <input type="hidden" name="action" value="create">
        <?php endif; ?>

        <div class="row">
          <div>
            <label>Nombre</label>
            <input name="LocationName" required
                   value="<?= htmlspecialchars((string)($isEditL ? $editLoc['LocationName'] : '')) ?>"
                   placeholder="Ej: Pediatría">
          </div>
          <div>
            <label>Código</label>
            <input name="LocationCode" required
                   value="<?= htmlspecialchars((string)($isEditL ? $editLoc['LocationCode'] : '')) ?>"
                   placeholder="Ej: ped-01">
            <p class="muted" style="margin:8px 0 0 0;">Este código es el que se autocompleta en egresos.</p>
          </div>
        </div>

        <div class="row">
          <div>
            <label>Zona</label>
            <select name="ZoneId" required>
              <option value="0">Seleccionar...</option>
              <?php foreach ($zonesActive as $z): ?>
                <?php
                  $zid = (int)$z['ZoneId'];
                  $sel = $isEditL && (int)$editLoc['ZoneId'] === $zid ? 'selected' : '';
                ?>
                <option value="<?= $zid ?>" <?= $sel ?>>
                  <?= htmlspecialchars((string)$z['ZoneName']) ?><?= !empty($z['ZoneCode']) ? ' ('.htmlspecialchars((string)$z['ZoneCode']).')' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <?php if ($isEditL): ?>
            <div style="display:flex; align-items:flex-end;">
              <label style="display:flex; align-items:center; gap:8px; margin:0;">
                <input type="checkbox" name="IsActive" <?= ((int)$editLoc['IsActive'] === 1) ? 'checked' : '' ?>>
                Activo
              </label>
            </div>
          <?php endif; ?>
        </div>

        <div class="actions">
          <button class="btn btn-primary" type="submit"><?= $isEditL ? 'Guardar cambios' : 'Crear' ?></button>
          <?php if ($isEditL): ?>
            <a class="btn btn-soft" href="/insumosHI/public/admin_zones.php">Cancelar</a>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>

  <div class="card">
    <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;">
      <h3 style="margin:0;">Listado de servicios</h3>
      <div class="muted">Total: <?= count($locations) ?></div>
    </div>

    <div class="table-wrap" style="margin-top:12px;">
      <table class="table">
        <thead>
          <tr>
            <th style="width:90px;">ID</th>
            <th>Nombre</th>
            <th style="width:150px;">Código</th>
            <th>Zona</th>
            <th style="width:110px;">Activo</th>
            <th style="width:240px;">Acciones</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($locations as $l): ?>
            <tr>
              <td>#<?= (int)$l['LocationId'] ?></td>
              <td><?= htmlspecialchars((string)$l['LocationName']) ?></td>
              <td><span class="pill"><?= htmlspecialchars((string)$l['LocationCode']) ?></span></td>
              <td>
                <?= !empty($l['ZoneName']) ? htmlspecialchars((string)$l['ZoneName']) : '<span class="muted">—</span>' ?>
              </td>
              <td>
                <?php if ((int)$l['IsActive'] === 1): ?>
                  <span class="badge badge-ok">Sí</span>
                <?php else: ?>
                  <span class="badge badge-warn">No</span>
                <?php endif; ?>
              </td>
              <td>
                <div class="actions" style="margin:0;">
                  <a class="btn btn-soft" href="/insumosHI/public/admin_zones.php?edit_loc=<?= (int)$l['LocationId'] ?>">Editar</a>
                  <form method="post" style="display:inline;">
                    <input type="hidden" name="module" value="locations">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="LocationId" value="<?= (int)$l['LocationId'] ?>">
                    <button class="btn" type="submit"
                            onclick="return confirm('¿Seguro que querés <?= ((int)$l['IsActive']===1)?'desactivar':'activar' ?> este servicio?');">
                      <?= ((int)$l['IsActive'] === 1) ? 'Desactivar' : 'Activar' ?>
                    </button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (count($locations) === 0): ?>
            <tr><td colspan="6" class="muted">No hay servicios.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

</div>

</body>
</html>
