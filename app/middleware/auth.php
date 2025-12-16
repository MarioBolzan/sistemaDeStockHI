<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

function require_login(): void {
    if (!current_user()) {
        header("Location: /insumosHI/public/login.php");
        exit;
    }
}

function require_role(string $roleName): void {
    $u = current_user();
    if (!$u || ($u['role'] ?? '') !== $roleName) {
        http_response_code(403);
        echo "403 - No tenés permisos.";
        exit;
    }
}
