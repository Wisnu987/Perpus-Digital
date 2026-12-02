-- ============================================================================
-- Migrasi Arsip Anggota Terhapus (`private.anggota_trash`)
-- Jalankan sekali di SQL Editor Supabase. Menjaga tabel `public` tetap 11.
-- ============================================================================

CREATE SCHEMA IF NOT EXISTS private;
REVOKE ALL ON SCHEMA private FROM PUBLIC, anon, authenticated;

CREATE TABLE IF NOT EXISTS private.anggota_trash (
    trash_id BIGSERIAL PRIMARY KEY,
    id_anggota VARCHAR(10) NOT NULL,
    nama VARCHAR(100) NOT NULL,
    no_telepon VARCHAR(15),
    alamat VARCHAR(150),
    tgl_bergabung DATE NOT NULL,
    tipe_anggota TEXT NOT NULL,
    nisn CHAR(10),
    kelas VARCHAR(5),
    tahun_angkatan SMALLINT,
    nip CHAR(18),
    unit_kerja_mata_pelajaran VARCHAR(60),
    deleted_by VARCHAR(10),
    deleted_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

ALTER TABLE private.anggota_trash ENABLE ROW LEVEL SECURITY;

CREATE INDEX IF NOT EXISTS idx_private_anggota_trash_deleted_at
    ON private.anggota_trash(deleted_at DESC);

CREATE OR REPLACE FUNCTION public.rpc_delete_anggota(
    p_token TEXT,
    p_id_anggota VARCHAR(10)
)
RETURNS BOOLEAN
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public, private, extensions
AS $$
DECLARE
    v_staf public.staf%ROWTYPE;
BEGIN
    v_staf := private.require_staf(p_token);

    INSERT INTO private.anggota_trash (
        id_anggota, nama, no_telepon, alamat, tgl_bergabung,
        tipe_anggota, nisn, kelas, tahun_angkatan, nip, unit_kerja_mata_pelajaran, deleted_by
    )
    SELECT
        a.id_anggota, a.nama, a.no_telepon, a.alamat, a.tgl_bergabung,
        CASE WHEN s.id_anggota IS NOT NULL THEN 'Siswa' ELSE 'Guru/Karyawan' END,
        s.nisn, s.kelas, s.tahun_angkatan,
        g.nip, g.unit_kerja_mata_pelajaran,
        v_staf.id_staf
    FROM public.anggota a
    LEFT JOIN public.siswa s ON s.id_anggota = a.id_anggota
    LEFT JOIN public.guru_karyawan g ON g.id_anggota = a.id_anggota
    WHERE a.id_anggota = p_id_anggota;

    DELETE FROM public.anggota WHERE id_anggota = p_id_anggota;
    RETURN FOUND;
END;
$$;

CREATE OR REPLACE FUNCTION public.rpc_get_anggota_trash(p_token TEXT)
RETURNS JSONB
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public, private, extensions
AS $$
DECLARE
    v_staf public.staf%ROWTYPE;
    v_res JSONB;
BEGIN
    v_staf := private.require_staf(p_token);

    SELECT COALESCE(jsonb_agg(row_to_json(t)), '[]'::jsonb)
    INTO v_res
    FROM (
        SELECT
            trash_id, id_anggota, nama, no_telepon, alamat, tgl_bergabung,
            tipe_anggota, nisn, kelas, tahun_angkatan, nip, unit_kerja_mata_pelajaran,
            deleted_by, deleted_at
        FROM private.anggota_trash
        ORDER BY deleted_at DESC, trash_id DESC
        LIMIT 50
    ) t;

    RETURN v_res;
END;
$$;

CREATE OR REPLACE FUNCTION public.rpc_restore_anggota(
    p_token TEXT,
    p_trash_id BIGINT
)
RETURNS VARCHAR(10)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public, private, extensions
AS $$
DECLARE
    v_staf public.staf%ROWTYPE;
    v_rec private.anggota_trash%ROWTYPE;
BEGIN
    v_staf := private.require_staf(p_token);

    SELECT * INTO v_rec
    FROM private.anggota_trash
    WHERE trash_id = p_trash_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Data arsip anggota tidak ditemukan.';
    END IF;

    IF EXISTS (SELECT 1 FROM public.anggota WHERE id_anggota = v_rec.id_anggota) THEN
        RAISE EXCEPTION 'ID Anggota % sudah dipakai oleh anggota aktif lain.', v_rec.id_anggota;
    END IF;

    INSERT INTO public.anggota (id_anggota, nama, no_telepon, alamat, tgl_bergabung)
    VALUES (v_rec.id_anggota, v_rec.nama, v_rec.no_telepon, v_rec.alamat, v_rec.tgl_bergabung);

    IF v_rec.tipe_anggota = 'Siswa' THEN
        INSERT INTO public.siswa (id_anggota, nisn, kelas, tahun_angkatan)
        VALUES (v_rec.id_anggota, v_rec.nisn, v_rec.kelas, v_rec.tahun_angkatan);
    ELSIF v_rec.tipe_anggota = 'Guru/Karyawan' THEN
        INSERT INTO public.guru_karyawan (id_anggota, nip, unit_kerja_mata_pelajaran)
        VALUES (v_rec.id_anggota, v_rec.nip, v_rec.unit_kerja_mata_pelajaran);
    END IF;

    DELETE FROM private.anggota_trash WHERE trash_id = p_trash_id;
    RETURN v_rec.id_anggota;
END;
$$;

REVOKE ALL ON FUNCTION public.rpc_delete_anggota(TEXT, VARCHAR) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.rpc_get_anggota_trash(TEXT) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.rpc_restore_anggota(TEXT, BIGINT) FROM PUBLIC;

GRANT EXECUTE ON FUNCTION
    public.rpc_delete_anggota(TEXT, VARCHAR),
    public.rpc_get_anggota_trash(TEXT),
    public.rpc_restore_anggota(TEXT, BIGINT)
TO anon, authenticated;
