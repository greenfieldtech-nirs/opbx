#!/usr/bin/env bash
#
# Run the PHPUnit suite for a git worktree in a fully isolated, throwaway stack.
#
# Usage: scripts/run-tests-isolated.sh <absolute worktree path> [artisan test args]
#   e.g. scripts/run-tests-isolated.sh /abs/path/to/worktree --filter=GrantableResourceTest
#
# Needs docker (or Podman's docker CLI), openssl and git; the first run builds the
# runner image (minutes) and needs network. Tested on macOS + Podman.
#
# What it does: creates a private network plus a throwaway MySQL 8.4 (database
# opbx_test) and Redis 7 on it, mounts the worktree into a container of the same
# PHP image the compose `app` service uses, and runs
# `php -d memory_limit=1024M artisan test` with the same forced test env as
# run-tests.sh. No host ports are published, the DB/Redis URL and CDR-archive
# host variables are forced empty, and empty files are mounted over the worktree's
# .env and .env.testing so neither is read. The dev stack (its network, database
# container, volumes) is never touched. Containers and the network are removed on
# exit, error or Ctrl-C, as are mount-point files this run created. Exit code =
# the tests' exit code (2 = refused or setup failed).
#
# The runner image opbx-test-runner:<hash> is kept for reuse; old ones can be
# removed with `docker image ls opbx-test-runner` / `docker image rm`.
#
# Only for linked git worktrees. In the main checkout use ./run-tests.sh (refused here).
# Keep the env list below in step with run-tests.sh.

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

for tool in docker openssl git; do
    command -v "$tool" >/dev/null 2>&1 || die "$tool not found in PATH"
done

# Same image definition as the compose `app` service (context ., docker/php/Dockerfile).
# The tag hashes the Dockerfile and the two ini files it bakes in, so a change to any rebuilds.
IMAGE_HASH="$(cat "$WT/docker/php/Dockerfile" "$WT/docker/php/php.ini" "$WT/docker/php/opcache.ini" | git hash-object --stdin | cut -c1-12)" || die "cannot hash the docker/php inputs"
IMAGE="opbx-test-runner:$IMAGE_HASH"

SUFFIX="$$-$(date +%s)-$RANDOM"
NET="opbx-iso-net-$SUFFIX"
MYSQL_C="opbx-iso-mysql-$SUFFIX"
REDIS_C="opbx-iso-redis-$SUFFIX"
TEST_C="opbx-iso-tests-$SUFFIX"
EMPTY_FILE="$(mktemp)" || die "mktemp failed"

# The empty overlay files below make the engine create mount points in the worktree; remember which are ours.
MOUNT_POINTS=()
for f in .env .env.testing; do
    [ -e "$WT/$f" ] || MOUNT_POINTS+=("$WT/$f")
done

