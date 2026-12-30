# REST API Documentation (v1)

Base URL (lokal): `http://localhost:8000/api/v1`  
Format respons: `application/json`

---

## 1. Autentikasi (Bearer Token — Laravel Sanctum)

### `POST /api/v1/auth/token`
Memperoleh token Bearer untuk mengakses endpoint terproteksi.

**Request Body:**
```json
{
  "email": "operator@trade.gov.id",
  "password": "password",
  "device_name": "postman"
}
```

**Response `200 OK`:**
```json
{
  "token_type": "Bearer",
  "access_token": "1|xxxxxxxxxxxxxxxxxxxxxxxx",
  "user": {
    "id": 1,
    "name": "Budi Operator",
    "email": "operator@trade.gov.id",
    "role": "operator"
  }
}
```

---

## 2. Memperoleh Data Perdagangan Terpublikasi

### `GET /api/v1/trades`
Mengembalikan **hanya data perdagangan yang telah diverifikasi (`approved`) dan dipublikasikan (`is_published = true`)**.

**Query Parameters:**

| Parameter | Tipe | Wajib | Deskripsi |
|---|---|---|---|
| `reporter` | string | Tidak | Filter negara reporter (pencarian parsial, contoh: `Indonesia`) |
| `partner` | string | Tidak | Filter negara mitra (contoh: `China`, `Japan`) |
| `year` | integer | Tidak | Filter tahun perdagangan (contoh: `2024`) |
| `hs_code` | string | Tidak | Filter kode HS persis (contoh: `1511`, `2701`) |
| `trade_type` | string | Tidak | `export` atau `import` |
| `source` | string | Tidak | Kode/nama sumber data (contoh: `trade_map`, `un_comtrade`) |
| `sort_by` | string | Tidak | `year`, `value_usd`, `partner`, `hs_code`, `published_at` |
| `sort_dir` | string | Tidak | `asc` atau `desc` (default: `desc`) |
| `per_page` | integer | Tidak | Jumlah baris per halaman (1–100, default: `15`) |
| `page` | integer | Tidak | Nomor halaman pagination |

**Contoh `curl`:**
```bash
curl -G "http://localhost:8000/api/v1/trades" \
  --data-urlencode "reporter=Indonesia" \
  --data-urlencode "partner=China" \
  --data-urlencode "year=2024" \
  --data-urlencode "hs_code=1511" \
  --data-urlencode "per_page=10"
```

**Contoh Response `200 OK`:**
```json
{
  "data": [
    {
      "series_id": 1,
      "version_id": 1,
      "version_number": 1,
      "reporter": "Indonesia",
      "partner": "China",
      "hs_code": "1511",
      "product_name": "Palm oil and its fractions",
      "year": 2024,
      "trade_type": "export",
      "value_usd": "850000.00",
      "source_code": "trade_map",
      "source_name": "Trade Map",
      "published_at": "2026-12-29 10:00:00"
    }
  ],
  "meta": {
    "current_page": 1,
    "per_page": 10,
    "total": 2,
    "last_page": 1,
    "filters": {
      "reporter": "Indonesia",
      "partner": "China",
      "year": "2024",
      "hs_code": "1511"
    }
  },
  "links": {
    "first": "http://localhost:8000/api/v1/trades?page=1",
    "last": "http://localhost:8000/api/v1/trades?page=1",
    "prev": null,
    "next": null
  }
}
```

---

## 3. Mengajukan Data Baru / Revisi (Khusus Role `Operator`)

### `POST /api/v1/trades`
Header wajib: `Authorization: Bearer <TOKEN_OPERATOR>`

- Jika diakses oleh role `viewer` atau `verifikator` → **`403 Forbidden`** (dan aktivitas dicatat ke `audit_logs`).
- Jika `expected_lock_version` tidak sesuai dengan `lock_version` terbaru di database → **`409 Conflict`** (mencegah *lost update* saat 2 operator mengedit bersamaan).
- Jika nilai identik dengan versi aktif/pending → **`409 Conflict`** dengan `outcome: "duplicate"`.

**Contoh `curl`:**
```bash
curl -X POST "http://localhost:8000/api/v1/trades" \
  -H "Authorization: Bearer <TOKEN_OPERATOR>" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "reporter": "Indonesia",
    "partner": "China",
    "hs_code": "1511",
    "year": 2024,
    "trade_type": "export",
    "value_usd": 885000,
    "source": "Trade Map",
    "expected_lock_version": 1,
    "notes": "Usulan revisi kuartal akhir"
  }'
```

---

## 4. Verifikasi Data (Khusus Role `Verifikator`)

- **`POST /api/v1/trades/versions/{version}/approve`** — Menyetujui dan mempublikasikan versi data + meng-invalidate cache dashboard.
- **`POST /api/v1/trades/versions/{version}/reject`** — Menolak data dengan body wajib `{"rejection_reason": "..."}`.

---

## 5. AI Trade Query Assistant

### `POST /api/v1/ai/ask`
Header wajib: `Authorization: Bearer <TOKEN>`

**Request Body:**
```json
{
  "question": "Berapa nilai ekspor Indonesia ke Jepang pada 2024?",
  "source": "trade_map"
}
```

**Response `200 OK`:**
```json
{
  "supported_by_data": true,
  "verification_status": "VERIFIED_AGAINST_DB",
  "engine": "deterministic_verified_engine",
  "intent": "trade_value",
  "answer": "Berdasarkan data terverifikasi dari sumber Trade Map, total nilai EXPORT Indonesia dengan Japan pada tahun 2024 adalah USD 1,135,000.00 (dihitung dari 2 seri data terpublikasi).",
  "verification": {
    "source_used": "Trade Map",
    "policy": "Hanya menggunakan versi terakhir berstatus Approved & Published (anti double-counting)",
    "matched_records": 2
  }
}
```
