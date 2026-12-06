#!/bin/bash
# Mengembalikan produksi PDO ke rilis sebelumnya (atau SHA tertentu yang
# gambarnya masih ada di server). Dijalankan DI SERVER, lewat:
#   ssh server 'bash -s -- [sha]' < scripts/rollback.sh
#
# PENTING — MIGRASI TIDAK DIBATALKAN. Entrypoint kontainer api menjalankan
# `php artisan migrate --force` setiap start, dan skrip ini tidak menjalankan
# `migrate:rollback`. Rilis lama harus bisa berjalan di atas skema yang lebih
# baru (migrasi hanya bertambah). Bila skema benar-benar harus turun, pulihkan
# dari cadangan AWS RDS — bukan dari sini.
set -euo pipefail

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'

PROJECT_DIR="${PROJECT_DIR:-/var/www/pdo.barumun-plantation.com}"
COMPOSE_FILE="$PROJECT_DIR/docker-compose.prod.yml"
RILIS_DIR="$PROJECT_DIR/.rilis"

cd "$PROJECT_DIR"

TAG="${1:-}"
if [ -z "$TAG" ]; then
  [ -f "$RILIS_DIR/SEBELUMNYA" ] || {
    echo -e "${RED}✗ Tidak ada $RILIS_DIR/SEBELUMNYA dan SHA tidak diberikan.${NC}" >&2; exit 2; }
  TAG="$(cat "$RILIS_DIR/SEBELUMNYA")"
fi

echo -e "${YELLOW}=== Mengembalikan PDO ke $TAG ===${NC}"

for repo in barumun-pdo-api barumun-pdo-web; do
  docker image inspect "$repo:$TAG" >/dev/null 2>&1 || {
    echo -e "${RED}✗ Gambar $repo:$TAG tidak ada di server.${NC}" >&2
    echo "  Gambar lama dibersihkan setelah beberapa rilis. Jalankan ulang CD pada" >&2
    echo "  SHA tersebut (Actions → CD → Run workflow) agar gambarnya dibangun lagi." >&2
    exit 1; }
done

SEKARANG="$(git rev-parse HEAD)"
git reset --hard "$TAG"
docker tag "barumun-pdo-api:$TAG" barumun-pdo-api:latest
docker tag "barumun-pdo-web:$TAG" barumun-pdo-web:latest
PDO_TAG="$TAG" docker compose -f "$COMPOSE_FILE" up -d

for i in $(seq 1 12); do
  web=$(curl -sS -o /dev/null -w '%{http_code}' -m 10 http://127.0.0.1:8080/ || echo 000)
  api=$(curl -sS -o /dev/null -w '%{http_code}' -m 10 -X POST http://127.0.0.1:8000/api/v1/auth/login \
         -H 'Content-Type: application/json' -d '{}' || echo 000)
  echo "  web=$web api=$api"
  if [ "$web" = "200" ] && { [ "$api" = "422" ] || [ "$api" = "401" ]; }; then
    echo "$TAG" > "$RILIS_DIR/SEKARANG"
    echo -e "${GREEN}=== ✅ Dikembalikan ke $TAG (sebelumnya $SEKARANG) ===${NC}"
    exit 0
  fi
  sleep 5
done

echo -e "${RED}✗ Pengembalian ke $TAG tidak sehat. BUTUH PENANGANAN MANUAL.${NC}" >&2
PDO_TAG="$TAG" docker compose -f "$COMPOSE_FILE" logs --tail 60 api web >&2 || true
exit 1