# shellcheck disable=SC2329 # invoked via trap
cleanup() {
    docker rm -f -v "$TEST_C" "$MYSQL_C" "$REDIS_C" >/dev/null 2>&1
    docker network rm "$NET" >/dev/null 2>&1
    rm -f "$EMPTY_FILE"
    for f in ${MOUNT_POINTS[@]+"${MOUNT_POINTS[@]}"}; do # the ${+} form: empty array under set -u on bash 3.2
        [ -f "$f" ] && [ ! -s "$f" ] && rm -f "$f"
    done
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Throwaway secrets, exported and passed to docker by name only (a value on the command line shows in ps).
export MYSQL_ROOT_PASSWORD MYSQL_PASSWORD MYSQL_PWD DB_PASSWORD APP_KEY
MYSQL_ROOT_PASSWORD="$(openssl rand -hex 16)" || die "openssl failed"
MYSQL_PASSWORD="$(openssl rand -hex 16)" || die "openssl failed"
MYSQL_PWD="$MYSQL_ROOT_PASSWORD" # for `docker exec` in the wait loop
DB_PASSWORD="$MYSQL_PASSWORD"
APP_KEY="base64:$(openssl rand -base64 32)" || die "openssl failed"

if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
    echo "Building $IMAGE from $WT (docker/php/Dockerfile)..."
    docker build -f "$WT/docker/php/Dockerfile" -t "$IMAGE" "$WT" || die "image build failed"
fi

docker network create "$NET" >/dev/null || die "network create failed"

# Aliases mysql/redis: phpunit.xml.dist forces DB_HOST=mysql; REDIS_HOST=redis is set below.
docker run -d --name "$MYSQL_C" --network "$NET" --network-alias mysql \
    --tmpfs /var/lib/mysql \
    -e MYSQL_ROOT_PASSWORD \
    -e MYSQL_DATABASE=opbx_test \
    -e MYSQL_USER=opbx \
    -e MYSQL_PASSWORD \
    mysql:8.4 >/dev/null || die "mysql start failed"
docker run -d --name "$REDIS_C" --network "$NET" --network-alias redis \
    --tmpfs /data \
    redis:7-alpine >/dev/null || die "redis start failed"

echo "Waiting for MySQL (max 90 s)..."
ready=0
for _ in $(seq 1 45); do
    # TCP (-h 127.0.0.1) only answers on the final server, not the init-time temp server.
    if docker exec -e MYSQL_PWD "$MYSQL_C" mysqladmin ping -h 127.0.0.1 -uroot --silent >/dev/null 2>&1; then
        ready=1
        break
    fi
    sleep 2
done
if [ "$ready" -ne 1 ]; then
    docker logs --tail 30 "$MYSQL_C" >&2
    die "MySQL not healthy after 90 s"
fi

# Forced test env: same list as run-tests.sh. DB_HOST/REDIS_HOST point at the throwaway containers.
# The URL and CDR-archive host/credential variables are forced empty so no env file can redirect a connection.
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
    -e DB_URL=
    -e REDIS_URL=
    -e DB_CDR_ARCHIVE_HOST=
    -e DB_CDR_ARCHIVE_PORT=
    -e DB_CDR_ARCHIVE_USERNAME=
    -e DB_CDR_ARCHIVE_PASSWORD=
    -e APP_KEY
    -e HOME=/tmp
)
# Empty files over .env and .env.testing: the container never reads either, and Laravel does not warn about a missing .env.
# label=disable: SELinux would otherwise deny the bind mounts (no-op elsewhere).
RUN_ARGS=(--init --network "$NET" --security-opt label=disable
    -v "$WT:$WORKDIR_IN_CONTAINER"
    -v "$EMPTY_FILE:$WORKDIR_IN_CONTAINER/.env:ro"
    -v "$EMPTY_FILE:$WORKDIR_IN_CONTAINER/.env.testing:ro"
    -w "$WORKDIR_IN_CONTAINER" --entrypoint "")
# Rootless Podman maps container root to the host user; elsewhere run as the host user so files stay owned by it.
ENGINE_INFO="$(docker version 2>/dev/null)"
if ! grep -qi podman <<<"$ENGINE_INFO"; then
    RUN_ARGS+=(--user "$(id -u):$(id -g)")
fi

if [ ! -d "$WT/vendor" ] || [ "$WT/composer.lock" -nt "$WT/vendor/composer/installed.json" ]; then
    echo "vendor/ missing or older than composer.lock in $WT; running composer install..."
    docker run --rm --name "$TEST_C" "${RUN_ARGS[@]}" "${ENV_ARGS[@]}" "$IMAGE" \
        composer install --no-interaction --no-progress --prefer-dist || die "composer install failed"
fi

# OPBX_RUNNER=phpunit runs vendor/bin/phpunit directly (a custom -c config without artisan test's
# prepended --configuration, which makes PHPUnit warn); default is artisan test.
if [ "${OPBX_RUNNER:-artisan}" = phpunit ]; then
    RUNNER=(vendor/bin/phpunit)
else
    RUNNER=(artisan test)
fi
docker run --rm --name "$TEST_C" "${RUN_ARGS[@]}" "${ENV_ARGS[@]}" "$IMAGE" \
    php -d memory_limit=1024M "${RUNNER[@]}" "$@"
rc=$?
exit "$rc"
