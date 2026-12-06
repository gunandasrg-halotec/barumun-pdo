# Penyempurnaan PDO untuk Integrasi RKAP — status & cara menjalankan

**Acuan:** `barumun-rkap/DOCS/specs/SRS_Penyempurnaan_PDO_v1.0.md`
**Berlaku sejak:** Desember 2026

Dokumen ini menjelaskan apa yang sudah ada di kode, apa yang masih menunggu
keputusan, dan urutan menjalankannya di produksi. Memo
`API-SPEC-Integrasi-RKAP-v0.1.md` tetap disimpan sebagai catatan permintaan
awal; bila keduanya berbeda, dokumen ini yang berlaku.

---

## 1. Ringkasan status

| Kode SRS | Isi | Status |
| :--- | :--- | :--- |
| PDO-ROL-01 | Peran `DIREKTUR_OPERASIONAL` | Selesai |
| PDO-ROL-02 | Peran `INTEGRASI_RKAP`, baca-saja lintas unit | Selesai |
| PDO-ROL-03 | Akun `mcp-pdo` pindah dari `ADMIN` | Langkah operasional, lihat §4 |
| PDO-KBN-01/02 | Tabel `estates`, `plantation_units.estate_id` | Selesai — seed K-38: KP {KP, KP-TERNAK}, BN {BN}, JM {JM}, SS {SS, SS-RPL}, HO {HO} |
| PDO-KBN-03 | `estates.shared_unit_access` | Selesai, default mati. Sejak K-38 tidak lagi menyangkut BN↔JM (kebun berbeda); hanya relevan bagi kebun ber-unit jamak (KP, SS) |
| PDO-MST-01..10 | Perapian master biaya | Perintah selesai; isi rencananya baru sebagian (§3) |
| PDO-API-01..08 | Endpoint integrasi | Selesai |
| PDO-MCP-01..05 | Tool MCP | Di repo `mcp-pdo`, di luar repo ini |
| PDO-PGU-01..10 | Pengecekan pagu RKAP | Selesai, default mati (§5) |

---

## 2. Endpoint baru

Semua di bawah `/api/v1`. Amplop `{"success": true, "data": {...}}`; `data`
selalu objek, tidak pernah array telanjang (PDO-API-U-02).

| Metode & path | Kode | Siapa yang boleh |
| :--- | :--- | :--- |
| `GET /integration/whoami` | PDO-API-01 | semua pengguna terautentikasi |
| `GET /integration/estates` | PDO-API-02 | peran pembaca integrasi |
| `GET /integration/subcategories?include_inactive=0\|1` | PDO-API-03 | peran pembaca integrasi |
| `GET /integration/budget-usage?year=&units[]=&month_from=&month_to=` | PDO-API-04 | peran pembaca integrasi |
| `GET /integration/roles` | PDO-API-06 | peran pembaca integrasi |
| `GET /integration/users/{user}/access` | PDO-API-08 | `INTEGRASI_RKAP` saja |
| `POST /pdo/{pdo}/budget-check/preview` | PDO-API-07 | pembuat/penyetuju PDO |
| `GET /pdo/{pdo}/budget-check` | PDO-PGU-08 | idem |
| `POST /pdo-supplementary/{id}/budget-check/preview` | PDO-API-07 | idem |
| `GET /pdo-supplementary/{id}/budget-check` | PDO-PGU-08 | idem |
| `GET /reports/rkap-over-budget` | PDO-PGU-10 | semua; kerani terbatas unitnya |
| `GET\|PUT /settings/rkap-budget-check` | PDO-PGU-10 | MANAJER_KEUANGAN, DIREKTUR_KEUANGAN, ADMIN |
| `GET\|POST\|PUT\|DELETE /estates` | PDO-KBN-01 | baca: semua; tulis: ADMIN |

Dua catatan kontrak yang mudah terlewat:

- `/integration/roles` mengirim **dua kunci dengan isi sama**, `peran` dan
  `roles`. SRS menamainya `roles`, klien MCP yang sudah rilis membaca `peran`;
  keduanya dikirim agar tidak ada yang harus dirilis berbarengan.
