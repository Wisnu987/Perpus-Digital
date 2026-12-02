<?php
declare(strict_types=1);

class SmartLibraryService
{
    private SupabaseClient $client;

    public function __construct(?SupabaseClient $client = null)
    {
        $this->client = $client ?? new SupabaseClient(SUPABASE_URL, SUPABASE_PUBLISHABLE_KEY);
    }

    public static function sanitizePostgrestSearch(string $str): string
    {
        $slice = mb_substr($str, 0, 100, 'UTF-8');
        $cleaned = preg_replace('/[(),.*"\\\'\\\\%_]/u', ' ', $slice) ?? '';
        $collapsed = preg_replace('/\s+/u', ' ', $cleaned) ?? '';
        return trim($collapsed);
    }

    public static function sanitizeStrictIdentifier(string $str): string
    {
        $trimmed = trim($str);
        return preg_match('/^[A-Za-z0-9_-]{1,30}$/', $trimmed) === 1 ? $trimmed : '';
    }

    public static function todayLocalISO(): string
    {
        return date('Y-m-d');
    }

    private function token(): ?string
    {
        return get_db_session_token();
    }

    public function checkSchema(): array
    {
        $res = $this->client->request('GET', '/rest/v1/kategori_buku', [
            'select' => 'id_kategori',
            'limit' => '1',
        ]);

        if ($res['status'] >= 200 && $res['status'] < 300) {
            return ['connected' => true, 'schemaReady' => true];
        }

        $data = is_array($res['data']) ? $res['data'] : [];
        $code = (string)($data['code'] ?? '');
        $msg = (string)($data['message'] ?? $res['raw'] ?? 'HTTP ' . $res['status']);
        $lower = strtolower($msg);
        $isMissing = $code === 'PGRST205'
            || $code === '42P01'
            || str_contains($lower, 'does not exist')
            || str_contains($lower, 'schema cache');

        if ($isMissing) {
            return ['connected' => true, 'schemaReady' => false, 'reason' => $msg];
        }

        throw new SupabaseException("Koneksi Supabase gagal: {$msg}", $code, $res['status'] > 0 ? $res['status'] : 502);
    }

    // ==================== AUTENTIKASI & SESI SERVER-SIDE ====================
    public function loginStaf(string $username, string $password): array
    {
        $rows = $this->client->rpc('staf_login_session', [
            'p_username' => trim($username),
            'p_password' => $password,
        ], 'Login staf');

        if (!is_array($rows) || count($rows) === 0) {
            throw new InvalidArgumentException('Username atau password staf salah.', 401);
        }

        $row = $rows[0];
        $user = [
            'id_staf' => $row['id_staf'],
            'jabatan' => $row['jabatan'],
            'username' => $row['username'],
            'id_supervisor' => $row['id_supervisor'],
        ];
        return set_auth_session('staf', $user, (string)$row['session_token'], (string)$row['expires_at']);
    }

    public function loginAnggota(string $idAnggota, string $identitas): array
    {
        $qId = self::sanitizeStrictIdentifier($idAnggota);
        $qIdent = trim($identitas);
        if ($qId === '') {
            throw new InvalidArgumentException('Format ID Anggota tidak valid (misal: A001).', 400);
        }
        if (preg_match('/^\d{10,18}$/', $qIdent) !== 1) {
            throw new InvalidArgumentException('Masukkan NISN (10 digit) atau NIP (18 digit) yang valid.', 400);
        }

        $rows = $this->client->rpc('anggota_login_session', [
            'p_id_anggota' => $qId,
            'p_identitas' => $qIdent,
        ], 'Login anggota');

        if (!is_array($rows) || count($rows) === 0) {
            throw new InvalidArgumentException('Kombinasi ID Anggota dan NISN/NIP tidak cocok.', 401);
        }

        $row = $rows[0];
        $user = [
            'id_anggota' => $row['id_anggota'],
            'nama' => $row['nama'],
            'tipe_anggota' => $row['tipe_anggota'],
            'kelas' => $row['kelas'],
            'tahun_angkatan' => $row['tahun_angkatan'],
            'unit_kerja_mata_pelajaran' => $row['unit_kerja_mata_pelajaran'],
            'tgl_bergabung' => $row['tgl_bergabung'],
        ];
        return set_auth_session('anggota', $user, (string)$row['session_token'], (string)$row['expires_at']);
    }

