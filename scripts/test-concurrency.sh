#!/usr/bin/env bash
#
# Run the PHPUnit `concurrency` group (phpunit.concurrency.xml: CACHE_STORE=redis, real parallel
# child processes) against a throwaway MySQL + Redis. The default suite never runs this group.
#
# Usage:
#   scripts/test-concurrency.sh <absolute worktree path> [artisan test args]   # linked worktree
#   scripts/test-concurrency.sh [artisan test args]                            # main checkout (dev stack)
#
# Worktree: delegates to scripts/run-tests-isolated.sh (same throwaway containers and forced env);
# its container sets CACHE_STORE=array, but phpunit.concurrency.xml force="true" wins inside PHPUnit.
# Main checkout: same call and guards as run-tests.sh (pre-test backup, forced opbx_test env).
# Runs vendor/bin/phpunit directly: `artisan test` prepends its own --configuration=phpunit.xml(.dist),
# so ours would be a duplicate (PHPUnit warns, last wins). The test asserts cache.default=redis,
# which only this configuration yields.

set -u -o pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
CONF=(--configuration=phpunit.concurrency.xml)

case "${1:-}" in
    /*)
        WT="$1"
        shift
        OPBX_RUNNER=phpunit exec "$ROOT/scripts/run-tests-isolated.sh" "$WT" "${CONF[@]}" "$@"
        ;;
esac

# Main checkout only: in a linked worktree this would reach the dev stack.
[ "$(git -C "$ROOT" rev-parse --git-dir)" = "$(git -C "$ROOT" rev-parse --git-common-dir)" ] \
    || { echo "ERROR: in a worktree pass its absolute path as the first argument" >&2; exit 2; }
cd "$ROOT" || exit 2
if [ -z "${DB_PASSWORD:-}" ] && [ -f .env ]; then
    set -a
    . ./.env
    set +a
fi
./scripts/backup-database.sh pre-test || echo "WARNING: pre-test backup failed; continuing (tests are guarded to opbx_test)"
export DB_PASSWORD="${DB_PASSWORD:-}"
# Keep this -e list in step with run-tests.sh; CACHE_STORE is redis for this lane.
exec docker compose exec \
    -e APP_ENV=testing -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_PORT=3306 \
    -e DB_DATABASE=opbx_test -e DB_CDR_ARCHIVE_DATABASE=opbx_test -e DB_USERNAME=opbx -e DB_PASSWORD \
    -e CACHE_STORE=redis -e QUEUE_CONNECTION=sync -e SESSION_DRIVER=array -e BROADCAST_CONNECTION=null \
    -e REDIS_DB=15 -e REDIS_CACHE_DB=14 -e REDIS_PREFIX=opbx-test- \
    -e PULSE_ENABLED=false -e TELESCOPE_ENABLED=false -e NIGHTWATCH_ENABLED=false \
    -e DB_URL= -e REDIS_URL= -e DB_SOCKET= \
    -e DB_CDR_ARCHIVE_HOST= -e DB_CDR_ARCHIVE_PORT= -e DB_CDR_ARCHIVE_USERNAME= \
    app php -d memory_limit=1024M vendor/bin/phpunit "${CONF[@]}" "$@"
