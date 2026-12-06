# Memo lanjutan — melanjutkan pekerjaan dari Mac lokal

**Tanggal:** 6 Desember 2026
**Sesi asal:** https://claude.ai/code/session_01K6mb3tAZK64d7aU61V85iV
**Cabang kerja (kedua repo):** `ccr-7d910aa3-c4mzt1`

Memo ini ditulis karena pekerjaan berikutnya **tidak bisa diselesaikan dari sesi cloud**:
sesi cloud tidak punya `bpn.pem` dan port 22 tertutup dari sana (`github.com:22` pun
ditolak, jadi yang diblokir SSH-nya, bukan server tujuan). Yang tersisa menuntut akses
SSH ke `ubuntu@54.206.23.51`, dan itu ada di Mac Bapak.

---

## 1. Keadaan sekarang

### barumun-pdo — PR #1 (draf)

<https://github.com/gunandasrg-halotec/barumun-pdo/pull/1>

```
99cd663 chore: hapus apps/api/.env.ci yang menyesatkan dan tidak dipakai
7a7a53e feat(cd): rilis otomatis ke produksi, digerbangi CI dan bisa dikembalikan
49129ea fix(test): peran DIREKTUR_OPERASIONAL juga diambil, bukan dibuat ulang
23f6f19 fix(test): dua uji yang rusak sejak ditulis, terungkap oleh CI baru
5a8ec04 ci: gerbang mutu PHPUnit 8.4 + web untuk setiap PR dan push ke main
e4d0396 feat(pagu): pesan blokir menyebut jalan keluarnya
3a390aa docs: IS-PDO-03 ditutup — blokir tetap, jalan keluarnya di RKAP
036fdc5 feat(estates): plantation_units.estate_id wajib (NOT NULL)
1c2d6ba feat(estates): seed kebun mengikuti K-38 (lokasi fisik, anggaran sendiri)
```

CI pada `99cd663`: **ketiganya hijau** — API (402 uji PHPUnit, PHP 8.4 + PostgreSQL 16),
Web (lint, typecheck, 40 uji vitest, build), Gambar produksi (build kedua image).

### barumun-rkap — PR #13 (draf)

<https://github.com/gunandasrg-halotec/barumun-rkap/pull/13>

```
cd55a2f style: baris kosong sebelum return di PaguRkap::kumpulkan (pint)
204b8d2 docs: pesan ERR-PGU-01 dibedakan untuk sub-kategori tanpa anggaran
9fb8e02 feat(pemetaan): layar Pemetaan Sub-kategori PDO pada versi Berlaku (K-39)
9b2795d docs: K-39 — Pemetaan Sub-kategori PDO pada versi Berlaku
```

CI pada `cd55a2f`: **keempatnya hijau** — api (148 uji, termasuk migrate/rollback/migrate),
web, mcp, compose.

Kedua working tree bersih; tidak ada perubahan yang belum di-commit.

---

## 2. Yang dikerjakan di sesi ini

1. **K-38** — kebun = lokasi fisik beranggaran sendiri. Seed menjadi Kota Pinang
   {KP, KP-TERNAK}, Binanga {BN}, Janji Matogu {JM}, Sosa {SS, SS-RPL}, Head Office {HO}.
   Dokumen RKAP disesuaikan seluruhnya.
2. **`plantation_units.estate_id` wajib (NOT NULL)**, dengan migrasi yang tidak pernah bisa
   gagal dan layar admin mendapat pemilih Kebun.
3. **K-39 — Pemetaan Sub-kategori PDO**: Manajer Keuangan menyambungkan sub-kategori PDO ke
   baris anggaran pada versi *Berlaku*, dijaga invarian Σ pagu per unit per bulan tidak berubah.
4. **Pesan blokir** di PDO diarahkan ke Manajer Keuangan, bukan ke "ajukan revisi RKAP".
5. **CI/CD barumun-pdo dibangun dari nol** (bagian 3 di bawah).

---

## 3. CI/CD barumun-pdo — yang baru

| Workflow | Berkas | Pemicu |
| --- | --- | --- |
| CI | `.github/workflows/ci.yml` | tiap PR, push ke `main`, manual |
| CD | `.github/workflows/deploy.yml` | **otomatis setelah CI lulus di `main`**, atau manual |
| Kembalikan rilis | `.github/workflows/rollback.yml` | manual |

Rancangannya dijelaskan lengkap di `CI_CD_SETUP.md`. Ringkasnya, rilis otomatis dulu
dimatikan karena deploy tanpa pengawasan menjatuhkan produksi; dua sebabnya ditutup dulu:

1. **Tidak ada CI sama sekali** — sekarang CD bergerbang `workflow_run` dan hanya jalan bila
   CI lulus.
2. **Image dibangun di server** yang RAM sisanya ±0,9 GB dan dipakai bersama RKAP — sekarang
   dibangun di runner GitHub lalu dikirim `docker save | gzip | ssh 'docker load'`.
   `scripts/deploy.sh` **berhenti** bila image untuk SHA itu tidak ada, bukan membangun sendiri.

Pengaman ketiga: cek kesehatan gagal → `scripts/deploy.sh` mengembalikan rilis sebelumnya
sendiri. Rem darurat: variabel repo `CD_NONAKTIF=true`.

### Tiga cacat yang ditemukan CI baru ini

1. `IntegrationEndpointTest` membuat peran `INTEGRASI_RKAP` / `DIREKTUR_OPERASIONAL` lewat
   factory padahal migrasi sudah menyisipkannya — 8 error.