    public function logout(): void
    {
        $token = get_db_session_token();
        $role = get_auth_role();
        clear_auth_session();
        if ($token === null || $token === '') {
            return;
        }
        try {
            $fn = $role === 'staf' ? 'staf_logout_session' : 'anggota_logout_session';
            $this->client->rpc($fn, ['p_token' => $token], 'Logout');
        } catch (Throwable) {
            // Abaikan error jaringan saat logout
        }
    }

    // ==================== ID GENERATOR & DASHBOARD ====================
    public function nextId(string $table, string $prefix, int $pad = 3): mixed
    {
        return $this->client->rpc('rpc_next_id', [
            'p_token' => $this->token(),
            'p_table' => $table,
            'p_prefix' => $prefix,
            'p_pad' => $pad,
        ], "Ambil ID {$table}");
    }

    public function getDashboardStats(): mixed
    {
        return $this->client->rpc('rpc_get_dashboard_stats', [
            'p_token' => $this->token(),
        ], 'Statistik dashboard');
    }

    // ==================== KATEGORI, KATALOG & INVENTARIS ====================
    public function getKategoriList(): array
    {
        return $this->client->select('kategori_buku', [
            'select' => '*',
            'order' => 'id_kategori.asc',
        ], 'Ambil kategori');
    }

    public function saveKategori(array $payload, bool $isEdit = false): mixed
    {
        $lokasi = $payload['lokasi_rak'] ?? null;
        return $this->client->rpc('rpc_save_kategori', [
            'p_token' => $this->token(),
            'p_id_kategori' => $payload['id_kategori'] ?? '',
            'p_nama_kategori' => $payload['nama_kategori'] ?? '',
            'p_lokasi_rak' => ($lokasi !== '' ? $lokasi : null),
            'p_is_edit' => $isEdit,
        ], $isEdit ? 'Perbarui kategori' : 'Tambah kategori');
    }

    public function deleteKategori(string $idKategori): mixed
    {
        return $this->client->rpc('rpc_delete_kategori', [
            'p_token' => $this->token(),
            'p_id_kategori' => $idKategori,
        ], 'Hapus kategori');
    }

    public function getKatalogStok(string $search = '', string $idKategori = 'ALL'): array
    {
        $query = [
            'select' => '*',
            'order' => 'id_buku.asc',
        ];
        if ($idKategori !== '' && $idKategori !== 'ALL') {
            $query['id_kategori'] = 'eq.' . $idKategori;
        }
        $s = self::sanitizePostgrestSearch($search);
        if ($s !== '') {
            $query['or'] = "(judul.ilike.*{$s}*,isbn.ilike.*{$s}*,penerbit.ilike.*{$s}*,id_buku.ilike.*{$s}*)";
        }
        return $this->client->select('v_katalog_stok', $query, 'Ambil katalog');
    }

    public function saveKatalog(array $payload, bool $isEdit = false, int $initialCopies = 1): mixed
    {
        $penerbit = $payload['penerbit'] ?? null;
        $tahun = $payload['tahun_terbit'] ?? null;
        return $this->client->rpc('rpc_save_katalog', [
            'p_token' => $this->token(),
            'p_id_buku' => $payload['id_buku'] ?? '',
            'p_isbn' => $payload['isbn'] ?? '',
            'p_judul' => $payload['judul'] ?? '',
            'p_penerbit' => ($penerbit !== '' ? $penerbit : null),
            'p_tahun_terbit' => ($tahun !== '' && $tahun !== null ? (int)$tahun : null),
            'p_id_kategori' => $payload['id_kategori'] ?? '',
            'p_is_edit' => $isEdit,
            'p_initial_copies' => max(1, $initialCopies),
        ], $isEdit ? 'Perbarui katalog' : 'Tambah katalog');
    }

    public function deleteKatalog(string $idBuku): mixed
    {
        return $this->client->rpc('rpc_delete_katalog', [
            'p_token' => $this->token(),
            'p_id_buku' => $idBuku,
        ], 'Hapus katalog buku');
    }

    public function getInventarisList(?string $idBuku = null, string $status = 'ALL'): array
    {
        $pageSize = 1000;
        $rows = [];
        for ($from = 0; ; $from += $pageSize) {
            $query = [
                'select' => 'id_buku,no_eksemplar,status_ketersediaan,kondisi_fisik,katalog_buku(judul,isbn,kategori_buku(nama_kategori,lokasi_rak))',
                'order' => 'id_buku.asc,no_eksemplar.asc',
            ];
            if ($idBuku !== null && $idBuku !== '') {
                $query['id_buku'] = 'eq.' . $idBuku;
            }
            if ($status !== '' && $status !== 'ALL') {
                $query['status_ketersediaan'] = 'eq.' . $status;
            }
            $to = $from + $pageSize - 1;
            try {
                $batch = $this->client->select('inventaris', $query, 'Ambil inventaris', [
                    'Range-Unit: items',
                    "Range: {$from}-{$to}",
                ]);
            } catch (SupabaseException $e) {
                if ($e->httpStatus === 416 && $from > 0) {
                    break;
                }
                throw $e;
            }
            array_push($rows, ...$batch);
            if (count($batch) < $pageSize) {
                break;
            }
        }
        return $rows;
    }

