<?php
declare(strict_types=1);

if (!isset($pageTitle)) $pageTitle = 'InsumosHI';
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <title><?= htmlspecialchars($pageTitle) ?></title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="stylesheet" href="/insumosHI/public/assets/styles.css">
</head>
<body>
<?php require_once __DIR__ . '/header.php'; ?>
<div class="container">
