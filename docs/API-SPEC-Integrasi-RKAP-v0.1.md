# API-SPEC — Endpoint Integrasi RKAP yang Dibutuhkan MCP PDO

**Versi:** 0.1 (permintaan, belum disepakati)
**Tanggal:** 3 Desember 2026
**Untuk:** Arsitek RKAP (daftar perbaikan yang perlu diimplementasikan di PDO)
**Dari:** Gunanda Siregar
**Status PDO:** belum ada satu pun endpoint di bawah ini

---

## 1. Kenapa memo ini ada

MCP PDO (`mcp-pdo`, repo `gunandasrg-halotec/mcp-pdo`) sudah rilis ke produksi
dengan **empat tool baca baru** untuk kebutuhan RKAP: `list_estates`,
`list_roles`, `list_subcategories`, dan `budget_usage`. Tool-nya sudah
terdaftar dan terlihat oleh klien (total 26 tool di
`https://mcp-pdo.barumun-plantation.com/mcp`), tapi **keempatnya belum bisa
dipakai** karena REST PDO belum punya endpoint-nya:

```
list_estates → isError: true
GET /integration/estates gagal: The route api/v1/integration/estates could not be found.
```

Jadi yang kurang ada di sisi **PDO (Laravel, `apps/api`)**, bukan di MCP. Begitu
endpoint di bawah tersedia, keempat tool langsung hidup tanpa perubahan kode MCP
sama sekali.

Memo ini memuat kontrak yang **sudah dikirim MCP hari ini** — bukan usulan baru —
supaya implementasi di PDO langsung cocok. Sumbernya:
`apps/mcp/src/index.ts` pada `main` commit `24976f8`.

---

## 2. Yang sudah ada di PDO dan sebaiknya dipakai ulang

Tiga dari empat kebutuhan ini sebagian besar sudah ada. Mohon diputuskan: bikin
endpoint `/integration/*` baru, atau arahkan MCP ke endpoint yang sudah ada.

| Kebutuhan MCP | Endpoint PDO yang sudah ada | Catatan |
|---|---|---|
| `list_roles` | `GET /v1/roles` (`UserController@roles`) | Isinya kemungkinan **sudah persis** yang dibutuhkan. Duplikasi paling mudah dihindari di sini. |
| `list_estates` | `GET /v1/plantation-units` (`PlantationUnitController@index`) | Sudah menyaring `is_active = true`, mendukung `?exclude_ho=1`. Deskripsi tool minta "kebun **dan** unit", jadi mungkin butuh pengelompokan kebun yang belum ada. |
| `list_subcategories` | `GET /v1/expense-subcategories` (`apiResource`) | Sudah punya filter `category_id` dan `is_active`. Yang belum: **kategori ikut dibawa** dan **jumlah item per subkategori**. |
| `budget_usage` | — | **Benar-benar baru.** Agregasi lintas unit/subkategori/bulan; lihat §4.4. |

Kalau yang dipilih adalah "pakai yang sudah ada", perubahannya ada di MCP (ganti
path) dan memo ini tinggal jadi acuan bentuk respons. Mohon dikabari pilihannya.

---

## 3. Kontrak umum (berlaku untuk keempat endpoint)

- **Prefix:** semua di bawah `{PDO_API_URL}/v1`, yaitu
  `https://pdo.barumun-plantation.com/api/v1/integration/...`.
- **Metode:** `GET` saja. Keempat tool ditandai `readOnlyHint: true`.
- **Autentikasi:** Sanctum bearer token dari `POST /v1/auth/login`
  (`{ email, password }` → `data.access_token`). Token PDO berumur 1 jam; MCP
  otomatis login ulang sekali saat dapat `401`, jadi **`401` aman** dan tidak
  perlu perlakuan khusus.
- **Envelope respons:** MCP membaca `result.data ?? result`. Artinya bentuk
  standar PDO `{"success": true, "data": ...}` sudah pas; isi `data` yang akan
  diteruskan ke klien.
- **Respons wajib objek JSON.** Kalau bukan objek, MCP menolak dengan
  *"Respons integrasi PDO bukan objek JSON."* Jadi **jangan** balas array
  telanjang di root.
