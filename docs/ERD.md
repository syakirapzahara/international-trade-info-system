# Database Design & Entity Relationship Diagram (ERD)

Dokumen ini menjelaskan rancangan skema database PostgreSQL untuk **International Trade Information System**, termasuk alasan pemilihan struktur, *primary key*, *foreign key*, serta aturan integritas data yang membedakan **data duplikat**, **data multi-sumber**, dan **revisi data**.

---

## 1. Entity Relationship Diagram (ERD)

```mermaid
erDiagram
    users ||--o{ trade_versions : "submits (submitted_by)"
    users ||--o{ trade_versions : "verifies (verified_by)"
    users ||--o{ upload_batches : "uploads (uploaded_by)"
    users ||--o{ audit_logs : "performs (user_id)"

    countries ||--o{ trade_series : "reporter (reporter_country_id)"
    countries ||--o{ trade_series : "partner (partner_country_id)"
    products ||--o{ trade_series : "classifies (product_id)"
    data_sources ||--o{ trade_series : "originates (data_source_id)"
    data_sources ||--o{ upload_batches : "source (data_source_id)"

    trade_series ||--o{ trade_versions : "has versions (trade_series_id)"
    upload_batches ||--o{ trade_versions : "imports (upload_batch_id)"

    users {
        bigint id PK
        varchar name
        varchar email UK
        varchar password
        varchar role "operator | verifikator | viewer"
        timestamp created_at
        timestamp updated_at
    }

    countries {
        bigint id PK
        varchar iso_code UK
        varchar name UK
        varchar normalized_name UK
        timestamp created_at
        timestamp updated_at
    }

    products {
        bigint id PK
        varchar hs_code UK
        varchar name
        text description
        timestamp created_at
        timestamp updated_at
    }

    data_sources {
        bigint id PK
        varchar code UK
        varchar name UK
        text description
        smallint priority
        boolean is_default
        boolean is_active
        timestamp created_at
        timestamp updated_at
    }

    upload_batches {
        bigint id PK
        bigint uploaded_by FK
        bigint data_source_id FK
        varchar filename
        char file_hash "SHA-256"
        int total_rows
        int inserted_rows
        int revision_rows
        int duplicate_rows
        int error_rows
        varchar status
        jsonb validation_summary
        timestamp created_at
    }

    trade_series {
        bigint id PK
        bigint reporter_country_id FK
        bigint partner_country_id FK
        bigint product_id FK
        smallint year
        varchar trade_type "export | import"
        bigint data_source_id FK
        bigint current_published_version_id FK
        int lock_version "Optimistic locking"
        timestamp created_at
        timestamp updated_at
    }

    trade_versions {
        bigint id PK
        bigint trade_series_id FK
        int version_number
        numeric value_usd
        varchar change_type "initial | revision | duplicate_attempt"
        varchar status "pending_verification | approved | rejected | duplicate_flagged"
        boolean is_published
        text notes
        bigint submitted_by FK
        bigint verified_by FK
        timestamp verified_at
        text rejection_reason
        bigint upload_batch_id FK
        timestamp created_at
        timestamp updated_at
    }

    audit_logs {
        bigint id PK
        bigint user_id FK
        varchar action
        varchar entity_type
        bigint entity_id
        jsonb old_values
        jsonb new_values
        varchar ip_address
        varchar user_agent
        timestamp created_at
    }
```

---

## 2. Alasan Pemilihan Struktur

### A. Normalisasi Master Data (`countries`, `products`, `data_sources`)
- **Ekstensibilitas sumber data**: Penambahan sumber baru (misalnya `BPS`, `IMF`, `World Bank`) cukup dilakukan dengan menambahkan baris baru di tabel `data_sources` tanpa perlu mengubah struktur tabel `trade_series` atau `trade_versions`.
- **Konsistensi nama negara & HS Code**: Menghindari variasi penulisan (*typo* seperti `Bostwana` vs `Botswana`, `Trinidad Tobago` vs `Trinidad and Tobago`) melalui tabel `countries` dengan kolom `normalized_name`.

### B. Pemisahan `trade_series` dan `trade_versions` (Inti Solusi)
Pemisahan ini secara struktural menjawab tiga kasus utama pada studi kasus:

| Kasus | Contoh Data Uji (PDF) | Representasi di Database |
|---|---|---|
| **1. Data Duplikat** | ID 2 (`Indonesia-China-1511-2024-Export-850.000-Trade Map`) mengulang ID 1 | Natural key 6 dimensi sama **dan** `value_usd` sama dengan versi aktif/pending. Sistem menandainya sebagai `duplicate_flagged` (`change_type = 'duplicate_attempt'`) saat validasi, tidak pernah dipublikasikan, dan tidak masuk agregasi. |
| **2. Data dari Sumber Berbeda** | ID 3 (`UN Comtrade`, `870.000`) vs ID 1 (`Trade Map`, `850.000`) | Karena `data_source_id` merupakan bagian dari *natural key* `trade_series`, keduanya disimpan sebagai **dua baris `trade_series` yang berbeda**. Tidak dianggap duplikat dan dapat dibandingkan langsung antar-sumber. |
| **3. Data yang Mengalami Revisi** | ID 8 (`Trade Map`, `880.000`) merevisi ID 1 (`Trade Map`, `850.000`) | Masuk pada `trade_series` yang **sama** sebagai baris baru di `trade_versions` dengan `version_number = 2`, `change_type = 'revision'`, `status = 'pending_verification'`, `is_published = false`. Versi 1 tetap `is_published = true` sampai revisi disetujui Verifikator. |

