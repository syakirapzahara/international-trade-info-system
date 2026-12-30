-- =============================================================================
-- 5 QUERY SQL ANALITIK - INTERNATIONAL TRADE INFORMATION SYSTEM (PostgreSQL 18)
-- =============================================================================
-- Catatan Aturan Agregasi (Anti Penghitungan Ganda):
--   Seluruh agregasi (Query 3 & 4) HANYA menggunakan:
--     1. Satu sumber data terpilih (contoh: data_sources.code = 'trade_map')
--     2. Versi terakhir yang telah diverifikasi & dipublikasikan
--        (ts.current_published_version_id = tv.id AND tv.is_published = true AND tv.status = 'approved')
-- =============================================================================


-- -----------------------------------------------------------------------------
-- QUERY 1: Mengidentifikasi data yang berpotensi duplikat
-- -----------------------------------------------------------------------------
-- Mendeteksi dua jenis potensi duplikasi:
--   (a) Entri yang ditandai sebagai duplicate_flagged / duplicate_attempt
--   (b) Lebih dari satu versi pada trade_series yang sama dengan value_usd identik
--       (pengiriman ulang dengan reporter, partner, HS code, tahun, jenis, sumber, & nilai sama)
SELECT
    r.name              AS reporter,
    p.name              AS partner,
    pr.hs_code          AS hs_code,
    pr.name             AS product_name,
    ts.year             AS tahun,
    ts.trade_type       AS jenis,
    ds.name             AS sumber,
    tv.value_usd        AS nilai_usd,
    COUNT(tv.id)        AS jumlah_entri_identik,
    ARRAY_AGG(tv.id ORDER BY tv.id) AS version_ids,
    ARRAY_AGG(tv.status ORDER BY tv.id) AS daftar_status
FROM trade_versions tv
JOIN trade_series ts ON ts.id = tv.trade_series_id
JOIN countries r     ON r.id  = ts.reporter_country_id
JOIN countries p     ON p.id  = ts.partner_country_id
JOIN products pr     ON pr.id = ts.product_id
JOIN data_sources ds ON ds.id = ts.data_source_id
GROUP BY
    r.name, p.name, pr.hs_code, pr.name, ts.year, ts.trade_type, ds.name, tv.value_usd
HAVING COUNT(tv.id) > 1
    OR BOOL_OR(tv.status = 'duplicate_flagged')
ORDER BY ts.year DESC, r.name, p.name, pr.hs_code;


-- -----------------------------------------------------------------------------
-- QUERY 2: Menampilkan data yang memiliki perbedaan nilai dari dua sumber atau lebih
-- -----------------------------------------------------------------------------
-- Membandingkan nilai versi terverifikasi/terpublikasi (atau versi aktif terbaru)
-- pada dimensi (reporter, partner, produk, tahun, jenis) yang sama across >= 2 sumber.
WITH latest_verified_per_source AS (
    SELECT
        ts.reporter_country_id,
        ts.partner_country_id,
        ts.product_id,
        ts.year,
        ts.trade_type,
        ds.name AS source_name,
        tv.value_usd
    FROM trade_series ts
    JOIN trade_versions tv ON tv.id = ts.current_published_version_id
    JOIN data_sources ds   ON ds.id = ts.data_source_id
    WHERE tv.is_published = TRUE
      AND tv.status = 'approved'
)
SELECT
    r.name                                          AS reporter,
    p.name                                          AS partner,
    pr.hs_code                                      AS hs_code,
    pr.name                                         AS product_name,
    lv.year                                         AS tahun,
    lv.trade_type                                   AS jenis,
    COUNT(DISTINCT lv.source_name)                  AS jumlah_sumber,
    MIN(lv.value_usd)                               AS nilai_min_usd,
    MAX(lv.value_usd)                               AS nilai_max_usd,
    (MAX(lv.value_usd) - MIN(lv.value_usd))         AS selisih_usd,
    ROUND(
        ((MAX(lv.value_usd) - MIN(lv.value_usd)) / NULLIF(MIN(lv.value_usd), 0)) * 100,
        2
    )                                               AS selisih_persen,
    JSONB_OBJECT_AGG(lv.source_name, lv.value_usd)  AS rincian_per_sumber
FROM latest_verified_per_source lv
JOIN countries r  ON r.id  = lv.reporter_country_id
JOIN countries p  ON p.id  = lv.partner_country_id
JOIN products pr  ON pr.id = lv.product_id
GROUP BY
    r.name, p.name, pr.hs_code, pr.name, lv.year, lv.trade_type
HAVING COUNT(DISTINCT lv.source_name) >= 2
   AND MIN(lv.value_usd) <> MAX(lv.value_usd)
ORDER BY selisih_usd DESC;