- `/integration/estates` selalu memuat **semua** unit: `plantation_units.estate_id`
  NOT NULL (PDO-KBN-01, K-38), sehingga tidak ada kelompok sisa dan RKAP dapat
  memakai jawaban ini sebagai daftar unit yang ada.

---

## 3. Perapian master biaya (PDO-MST)

```bash
# 1. Laporan saja — tidak ada yang berubah. Inilah yang ditinjau tim keuangan.
php artisan pdo:rapikan-master

# 2. Setelah laporan disetujui
php artisan pdo:rapikan-master --apply

# 3. Bahan pemetaan kanonik (PDO-MST-08)
php artisan pdo:rapikan-master --export-mapping=storage/app/pemetaan_subkategori.csv
```

Rencananya ada di `apps/api/config/pdo_master_cleanup.php`, bukan di dalam kode.
Isinya **baru sebagian**: hanya perubahan yang disebut eksplisit di SRS
(sub-kategori baru `BUL-JJU/ATK/PJK/PNR/AIR` dan `BKR-BPJ`, tiga pemindahan item,
penonaktifan `BUL-OPR`). Daftar item untuk sub-kategori baru, perbaikan salah
ketik, kode yang tidak sesuai induk, dan penggabungan nama ganda menunggu
`--dry-run` atas master produksi dan keputusan tim keuangan (IS-PDO-02); tempatnya
sudah disediakan di berkas yang sama.

Yang perlu diumumkan sebelum `--apply`: item **dipindah**, bukan diganti, sehingga
laporan per sub-kategori untuk bulan lampau ikut mengikuti struktur baru.

Perintah berhenti dengan ERR-MST-01 bila item yang akan dipindah sedang dipakai
PDO berstatus draf. Jalankan ulang setelah PDO itu diajukan, atau `--force` bila
memang ingin dilanjutkan.

---

## 4. Peralihan akun MCP (PDO-ROL-03)

1. Rilis kode ini dan jalankan migrasi (peran `INTEGRASI_RKAP` ikut dibuat).
2. Ubah peran akun `mcp-user@barumun-plantation.com` menjadi `INTEGRASI_RKAP`,
   atau arahkan `.env` `mcp-pdo` ke akun `INTEGRASI_RKAP` baru.
3. Uji ke-26 tool `mcp-pdo`. Semua tool baca harus tetap berjalan.
4. Bila ada tool baca yang gagal, **buka endpoint bacanya untuk peran ini** —
   jangan kembalikan akunnya ke `ADMIN`.
5. Pastikan `POST` apa pun dengan token akun itu menjawab 403 `ERR-INT-01`.

Selama peralihan belum dilakukan, endpoint integrasi tetap menerima `ADMIN`.

---

## 5. Menyalakan pengecekan pagu RKAP (PDO-PGU)

Default rilis ini **tidak mengubah perilaku submit PDO**: setelan mati, dan tanpa
`RKAP_MCP_URL`/`RKAP_MCP_TOKEN` sambungannya memang belum ada.

Urutan menyalakan, setelah RKAP tahun berjalan *Disahkan*:

1. Isi `.env` `apps/api`:
   ```
   RKAP_MCP_URL=https://rkap-mcp.barumun-plantation.com/mcp
   RKAP_MCP_TOKEN=<token layanan PDO di server MCP RKAP>
   ```
2. Pastikan master biaya sudah dirapikan (§3) dan RKAP sudah mengimpor anggaran
   2027 memakai pemetaan sub-kategori yang sama.
3. Uji coba satu unit dulu (IS-PDO-03):
   ```http
   PUT /api/v1/settings/rkap-budget-check
   { "enabled": true, "start_period": "2027-01", "only_unit_codes": ["KP"] }
   ```
4. Setelah satu bulan berjalan tanpa keluhan, kosongkan `only_unit_codes` agar
   berlaku untuk semua unit.