- **`403` punya arti khusus.** Untuk path `/integration/*`, `403` diterjemahkan
  jadi *"Akun integrasi tidak berhak"*. Pakai `403` kalau akunnya memang tidak
  berhak, dan **bukan** untuk hasil kosong.
- **Daftar kosong bukan galat.** Kalau tidak ada data, balas `200` dengan
  `data` kosong, jangan `404`/`403`.
- **Serialisasi query dari MCP** (penting untuk validasi di Laravel):
  array dikirim sebagai `key[]` berulang (`units[]=...&units[]=...`), boolean
  dikirim sebagai `1`/`0`, nilai kosong/undefined tidak dikirim sama sekali.

---

## 4. Endpoint yang diminta

Kolom "dikirim MCP" adalah fakta dari kode yang sudah jalan. Kolom "bentuk
respons" untuk tiga endpoint pertama berasal dari REST tiruan di
`tests/rkap.test.mjs` — itu **asumsi penulis PR**, bukan kontrak final, jadi
mohon dikoreksi kalau bentuk lain lebih tepat.

### 4.1 `GET /v1/integration/estates` — PDO-API-02

| | |
|---|---|
| Tool MCP | `list_estates` — "Daftar kebun dan unit PDO." |
| Dikirim MCP | tanpa parameter sama sekali |
| Bentuk respons (asumsi) | `{"success": true, "data": {"kebun": [...]}}` |

