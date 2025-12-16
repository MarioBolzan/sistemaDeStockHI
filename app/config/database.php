<?php
declare(strict_types=1);

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $server   = "DESKTOP-JMD48EJ\\SQLEXPRESS02";
    $database = "InsumosHI";
    $dsn = "sqlsrv:Server=$server;Database=$database;TrustServerCertificate=1";

    $pdo = new PDO($dsn, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    return $pdo;
}
