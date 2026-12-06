# CI/CD PDO Barumun

Dokumen ini menjelaskan pipeline yang **benar-benar ada di repo ini**.

> Versi sebelumnya dokumen ini menjelaskan pipeline berbasis GitHub Container
> Registry yang tidak pernah terpasang: `deploy.yml` lama hanya manual dan
> `scripts/deploy.sh` membangun gambar di server. Dokumen ini menggantikannya.

## Ringkas

| Workflow | Berkas | Pemicu | Guna |
| --- | --- | --- | --- |
| **CI** | `.github/workflows/ci.yml` | setiap PR, setiap push ke `main`, manual | Uji API (PHPUnit, PHP 8.4 + PostgreSQL), uji web (lint, typecheck, vitest, build), build kedua gambar produksi |
| **CD** | `.github/workflows/deploy.yml` | **otomatis setelah CI lulus di `main`**, atau manual | Bangun gambar di GitHub → kirim ke server → rilis → periksa kesehatan |
| **Kembalikan rilis** | `.github/workflows/rollback.yml` | manual | Kembalikan ke rilis sebelumnya atau SHA tertentu |

## Mengapa dirancang begini

Rilis otomatis pernah ada di repo ini lalu dimatikan karena **deploy tanpa
pengawasan menjatuhkan produksi**. Saat itu ada dua lubang:

1. **Tidak ada CI sama sekali.** Tidak satu pun dari 402 uji berjalan sebelum
   kode mendarat di server.
2. **Gambar dibangun di server.** Server ini dipakai bersama dengan RKAP dan
   sisa RAM-nya hanya ±0,9 GB. Membangun gambar PHP dan bundel Vite di sana
   saat produksi sedang melayani pengguna adalah undangan untuk kehabisan memori.

Otomatisasi dihidupkan lagi dengan tiga pengaman:

1. **Gerbang uji.** CD memakai pemicu `workflow_run` dan hanya berjalan bila CI
   berkesimpulan `success` pada push ke `main`. Kode yang gagal uji tidak bisa
   mencapai server.
2. **Build di GitHub.** CD membangun `barumun-pdo-api` dan `barumun-pdo-web` di
   runner, lalu mengalirkannya lewat `docker save | gzip | ssh 'docker load'`.
   `scripts/deploy.sh` **menolak berjalan** bila gambar untuk SHA itu tidak ada
   di server — sengaja berhenti, bukan membangun sendiri.
3. **Pengembalian otomatis.** Bila pemeriksaan kesehatan gagal setelah rilis,
   `scripts/deploy.sh` mengembalikan rilis sebelumnya sendiri, tanpa menunggu
   manusia, lalu memeriksa kesehatan lagi.

## Rem darurat

Settings → Secrets and variables → Actions → **Variables** → `CD_NONAKTIF=true`.

Rilis otomatis berhenti seketika. Rilis manual lewat **Actions → CD → Run
workflow** tetap bisa. Hapus variabel itu untuk menyalakannya lagi.

## Pengaturan yang dibutuhkan

Settings → Environments → **production**.

### Secrets

| Nama | Wajib | Isi |
| --- | --- | --- |
| `DEPLOY_SSH_KEY` | ya | Kunci privat SSH untuk `ubuntu@54.206.23.51`. Seluruh isi berkas, termasuk baris `-----BEGIN ...-----`. |
| `SSH_KNOWN_HOSTS` | disarankan | Keluaran `ssh-keyscan -t ed25519,ecdsa,rsa 54.206.23.51`. Bila kosong, workflow mengambil kunci host saat rilis (rawan man-in-the-middle) dan memasang peringatan di log. |

### Variables (semuanya opsional — nilai bawaan sama dengan setelan sekarang)

| Nama | Bawaan |
| --- | --- |
| `SSH_HOST` | `54.206.23.51` |
| `SSH_USER` | `ubuntu` |
| `PROJECT_DIR` | `/var/www/pdo.barumun-plantation.com` |
| `SITE_URL` | `https://pdo.barumun-plantation.com` |
| `VITE_API_URL` | `https://pdo.barumun-plantation.com` |
| `CD_NONAKTIF` | tidak diisi (rilis otomatis menyala) |

### Membuat kunci SSH (sekali saja)

```bash
ssh-keygen -t ed25519 -f ~/.ssh/deploy_key_pdo -C "github-actions-deploy" -N ""
ssh-copy-id -i ~/.ssh/deploy_key_pdo.pub ubuntu@54.206.23.51
# lalu isi secret DEPLOY_SSH_KEY dengan isi ~/.ssh/deploy_key_pdo
ssh-keyscan -t ed25519,ecdsa,rsa 54.206.23.51   # isi secret SSH_KNOWN_HOSTS
```

## Jalannya rilis