2. `RkapBudgetCheckTest::test_pengajuan_ulang_...` — `$pdo` di memori memegang status lama,
   `update()` tidak menulis apa pun, pengajuan kedua ditolak 409 — 1 gagal.
3. `scripts/health-check.sh` mengabaikan argumen `expected_status` dan selalu membandingkan
   dengan 200, sehingga cek API selalu gagal — tertutupi `continue-on-error: true`.

---

## 4. Yang tersisa — ini yang perlu dikerjakan dari Mac

### 4a. Isi dua secret di GitHub (wajib sebelum CD bisa jalan)

GitHub → repo `barumun-pdo` → **Settings → Environments → `production`**:

| Secret | Isi |
| --- | --- |
| `DEPLOY_SSH_KEY` | seluruh isi `bpn.pem`, termasuk baris `-----BEGIN ...-----` dan `-----END ...-----` |
| `SSH_KNOWN_HOSTS` | keluaran `ssh-keyscan -t ed25519,ecdsa,rsa 54.206.23.51` |

Tanpa `SSH_KNOWN_HOSTS`, workflow tetap jalan tetapi mengambil kunci host saat rilis
(rawan man-in-the-middle) dan memasang peringatan di log.

> Jangan pernah menempelkan isi `bpn.pem` ke dalam percakapan, issue, atau berkas repo.

### 4b. Periksa keadaan server (baca-saja)

```bash
ssh -i /path/ke/bpn.pem ubuntu@54.206.23.51 \
  'free -h; echo ---; df -h /; echo ---; docker ps --format "{{.Names}}\t{{.Status}}\t{{.Image}}"; echo ---; cd /var/www/pdo.barumun-plantation.com && git log --oneline -1 && docker compose -f docker-compose.prod.yml config --images'
```

Yang perlu dipastikan:

- `git log` di server menunjuk commit `main` yang wajar (deploy.sh melakukan `git reset --hard`).
- `docker compose config --images` menampilkan `barumun-pdo-api:latest` dan
  `barumun-pdo-web:latest` setelah `docker-compose.prod.yml` yang baru terpasang.
- Sisa disk cukup untuk menampung 3 rilis image (`deploy.sh` menyisakan 3 terbaru).

### 4c. Rilis pertama — tunggui

Jalur ini **belum pernah dijalankan sekali pun**. Urutan yang disarankan:

1. Merge PR #1 ke `main` (CI akan jalan lagi di `main`).
2. Begitu CI hijau, CD jalan sendiri.
   Perlu diingat: pemicu `workflow_run` baru aktif setelah `deploy.yml` ada di `main`,
   jadi rilis otomatis mulai berlaku **sesudah** merge, bukan sebelumnya.
3. Pantau Actions → CD. Bila ingin mencoba lebih dulu tanpa merge: Actions → CD →
   Run workflow (manual), isi SHA bila perlu.

Kalau gagal:

- Cek kesehatan **di dalam** server gagal → `deploy.sh` sudah mengembalikan sendiri.
- Cek kesehatan **dari luar** gagal → kontainer bisa jadi sehat sementara nginx host atau
  TLS bermasalah. Periksa dulu, jangan langsung dikembalikan.
- Pengembalian manual: Actions → **Kembalikan rilis** → Run workflow.

### 4d. Batas yang harus diingat

- **Migrasi tidak pernah dibatalkan.** Entrypoint kontainer api menjalankan
  `php artisan migrate --force` tiap start; pengembalian hanya mengembalikan kode dan image.
  Rilis lama harus bisa jalan di atas skema yang lebih baru.
- **Hanya 3 image terakhir disimpan** di server. Untuk kembali lebih jauh, jalankan CD manual
  pada SHA tersebut agar image-nya dibangun ulang.

---

## 5. Hal yang belum selesai dari sebelumnya

- `config/pdo_master_cleanup.php` baru terisi sebagian — menunggu `--dry-run` atas master
  produksi dan keputusan tim keuangan (IS-PDO-02).
- PDO-MCP-01..04 ada di repo `mcp-pdo`, di luar kedua repo ini.
- Konsekuensi K-38 yang perlu ditinjau: BR-HRG-02 "harga termahal per kebun" kini berjalan
  di dalam BN sendiri dan JM sendiri, sehingga perilaku impor Excel 2027 berubah.

---

## 6. Koreksi riwayat commit

Commit `23f6f19` berjudul "fix(test): dua uji yang rusak sejak ditulis" menyatakan
"kode produksi tidak diubah". Itu keliru: `git add -A` ikut menyertakan `scripts/deploy.sh`
dan `docker-compose.prod.yml` yang saat itu sedang dikerjakan untuk CD. Isi perubahannya
sendiri benar dan dijelaskan di `7a7a53e`. Riwayat sengaja tidak ditulis ulang karena PR
sudah terdorong.

---

## 7. Cara melanjutkan di Mac

```bash
cd ~/Documents/CodingWork/Barumun-PDO      # sesuaikan
git fetch origin
git checkout ccr-7d910aa3-c4mzt1
git pull
claude
```

Prompt pembuka yang bisa ditempel:

> Baca `docs/MEMO_LANJUTAN_SESI_LOKAL_2026-12-06.md`. Lanjutkan dari bagian 4: saya sudah
> di Mac dan punya `bpn.pem`, jadi SSH ke `ubuntu@54.206.23.51` bisa dijalankan dari sini.
> Mulai dengan 4b — periksa keadaan server — lalu laporkan apakah server siap menerima
> rilis lewat CD yang baru.

Repo `barumun-rkap` ada di cabang yang sama (`ccr-7d910aa3-c4mzt1`) bila diperlukan.
