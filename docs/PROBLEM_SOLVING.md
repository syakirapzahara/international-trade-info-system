# Problem Solving & System Evaluation (Soal 4)

Dokumen ini menganalisis 5 skenario permasalahan operasional yang dilaporkan setelah sistem digunakan, mencakup kemungkinan penyebab, mekanisme pencegahan/penanganan di sistem ini, bukti simulasi terotomasi, serta pendekatan peningkatan skala di masa depan.

---

## Ringkasan Analisis 5 Permasalahan

### 1. Operator mengunggah file yang sama dua kali sehingga nilai perdagangan pada dashboard meningkat dua kali lipat
- **Kemungkinan Penyebab**:
  1. Tidak ada *idempotency check* pada level file (tidak menyimpan hash isi file) sehingga unggahan berulang diproses ulang.
  2. Tabel transaksi tidak memiliki *natural unique key* per `(reporter, partner, product, year, trade_type, data_source)`, sehingga baris identik di-insert sebagai baris baru.
  3. Data hasil unggahan langsung masuk status *published* tanpa melalui verifikasi, dan query dashboard langsung menjumlahkan seluruh baris tanpa memfilter versi aktif tunggal.
- **Penanganan di Sistem Ini**:
  1. **SHA-256 File Hash (`upload_batches.file_hash`)**: Setiap file dihitung hash SHA-256 sebelum commit. Jika hash identik sudah pernah diproses, sistem memblokir penyimpanan ulang dan menampilkan peringatan *Duplicate File*.
  2. **Pre-Save Row Validation & Natural Unique Key**: Baris dengan 6 kunci natural identik + nilai sama ditandai `duplicate_flagged` (tidak pernah `is_published = true`).
  3. **Partial Unique Index PostgreSQL (`uq_trade_versions_one_published`)**: Menjamin maksimal hanya 1 versi `is_published = true` per `trade_series`.
- **Simulasi Bukti**: Terverifikasi otomatis melalui `TradeGovernanceSimulationTest::test_simulation_1_double_file_upload_is_blocked_and_does_not_double_dashboard`.

---

### 2. Dua operator memperbarui data yang sama dalam waktu hampir bersamaan
- **Kemungkinan Penyebab**:
  1. *Race condition / Lost Update*: Operator A dan B membaca data versi lama secara bersamaan; Operator A menyimpan terlebih dahulu, lalu Operator B menimpa perubahan Operator A tanpa mengetahui data sudah berubah.
  2. Tidak ada mekanisme *locking* (*optimistic* maupun *pessimistic*) pada transaksi database.
- **Penanganan di Sistem Ini**:
  1. **Optimistic Locking (`trade_series.lock_version`)**: Setiap form revisi dan payload API (`expected_lock_version`) membawa `lock_version` saat data dibaca.
  2. **Pessimistic Row Locking (`SELECT ... FOR UPDATE`)** di dalam `DB::transaction`: Saat Operator 1 menyimpan, `lock_version` naik (`1 -> 2`). Ketika Operator 2 mengirim dengan `lock_version = 1`, sistem menolak dengan **`409 Conflict` (`ConcurrencyConflictException`)** dan meminta Operator 2 memuat ulang data terbaru.
  3. Selain itu, karena revisi selalu disimpan sebagai baris baru di `trade_versions` (bukan menimpa baris lama), histori tetap aman.
- **Simulasi Bukti**: Terverifikasi otomatis melalui `TradeGovernanceSimulationTest::test_simulation_2_concurrent_update_by_two_operators_triggers_optimistic_lock_conflict`.

---

### 3. Viewer mencoba mengakses API untuk mengubah data
- **Kemungkinan Penyebab**:
  1. Pembatasan hak akses hanya diterapkan di frontend (menyembunyikan tombol UI), tetapi endpoint backend/API tidak memeriksa role pengguna (*Broken Access Control*).
  2. Token autentikasi API hanya memeriksa "sudah login" (`auth:sanctum`) tanpa memeriksa otorisasi role.
- **Penanganan di Sistem Ini**:
  1. **Middleware RBAC Backend (`EnsureRole`)**: Seluruh endpoint mutasi API (`POST /api/v1/trades`) wajib melewati `auth:sanctum` **dan** `role:operator`. Endpoint verifikasi wajib `role:verifikator`.
  2. Ketika pengguna ber-role `viewer` mengirim request mutasi ke API, backend langsung mengembalikan **`403 Forbidden`** dan mencatat insiden ke tabel `audit_logs` dengan aksi `auth.forbidden_attempt`.
