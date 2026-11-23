<?php
require_once dirname(__DIR__) . '/db.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function requireAdmin(PDO $pdo): array
{
    if (($_SESSION['logged_in'] ?? false) !== true || !isset($_SESSION['user_id'])) {
        header('Location: ../index.html');
        exit;
    }

    $stmt = $pdo->prepare(
        'SELECT a.Admin_ID, a.Security_Level, u.First_Name, u.Last_Name
         FROM Admin a JOIN User u ON u.User_ID = a.Admin_ID
         WHERE a.Admin_ID = :admin_id'
    );
    $stmt->execute([':admin_id' => $_SESSION['user_id']]);
    $admin = $stmt->fetch();
    if (!$admin) {
        $_SESSION = [];
        session_destroy();
        header('Location: ../index.html');
        exit;
    }

    return $admin;
}

function adminCsrfToken(): string
{
    if (empty($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['admin_csrf_token'];
}

function verifyAdminCsrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals(adminCsrfToken(), $token)) {
        http_response_code(400);
        exit('Invalid request token. Please reload the page and try again.');
    }
}

function setAdminFlash(string $type, string $message): void
{
    $_SESSION['admin_flash'] = ['type' => $type, 'message' => $message];
}

function getAdminFlash(): ?array
{
    $flash = $_SESSION['admin_flash'] ?? null;
    unset($_SESSION['admin_flash']);
    return is_array($flash) ? $flash : null;
}

function redirectManagement(string $page, array $query = []): void
{
    $url = $page . ($query ? '?' . http_build_query($query) : '');
    header('Location: ' . $url);
    exit;
}

function positiveInt($value): ?int
{
    $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $parsed === false ? null : $parsed;
}

function validDate(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}
