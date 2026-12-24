#!/bin/sh

set -eu

umask 077

log() {
    printf '[deploy] %s\n' "$*"
}

fail() {
    printf '[deploy] ERROR: %s\n' "$*" >&2
    exit 1
}

read_env_value() {
    key="$1"
    sed -n "s/^${key}=//p" "$APP_ENV_FILE" \
        | tail -n 1 \
        | tr -d '\r' \
        | sed 's/^"//; s/"$//'
}

is_valid_image_ref() {
    candidate="$1"
    prefix="$2"

    case "$candidate" in
        "$prefix"@sha256:*) ;;
        *) return 1 ;;
    esac

    digest="${candidate#"$prefix"@sha256:}"
    [ "${#digest}" -eq 64 ] || return 1

    case "$digest" in
        *[!0-9a-f]*) return 1 ;;
    esac
}

is_valid_release() {
    candidate="$1"

    [ "${#candidate}" -ge 7 ] || return 1
    [ "${#candidate}" -le 80 ] || return 1

    case "$candidate" in
        *[!A-Za-z0-9._-]*) return 1 ;;
    esac
}

is_valid_replica_count() {
    candidate="$1"

    case "$candidate" in
        ''|*[!0-9]*) return 1 ;;
    esac

    [ "$candidate" -ge 2 ] && [ "$candidate" -le 20 ]
}

compose() {
    docker compose --env-file "$APP_ENV_FILE" -f "$COMPOSE_FILE" "$@"
}

write_state() {
    target="$1"
    value="$2"
    temporary="${target}.tmp"

    printf '%s\n' "$value" > "$temporary"
    mv "$temporary" "$target"
}

verify_running_image() {
    service="$1"
    reference="$2"
    expected_id="$(docker image inspect --format '{{.Id}}' "$reference")"
    containers="$(compose ps -q "$service")"

    [ -n "$containers" ] || return 1

    for container in $containers; do
        running_id="$(docker inspect --format '{{.Image}}' "$container")"
        if [ "$running_id" != "$expected_id" ]; then
            log "$service container $container does not use the requested digest."
            return 1
        fi
    done
}

show_diagnostics() {
    compose ps -a || true
    compose logs --no-color --tail=160 app web worker scheduler release-gate || true
}

run_internal_smoke() {
    index=1

    while [ "$index" -le "$web_replicas" ]; do
        compose exec -T --index "$index" web sh -ec \
            'wget --quiet --spider --header="Host: $CLINIC_DOMAIN" http://127.0.0.1/api/operations/live'
        index=$((index + 1))
    done

    log 'Internal liveness checks passed for every web replica.'
}

run_public_smoke() {
    case "$SMOKE_BASE_URL" in
        https://*) ;;
        *) fail 'SMOKE_BASE_URL must use HTTPS.' ;;
    esac

    base="${SMOKE_BASE_URL%/}"
    live_body="$(mktemp)"
    home_body="$(mktemp)"

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        --retry 8 \
        --retry-delay 3 \
        --retry-all-errors \
        "$base/api/operations/live" > "$live_body"; then
        rm -f "$live_body" "$home_body"
        return 1
    fi

    if ! grep -Fq '"status":"ok"' "$live_body"; then
        log 'Public liveness response did not contain status=ok.'
        rm -f "$live_body" "$home_body"
        return 1
    fi

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        --retry 8 \
        --retry-delay 3 \
        --retry-all-errors \
        "$base/" > "$home_body"; then
        rm -f "$live_body" "$home_body"
        return 1
    fi

    if ! grep -Fq 'Clinic eCRF' "$home_body"; then
        log 'Public landing page did not contain the Clinic eCRF marker.'
        rm -f "$live_body" "$home_body"
        return 1
    fi

    rm -f "$live_body" "$home_body"
    log 'Public HTTPS smoke tests passed.'
}

DEPLOY_PATH="${DEPLOY_PATH:-$(pwd)}"
APP_ENV_FILE="${APP_ENV_FILE:-.env.production}"
COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.production.yml}"
SMOKE_BASE_URL="${SMOKE_BASE_URL:-https://clinic.strefaankiet.pl}"
RUN_MIGRATIONS="${RUN_MIGRATIONS:-true}"