- **Simulasi Bukti**: Terverifikasi otomatis melalui `TradeGovernanceSimulationTest::test_simulation_3_viewer_attempting_to_mutate_via_api_gets_403_and_audit_log`.

---

### 4. Setelah jumlah data mencapai 100.000 baris, pencarian dan filtering menjadi lambat
- **Kemungkinan Penyebab**:
  1. *Full Table Scan* (*Sequential Scan*) karena belum ada *composite index* pada kolom filter yang sering digunakan (`data_source_id`, `year`, `trade_type`, `reporter_country_id`, `partner_country_id`, `product_id`, `status`).
  2. Query pencarian menggunakan `LIKE '%keyword%'` tanpa index trigram (`pg_trgm`) dan melakukan `JOIN` ke seluruh versi non-aktif padahal yang dicari hanya versi terpublikasi.
  3. Pagination berbasis `OFFSET` besar tanpa pembatasan atau *summary table*.
- **Penanganan di Sistem Ini**:
  1. **Composite & Partial Indexes**:
     - `idx_trade_series_filter (data_source_id, year, trade_type, reporter_country_id, partner_country_id)`
     - `idx_trade_series_product_year (product_id, year, trade_type)`
     - `idx_trade_series_published_not_null` (*Partial Index* `WHERE current_published_version_id IS NOT NULL`)
     - `idx_trade_versions_status_created (status, created_at)`
  2. **Direct Pointer (`trade_series.current_published_version_id`)**: Query dashboard & REST API langsung melakukan `JOIN` tepat ke 1 versi aktif terpublikasi tanpa perlu subquery `MAX(version_number)` di setiap request.
  3. **Dataset Nyata 100.000+ Baris**: Sistem dilengkapi perintah `php artisan trade:import-dataset` untuk mengimpor 386 file `.xls` asli dari `Dataset/` guna menguji langsung `EXPLAIN (ANALYZE, BUFFERS)` di PostgreSQL 18.
- **Pendekatan Penyelesaian Lanjutan (Skala Jutaan Baris)**:
  - Menambahkan PostgreSQL extension `pg_trgm` + `GIN index` untuk pencarian teks bebas (`LOWER(name) LIKE '%...%'`).
  - *Table partitioning* berdasarkan `year` pada `trade_series` dan *Materialized View* (`REFRESH MATERIALIZED VIEW CONCURRENTLY`) untuk agregasi dashboard skala sangat besar.
  - Migrasi pagination API ke *keyset/cursor pagination* (`cursorPaginate`).

---

### 5. Data telah disetujui, tetapi nilai pada dashboard belum berubah
- **Kemungkinan Penyebab**:
  1. Dashboard menggunakan *cache* (Redis/File/Database cache) dengan TTL panjang, tetapi tidak ada mekanisme *cache invalidation* saat Verifikator menyetujui data.
  2. Atau, saat revisi disetujui, `is_published` pada versi lama tidak di-set `false` / pointer `current_published_version_id` pada `trade_series` tidak diperbarui ke versi baru.
  3. Atau, data disetujui untuk sumber lain (misal `UN Comtrade`), sementara dashboard sedang memfilter sumber default (`Trade Map`).
- **Penanganan di Sistem Ini**:
  1. **Atomic Publication Switch**: Di dalam satu `DB::transaction`, `TradeService::approveVersion()` menonaktifkan `is_published` versi lama, mengaktifkan versi baru, dan memperbarui `trade_series.current_published_version_id` secara atomik.
  2. **Versioned Cache Invalidation**: Dashboard memakai cache key berversi (`trade_dashboard:v{N}:...`). Begitu `approveVersion()` atau `rejectVersion()` selesai, sistem memanggil `TradeService::invalidateDashboardCache()` yang langsung menaikkan nomor versi cache (`v1 -> v2`), sehingga permintaan dashboard berikutnya **langsung membaca nilai terbaru dari database**.
- **Simulasi Bukti**: Terverifikasi otomatis melalui `TradeGovernanceSimulationTest::test_simulation_5_approving_revision_invalidates_dashboard_cache_immediately`.

---

## Cara Menjalankan Simulasi Bukti

Jalankan seluruh simulasi terotomasi dengan satu perintah:
```bash
php artisan test --filter=TradeGovernanceSimulationTest
```

Untuk simulasi performa skala besar (100.000+ baris nyata) di PostgreSQL 18:
```bash
php artisan trade:import-dataset
psql -U postgres -d trade_info_system -c "EXPLAIN (ANALYZE, BUFFERS) SELECT ...;"
```