### C. Audit Trail & Kontrol Upload (`audit_logs`, `upload_batches`)
- `upload_batches` menyimpan `file_hash` (SHA-256) untuk mendeteksi pengunggahan file identik dua kali (*idempotency*).
- `audit_logs` menyimpan seluruh aktivitas beserta snapshot `old_values` dan `new_values` dalam tipe `JSONB`.

---

## 3. Primary Key, Foreign Key, & Aturan Integritas Data

1. **Surrogate Primary Key (`BIGSERIAL` / `BIGINT`)** pada seluruh tabel agar operasi `JOIN`, indexing, dan foreign key tetap cepat meski data melebihi 100.000+ baris.
2. **Natural Unique Key pada `trade_series`**:
   ```sql
   UNIQUE (reporter_country_id, partner_country_id, product_id, year, trade_type, data_source_id)
   ```
   Menjamin satu seri perdagangan unik per kombinasi negara reporter, mitra, produk, tahun, jenis perdagangan, dan sumber data.
3. **Partial Unique Index PostgreSQL pada `trade_versions`**:
   ```sql
   CREATE UNIQUE INDEX uq_trade_versions_one_published
       ON trade_versions (trade_series_id)
       WHERE is_published = true;
   ```
   Menjamin di level database bahwa **maksimal hanya 1 versi yang berstatus terpublikasi** untuk setiap `trade_series`, sehingga mencegah *double counting*.
4. **Check Constraints (Penegakan Aturan Bisnis di Level Database)**:
   - `trade_series.reporter_country_id <> trade_series.partner_country_id` (negara tidak boleh berdagang dengan dirinya sendiri).
   - `trade_versions.value_usd >= 0` (nilai perdagangan tidak boleh negatif).
   - `trade_versions.verified_by IS NULL OR trade_versions.verified_by <> trade_versions.submitted_by` (Operator dilarang menyetujui data yang diajukannya sendiri).
   - `trade_versions.status <> 'rejected' OR (rejection_reason IS NOT NULL AND length(trim(rejection_reason)) > 0)` (Verifikator wajib mengisi alasan saat menolak data).
   - `trade_versions.is_published = false OR trade_versions.status = 'approved'` (hanya data berstatus `approved` yang boleh dipublikasikan).
5. **Optimistic Locking (`trade_series.lock_version`)**:
   Mencegah *lost update* ketika dua Operator mengajukan perubahan pada seri data yang sama secara bersamaan.
6. **Composite Indexes untuk Skala 100.000+ Baris**:
   - `idx_trade_series_filter (data_source_id, year, trade_type, reporter_country_id, partner_country_id)`
   - `idx_trade_series_product_year (product_id, year, trade_type)`
   - `idx_trade_versions_status (status, created_at DESC)`

---

## 4. Penanganan Data Tidak Lengkap, Duplikat, dan Multi-Versi

1. **Data Tidak Lengkap (Incomplete Data)**:
   - Saat input manual maupun upload CSV/Excel, baris dengan kolom wajib kosong (`reporter`, `partner`, `hs_code`, `year`, `trade_type`, `value_usd`, `source`) atau format tidak valid (mis. nilai negatif, tahun di luar rentang, jenis bukan `export`/`import`) ditolak pada tahap *pre-save validation* dan ditampilkan pada laporan validasi baris per baris agar Operator dapat memperbaikinya.
   - Nilai `0` yang sah tetap diterima jika memang dilaporkan `0`, sedangkan sel kosong/`null` tidak dikonversi sembarangan menjadi `0` untuk data wajib (pada file Excel multi-tahun, tahun yang kosong dilewati tanpa merusak tahun lain yang terisi).
2. **Data Duplikat**:
   - **Level File**: Dihitung hash SHA-256 (`upload_batches.file_hash`); jika file identik sudah pernah diunggah, sistem menampilkan peringatan dan mencegah penyimpanan ganda.
   - **Level Baris**: Baris dengan 6 kunci natural identik dan nilai `value_usd` identik dengan versi aktif/pending ditandai sebagai `duplicate_flagged`, tidak menimpa data yang ada, dan tidak pernah masuk agregasi.
3. **Data Multi-Versi & Multi-Sumber (Pencegahan Penghitungan Ganda)**:
   - Seluruh query agregasi (dashboard, neraca, pertumbuhan ekspor) **wajib** memfilter:
     1. **Satu sumber terpilih** (default: sumber dengan `is_default = true`, yaitu `Trade Map`, atau sumber yang dipilih eksplisit oleh pengguna).
     2. **Hanya versi terakhir yang telah diverifikasi & dipublikasikan** (`tv.is_published = true AND tv.status = 'approved'`, atau melalui join `ts.current_published_version_id = tv.id`).
   - Dengan demikian, data `pending_verification`, `rejected`, `duplicate_flagged`, versi lama yang sudah digantikan revisi, maupun data dari sumber pembanding tidak akan pernah ikut terjumlah ganda.
