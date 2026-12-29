#!/usr/bin/env bash
# Corre los e2e de la PWA / panel mobile contra una instalación levantada (QA o local).
#
# Uso:
#   scripts/e2e-qa.sh [--base URL] [--cookie nombre=valor] [--capturas] [--solo test,...]
#
# La URL base y la cookie también se pueden pasar por entorno: OI_E2E_BASE y OI_E2E_COOKIE.
# Sin cookie, los chequeos que necesitan sesión iniciada se saltean (SKIP).
# Salida: JSON y capturas en tests/e2e/out/ (gitignored). Exit 1 si algún test da FAIL.
set -u

AQUI="$(cd "$(dirname "$0")/.." && pwd)"
E2E="$AQUI/tests/e2e"
PY="${PYTHON:-python3}"
OUT="${OI_E2E_OUT:-$E2E/out}"
BASE="${OI_E2E_BASE:-http://localhost:8090}"
COOKIE="${OI_E2E_COOKIE:-}"
CAPTURAS=0
SOLO=""

while [ $# -gt 0 ]; do
  case "$1" in
    --base) BASE="$2"; shift 2 ;;
    --cookie) COOKIE="$2"; shift 2 ;;
    --capturas) CAPTURAS=1; shift ;;
    --solo) SOLO="$2"; shift 2 ;;
    *) echo "argumento desconocido: $1" >&2; exit 2 ;;
  esac
done

mkdir -p "$OUT"

TESTS=(test_pwa_manifest test_instalacion test_ilustraciones test_pwa_sw_offline test_mobile_walk)
fallo=0

for t in "${TESTS[@]}"; do
  if [ -n "$SOLO" ] && [[ ",$SOLO," != *",$t,"* ]]; then
    continue
  fi
  args=(--base "$BASE" --out "$OUT")
  [ -n "$COOKIE" ] && args+=(--cookie "$COOKIE")
  [ "$CAPTURAS" = "1" ] && args+=(--capturas)
  if "$PY" "$E2E/$t.py" "${args[@]}" > "$OUT/$t.stdout.json" 2> "$OUT/$t.stderr.txt"; then
    echo "PASS  $t"
  else
    echo "FAIL  $t  (ver $OUT/$t.stderr.txt y $OUT/$t.json)"
    fallo=1
  fi
done

exit "$fallo"