Risiko terbesar ada di langkah 3–4: sub-kategori yang tidak punya pagu diperlakukan
sebagai pagu 0 dan **memblokir pengajuan** (FR-PDO-05). Bila pemetaan master belum
sempurna, kerani akan terhalang. Karena itu jangan melewati uji coba per unit, dan
pantau laporan `GET /reports/rkap-over-budget`.

Yang tidak memblokir: RKAP mati, lambat, atau belum punya versi Berlaku. Dokumen
tetap dapat diajukan dan ditandai `tidak_tersedia` agar penyetuju tahu pagunya
tidak sempat diperiksa.

---

## 6. Kode galat

| Kode | HTTP | Arti |
| :--- | :--- | :--- |
| ERR-PGU-01 | 422 | Sub-kategori melampaui anggaran setahun RKAP, atau belum punya anggaran sama sekali. Pesannya dibedakan: `di_luar_rkap` → hubungi Manajer Keuangan (K-39); `melampaui_tahun` → revisi RKAP |
| ERR-PGU-02 | 422 | Justifikasi (min. 10 karakter) wajib untuk pelampauan anggaran s.d. bulan |
| ERR-INT-01 | 403 | Peran baca-saja mencoba permintaan tulis |
| ERR-MST-01 | — | `pdo:rapikan-master` berhenti karena item dipakai PDO draf |

---

## 7. Yang masih terbuka

**Sudah diputuskan — K-38 (6 Desember 2026):** kebun = **lokasi fisik yang memiliki anggaran sendiri**.
Janji Matogu kebun tersendiri (bukan lokasi kedua Binanga), `KP-TERNAK` unit usaha ternak di dalam Kebun
Kota Pinang, dan harga TBS maupun harga satuan BN dan JM boleh berbeda. Keputusan ini menutup isu X-04 dan
IS-PDO-01; seed `estates` di migrasi `2026_12_06_000002` sudah mengikutinya, dan dokumen RKAP
(PRD, SRS RKAP, SRS Penyempurnaan PDO, SRS Tool MCP PDO, mockup) sudah disesuaikan.

**Sudah diputuskan — sub-kategori tanpa pagu tetap diblokir (6 Desember 2026).** FR-PDO-05 dan
`PdoBudgetCheckService` tidak berubah: status `di_luar_rkap` menolak pengajuan, tanpa jalur justifikasi. Jalan
keluarnya disediakan di sisi RKAP — layar **Pemetaan Sub-kategori PDO** (FR-PDO-06, K-39) tempat Manajer Keuangan
menyambungkan sub-kategori PDO ke baris anggaran pada versi *Berlaku* tanpa revisi. Alur yang diharapkan: kerani
melihat galat `ERR-PGU-01`, Manajer Keuangan (bila perlu membuat item PDO baru lebih dulu) membuka layar itu dan
menyambungkan sub-kategorinya, lalu pengajuan diulang. `only_unit_codes` tetap disarankan untuk uji coba satu
bulan di satu unit sebelum dinyalakan untuk semua. IS-PDO-03 ditutup.

**Sudah diputuskan — `plantation_units.estate_id` wajib (6 Desember 2026).** Kolom dibuat nullable di
dalam migrasi hanya agar seed dapat mengisinya, lalu dikunci `NOT NULL`. Unit yang tidak ada di seed
diikutkan ke kebun induknya lewat `linked_unit_id`; bila tetap tidak ketemu, migrasi membuatkan kebun atas
nama unit itu sendiri — migrasi tidak pernah gagal dan tidak ada unit yang hilang dari laporan. Akibatnya
`/integration/estates` tidak lagi punya kelompok `TANPA-KEBUN`, layar admin Unit Kebun mendapat pilihan
Kebun (PDO-KBN-01), dan `estate_id` hanya dapat dipindah, tidak dikosongkan.

| Kode | Isu |
| :--- | :--- |
| IS-PDO-02 | Nama/kode akhir sub-kategori baru dan penggabungan nama ganda — menunggu tinjauan `--dry-run`. |
