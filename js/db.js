/**
 * Smart Library SMP Negeri 1 Dramaga — Client API Bridge ke Backend PHP
 * Kelompok 10 (Paralel 2) — Basis Data IPB University
 *
 * Seluruh komunikasi ke Supabase PostgreSQL dilakukan oleh server PHP (api.php + includes/).
 * Sesi autentikasi dan token database disimpan aman di $_SESSION server-side.
 */

function todayLocalISO() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

function addDaysISO(baseIso, days) {
    const [y, m, d] = baseIso.split('-').map(Number);
    const dt = new Date(y, m - 1, d);
    dt.setDate(dt.getDate() + Number(days || 0));
    const yy = dt.getFullYear();
    const mm = String(dt.getMonth() + 1).padStart(2, '0');
    const dd = String(dt.getDate()).padStart(2, '0');
    return `${yy}-${mm}-${dd}`;
}

function diffDaysISO(laterIso, earlierIso) {
    if (!laterIso || !earlierIso) return 0;
    const [y1, m1, d1] = laterIso.split('-').map(Number);
    const [y2, m2, d2] = earlierIso.split('-').map(Number);
    const ms = new Date(y1, m1 - 1, d1) - new Date(y2, m2 - 1, d2);
    return Math.max(0, Math.round(ms / 86400000));
}

