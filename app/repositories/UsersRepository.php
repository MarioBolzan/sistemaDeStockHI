<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

function find_user_by_username(string $username): ?array {
    $pdo = db();
    $stmt = $pdo->prepare("
        SELECT u.UserId, u.Username, u.PasswordHash, u.FullName, u.IsActive, r.RoleName
        FROM dbo.Users u
        JOIN dbo.Roles r ON r.RoleId = u.RoleId
        WHERE u.Username = ?
    ");
    $stmt->execute([$username]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
