<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/supabase.php';
require_once __DIR__ . '/includes/db.php';

init_session();

$action = (string)($_GET['action'] ?? '');

if ($action === 'schema_sql') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Method Not Allowed');
    }
    $schemaPath = __DIR__ . '/database/schema.sql';
    if (!is_file($schemaPath)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('schema.sql not found');
    }
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    readfile($schemaPath);
    exit;
}

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function json_out(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
        throw new InvalidArgumentException('Body JSON tidak valid.', 400);
    }
    return $decoded;
}

$service = new SmartLibraryService();
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

$getActions = [
    'init',
    'check_schema',
    'session',
    'dashboard_stats',
    'kategori_list',
    'katalog_stok',
    'inventaris_list',
    'anggota_list',
    'anggota_trash',
    'staf_list',
    'peminjaman_list',
    'pengembalian_list',
    'denda_list',
    'next_id',
    'mission1',
    'mission2',
    'mission3',
    'mission4',
    'mission5',
    'laporan_statistik',
];

$postActions = [
    'login_staf',
    'login_anggota',
    'logout',
    'save_kategori',
    'delete_kategori',
    'save_katalog',
    'delete_katalog',
    'add_inventaris_copy',
    'update_inventaris_copy',
    'delete_inventaris_copy',
    'create_anggota',
    'update_anggota',
    'delete_anggota',
    'restore_anggota',
    'save_staf',
    'delete_staf',
    'create_peminjaman',
    'process_pengembalian',
    'bayar_denda',
    'update_denda',
];