-- -----------------------------------------------------------------------------
-- QUERY 3: Menampilkan tiga produk dengan pertumbuhan nilai ekspor tertinggi
--          pada tahun 2024 dibandingkan tahun 2023
-- -----------------------------------------------------------------------------
-- Menggunakan SATU sumber terpilih ('trade_map') dan versi terakhir terpublikasi
-- agar tidak terjadi penghitungan ganda.
WITH export_by_product AS (
    SELECT
        pr.hs_code,
        pr.name AS product_name,
        COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.year = 2023), 0) AS export_2023_usd,
        COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.year = 2024), 0) AS export_2024_usd
    FROM trade_series ts
    JOIN trade_versions tv ON tv.id = ts.current_published_version_id
    JOIN countries r       ON r.id  = ts.reporter_country_id
    JOIN products pr       ON pr.id = ts.product_id
    JOIN data_sources ds   ON ds.id = ts.data_source_id
    WHERE r.normalized_name = 'indonesia'
      AND ds.code = 'trade_map'
      AND ts.trade_type = 'export'
      AND ts.year IN (2023, 2024)
      AND tv.is_published = TRUE
      AND tv.status = 'approved'
    GROUP BY pr.hs_code, pr.name
)
SELECT
    hs_code,
    product_name,
    export_2023_usd,
    export_2024_usd,
    (export_2024_usd - export_2023_usd) AS pertumbuhan_usd,
    ROUND(
        ((export_2024_usd - export_2023_usd) / NULLIF(export_2023_usd, 0)) * 100,
        2
    ) AS pertumbuhan_persen
FROM export_by_product
WHERE export_2023_usd > 0
ORDER BY pertumbuhan_persen DESC, pertumbuhan_usd DESC
LIMIT 3;


-- -----------------------------------------------------------------------------
-- QUERY 4: Menampilkan neraca perdagangan Indonesia berdasarkan negara mitra
-- -----------------------------------------------------------------------------
-- Neraca Perdagangan = Total Ekspor - Total Impor
-- Menggunakan SATU sumber terpilih ('trade_map') dan versi terakhir terpublikasi.
SELECT
    p.name                                                                        AS negara_mitra,
    COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.trade_type = 'export'), 0)        AS total_ekspor_usd,
    COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.trade_type = 'import'), 0)        AS total_impor_usd,
    (
        COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.trade_type = 'export'), 0)
        - COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.trade_type = 'import'), 0)
    )                                                                             AS neraca_perdagangan_usd,
    CASE
        WHEN COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.trade_type = 'export'), 0)
           > COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.trade_type = 'import'), 0)
            THEN 'Surplus'
        WHEN COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.trade_type = 'export'), 0)
           < COALESCE(SUM(tv.value_usd) FILTER (WHERE ts.trade_type = 'import'), 0)
            THEN 'Defisit'
        ELSE 'Seimbang'
    END                                                                           AS status_neraca
FROM trade_series ts
JOIN trade_versions tv ON tv.id = ts.current_published_version_id
JOIN countries r       ON r.id  = ts.reporter_country_id
JOIN countries p       ON p.id  = ts.partner_country_id
JOIN data_sources ds   ON ds.id = ts.data_source_id
WHERE r.normalized_name = 'indonesia'
  AND ds.code = 'trade_map'
  AND tv.is_published = TRUE
  AND tv.status = 'approved'
GROUP BY p.name
ORDER BY neraca_perdagangan_usd DESC;


-- -----------------------------------------------------------------------------
-- QUERY 5: Menampilkan riwayat perubahan nilai perdagangan berdasarkan produk,
--          negara, tahun, dan sumber tertentu
-- -----------------------------------------------------------------------------
-- Contoh parameter: Reporter = Indonesia, Partner = China, HS Code = 1511,
--                   Tahun = 2024, Sumber = Trade Map (mencakup data awal,
--                   percobaan duplikat, dan usulan revisi ID 8).
SELECT
    r.name                      AS reporter,
    p.name                      AS partner,
    pr.hs_code                  AS hs_code,
    ts.year                     AS tahun,
    ts.trade_type               AS jenis,
    ds.name                     AS sumber,
    tv.version_number           AS versi,
    tv.value_usd                AS nilai_usd,
    LAG(tv.value_usd) OVER (
        PARTITION BY tv.trade_series_id
        ORDER BY tv.version_number
    )                           AS nilai_sebelumnya_usd,
    tv.change_type              AS tipe_perubahan,
    tv.status                   AS status_verifikasi,
    tv.is_published             AS aktif_terpublikasi,
    sub.name                    AS diajukan_oleh,
    ver.name                    AS diverifikasi_oleh,
    tv.verified_at              AS waktu_verifikasi,
    tv.rejection_reason         AS alasan_penolakan,
    tv.created_at               AS waktu_dibuat
FROM trade_versions tv
JOIN trade_series ts ON ts.id = tv.trade_series_id
JOIN countries r     ON r.id  = ts.reporter_country_id
JOIN countries p     ON p.id  = ts.partner_country_id
JOIN products pr     ON pr.id = ts.product_id
JOIN data_sources ds ON ds.id = ts.data_source_id
JOIN users sub       ON sub.id = tv.submitted_by
LEFT JOIN users ver  ON ver.id = tv.verified_by
WHERE r.normalized_name = 'indonesia'
  AND p.normalized_name = 'china'
  AND pr.hs_code        = '1511'
  AND ts.year           = 2024
  AND ds.code           = 'trade_map'
ORDER BY tv.version_number ASC, tv.created_at ASC;
