#!/usr/bin/env bash
#
# Run the PHPUnit suite for a git worktree in a fully isolated, throwaway stack.
#
# Usage: scripts/run-tests-isolated.sh <absolute worktree path> [artisan test args]
#   e.g. scripts/run-tests-isolated.sh /abs/path/to/worktree --filter=GrantableResourceTest
#
# What it does: creates a private network plus a throwaway MySQL 8.4 (database
# opbx_test) and Redis 7 on it, mounts the worktree into a container of the same
# PHP image the compose `app` service uses, and runs
# `php -d memory_limit=1024M artisan test` with the same forced test env as
# run-tests.sh. No host ports are published, no dotenv file is read, and the
# dev stack (its network, database container, volumes) is never touched.
# Everything is removed on exit, error or Ctrl-C. Exit code = the tests' exit code.
#
# Only for linked git worktrees. In the main checkout use ./run-tests.sh (refused here).

set -u -o pipefail

WORKDIR_IN_CONTAINER="/var/www/html" # compose `app` service: volumes ./:/var/www/html, WORKDIR in docker/php/Dockerfile

die() { echo "ERROR: $*" >&2; exit 2; }

[ "$#" -ge 1 ] || die "usage: $0 <absolute worktree path> [artisan test args]"
WT_IN="$1"
shift
case "$WT_IN" in
    /*) ;;
    *) die "worktree path must be absolute: $WT_IN" ;;
esac
case "$WT_IN" in
    *:* | *,*) die "worktree path must not contain ':' or ','" ;;
esac
[ -d "$WT_IN" ] || die "not a directory: $WT_IN"
[ -f "$WT_IN/artisan" ] || die "no artisan file in $WT_IN (not a Laravel checkout)"
WT="$(cd "$WT_IN" && pwd -P)"
# Only a linked worktree: in the main checkout git-dir and git-common-dir are the same.
GIT_DIR_ABS="$(cd "$WT" && cd "$(git rev-parse --git-dir 2>/dev/null)" 2>/dev/null && pwd -P)" || die "not a git checkout: $WT"
GIT_COMMON_ABS="$(cd "$WT" && cd "$(git rev-parse --git-common-dir 2>/dev/null)" 2>/dev/null && pwd -P)" || die "not a git checkout: $WT"
[ "$GIT_DIR_ABS" != "$GIT_COMMON_ABS" ] || die "use ./run-tests.sh in the main checkout"

# Same image definition as the compose `app` service (context ., docker/php/Dockerfile).
# Tag carries the Dockerfile hash, so a changed Dockerfile triggers a rebuild.
DOCKERFILE_HASH="$(shasum -a 256 "$WT/docker/php/Dockerfile" | cut -c1-12)" || die "cannot hash docker/php/Dockerfile"
IMAGE="opbx-test-runner:$DOCKERFILE_HASH"

SUFFIX="$$-$(date +%s)-$RANDOM"
NET="opbx-iso-net-$SUFFIX"
MYSQL_C="opbx-iso-mysql-$SUFFIX"
REDIS_C="opbx-iso-redis-$SUFFIX"
TEST_C="opbx-iso-tests-$SUFFIX"
EMPTY_ENV="$(mktemp)" || die "mktemp failed"

# shellcheck disable=SC2329 # invoked via trap
cleanup() {
    docker rm -f -v "$TEST_C" "$MYSQL_C" "$REDIS_C" >/dev/null 2>&1
    docker network rm "$NET" >/dev/null 2>&1
    rm -f "$EMPTY_ENV"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Throwaway secrets, passed by name only (never on a command line).
export DB_ROOT_PASSWORD DB_PASSWORD APP_KEY
DB_ROOT_PASSWORD="$(openssl rand -hex 16)"
DB_PASSWORD="$(openssl rand -hex 16)"
APP_KEY="base64:$(openssl rand -base64 32)"

if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
    echo "Building $IMAGE from $WT (docker/php/Dockerfile)..."
    docker build -f "$WT/docker/php/Dockerfile" -t "$IMAGE" "$WT" || die "image build failed"
fi

docker network create "$NET" >/dev/null || die "network create failed"

# Aliases mysql/redis: phpunit.xml.dist forces DB_HOST=mysql and the Redis host name.
docker run -d --name "$MYSQL_C" --network "$NET" --network-alias mysql \
    --tmpfs /var/lib/mysql \
    -e MYSQL_ROOT_PASSWORD="$DB_ROOT_PASSWORD" \
    -e MYSQL_DATABASE=opbx_test \
    -e MYSQL_USER=opbx \
    -e MYSQL_PASSWORD="$DB_PASSWORD" \
    mysql:8.4 >/dev/null || die "mysql start failed"
docker run -d --name "$REDIS_C" --network "$NET" --network-alias redis \
    --tmpfs /data \
    redis:7-alpine >/dev/null || die "redis start failed"

echo "Waiting for MySQL (max 90 s)..."
ready=0
for _ in $(seq 1 45); do
    # TCP (-h 127.0.0.1) only answers on the final server, not the init-time temp server.
    if docker exec -e MYSQL_PWD="$DB_ROOT_PASSWORD" "$MYSQL_C" mysqladmin ping -h 127.0.0.1 -uroot --silent >/dev/null 2>&1; then
        ready=1
        break
    fi
    sleep 2
done
[ "$ready" -eq 1 ] || die "MySQL not healthy after 90 s"

# Forced test env: same list as run-tests.sh. DB_HOST/REDIS_HOST point at the throwaway containers.
ENV_ARGS=(
    -e APP_ENV=testing
    -e DB_CONNECTION=mysql
    -e DB_HOST=mysql
    -e DB_PORT=3306
    -e DB_DATABASE=opbx_test
    -e DB_CDR_ARCHIVE_DATABASE=opbx_test
    -e DB_USERNAME=opbx
    -e DB_PASSWORD
    -e CACHE_STORE=array
    -e QUEUE_CONNECTION=sync
    -e SESSION_DRIVER=array
    -e BROADCAST_CONNECTION=null
    -e REDIS_DB=15
    -e REDIS_CACHE_DB=14
    -e REDIS_PREFIX=opbx-test-
    -e PULSE_ENABLED=false
    -e TELESCOPE_ENABLED=false
    -e NIGHTWATCH_ENABLED=false
    -e REDIS_HOST=redis
    -e APP_KEY
    -e HOME=/tmp
)
# An empty file over .env: the container never sees a real .env, and Laravel does not warn about a missing one.
RUN_ARGS=(--network "$NET" -v "$WT:$WORKDIR_IN_CONTAINER" -v "$EMPTY_ENV:$WORKDIR_IN_CONTAINER/.env:ro" -w "$WORKDIR_IN_CONTAINER" --entrypoint "")

if [ ! -d "$WT/vendor" ]; then
    echo "No vendor/ in $WT; running composer install..."
    docker run --rm --name "$TEST_C" "${RUN_ARGS[@]}" "${ENV_ARGS[@]}" "$IMAGE" \
        composer install --no-interaction --no-progress --prefer-dist || die "composer install failed"
fi

docker run --rm --name "$TEST_C" "${RUN_ARGS[@]}" "${ENV_ARGS[@]}" "$IMAGE" \
    php -d memory_limit=1024M artisan test "$@"
rc=$?
exit "$rc"