Yang perlu diputuskan: isi tiap elemen `kebun`. Minimal yang berguna untuk RKAP:
`id`, `code`, `name`, dan relasi unit di bawahnya (PDO punya
`linked_unit_id` di `plantation_units`, yang mungkin yang dimaksud "kebun vs
unit").

### 4.2 `GET /v1/integration/roles` — PDO-API-03

| | |
|---|---|
| Tool MCP | `list_roles` — "Daftar peran PDO." |
| Dikirim MCP | tanpa parameter sama sekali |
| Bentuk respons (asumsi) | `{"success": true, "data": [...]}` atau objek pembungkus |

`GET /v1/roles` sudah melakukan ini (lihat §2). Saran: cukup alias, atau MCP
diarahkan ke sana.

### 4.3 `GET /v1/integration/subcategories` — PDO-API-04

| | |
|---|---|
| Tool MCP | `list_subcategories` — "Subkategori PDO beserta kategori dan jumlah item." |
| Dikirim MCP | `?include_inactive=0` (default) atau `?include_inactive=1` |
| Bentuk respons (asumsi) | `{"success": true, "data": {"subkategori": [...]}}` |

Catatan:

- `include_inactive` dikirim **selalu**, sebagai `0`/`1` (bukan
  `true`/`false`, bukan dihilangkan). `0` = hanya `is_active = true`.
- "Jumlah item" = banyaknya `expense_items` per subkategori; ini tambahan di
  atas `GET /v1/expense-subcategories` yang sekarang.
- "Beserta kategori" = `expense_categories` (`category_id`) ikut dibawa, supaya
  klien tidak perlu panggilan kedua.

### 4.4 `GET /v1/integration/budget-usage` — PDO-API-05/06

| | |
|---|---|
| Tool MCP | `budget_usage` — "Pengajuan, anggaran final dan realisasi PDO per unit, subkategori dan bulan." |
| Dikirim MCP | `?year=2027&units[]=<uuid>&units[]=<uuid>&month_from=3&month_to=3` |
| Bentuk respons (asumsi) | `{"success": true, "data": {"year": 2027, "rows": [...]}}` |

Validasi yang **sudah dilakukan MCP** sebelum request dikirim (tidak perlu
diulang, tapi silakan divalidasi ulang di server):

| Parameter | Aturan |
|---|---|
| `year` | integer, 1900–9999 |
| `units` | array **UUID**, minimal 1, maksimal 100; dikirim sebagai `units[]` |
| `month_from`, `month_to` | integer 1–12, dan `month_to >= month_from` |

Ini endpoint yang paling perlu kesepakatan, karena menyangkut tiga angka yang
definisinya bisa berbeda-beda:

1. **Pengajuan** — kemungkinan `SUM(pdo_details.amount)`, atau
   `pdo_headers.grand_total_amount`. PDO sudah punya
   `GET /v1/pdo/{pdo}/pengajuan-breakdown` yang bisa jadi acuan.
2. **Anggaran final** — **belum jelas dari sisi MCP.** Apakah ini nilai setelah
   approval Manajer Kebun + Manajer Keuangan, nilai setelah PDO ditutup, atau
   angka RKAP yang memang belum ada di PDO? Mohon ini yang ditetapkan lebih
   dulu, karena menentukan apakah butuh tabel/kolom baru.
3. **Realisasi** — `realization_entries`; logika yang ada di
   `GET /v1/reports/realization` dan `GET /v1/dashboard/category-summary`
   kemungkinan bisa dipakai ulang.

Granularitas yang diminta: **per unit × subkategori × bulan**, dalam rentang
`month_from..month_to` pada satu `year`. Status PDO mana yang ikut dihitung
(draft? ditolak? ditutup?) juga perlu ditetapkan — MCP tidak mengirim filter
status, jadi apa pun keputusannya akan jadi perilaku bawaan.

---

## 5. Peran `INTEGRASI_RKAP`

README MCP meminta instans RKAP memakai akun PDO berperan `INTEGRASI_RKAP`.
Peran itu **belum ada** di PDO. `RoleSeeder` sekarang hanya memuat delapan:

`ADMIN`, `KERANI`, `ASISTEN_KEBUN`, `MANAJER_KEBUN`, `MANAJER_KEUANGAN`,
`STAFF_KEUANGAN`, `DIREKTUR_KEUANGAN`, `STAFF_PURCHASING`

Yang dibutuhkan:

- Peran baru `INTEGRASI_RKAP` yang **hanya baca** — semua endpoint tulis PDO
  harus menolaknya (idealnya `403`, yang sudah ditangani MCP).
- Lingkup **semua unit** (bukan per-unit seperti KERANI/ASISTEN_KEBUN), karena
  RKAP bersifat lintas kebun.
- Akses ke `/integration/*` dan ke master data yang dipakai tool lain.

> **Catatan keamanan (terpisah tapi berkaitan).** Instans MCP PDO yang jalan
> hari ini memakai akun `mcp-user@barumun-plantation.com`, yang masih berperan
> **`ADMIN` dengan `unit: null`**. Kombinasi "hanya baca + semua unit" belum
> ada di PDO, jadi `INTEGRASI_RKAP` sekaligus menjadi jawaban untuk akun MCP
> yang sekarang kelebihan hak. Kalau peran ini dibuat, mohon dirancang supaya
> bisa dipakai oleh semua instans MCP, bukan khusus RKAP.

---

## 6. Cara menguji setelah diimplementasikan

Dari server produksi (token dibaca dari `.env`, tidak perlu ditampilkan):

```bash
cd /var/www/mcp-pdo && TOKEN="$(grep -E '^MCP_AUTH_TOKEN=' .env | cut -d= -f2-)"
```

Lakukan `initialize` ke `http://127.0.0.1:18082/mcp` dengan header
`Authorization: Bearer $TOKEN` dan `Accept: application/json, text/event-stream`,
simpan `mcp-session-id`-nya, lalu panggil `tools/call` untuk `list_estates`.
Berhasil kalau `isError` tidak ada lagi dan isinya data, bukan pesan
*"could not be found"*.

Uji kontrak lokal (REST tiruan, bukan staging) tetap bisa dijalankan dengan
`npm test` di repo `mcp-pdo`.

---

## 7. Ringkasan permintaan

| # | Yang diminta | Sifat |
|---|---|---|
| 1 | `GET /v1/integration/estates` | baru, atau alias `plantation-units` |
| 2 | `GET /v1/integration/roles` | hampir pasti cukup alias `GET /v1/roles` |
| 3 | `GET /v1/integration/subcategories?include_inactive=0\|1` | perluasan `expense-subcategories` (+kategori, +jumlah item) |
| 4 | `GET /v1/integration/budget-usage?year&units[]&month_from&month_to` | **baru**, butuh kesepakatan definisi angka |
| 5 | Peran `INTEGRASI_RKAP` (hanya baca, semua unit) | baru |

Pertanyaan yang paling menentukan jadwal: **apa definisi "anggaran final"** di
§4.4, dan **apakah endpoint `/integration/*` dibuat baru atau MCP diarahkan ke
endpoint yang sudah ada**.