1. PR digabung ke `main`.
2. **CI** jalan: uji API, uji web, build kedua gambar produksi.
3. CI lulus → **CD** jalan sendiri.
4. CD membangun gambar bertag SHA commit, mengalirkannya ke server.
5. `scripts/deploy.sh` di server:
   - memastikan gambar `barumun-pdo-api:<sha>` dan `barumun-pdo-web:<sha>` ada
     (kalau tidak: berhenti, tidak membangun);
   - mencatat SHA yang sedang berjalan ke `.rilis/SEBELUMNYA`;
   - `git reset --hard <sha>`;
   - `docker compose up -d` — hanya kontainer yang gambarnya berubah;
   - memeriksa kesehatan 12× setiap 5 detik;
   - **gagal → kembalikan ke SHA sebelumnya secara otomatis**, lalu periksa lagi;
   - membersihkan gambar lama, menyisakan 3 rilis terakhir.
6. CD memeriksa kesehatan sekali lagi dari luar (lewat internet), sehingga nginx
   host dan TLS ikut teruji.

**Migrasi** dijalankan entrypoint kontainer api (`php artisan migrate --force`)
setiap kali kontainer start.

### Alat rilis selalu dari `main`, bahan rilis dari SHA

CD melakukan **dua** checkout: kode aplikasi pada SHA yang dirilis (untuk
dibangun jadi gambar), dan `scripts/` dari `main` ke `.alat-rilis/` (untuk
dijalankan). `deploy.sh`, `rollback.sh`, dan `health-check.sh` adalah alat
rilis, bukan isi rilis.

Pemisahan ini dibuat setelah rilis 6 Desember 2026. Saat itu CD hanya punya satu
checkout, dan `ssh server ... < scripts/deploy.sh` membaca berkas hasil checkout
SHA tujuan. Rilis uji ke SHA lama `a0f542a` karena itu menjalankan `deploy.sh`
versi lama, yang `git reset --hard origin/main` dan `docker compose build` di
server. Akibatnya yang terpasang justru `main` terbaru, dibangun di server —
dua pengaman utama rancangan ini terlewati tanpa satu pun pesan gagal.

Aturan yang lahir darinya: **jangan pernah memberi `ref: <sha-tujuan>` pada
checkout yang skripnya akan dijalankan.** `rollback.yml` sengaja memakai
`actions/checkout@v4` tanpa `ref`.

Masukan `sha` juga wajib SHA lengkap 40 karakter; CD menolak SHA pendek, sebab
`actions/checkout` memperlakukan nilai pendek sebagai nama cabang dan gagal
dengan pesan yang tidak menyebut sebabnya.

## Batas pengembalian — baca sebelum mengandalkannya

Pengembalian hanya mengembalikan **kode dan gambar**, tidak pernah membatalkan
migrasi. Rilis lama karena itu harus bisa berjalan di atas skema yang lebih
baru. Hindari migrasi yang merusak kompatibilitas mundur dalam satu rilis;
pecah menjadi dua rilis (tambah kolom dulu, hapus kolom lama di rilis
berikutnya). Bila skema benar-benar harus turun, pulihkan dari cadangan AWS RDS.

Gambar lama hanya disimpan **3 rilis terakhir**. Untuk kembali lebih jauh,
jalankan CD manual pada SHA tersebut agar gambarnya dibangun ulang.

## Bila ada masalah

| Gejala | Kemungkinan |
| --- | --- |
| CD tidak jalan setelah merge | `CD_NONAKTIF=true`, atau CI gagal. `workflow_run` juga hanya aktif bila `deploy.yml` sudah ada di `main`. |
| `Gambar barumun-pdo-api:<sha> tidak ada di server` | Langkah pengiriman gambar gagal. Periksa log "Kirim gambar ke server". |
| `Permission denied (publickey)` | `DEPLOY_SSH_KEY` salah, atau kunci publiknya belum ada di `~/.ssh/authorized_keys` di server. |
| Kesehatan di dalam server lulus, dari luar gagal | Kontainer sehat tetapi nginx host atau TLS bermasalah. Periksa dulu; jangan langsung dikembalikan. |
| Server kehabisan disk | `scripts/deploy.sh` menyisakan 3 gambar per repo. Untuk membersihkan lebih dalam: `docker image prune -a` di server, saat tidak ada rilis berjalan. |

## Berkas terkait

```
.github/workflows/ci.yml        # gerbang uji + build gambar
.github/workflows/deploy.yml    # CD otomatis
.github/workflows/rollback.yml  # pengembalian manual
scripts/deploy.sh               # dijalankan DI SERVER oleh CD
scripts/rollback.sh             # dijalankan DI SERVER oleh workflow pengembalian
scripts/health-check.sh         # dijalankan di runner, lewat internet
docker-compose.prod.yml         # memakai image: bertag ${PDO_TAG}
```