case "$DEPLOY_PATH" in
    /*) ;;
    *) fail 'DEPLOY_PATH must be an absolute path.' ;;
esac

case "$DEPLOY_PATH" in
    *[!A-Za-z0-9_./-]*) fail 'DEPLOY_PATH contains unsupported characters.' ;;
esac

case "$RUN_MIGRATIONS" in
    true|false) ;;
    *) fail 'RUN_MIGRATIONS must be true or false.' ;;
esac

cd "$DEPLOY_PATH"

[ -f "$APP_ENV_FILE" ] || fail "$APP_ENV_FILE does not exist on the deployment host."
[ -f "$COMPOSE_FILE" ] || fail "$COMPOSE_FILE is missing from the deployment bundle."

env_mode="$(stat -c '%a' "$APP_ENV_FILE" 2>/dev/null || true)"
case "$env_mode" in
    400|600) ;;
    *) fail "$APP_ENV_FILE must have mode 600 or 400 (current: ${env_mode:-unknown})." ;;
esac

: "${APP_IMAGE:?APP_IMAGE is required}"
: "${WEB_IMAGE:?WEB_IMAGE is required}"
: "${RELEASE:?RELEASE is required}"

EXPECTED_APP_IMAGE_PREFIX="${EXPECTED_APP_IMAGE_PREFIX:-${APP_IMAGE%@sha256:*}}"
EXPECTED_WEB_IMAGE_PREFIX="${EXPECTED_WEB_IMAGE_PREFIX:-${WEB_IMAGE%@sha256:*}}"

is_valid_image_ref "$APP_IMAGE" "$EXPECTED_APP_IMAGE_PREFIX" \
    || fail "APP_IMAGE must be an immutable digest under $EXPECTED_APP_IMAGE_PREFIX."
is_valid_image_ref "$WEB_IMAGE" "$EXPECTED_WEB_IMAGE_PREFIX" \
    || fail "WEB_IMAGE must be an immutable digest under $EXPECTED_WEB_IMAGE_PREFIX."
is_valid_release "$RELEASE" || fail 'RELEASE contains unsupported characters or has an invalid length.'

case "$SMOKE_BASE_URL" in
    https://*) ;;
    *) fail 'SMOKE_BASE_URL must use HTTPS.' ;;
esac

case "$SMOKE_BASE_URL" in
    *[!A-Za-z0-9.:/_-]*) fail 'SMOKE_BASE_URL contains unsupported characters.' ;;
esac

ECRF_APP_IMAGE="$APP_IMAGE"
ECRF_WEB_IMAGE="$WEB_IMAGE"
ECRF_RELEASE="$RELEASE"
export ECRF_APP_IMAGE ECRF_WEB_IMAGE ECRF_RELEASE APP_ENV_FILE

docker compose version >/dev/null
compose config --quiet

app_replicas="$(read_env_value ECRF_APP_REPLICAS)"
web_replicas="$(read_env_value ECRF_WEB_REPLICAS)"
worker_replicas="$(read_env_value ECRF_WORKER_REPLICAS)"
scheduler_replicas="$(read_env_value ECRF_SCHEDULER_REPLICAS)"

app_replicas="${app_replicas:-2}"
web_replicas="${web_replicas:-2}"
worker_replicas="${worker_replicas:-2}"
scheduler_replicas="${scheduler_replicas:-2}"

for replicas in "$app_replicas" "$web_replicas" "$worker_replicas" "$scheduler_replicas"; do
    is_valid_replica_count "$replicas" || fail 'Every production replica count must be between 2 and 20.'
done

edge_network="$(read_env_value ECRF_EDGE_NETWORK)"
storage_volume="$(read_env_value ECRF_STORAGE_VOLUME)"
backup_volume="$(read_env_value ECRF_BACKUP_VOLUME)"

for resource in "$edge_network" "$storage_volume" "$backup_volume"; do
    case "$resource" in
        ''|*[!A-Za-z0-9_.-]*) fail 'External Docker resource names must be explicit and use safe characters.' ;;
    esac
done

docker network inspect "$edge_network" >/dev/null 2>&1 \
    || fail "External edge network does not exist: $edge_network"
docker volume inspect "$storage_volume" >/dev/null 2>&1 \
    || fail "External storage volume does not exist: $storage_volume"
docker volume inspect "$backup_volume" >/dev/null 2>&1 \
    || fail "External backup volume does not exist: $backup_volume"

previous_app_running=0
maintenance_enabled=0
migration_started=0
runtime_switched=0

if [ -n "$(compose ps --status running -q app 2>/dev/null || true)" ]; then
    previous_app_running=1
fi

deployment_failure() {
    status="$?"
    trap - EXIT HUP INT TERM

    if [ "$status" -ne 0 ]; then
        log 'Deployment failed; collecting diagnostics.'
        show_diagnostics

        if [ "$maintenance_enabled" -eq 1 ]; then
            if [ "$migration_started" -eq 0 ] && [ "$runtime_switched" -eq 0 ] && [ "$previous_app_running" -eq 1 ]; then
                log 'Failure happened before schema/runtime change; restoring previous workers and traffic.'
                compose start worker scheduler >/dev/null 2>&1 || true
                compose exec -T app php artisan up >/dev/null 2>&1 || true
            else
                log 'Schema or runtime may have changed; retaining maintenance mode for controlled operator review.'
                compose exec -T app php artisan down --retry=60 --refresh=15 >/dev/null 2>&1 || true
            fi
        fi
    fi

    exit "$status"
}

trap deployment_failure EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

log "Pulling immutable images for release $RELEASE"
docker pull "$APP_IMAGE"
docker pull "$WEB_IMAGE"

if [ "$previous_app_running" -eq 1 ]; then
    log 'Creating an encrypted operational backup before maintenance and migrations.'
    compose exec -T app php artisan clinic:backup --no-interaction

    log 'Enabling shared maintenance mode and pausing background roles.'
    compose exec -T app php artisan down --retry=60 --refresh=15
    maintenance_enabled=1
    compose stop worker scheduler
else
    log 'No running app service was detected; the release gate must prove current off-site backup and DR evidence.'
fi

if [ "$RUN_MIGRATIONS" = "true" ]; then
    log 'Running the isolated forward migration job.'
    migration_started=1
    compose run --rm --no-deps app php artisan migrate --isolated --force --no-interaction
else
    log 'Schema migration is disabled for this controlled image rollback.'
fi

runtime_switched=1
log 'Starting app, worker and scheduler outside public traffic.'
compose up \
    -d \
    --no-deps \
    --remove-orphans \
    --wait \
    --wait-timeout 240 \
    --scale app="$app_replicas" \
    --scale worker="$worker_replicas" \
    --scale scheduler="$scheduler_replicas" \
    app worker scheduler

index=1
while [ "$index" -le "$app_replicas" ]; do
    compose exec -T --index "$index" app php artisan optimize
    index=$((index + 1))
done

verify_running_image app "$APP_IMAGE" || fail 'App image verification failed.'
verify_running_image worker "$APP_IMAGE" || fail 'Worker image verification failed.'
verify_running_image scheduler "$APP_IMAGE" || fail 'Scheduler image verification failed.'

if [ "$maintenance_enabled" -eq 0 ]; then
    log 'Holding the new runtime in maintenance until gate and smoke tests pass.'
    compose exec -T app php artisan down --retry=60 --refresh=15
    maintenance_enabled=1
fi

log 'Running the fail-closed production release gate.'
compose rm -f release-gate >/dev/null 2>&1 || true
compose up \
    --no-deps \
    --force-recreate \
    --abort-on-container-exit \
    --exit-code-from release-gate \
    release-gate

log 'Starting web replicas only after the release gate passed.'
compose up \
    -d \
    --no-deps \
    --wait \
    --wait-timeout 180 \
    --scale web="$web_replicas" \
    web

verify_running_image web "$WEB_IMAGE" || fail 'Web image verification failed.'
run_internal_smoke

compose exec -T app php artisan up

if ! run_public_smoke; then
    fail 'Public HTTPS smoke tests failed.'
fi

maintenance_enabled=0

current_app="$(cat .deployed-app-image 2>/dev/null || true)"
current_web="$(cat .deployed-web-image 2>/dev/null || true)"
current_release="$(cat .deployed-release 2>/dev/null || true)"

if is_valid_image_ref "$current_app" "$EXPECTED_APP_IMAGE_PREFIX" \
    && is_valid_image_ref "$current_web" "$EXPECTED_WEB_IMAGE_PREFIX" \
    && is_valid_release "$current_release" \
    && { [ "$current_app" != "$APP_IMAGE" ] || [ "$current_web" != "$WEB_IMAGE" ]; }; then
    write_state .previous-app-image "$current_app"
    write_state .previous-web-image "$current_web"
    write_state .previous-release "$current_release"
fi

write_state .app-image-prefix "$EXPECTED_APP_IMAGE_PREFIX"
write_state .web-image-prefix "$EXPECTED_WEB_IMAGE_PREFIX"
write_state .deployed-app-image "$APP_IMAGE"
write_state .deployed-web-image "$WEB_IMAGE"
write_state .deployed-release "$RELEASE"

rm -f deployment-bundle.tgz
trap - EXIT HUP INT TERM

compose ps
log "Deployment completed for release $RELEASE"