    public function addInventarisCopy(array $payload): mixed
    {
        return $this->client->rpc('rpc_add_inventaris_copy', [
            'p_token' => $this->token(),
            'p_id_buku' => $payload['id_buku'] ?? '',
            'p_status_ketersediaan' => $payload['status_ketersediaan'] ?? 'Tersedia',
            'p_kondisi_fisik' => $payload['kondisi_fisik'] ?? 'Baik',
        ], 'Tambah eksemplar');
    }

    public function updateInventarisCopy(array $payload): mixed
    {
        return $this->client->rpc('rpc_update_inventaris_copy', [
            'p_token' => $this->token(),
            'p_id_buku' => $payload['id_buku'] ?? '',
            'p_no_eksemplar' => (int)($payload['no_eksemplar'] ?? 0),
            'p_status_ketersediaan' => $payload['status_ketersediaan'] ?? 'Tersedia',
            'p_kondisi_fisik' => $payload['kondisi_fisik'] ?? 'Baik',
        ], 'Perbarui eksemplar');
    }

    public function deleteInventarisCopy(string $idBuku, int $noEksemplar): mixed
    {
        return $this->client->rpc('rpc_delete_inventaris_copy', [
            'p_token' => $this->token(),
            'p_id_buku' => $idBuku,
            'p_no_eksemplar' => $noEksemplar,
        ], 'Hapus eksemplar');
    }

    // ==================== ANGGOTA (DISJOINT) & STAF (REKURSIF) ====================
    public function getAnggotaList(string $tipe = 'ALL', string $search = ''): mixed
    {
        return $this->client->rpc('rpc_get_anggota_list', [
            'p_token' => $this->token(),
            'p_tipe' => $tipe !== '' ? $tipe : 'ALL',
            'p_search' => $search,
        ], 'Ambil anggota');
    }

    public function saveAnggotaLengkap(array $base, string $tipe, array $detail, bool $isEdit = false, ?string $idAnggota = null): mixed
    {
        $id = $isEdit ? ($idAnggota ?? ($base['id_anggota'] ?? '')) : ($base['id_anggota'] ?? '');
        return $this->client->rpc('rpc_save_anggota', [
            'p_token' => $this->token(),
            'p_id_anggota' => $id,
            'p_nama' => $base['nama'] ?? '',
            'p_no_telepon' => $base['no_telepon'] ?? '',
            'p_alamat' => $base['alamat'] ?? '',
            'p_tgl_bergabung' => $base['tgl_bergabung'] ?? '',
            'p_tipe' => $tipe,
            'p_nisn' => !empty($detail['nisn']) ? $detail['nisn'] : null,
            'p_kelas' => !empty($detail['kelas']) ? $detail['kelas'] : null,
            'p_tahun_angkatan' => !empty($detail['tahun_angkatan']) ? $detail['tahun_angkatan'] : null,
            'p_nip' => !empty($detail['nip']) ? $detail['nip'] : null,
            'p_unit_kerja' => !empty($detail['unit_kerja_mata_pelajaran']) ? $detail['unit_kerja_mata_pelajaran'] : null,
            'p_is_edit' => $isEdit,
        ], $isEdit ? 'Perbarui anggota' : 'Tambah anggota');
    }

    public function deleteAnggota(string $idAnggota): mixed
    {
        return $this->client->rpc('rpc_delete_anggota', [
            'p_token' => $this->token(),
            'p_id_anggota' => $idAnggota,
        ], 'Hapus anggota');
    }

    public function getAnggotaTrash(): mixed
    {
        return $this->client->rpc('rpc_get_anggota_trash', [
            'p_token' => $this->token(),
        ], 'Ambil arsip anggota terhapus');
    }

    public function restoreAnggota(int $trashId): mixed
    {
        if ($trashId <= 0) {
            throw new InvalidArgumentException('ID arsip anggota tidak valid.', 400);
        }
        return $this->client->rpc('rpc_restore_anggota', [
            'p_token' => $this->token(),
            'p_trash_id' => $trashId,
        ], 'Pulihkan anggota');
    }

