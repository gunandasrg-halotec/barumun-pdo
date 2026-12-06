#!/bin/bash
# Rilis produksi PDO Barumun. Dijalankan DI SERVER, lewat:
#   ssh server 'bash -s -- <sha>' < scripts/deploy.sh
#
# Jaminan keamanan:
#  - TIDAK PERNAH menyentuh volume Docker (tidak ada `down -v`). Basis data
#    produksi ada di AWS RDS lewat pgbouncer di host; tidak ada di sini yang
#    bisa menghapus data.
#  - TIDAK membangun gambar di server. Server bersama ini hanya punya sisa RAM
#    ±0,9 GB; gambar dibangun di GitHub Actions lalu dikirim lewat `docker load`.
#    Bila gambar untuk SHA yang diminta tidak ada, skrip ini berhenti alih-alih
#    membangun — mencegah OOM saat produksi sedang melayani pengguna.
#  - `up -d` hanya membuat ulang kontainer yang gambarnya berubah.
#  - Bila pemeriksaan kesehatan gagal, rilis sebelumnya dikembalikan otomatis.
#
# CATATAN MIGRASI: entrypoint kontainer api menjalankan `php artisan migrate
# --force` setiap kali start. Pengembalian kode TIDAK membatalkan migrasi yang
# sudah jalan — rilis lama harus bisa berjalan di atas skema yang lebih baru.
# Bila skema benar-benar harus turun, pulihkan dari cadangan RDS.
set -euo pipefail

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'

PROJECT_DIR="${PROJECT_DIR:-/var/www/pdo.barumun-plantation.com}"
COMPOSE_FILE="$PROJECT_DIR/docker-compose.prod.yml"
RILIS_DIR="$PROJECT_DIR/.rilis"
SIMPAN_GAMBAR="${SIMPAN_GAMBAR:-3}"   # berapa rilis lama yang gambarnya disimpan

TAG="${1:-}"
if [ -z "$TAG" ]; then
  echo -e "${RED}✗ SHA rilis tidak diberikan. Pemakaian: bash deploy.sh <sha>${NC}" >&2
  exit 2
fi

cd "$PROJECT_DIR"
mkdir -p "$RILIS_DIR"

compose() { PDO_TAG="$1" docker compose -f "$COMPOSE_FILE" "${@:2}"; }

cek_sehat() {
  local web_code api_code
  web_code=$(curl -sS -o /dev/null -w '%{http_code}' -m 10 http://127.0.0.1:8080/ || echo 000)
  # 422/401 = API hidup dan memvalidasi; 200 tidak diharapkan untuk login kosong.
  api_code=$(curl -sS -o /dev/null -w '%{http_code}' -m 10 -X POST http://127.0.0.1:8000/api/v1/auth/login \
              -H 'Content-Type: application/json' -d '{}' || echo 000)
  echo "  web=$web_code api=$api_code"
  [ "$web_code" = "200" ] && { [ "$api_code" = "422" ] || [ "$api_code" = "401" ]; }
}

tunggu_sehat() {
  local i
  for i in $(seq 1 12); do
    if cek_sehat; then return 0; fi
    echo "  belum siap, mencoba lagi ($i/12)..."
    sleep 5
  done
  return 1
}

echo -e "${YELLOW}=== Rilis Produksi PDO Barumun ===${NC}"
echo "Mulai  : $(date -Is)"
echo "Target : $TAG"

echo -e "${YELLOW}[1/6] Memastikan gambar rilis tersedia...${NC}"
for repo in barumun-pdo-api barumun-pdo-web; do
  if ! docker image inspect "$repo:$TAG" >/dev/null 2>&1; then
    echo -e "${RED}✗ Gambar $repo:$TAG tidak ada di server.${NC}" >&2
    echo "  Gambar dibangun di GitHub Actions dan dikirim lewat docker load." >&2
    echo "  Skrip ini sengaja TIDAK membangun di server (risiko kehabisan RAM)." >&2
    exit 1
  fi
done
echo -e "${GREEN}✓ barumun-pdo-api:$TAG dan barumun-pdo-web:$TAG siap${NC}"

echo -e "${YELLOW}[2/6] Mencatat rilis berjalan...${NC}"
SEBELUMNYA="$(git rev-parse HEAD)"
echo -e "${GREEN}✓ Sekarang di $SEBELUMNYA${NC}"

echo -e "${YELLOW}[3/6] Menyetel kode ke $TAG...${NC}"
git fetch origin main --tags
git reset --hard "$TAG"
echo -e "${GREEN}✓ $(git log --oneline -1)${NC}"

echo -e "${YELLOW}[4/6] Menerapkan (hanya kontainer yang berubah; volume tidak disentuh)...${NC}"
# :latest ikut ditandai supaya `docker compose up -d` tanpa PDO_TAG (mis. saat
# seseorang menjalankannya manual) memakai gambar ini, bukan membangun ulang.
docker tag "barumun-pdo-api:$TAG" barumun-pdo-api:latest
docker tag "barumun-pdo-web:$TAG" barumun-pdo-web:latest
compose "$TAG" up -d

echo -e "${YELLOW}[5/6] Memeriksa kesehatan...${NC}"
if tunggu_sehat; then
  echo -e "${GREEN}✓ Sehat${NC}"
else
  echo -e "${RED}✗ Pemeriksaan kesehatan gagal — mengembalikan ke $SEBELUMNYA${NC}" >&2
  compose "$TAG" logs --tail 60 api web >&2 || true
  if [ "$SEBELUMNYA" != "$TAG" ] && docker image inspect "barumun-pdo-api:$SEBELUMNYA" >/dev/null 2>&1 \
     && docker image inspect "barumun-pdo-web:$SEBELUMNYA" >/dev/null 2>&1; then
    git reset --hard "$SEBELUMNYA"
    docker tag "barumun-pdo-api:$SEBELUMNYA" barumun-pdo-api:latest
    docker tag "barumun-pdo-web:$SEBELUMNYA" barumun-pdo-web:latest
    compose "$SEBELUMNYA" up -d
    if tunggu_sehat; then
      echo -e "${YELLOW}⚠ Dikembalikan ke $SEBELUMNYA dan sehat. Rilis $TAG GAGAL.${NC}" >&2
    else
      echo -e "${RED}✗✗ Pengembalian juga tidak sehat. BUTUH PENANGANAN MANUAL.${NC}" >&2
    fi
  else
    echo -e "${RED}✗✗ Gambar rilis sebelumnya tidak tersedia — tidak bisa dikembalikan otomatis.${NC}" >&2
    echo "    Jalankan workflow 'Kembalikan rilis' atau tangani manual di server." >&2
  fi
  exit 1
fi

echo -e "${YELLOW}[6/6] Merapikan gambar lama (menyimpan $SIMPAN_GAMBAR terbaru)...${NC}"
echo "$TAG" > "$RILIS_DIR/SEKARANG"
echo "$SEBELUMNYA" > "$RILIS_DIR/SEBELUMNYA"
for repo in barumun-pdo-api barumun-pdo-web; do
  docker images "$repo" --format '{{.Tag}}\t{{.CreatedAt}}' \
    | grep -v '^latest' | sort -k2 -r | tail -n +$((SIMPAN_GAMBAR + 1)) | cut -f1 \
    | while read -r t; do [ -n "$t" ] && docker rmi "$repo:$t" >/dev/null 2>&1 || true; done
done
docker image prune -f >/dev/null 2>&1 || true

docker compose -f "$COMPOSE_FILE" ps
echo -e "${GREEN}=== ✅ Rilis $TAG OK ===${NC}"
