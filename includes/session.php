<?php
declare(strict_types=1);

function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function init_session(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('SMARTLIB_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function get_csrf_token(): string
{
    init_session();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token): void
{
    $expected = get_csrf_token();
    if (!is_string($token) || $token === '' || !hash_equals($expected, $token)) {
        throw new RuntimeException('Token keamanan CSRF tidak valid. Muat ulang halaman.', 403);
    }
}

function get_auth_session(): ?array
{
    init_session();
    $auth = $_SESSION['auth'] ?? null;
    if (!is_array($auth)) {
        return null;
    }
    $role = $auth['role'] ?? '';
    $user = $auth['user'] ?? null;
    $token = $auth['token'] ?? '';
    $expiresAt = (string)($auth['expires_at'] ?? '');
    $expTs = $expiresAt !== '' ? strtotime($expiresAt) : false;

    if (
        ($role !== 'staf' && $role !== 'anggota') ||
        !is_array($user) ||
        !is_string($token) ||
        strlen($token) < 32 ||
        $expTs === false ||
        $expTs <= time()
    ) {
        unset($_SESSION['auth']);
        return null;
    }

    return [
        'role' => $role,
        'user' => $user,
        'expires_at' => $expiresAt,
    ];
}

function get_db_session_token(): ?string
{
    if (get_auth_session() === null) {
        return null;
    }
    $token = $_SESSION['auth']['token'] ?? null;
    return is_string($token) ? $token : null;
}

function get_auth_role(): ?string
{
    $auth = get_auth_session();
    return $auth['role'] ?? null;
}

function set_auth_session(string $role, array $user, string $token, string $expiresAt): array
{
    init_session();
    session_regenerate_id(true);
    $_SESSION['auth'] = [
        'role' => $role,
        'user' => $user,
        'token' => $token,
        'expires_at' => $expiresAt,
    ];
    return [
        'role' => $role,
        'user' => $user,
        'expires_at' => $expiresAt,
    ];
}

function clear_auth_session(): void
{
    init_session();
    unset($_SESSION['auth']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}
