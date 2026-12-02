-- ============================================================================
-- Migrasi Opsi 2B: Tracking Eksemplar per Peminjaman di Skema `private`
-- Jalankan sekali di SQL Editor Supabase. Menjaga tabel `public` tetap 11.
-- ============================================================================

CREATE SCHEMA IF NOT EXISTS private;
REVOKE ALL ON SCHEMA private FROM PUBLIC, anon, authenticated;

CREATE TABLE IF NOT EXISTS private.peminjaman_items (
    id_peminjaman VARCHAR(10) NOT NULL REFERENCES public.peminjaman(id_peminjaman) ON DELETE CASCADE,
    id_buku VARCHAR(10) NOT NULL,
    no_eksemplar SMALLINT NOT NULL,
    PRIMARY KEY (id_peminjaman, id_buku, no_eksemplar),
    CONSTRAINT fk_private_peminjaman_items_inv FOREIGN KEY (id_buku, no_eksemplar)
        REFERENCES public.inventaris(id_buku, no_eksemplar) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_private_peminjaman_items_inv
    ON private.peminjaman_items(id_buku, no_eksemplar);

CREATE OR REPLACE FUNCTION public.rpc_get_peminjaman_list(
    p_token TEXT,
    p_status TEXT DEFAULT 'ALL',
    p_search TEXT DEFAULT ''
)
RETURNS JSONB
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public, private, extensions
AS $$
DECLARE
    v_actor RECORD;
    v_q TEXT := trim(COALESCE(p_search, ''));
    v_res JSONB;
BEGIN
    SELECT * INTO v_actor FROM private.require_actor(p_token) LIMIT 1;

    SELECT COALESCE(jsonb_agg(
        jsonb_build_object(
            'id_peminjaman', p.id_peminjaman,
            'tgl_pinjam', p.tgl_pinjam,
            'tgl_jatuh_tempo', p.tgl_jatuh_tempo,
            'status_peminjaman', p.status_peminjaman,
            'id_anggota', p.id_anggota,
            'id_staf', p.id_staf,
            'anggota', jsonb_build_object('nama', a.nama),
            'staf', jsonb_build_object('username', st.username, 'jabatan', st.jabatan),
            'pengembalian', CASE
                WHEN pg.id_pengembalian IS NOT NULL THEN jsonb_build_object(
                    'id_pengembalian', pg.id_pengembalian,
                    'tgl_kembali', pg.tgl_kembali,
                    'hari_terlambat', pg.hari_terlambat
                )
                ELSE NULL
            END,
            'items', COALESCE((
                SELECT jsonb_agg(
                    jsonb_build_object(
                        'id_buku', pi.id_buku,
                        'no_eksemplar', pi.no_eksemplar,
                        'judul', kb.judul,
                        'status_ketersediaan', inv.status_ketersediaan,
                        'kondisi_fisik', inv.kondisi_fisik
                    )
                    ORDER BY pi.id_buku, pi.no_eksemplar
                )
                FROM private.peminjaman_items pi
                JOIN public.inventaris inv
                  ON inv.id_buku = pi.id_buku AND inv.no_eksemplar = pi.no_eksemplar
                JOIN public.katalog_buku kb
                  ON kb.id_buku = pi.id_buku
                WHERE pi.id_peminjaman = p.id_peminjaman
            ), '[]'::jsonb)
        )
        ORDER BY p.tgl_pinjam DESC, p.id_peminjaman DESC
    ), '[]'::jsonb)
    INTO v_res
    FROM public.peminjaman p
    JOIN public.anggota a ON a.id_anggota = p.id_anggota
    JOIN public.staf st ON st.id_staf = p.id_staf
    LEFT JOIN public.pengembalian pg ON pg.id_peminjaman = p.id_peminjaman
    WHERE (v_actor.actor_role = 'staf' OR p.id_anggota = v_actor.actor_id)
      AND (
          p_status = 'ALL'
          OR (p_status = 'AKTIF' AND p.status_peminjaman IN ('Dipinjam', 'Terlambat'))
          OR p.status_peminjaman = p_status
      )
      AND (
          v_q = ''
          OR p.id_peminjaman ILIKE '%' || v_q || '%'
          OR p.id_anggota ILIKE '%' || v_q || '%'
          OR a.nama ILIKE '%' || v_q || '%'
      );

    RETURN v_res;
END;
$$;

CREATE OR REPLACE FUNCTION public.rpc_create_peminjaman(
    p_token TEXT,
    p_id_peminjaman VARCHAR(10),
    p_tgl_pinjam DATE,
    p_tgl_jatuh_tempo DATE,
    p_id_anggota VARCHAR(10),
    p_copies JSONB
)
RETURNS public.peminjaman
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public, private, extensions
AS $$
DECLARE
    v_staf public.staf%ROWTYPE;
    v_loan public.peminjaman%ROWTYPE;
    v_item JSONB;
    v_id_buku VARCHAR(10);
    v_no_eksemplar SMALLINT;
    v_inv public.inventaris%ROWTYPE;
BEGIN
    v_staf := private.require_staf(p_token);

    IF p_copies IS NULL OR jsonb_typeof(p_copies) <> 'array' OR jsonb_array_length(p_copies) = 0 THEN
        RAISE EXCEPTION 'Pilih minimal 1 eksemplar buku yang tersedia.';
    END IF;

    IF p_tgl_jatuh_tempo < p_tgl_pinjam THEN
        RAISE EXCEPTION 'Tanggal jatuh tempo tidak boleh lebih awal dari tanggal pinjam.';
    END IF;

    INSERT INTO public.peminjaman (
        id_peminjaman, tgl_pinjam, tgl_jatuh_tempo, status_peminjaman, id_anggota, id_staf
    ) VALUES (
        p_id_peminjaman, p_tgl_pinjam, p_tgl_jatuh_tempo, 'Dipinjam', p_id_anggota, v_staf.id_staf
    )
    RETURNING * INTO v_loan;

    FOR v_item IN SELECT * FROM jsonb_array_elements(p_copies)
    LOOP
        v_id_buku := v_item->>'id_buku';
        v_no_eksemplar := (v_item->>'no_eksemplar')::SMALLINT;

        SELECT * INTO v_inv
        FROM public.inventaris
        WHERE id_buku = v_id_buku AND no_eksemplar = v_no_eksemplar
        FOR UPDATE;

        IF NOT FOUND OR v_inv.status_ketersediaan <> 'Tersedia' THEN
            RAISE EXCEPTION 'Eksemplar % #% tidak tersedia untuk dipinjam.', v_id_buku, v_no_eksemplar;
        END IF;

        UPDATE public.inventaris
        SET status_ketersediaan = 'Dipinjam'
        WHERE id_buku = v_id_buku AND no_eksemplar = v_no_eksemplar;

        INSERT INTO private.peminjaman_items (id_peminjaman, id_buku, no_eksemplar)
        VALUES (p_id_peminjaman, v_id_buku, v_no_eksemplar)
        ON CONFLICT (id_peminjaman, id_buku, no_eksemplar) DO NOTHING;
    END LOOP;

    RETURN v_loan;
END;
$$;
