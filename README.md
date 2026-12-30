# International Trade Information System

Sistem informasi manajemen, verifikasi, analitik, dan asisten AI untuk data perdagangan internasional multi-sumber dengan dukungan versioning, audit trail, dan REST API.

## Fitur Utama (Roadmap)
- [ ] **Database Design & SQL Analytics**: Skema ternormalisasi yang membedakan *duplikat*, *multi-sumber*, dan *revisi*, dilengkapi ERD dan 5 query SQL analitik.
- [ ] **User Management (RBAC)**: Pembatasan hak akses untuk role `Operator`, `Verifikator`, dan `Viewer` pada backend dan frontend.
- [ ] **Data Management**: Input manual, unggah CSV/Excel (`.xls`, `.xlsx`, `.csv`) dengan validasi & deteksi duplikat sebelum simpan, versioning, pencarian, filter, sorting, dan pagination.
- [ ] **Data Verification & Audit Trail**: Alur `Input/Upload → Validasi Sistem → Pending Verification → Approved/Rejected`, larangan *self-approve*, alasan penolakan wajib, revisi aman tanpa menimpa data terpublikasi sebelum disetujui, serta log aktivitas lengkap.
- [ ] **REST API**: Endpoint publikasi data terverifikasi dengan filter negara reporter, partner, tahun, HS Code, dan pagination + dokumentasi API.
- [ ] **Executive Dashboard**: Visualisasi ekspor/impor/neraca, Top 5 negara mitra, tren produk & tahun, perbandingan antar-sumber, dan distribusi status verifikasi langsung dari database.
- [ ] **AI Trade Assistant**: Tanya-jawab berbasis data perdagangan dengan verifikasi jawaban terhadap database dan penolakan eksplisit untuk pertanyaan tanpa data pendukung.
- [ ] **Problem Solving & Simulations**: Analisis dan simulasi bukti untuk skenario operasional (double upload, concurrency/race condition, proteksi API Viewer, performa 100.000+ baris, cache invalidation).

## Tech Stack
- **Backend & Web**: PHP 8.3 (Laravel)
- **Frontend**: Blade, Tailwind CSS, Alpine.js, Chart.js
- **Database**: PostgreSQL 18
- **Excel/CSV Processing**: PhpSpreadsheet

## Dokumentasi
- `docs/ERD.md` — Entity Relationship Diagram & aturan integritas data *(coming soon)*
- `docs/queries.sql` — 5 query SQL analitik & penjelasan penanganan data *(coming soon)*
- `docs/API.md` — Dokumentasi REST API & contoh penggunaan *(coming soon)*
- `docs/PROBLEM_SOLVING.md` — Analisis 5 permasalahan operasional & hasil simulasi *(coming soon)*
- `AI_USAGE_LOG.md` — Catatan transparansi penggunaan AI selama pengembangan
