# Smart Library — SMP Negeri 1 Dramaga (Full PHP)

Aplikasi web sistem basis data perpustakaan sekolah berbasis **PHP 8+ (Full Backend PHP)** + **PostgreSQL (Supabase)** dengan skema relasional **11 tabel (3NF)** — Kelompok 10, Paralel 2 — IPB University.

Seluruh file antarmuka dan API berjalan 100% melalui PHP (tanpa file `.html`):
- [index.php](index.php) + `partials/*.php` — render HTML server-side dan proteksi CSP/CSRF.
- [api.php](api.php) + `includes/` — jembatan server-side PHP ke Supabase PostgREST/RPC (`cURL` + fallback stream) dan penyimpanan token sesi di `$_SESSION` PHP (`HttpOnly`, `SameSite=Lax`).
- Browser tidak pernah memanggil CDN Supabase atau `supabase.co` secara langsung.

## Struktur Skema Basis Data (11 Tabel)

Lihat skrip lengkap pada [database/schema.sql](database/schema.sql):

1. `anggota` — Super class peminjam (`id_anggota`, `nama`, `no_telepon`, `alamat`, `tgl_bergabung`)
2. `siswa` — Subclass disjoint anggota (`nisn`, `kelas`, `tahun_angkatan`)
3. `guru_karyawan` — Subclass disjoint anggota (`nip`, `unit_kerja_mata_pelajaran`)
4. `staf` — Petugas perpustakaan dengan relasi rekursif `id_supervisor`
5. `kategori_buku` — Klasifikasi dan `lokasi_rak`
6. `katalog_buku` — Master judul buku (`isbn`, `judul`, `penerbit`, `tahun_terbit`, `id_kategori`)
7. `inventaris` — Komposisi eksemplar fisik (`id_buku`, `no_eksemplar`, `status_ketersediaan`, `kondisi_fisik`)
8. `peminjaman` — Transaksi peminjaman (`tgl_pinjam`, `tgl_jatuh_tempo`, `status_peminjaman`, `id_anggota`, `id_staf`)
9. `pengembalian` — Transaksi pengembalian 1:1 terhadap `peminjaman` (`tgl_kembali`, `hari_terlambat`)
10. `detail_pengembalian` — Resolusi M:N antara `pengembalian` dan `inventaris`
11. `sanksi_denda` — Pencatatan sanksi keterlambatan/kerusakan dan status pelunasan (`Lunas` / `Belum Lunas`)

## Cara Menjalankan di Lokal

1. Pastikan skema [database/schema.sql](database/schema.sql) sudah dijalankan di **SQL Editor** Supabase.
2. Jalankan via PHP built-in server dari folder root proyek:
   ```bash
   php -S localhost:8000
   ```
   Lalu buka `http://localhost:8000/`.
   *(Atau letakkan folder ini di `htdocs/` XAMPP/Laragon lalu buka `http://localhost/<nama-folder>/`.)*

## Cara Deploy Gratis

### Opsi 1: InfinityFree (Gratis Tanpa Kartu Kredit)
1. Daftar akun di [infinityfree.com](https://www.infinityfree.com/) dan buat akun hosting baru.
2. Buka **File Manager** → masuk ke folder `htdocs/`.
3. Upload seluruh isi folder proyek (kecuali `tests/` dan `.git/`). Pastikan `.htaccess`, `index.php`, `api.php`, `includes/`, `partials/`, `js/`, `css/`, `assets/`, `database/` ikut terunggah.
4. Buka URL subdomain gratis Anda (mis. `https://nama-perpus.infinityfreeapp.com/`).
5. *Catatan:* Jika InfinityFree membatasi koneksi `cURL` keluar ke `supabase.co` pada akun free tertentu, gunakan Opsi 2 (Docker).

### Opsi 2: Render.com / Koyeb (Auto-Deploy GitHub via `Dockerfile`)
Repo ini sudah menyertakan [Dockerfile](Dockerfile) berbasis `php:8.2-apache` yang otomatis menyesuaikan `$PORT`.
1. Push folder proyek ini ke repository GitHub.
2. Di **Render** (Web Service) atau **Koyeb**, pilih **Deploy from GitHub** dengan runtime **Docker**.
3. (Opsional) Set Environment Variables `SUPABASE_URL` dan `SUPABASE_PUBLISHABLE_KEY` di dashboard hosting (nilai default sudah tersedia di `includes/config.php`).
4. Deploy dan buka URL publik `https://<nama-app>.onrender.com/` atau `https://<nama-app>.koyeb.app/`.

## Verifikasi Mandiri

```bash
php tests/self_check.php
```
