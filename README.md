# International Trade Information System

Prototipe sistem informasi pengelolaan, verifikasi, analitik, REST API, dan asisten AI untuk data perdagangan internasional multi-sumber dengan dukungan *versioning*, deteksi duplikasi, kontrol akses berbasis peran (RBAC), dan *audit trail*.

---

## Fitur Utama
- **Database Design & SQL Analytics** ([docs/ERD.md](docs/ERD.md), [docs/queries.sql](docs/queries.sql)): Skema PostgreSQL ternormalisasi yang memisahkan `trade_series` dan `trade_versions` untuk membedakan secara tegas **duplikat**, **multi-sumber**, dan **revisi**, diperkuat *Partial Unique Index* dan *Check Constraints*.
- **User Management (RBAC)**: Role `Operator`, `Verifikator`, dan `Viewer` ditegakkan pada **frontend** (tampilan navigasi & tombol) dan **backend** (middleware `EnsureRole` + audit log percobaan ilegal).
- **Data Management**: Input manual, unggah CSV/Excel (`.csv`, `.xls`, `.xlsx`) dengan laporan validasi & deteksi duplikasi sebelum penyimpanan, *versioning* tanpa menghilangkan versi lama, pencarian, multi-filter, sorting, dan pagination.
- **Data Verification & Audit Trail**: Alur `Input/Upload → Validasi Sistem → Pending Verification → Approved/Rejected`, larangan *self-approve*, alasan penolakan wajib, revisi aman tanpa menimpa data terpublikasi sebelum disetujui, serta `audit_logs` (JSONB).
- **REST API** ([docs/API.md](docs/API.md)): Endpoint `GET /api/v1/trades` (khusus data terpublikasi) dengan filter reporter, partner, tahun, kode HS, sumber, sorting, dan pagination, serta endpoint terproteksi Sanctum.
- **Executive Dashboard**: Visualisasi interaktif (Chart.js) langsung dari database — Ekspor/Impor/Neraca, Top 5 Negara Mitra, Tren Produk & Tahun, Perbandingan Antar-Sumber, Top 3 Pertumbuhan Ekspor, dan Distribusi Status Verifikasi dengan *auto cache invalidation*.
- **AI Trade Query Assistant**: Tanya-jawab berbasis database terverifikasi dengan *verification evidence panel* dan mekanisme penolakan eksplisit untuk pertanyaan di luar cakupan / tanpa data pendukung.
- **Problem Solving & Simulations** ([docs/PROBLEM_SOLVING.md](docs/PROBLEM_SOLVING.md)): Analisis 5 permasalahan operasional beserta simulasi terotomasi di PHPUnit (`TradeGovernanceSimulationTest`).

---

## Tech Stack
- **Backend**: PHP 8.3, Laravel 13, Laravel Sanctum
- **Database**: PostgreSQL 18 (mendukung SQLite in-memory untuk automated testing)
- **Frontend**: Blade, Tailwind CSS, Chart.js
- **Excel/CSV**: PhpSpreadsheet (`phpoffice/phpspreadsheet`)
- **AI**: Grounded Database Query Engine + opsional Gemini API (`GEMINI_API_KEY`)

---

## Petunjuk Menjalankan Aplikasi (Lokal)

### 1. Prasyarat
- PHP `>= 8.3` dengan ekstensi `pdo_pgsql`, `pgsql`, `zip`, `gd`, `mbstring`, `openssl`, `fileinfo`
- Composer
- PostgreSQL `>= 15` (diuji pada PostgreSQL 18)

### 2. Instalasi & Konfigurasi
```bash
git clone https://github.com/syakirapzahara/international-trade-info-system.git
cd international-trade-info-system
composer install
cp .env.example .env
php artisan key:generate
```

Sesuaikan kredensial database PostgreSQL pada `.env`:
```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=trade_info_system
DB_USERNAME=postgres
DB_PASSWORD=your_postgres_password
```
*(Opsional)* Isi `GEMINI_API_KEY` pada `.env` untuk mengaktifkan penyusunan narasi AI via Gemini (tetap diverifikasi terhadap database). Jika dikosongkan, sistem berjalan dengan *Deterministic Verified Engine* yang 100% terverifikasi terhadap database.

### 3. Migrasi & Seeding Data Awal
Buat database `trade_info_system` di PostgreSQL, lalu jalankan:
```bash
php artisan migrate --seed
```
Seeder otomatis membuat:
- **8 data uji wajib** (ID 1–8: termasuk kasus duplikat ID 2, beda sumber UN Comtrade ID 3, dan usulan revisi ID 8) beserta data pembanding multi-tahun & multi-sumber.
- **Akun Demo RBAC** (semua password: `password`):
  - **Operator 1**: `operator@trade.gov.id`
  - **Operator 2**: `operator2@trade.gov.id`
  - **Verifikator**: `verifikator@trade.gov.id`
  - **Viewer**: `viewer@trade.gov.id`

### 4. (Opsional) Impor Dataset Trade Map `.xls` Skala Besar
Jika memiliki folder `Dataset/export` dan `Dataset/import`:
```bash
# Impor sebagian (mis. 10 file per arah)
php artisan trade:import-dataset --limit-files=10

# Atau impor seluruh 386 file (100.000+ baris untuk benchmark performa)
php artisan trade:import-dataset
```

### 5. Jalankan Aplikasi & Automated Simulation Tests
```bash
php artisan serve
# Buka http://localhost:8000
```
Untuk menjalankan simulasi terotomasi (Double Upload, Race Condition, Viewer API 403, Cache Invalidation, AI Verification):
```bash
php artisan test --filter=TradeGovernanceSimulationTest
```

---

## Struktur Dokumentasi
- [docs/ERD.md](docs/ERD.md) — Entity Relationship Diagram, alasan desain, PK/FK, aturan integritas, dan penanganan data.
- [docs/queries.sql](docs/queries.sql) — 5 query SQL analitik siap pakai untuk PostgreSQL.
- [docs/API.md](docs/API.md) — Dokumentasi REST API v1 & contoh penggunaan `curl`.
- [docs/PROBLEM_SOLVING.md](docs/PROBLEM_SOLVING.md) — Analisis 5 skenario permasalahan & bukti simulasi.
- [sample-data/sample_trade_data.csv](sample-data/sample_trade_data.csv) — Contoh file CSV berisi 8 data uji untuk pengujian fitur upload.
- [AI_USAGE_LOG.md](AI_USAGE_LOG.md) — Catatan transparansi penggunaan AI.