class SmartLibraryDB {
    constructor() {
        this.schemaReady = false;
        this.sessionToken = null;
        this.sessionRole = null;
        this.onSessionExpired = null;
        this.csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    setSession(token, role) {
        this.sessionToken = token || null;
        this.sessionRole = role || null;
    }

    async _request(method, action, { params = null, body = null } = {}) {
        const qs = new URLSearchParams({ action });
        if (params) {
            for (const [k, v] of Object.entries(params)) {
                if (v !== undefined && v !== null) {
                    qs.set(k, String(v));
                }
            }
        }

        const headers = { Accept: 'application/json' };
        const opts = {
            method,
            credentials: 'same-origin',
            headers
        };

        if (method === 'POST') {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-Token'] = this.csrfToken;
            opts.body = JSON.stringify(body ?? {});
        }

        const res = await fetch(`api.php?${qs.toString()}`, opts);
        let json = null;
        try {
            json = await res.json();
        } catch (_) {
            throw new Error(`Respons server PHP tidak valid (HTTP ${res.status}).`);
        }

        if (json?.data?.csrfToken) {
            this.csrfToken = json.data.csrfToken;
        }

        if (!res.ok || !json || !json.ok) {
            if (json?.code === '28000' && typeof this.onSessionExpired === 'function') {
                this.onSessionExpired();
            }
            throw new Error(json?.error || `Kesalahan server PHP (HTTP ${res.status}).`);
        }

        return json.data;
    }

    _get(action, params = null) {
        return this._request('GET', action, { params });
    }

    _post(action, body = {}) {
        return this._request('POST', action, { body });
    }

    async init() {
        const data = await this._get('init');
        this.schemaReady = Boolean(data.schemaReady);
        if (data.csrfToken) {
            this.csrfToken = data.csrfToken;
        }
        return data;
    }

    async checkSchema() {
        const data = await this._get('check_schema');
        this.schemaReady = Boolean(data.schemaReady);
        return data;
    }

    // ==================== AUTENTIKASI & SESI SERVER-SIDE ====================
    async loginStaf(username, password) {
        const data = await this._post('login_staf', {
            username: String(username || '').trim(),
            password: String(password || '')
        });
        this.setSession(`php-session-${Date.now()}`, 'staf');
        return {
            role: 'staf',
            expires_at: data.expires_at,
            user: data.user
        };
    }

    async loginAnggota(idAnggota, identitas) {
        const data = await this._post('login_anggota', {
            id_anggota: String(idAnggota || '').trim(),
            identitas: String(identitas || '').trim()
        });
        this.setSession(`php-session-${Date.now()}`, 'anggota');
        return {
            role: 'anggota',
            expires_at: data.expires_at,
            user: data.user
        };
    }

    async logout() {
        this.setSession(null, null);
        try {
            await this._post('logout', {});
        } catch (_) {
            // Abaikan error jaringan saat logout
        }
    }

    // ==================== ID GENERATOR & DASHBOARD ====================
    nextId(table, _col, prefix, pad = 3) {
        return this._get('next_id', { table, prefix, pad });
    }

    getDashboardStats() {
        return this._get('dashboard_stats');
    }

    // ==================== KATEGORI, KATALOG & INVENTARIS ====================
    getKategoriList() {
        return this._get('kategori_list');
    }

    saveKategori(payload, isEdit = false) {
        return this._post('save_kategori', { payload, isEdit });
    }

    deleteKategori(id_kategori) {
        return this._post('delete_kategori', { id_kategori });
    }

    getKatalogStok({ search = '', idKategori = 'ALL' } = {}) {
        return this._get('katalog_stok', { search, idKategori });
    }

    saveKatalog(payload, isEdit = false, initialCopies = 1) {
        return this._post('save_katalog', {
            payload,
            isEdit,
            initialCopies: Number(initialCopies || 1)
        });
    }

    deleteKatalog(id_buku) {
        return this._post('delete_katalog', { id_buku });
    }

    getInventarisList({ idBuku = null, status = 'ALL' } = {}) {
        return this._get('inventaris_list', { idBuku: idBuku || '', status });
    }

    addInventarisCopy({ id_buku, status_ketersediaan = 'Tersedia', kondisi_fisik = 'Baik' }) {
        return this._post('add_inventaris_copy', {
            id_buku,
            status_ketersediaan,
            kondisi_fisik
        });
    }

    updateInventarisCopy({ id_buku, no_eksemplar, status_ketersediaan, kondisi_fisik }) {
        return this._post('update_inventaris_copy', {
            id_buku,
            no_eksemplar: Number(no_eksemplar),
            status_ketersediaan,
            kondisi_fisik
        });
    }

    deleteInventarisCopy(id_buku, no_eksemplar) {
        return this._post('delete_inventaris_copy', {
            id_buku,
            no_eksemplar: Number(no_eksemplar)
        });
    }

    // ==================== ANGGOTA (DISJOINT) & STAF (REKURSIF) ====================
    getAnggotaList({ tipe = 'ALL', search = '' } = {}) {
        return this._get('anggota_list', { tipe, search });
    }

    createAnggotaLengkap({ base, tipe, detail }) {
        return this._post('create_anggota', { base, tipe, detail });
    }

    updateAnggotaLengkap({ id_anggota, base, tipe, detail }) {
        return this._post('update_anggota', { id_anggota, base, tipe, detail });
    }

    deleteAnggota(id_anggota) {
        return this._post('delete_anggota', { id_anggota });
    }

    getAnggotaTrash() {
        return this._get('anggota_trash');
    }

    restoreAnggota(trash_id) {
        return this._post('restore_anggota', { trash_id: Number(trash_id) });
    }

    getStafList() {
        return this._get('staf_list');
    }

    saveStaf(payload, isEdit = false) {
        return this._post('save_staf', { payload, isEdit });
    }

    deleteStaf(id_staf) {
        return this._post('delete_staf', { id_staf });
    }

    // ==================== SIRKULASI: PEMINJAMAN & PENGEMBALIAN ====================
    getPeminjamanList({ status = 'ALL', search = '' } = {}) {
        return this._get('peminjaman_list', { status, search });
    }

    createPeminjaman({ id_peminjaman, tgl_pinjam, tgl_jatuh_tempo, id_anggota, copies }) {
        return this._post('create_peminjaman', {
            id_peminjaman,
            tgl_pinjam,
            tgl_jatuh_tempo,
            id_anggota,
            copies
        });
    }

    getPengembalianList() {
        return this._get('pengembalian_list');
    }

    processPengembalian({ id_pengembalian, id_peminjaman, tgl_kembali, hari_terlambat, items, denda }) {
        return this._post('process_pengembalian', {
            id_pengembalian,
            id_peminjaman,
            tgl_kembali,
            hari_terlambat,
            items,
            denda
        });
    }

    // ==================== SANKSI & DENDA ====================
    getDendaList({ statusFilter = 'ALL' } = {}) {
        return this._get('denda_list', { statusFilter });
    }

    bayarDenda(id_denda, tgl_bayar = todayLocalISO()) {
        return this._post('bayar_denda', { id_denda, tgl_bayar });
    }

    updateDenda({ id_denda, jumlah_denda, status_pembayaran, tgl_bayar = null }) {
        return this._post('update_denda', {
            id_denda,
            jumlah_denda,
            status_pembayaran,
            tgl_bayar
        });
    }

    // ==================== 5 SQL MISSION OBJECTIVES & LAPORAN ====================
    mission1CariAnggota(keyword) {
        return this._get('mission1', { keyword: keyword || '' });
    }

    mission2CariBuku(keyword) {
        return this._get('mission2', { keyword: keyword || '' });
    }

    mission3PeminjamanTanggal(tglPinjam) {
        return this._get('mission3', { tglPinjam: tglPinjam || '' });
    }

    mission4PeminjamanAnggota(idOrNama) {
        return this._get('mission4', { idOrNama: idOrNama || '' });
    }

    mission5DendaBelumLunas() {
        return this._get('mission5');
    }

    getLaporanStatistik() {
        return this._get('laporan_statistik');
    }
}

window.SmartDB = new SmartLibraryDB();
window.DateUtil = { todayLocalISO, addDaysISO, diffDaysISO };
