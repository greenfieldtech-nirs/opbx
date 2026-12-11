#!/usr/bin/env bash
# Parity check: phpunit.concurrency.xml must force exactly the same env/server keys and values as
# phpunit.xml.dist (test-DB guard, T-036), differing only in CACHE_STORE (array vs redis).
# Run: scripts/tests/phpunit-parity-test.sh [dist-file concurrency-file]
set -u
ROOT="$(cd "$(dirname "$0")/../.." >/dev/null && pwd)"
DIST="${1:-$ROOT/phpunit.xml.dist}"
CONC="${2:-$ROOT/phpunit.concurrency.xml}"
forced() { grep -E '<(env|server) ' "$1" | grep 'force="true"' | grep -v 'name="CACHE_STORE"' | sed -E 's/^ +//' | sort; }
fail=0
diff <(forced "$DIST") <(forced "$CONC") || { echo "FAIL forced keys differ (< dist, > concurrency)"; fail=1; }
for t in env server; do
    grep -q "<$t name=\"CACHE_STORE\" value=\"array\" force=\"true\"" "$DIST" || { echo "FAIL dist lacks forced $t CACHE_STORE=array"; fail=1; }
    grep -q "<$t name=\"CACHE_STORE\" value=\"redis\" force=\"true\"" "$CONC" || { echo "FAIL concurrency lacks forced $t CACHE_STORE=redis"; fail=1; }
done
grep -q '<exclude>' "$DIST" && grep -q '<group>concurrency</group>' "$DIST" || { echo "FAIL dist does not exclude group concurrency"; fail=1; }
grep -q '<include>' "$CONC" && grep -q '<group>concurrency</group>' "$CONC" || { echo "FAIL concurrency config does not include group concurrency"; fail=1; }
[ "$fail" -eq 0 ] && echo "PASS phpunit config parity ($(forced "$DIST" | wc -l | tr -d ' ') forced entries)"
exit "$fail"