try {
    if ($method === 'GET' && in_array($action, $getActions, true)) {
        $data = match ($action) {
            'init' => array_merge($service->checkSchema(), [
                'auth' => get_auth_session(),
                'csrfToken' => get_csrf_token(),
            ]),
            'check_schema' => $service->checkSchema(),
            'session' => [
                'auth' => get_auth_session(),
                'csrfToken' => get_csrf_token(),
            ],
            'dashboard_stats' => $service->getDashboardStats(),
            'kategori_list' => $service->getKategoriList(),
            'katalog_stok' => $service->getKatalogStok(
                (string)($_GET['search'] ?? ''),
                (string)($_GET['idKategori'] ?? 'ALL')
            ),
            'inventaris_list' => $service->getInventarisList(
                isset($_GET['idBuku']) && $_GET['idBuku'] !== '' ? (string)$_GET['idBuku'] : null,
                (string)($_GET['status'] ?? 'ALL')
            ),
            'anggota_list' => $service->getAnggotaList(
                (string)($_GET['tipe'] ?? 'ALL'),
                (string)($_GET['search'] ?? '')
            ),
            'anggota_trash' => $service->getAnggotaTrash(),
            'staf_list' => $service->getStafList(),
            'peminjaman_list' => $service->getPeminjamanList(
                (string)($_GET['status'] ?? 'ALL'),
                (string)($_GET['search'] ?? '')
            ),
            'pengembalian_list' => $service->getPengembalianList(),
            'denda_list' => $service->getDendaList((string)($_GET['statusFilter'] ?? 'ALL')),
            'next_id' => $service->nextId(
                (string)($_GET['table'] ?? ''),
                (string)($_GET['prefix'] ?? ''),
                (int)($_GET['pad'] ?? 3)
            ),
            'mission1' => $service->mission1CariAnggota((string)($_GET['keyword'] ?? '')),
            'mission2' => $service->mission2CariBuku((string)($_GET['keyword'] ?? '')),
            'mission3' => $service->mission3PeminjamanTanggal(
                isset($_GET['tglPinjam']) && $_GET['tglPinjam'] !== '' ? (string)$_GET['tglPinjam'] : null
            ),
            'mission4' => $service->mission4PeminjamanAnggota((string)($_GET['idOrNama'] ?? '')),
            'mission5' => $service->mission5DendaBelumLunas(),
            'laporan_statistik' => $service->getLaporanStatistik(),
        };
        json_out(200, ['ok' => true, 'data' => $data]);
    }

    if (in_array($action, $postActions, true)) {
        if ($method !== 'POST') {
            json_out(405, ['ok' => false, 'error' => 'Method Not Allowed']);
        }
        verify_csrf_token($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
        $body = read_json_body();

        $data = match ($action) {
            'login_staf' => array_merge(
                $service->loginStaf((string)($body['username'] ?? ''), (string)($body['password'] ?? '')),
                ['csrfToken' => get_csrf_token()]
            ),
            'login_anggota' => array_merge(
                $service->loginAnggota((string)($body['id_anggota'] ?? ''), (string)($body['identitas'] ?? '')),
                ['csrfToken' => get_csrf_token()]
            ),
            'logout' => (function () use ($service): array {
                $service->logout();
                return ['loggedOut' => true, 'csrfToken' => get_csrf_token()];
            })(),
            'save_kategori' => $service->saveKategori(
                is_array($body['payload'] ?? null) ? $body['payload'] : $body,
                (bool)($body['isEdit'] ?? false)
            ),
            'delete_kategori' => $service->deleteKategori((string)($body['id_kategori'] ?? '')),
            'save_katalog' => $service->saveKatalog(
                is_array($body['payload'] ?? null) ? $body['payload'] : $body,
                (bool)($body['isEdit'] ?? false),
                (int)($body['initialCopies'] ?? 1)
            ),
            'delete_katalog' => $service->deleteKatalog((string)($body['id_buku'] ?? '')),
            'add_inventaris_copy' => $service->addInventarisCopy($body),
            'update_inventaris_copy' => $service->updateInventarisCopy($body),
            'delete_inventaris_copy' => $service->deleteInventarisCopy(
                (string)($body['id_buku'] ?? ''),
                (int)($body['no_eksemplar'] ?? 0)
            ),
            'create_anggota' => $service->saveAnggotaLengkap(
                is_array($body['base'] ?? null) ? $body['base'] : [],
                (string)($body['tipe'] ?? ''),
                is_array($body['detail'] ?? null) ? $body['detail'] : [],
                false
            ),
            'update_anggota' => $service->saveAnggotaLengkap(
                is_array($body['base'] ?? null) ? $body['base'] : [],
                (string)($body['tipe'] ?? ''),
                is_array($body['detail'] ?? null) ? $body['detail'] : [],
                true,
                isset($body['id_anggota']) ? (string)$body['id_anggota'] : null
            ),
            'delete_anggota' => $service->deleteAnggota((string)($body['id_anggota'] ?? '')),
            'restore_anggota' => $service->restoreAnggota((int)($body['trash_id'] ?? 0)),
            'save_staf' => $service->saveStaf(
                is_array($body['payload'] ?? null) ? $body['payload'] : $body,
                (bool)($body['isEdit'] ?? false)
            ),
            'delete_staf' => $service->deleteStaf((string)($body['id_staf'] ?? '')),
            'create_peminjaman' => $service->createPeminjaman($body),
            'process_pengembalian' => $service->processPengembalian($body),
            'bayar_denda' => $service->bayarDenda(
                (string)($body['id_denda'] ?? ''),
                isset($body['tgl_bayar']) ? (string)$body['tgl_bayar'] : null
            ),
            'update_denda' => $service->updateDenda($body),
        };
        json_out(200, ['ok' => true, 'data' => $data]);
    }

    if (in_array($action, $getActions, true)) {
        json_out(405, ['ok' => false, 'error' => 'Method Not Allowed']);
    }

    json_out(404, ['ok' => false, 'error' => 'Action API tidak dikenal.']);
} catch (SupabaseException $e) {
    if ($e->pgCode === '28000') {
        clear_auth_session();
        json_out(401, ['ok' => false, 'code' => '28000', 'error' => $e->getMessage()]);
    }
    $status = ($e->httpStatus >= 400 && $e->httpStatus < 600) ? $e->httpStatus : 500;
    json_out($status, ['ok' => false, 'code' => $e->pgCode, 'error' => $e->getMessage()]);
} catch (InvalidArgumentException $e) {
    $code = $e->getCode();
    $status = ($code >= 400 && $code < 600) ? $code : 400;
    json_out($status, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    $status = $e->getCode() === 403 ? 403 : 500;
    json_out($status, ['ok' => false, 'error' => $e->getMessage()]);
}