    public function getStafList(): mixed
    {
        return $this->client->rpc('rpc_get_staf_list', [
            'p_token' => $this->token(),
        ], 'Ambil data staf');
    }

    public function saveStaf(array $payload, bool $isEdit = false): mixed
    {
        $username = trim((string)($payload['username'] ?? ''));
        if (preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $username) !== 1) {
            throw new InvalidArgumentException('Username staf harus 3-30 karakter (huruf, angka, _, ., atau -).', 400);
        }
        $password = (string)($payload['password'] ?? '');
        if ($password !== '' && strlen($password) < 8) {
            throw new InvalidArgumentException('Password staf minimal 8 karakter.', 400);
        }
        if (!$isEdit && $password === '') {
            throw new InvalidArgumentException('Password wajib diisi untuk staf baru.', 400);
        }

        $sup = $payload['id_supervisor'] ?? null;
        return $this->client->rpc('rpc_upsert_staf', [
            'p_token' => $this->token(),
            'p_id_staf' => $payload['id_staf'] ?? '',
            'p_jabatan' => $payload['jabatan'] ?? '',
            'p_username' => $username,
            'p_password' => ($password !== '' ? $password : null),
            'p_id_supervisor' => ($sup !== '' ? $sup : null),
            'p_is_edit' => $isEdit,
        ], $isEdit ? 'Perbarui staf' : 'Tambah staf');
    }

    public function deleteStaf(string $idStaf): mixed
    {
        return $this->client->rpc('rpc_delete_staf', [
            'p_token' => $this->token(),
            'p_id_staf' => $idStaf,
        ], 'Hapus staf');
    }

    // ==================== SIRKULASI: PEMINJAMAN & PENGEMBALIAN ====================
    public function getPeminjamanList(string $status = 'ALL', string $search = ''): mixed
    {
        return $this->client->rpc('rpc_get_peminjaman_list', [
            'p_token' => $this->token(),
            'p_status' => $status !== '' ? $status : 'ALL',
            'p_search' => $search,
        ], 'Ambil daftar peminjaman');
    }

    public function createPeminjaman(array $payload): mixed
    {
        $copies = $payload['copies'] ?? [];
        if (!is_array($copies) || count($copies) === 0) {
            throw new InvalidArgumentException('Pilih minimal 1 eksemplar buku yang tersedia.', 400);
        }
        $tglPinjam = (string)($payload['tgl_pinjam'] ?? '');
        $tglTempo = (string)($payload['tgl_jatuh_tempo'] ?? '');
        if ($tglPinjam === '' || $tglTempo === '' || $tglTempo < $tglPinjam) {
            throw new InvalidArgumentException('Tanggal jatuh tempo tidak boleh lebih awal dari tanggal pinjam.', 400);
        }

        return $this->client->rpc('rpc_create_peminjaman', [
            'p_token' => $this->token(),
            'p_id_peminjaman' => $payload['id_peminjaman'] ?? '',
            'p_tgl_pinjam' => $tglPinjam,
            'p_tgl_jatuh_tempo' => $tglTempo,
            'p_id_anggota' => $payload['id_anggota'] ?? '',
            'p_copies' => array_values($copies),
        ], 'Simpan peminjaman');
    }

    public function getPengembalianList(): mixed
    {
        return $this->client->rpc('rpc_get_pengembalian_list', [
            'p_token' => $this->token(),
        ], 'Ambil riwayat pengembalian');
    }

    public function processPengembalian(array $payload): mixed
    {
        $items = $payload['items'] ?? [];
        if (!is_array($items) || count($items) === 0) {
            throw new InvalidArgumentException('Pilih minimal 1 eksemplar buku yang dikembalikan.', 400);
        }
        $lateRaw = $payload['hari_terlambat'] ?? 0;
        if (!is_numeric($lateRaw) || (float)$lateRaw < 0) {
            throw new InvalidArgumentException('Hari terlambat tidak boleh bernilai negatif.', 400);
        }
        $lateDays = (int)$lateRaw;
        $denda = $payload['denda'] ?? null;
        $dendaParam = null;
        if (is_array($denda)) {
            $amt = (float)($denda['jumlah_denda'] ?? 0);
            if ($amt < 0) {
                throw new InvalidArgumentException('Nominal denda tidak boleh bernilai negatif.', 400);
            }
            if ($amt > 0) {
                $dendaParam = $denda;
            }
        }

        return $this->client->rpc('rpc_process_pengembalian', [
            'p_token' => $this->token(),
            'p_id_pengembalian' => $payload['id_pengembalian'] ?? '',
            'p_id_peminjaman' => $payload['id_peminjaman'] ?? '',
            'p_tgl_kembali' => $payload['tgl_kembali'] ?? '',
            'p_hari_terlambat' => $lateDays,
            'p_items' => array_values($items),
            'p_denda' => $dendaParam,
        ], 'Catat pengembalian');
    }

    // ==================== SANKSI & DENDA ====================
    public function getDendaList(string $statusFilter = 'ALL'): mixed
    {
        return $this->client->rpc('rpc_get_denda_list', [
            'p_token' => $this->token(),
            'p_status' => $statusFilter !== '' ? $statusFilter : 'ALL',
        ], 'Ambil sanksi denda');
    }

    public function bayarDenda(string $idDenda, ?string $tglBayar = null): mixed
    {
        return $this->client->rpc('rpc_bayar_denda', [
            'p_token' => $this->token(),
            'p_id_denda' => $idDenda,
            'p_tgl_bayar' => ($tglBayar !== null && $tglBayar !== '') ? $tglBayar : self::todayLocalISO(),
        ], 'Pelunasan denda');
    }

    public function updateDenda(array $payload): mixed
    {
        $rawAmt = $payload['jumlah_denda'] ?? null;
        if (!is_numeric($rawAmt) || !is_finite((float)$rawAmt) || (float)$rawAmt < 0) {
            throw new InvalidArgumentException('Jumlah denda tidak boleh bernilai negatif.', 400);
        }
        $amount = (float)$rawAmt;
        $status = (string)($payload['status_pembayaran'] ?? '');
        if ($status !== 'Lunas' && $status !== 'Belum Lunas') {
            throw new InvalidArgumentException('Status pembayaran harus Lunas atau Belum Lunas.', 400);
        }
        $tglBayar = $payload['tgl_bayar'] ?? null;
        if ($tglBayar === '' || $tglBayar === null) {
            $tglBayar = $status === 'Lunas' ? self::todayLocalISO() : null;
        }

        return $this->client->rpc('rpc_update_denda', [
            'p_token' => $this->token(),
            'p_id_denda' => $payload['id_denda'] ?? '',
            'p_jumlah_denda' => $amount,
            'p_status_pembayaran' => $status,
            'p_tgl_bayar' => $tglBayar,
        ], 'Perbarui denda');
    }

    // ==================== 5 SQL MISSION OBJECTIVES & LAPORAN ====================
    public function mission1CariAnggota(string $keyword = ''): mixed
    {
        return $this->client->rpc('rpc_mission1_cari_anggota', [
            'p_token' => $this->token(),
            'p_keyword' => $keyword,
        ], 'Query 1');
    }

    public function mission2CariBuku(string $keyword = ''): array
    {
        $query = [
            'select' => 'id_buku,isbn,judul,penerbit,tahun_terbit,nama_kategori,lokasi_rak,stok_total,stok_tersedia',
            'order' => 'id_buku.asc',
        ];
        $s = self::sanitizePostgrestSearch($keyword);
        if ($s !== '') {
            $query['or'] = "(judul.ilike.*{$s}*,penerbit.ilike.*{$s}*,isbn.ilike.*{$s}*,nama_kategori.ilike.*{$s}*)";
        }
        return $this->client->select('v_katalog_stok', $query, 'Query 2');
    }

    public function mission3PeminjamanTanggal(?string $tglPinjam = null): mixed
    {
        return $this->client->rpc('rpc_mission3_peminjaman_tanggal', [
            'p_token' => $this->token(),
            'p_tgl' => ($tglPinjam !== null && $tglPinjam !== '') ? $tglPinjam : null,
        ], 'Query 3');
    }

    public function mission4PeminjamanAnggota(string $idOrNama = ''): mixed
    {
        return $this->client->rpc('rpc_mission4_peminjaman_anggota', [
            'p_token' => $this->token(),
            'p_keyword' => $idOrNama,
        ], 'Query 4');
    }

    public function mission5DendaBelumLunas(): mixed
    {
        return $this->client->rpc('rpc_mission5_denda_belum_lunas', [
            'p_token' => $this->token(),
        ], 'Query 5');
    }

    public function getLaporanStatistik(): mixed
    {
        return $this->client->rpc('rpc_get_laporan_statistik', [
            'p_token' => $this->token(),
        ], 'Laporan statistik');
    }
}
