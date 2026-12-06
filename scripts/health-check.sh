#!/bin/bash
# Pemeriksaan kesehatan dari luar (dijalankan di runner GitHub, lewat internet),
# jadi ikut menguji nginx host dan TLS — bukan hanya kontainer seperti
# pemeriksaan di dalam scripts/deploy.sh.
#
# Kontrak yang diperiksa sama dengan deploy.sh:
#   - Web  : 200
#   - API  : POST /auth/login dengan body kosong => 422 (validasi) atau 401.
#            200 justru TIDAK sehat untuk body kosong.
set -uo pipefail

RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'

BASE_URL="${BASE_URL:-https://pdo.barumun-plantation.com}"
MAX_RETRIES="${MAX_RETRIES:-6}"
RETRY_DELAY="${RETRY_DELAY:-5}"
TIMEOUT="${TIMEOUT:-15}"

# periksa <nama> <daftar-kode-yang-diterima> <curl args...>
periksa() {
  local nama="$1" diterima="$2"; shift 2
  local kode i
  echo -n "  $nama ... "
  for i in $(seq 1 "$MAX_RETRIES"); do
    kode=$(curl -s -o /dev/null -w '%{http_code}' -m "$TIMEOUT" "$@" 2>/dev/null || echo 000)
    if [[ " $diterima " == *" $kode "* ]]; then
      echo -e "${GREEN}✓ HTTP $kode${NC}"
      return 0
    fi
    [ "$i" -lt "$MAX_RETRIES" ] && { echo -n "($kode) ulang... "; sleep "$RETRY_DELAY"; }
  done
  echo -e "${RED}✗ HTTP $kode (diharapkan salah satu dari: $diterima)${NC}"
  return 1
}

echo -e "${YELLOW}=== Pemeriksaan Kesehatan: $BASE_URL ===${NC}"

gagal=0
periksa "Web UI" "200" "$BASE_URL/" || gagal=1
periksa "API login (validasi)" "422 401" \
  -X POST "$BASE_URL/api/v1/auth/login" \
  -H 'Content-Type: application/json' -d '{}' || gagal=1

echo ""
if [ "$gagal" -eq 0 ]; then
  echo -e "${GREEN}✓ Semua pemeriksaan lulus${NC}"
  exit 0
fi
echo -e "${RED}✗ Ada pemeriksaan yang gagal${NC}"
exit 1
