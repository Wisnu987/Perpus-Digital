<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/session.php';
require_once $root . '/includes/supabase.php';
require_once $root . '/includes/db.php';

function assert_true(bool $cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$label}\n");
        exit(1);
    }
    echo "[PASS] {$label}\n";
}

function assert_throws(callable $fn, string $expectedClass, string $label): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $expectedClass) {
            echo "[PASS] {$label}\n";
            return;
        }
        fwrite(STDERR, "[FAIL] {$label}: expected {$expectedClass}, got " . get_class($e) . " ({$e->getMessage()})\n");
        exit(1);
    }
    fwrite(STDERR, "[FAIL] {$label}: expected {$expectedClass}, nothing thrown\n");
    exit(1);
}

// 1. Input sanitizer checks
$sanitized = SmartLibraryService::sanitizePostgrestSearch("Matematika (VIII), *2024* \"test\" %_\\");
assert_true($sanitized === 'Matematika VIII 2024 test', 'sanitizePostgrestSearch strips PostgREST special chars');
assert_true(mb_strlen(SmartLibraryService::sanitizePostgrestSearch(str_repeat('a', 150))) === 100, 'sanitizePostgrestSearch caps length at 100');

assert_true(SmartLibraryService::sanitizeStrictIdentifier(' A001 ') === 'A001', 'sanitizeStrictIdentifier accepts valid ID');
assert_true(SmartLibraryService::sanitizeStrictIdentifier('A001; DROP TABLE') === '', 'sanitizeStrictIdentifier rejects injection string');

// 2. Client-boundary validation checks (no network required)
$service = new SmartLibraryService();

assert_throws(
    fn() => $service->loginAnggota('A001; DROP', '1234567890'),
    InvalidArgumentException::class,
    'loginAnggota rejects invalid ID format'
);

assert_throws(
    fn() => $service->loginAnggota('A001', '12345'),
    InvalidArgumentException::class,
    'loginAnggota rejects short NISN/NIP'
);

assert_throws(
    fn() => $service->saveStaf(['username' => 'ab', 'password' => '12345678'], false),
    InvalidArgumentException::class,
    'saveStaf rejects short username'
);

assert_throws(
    fn() => $service->saveStaf(['username' => 'staf_baru', 'password' => '123'], false),
    InvalidArgumentException::class,
    'saveStaf rejects short password'
);

assert_throws(
    fn() => $service->createPeminjaman(['copies' => [], 'tgl_pinjam' => '2026-12-01', 'tgl_jatuh_tempo' => '2026-12-08']),
    InvalidArgumentException::class,
    'createPeminjaman rejects empty copies'
);

assert_throws(
    fn() => $service->createPeminjaman([
        'copies' => [['id_buku' => 'B001', 'no_eksemplar' => 1]],
        'tgl_pinjam' => '2026-12-10',
        'tgl_jatuh_tempo' => '2026-12-05',
    ]),
    InvalidArgumentException::class,
    'createPeminjaman rejects jatuh_tempo < tgl_pinjam'
);

// 3. Live Supabase smoke checks via PHP backend
$schema = $service->checkSchema();
assert_true(($schema['connected'] ?? false) === true, 'Supabase connected via PHP cURL');
assert_true(($schema['schemaReady'] ?? false) === true, 'Supabase schema ready');

$cats = $service->getKategoriList();
assert_true(is_array($cats) && count($cats) > 0, 'getKategoriList returns non-empty array');

$katalog = $service->getKatalogStok('Matematika', 'ALL');
assert_true(is_array($katalog), 'getKatalogStok returns array');

$inv = $service->getInventarisList(null, 'Tersedia');
assert_true(is_array($inv) && count($inv) > 0 && isset($inv[0]['katalog_buku']), 'getInventarisList returns embedded katalog_buku');

$m2 = $service->mission2CariBuku('Matematika');
assert_true(is_array($m2), 'mission2CariBuku returns array');

echo "ALL SELF-CHECKS PASSED\n";
