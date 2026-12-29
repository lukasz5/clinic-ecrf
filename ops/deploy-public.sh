#!/bin/sh

set -eu

umask 077

log() {
    printf '[deploy-public] %s\n' "$*"
}

fail() {
    printf '[deploy-public] ERROR: %s\n' "$*" >&2
    exit 1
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

write_state() {
    target="$1"
    value="$2"
    temporary="${target}.tmp"

    printf '%s\n' "$value" > "$temporary"
    mv "$temporary" "$target"
}

compose() {
    docker compose -f "$COMPOSE_FILE" "$@"
}

verify_running_image() {
    reference="$1"
    expected_id="$(docker image inspect --format '{{.Id}}' "$reference")"
    container="$(compose ps -q public)"

    [ -n "$container" ] || return 1
    [ "$(docker inspect --format '{{.Image}}' "$container")" = "$expected_id" ]
}

run_public_smoke() {
    body="$(mktemp)"
    release_body="$(mktemp)"
    contact_body="$(mktemp)"
    studio_body="$(mktemp)"
    sitemap_body="$(mktemp)"
    blog_body="$(mktemp)"
    base="${PUBLIC_URL%/}"

    cleanup_smoke() {
        rm -f "$body" "$release_body" "$contact_body" "$studio_body" "$sitemap_body" "$blog_body"
    }

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        --retry 12 \
        --retry-delay 5 \
        --retry-all-errors \
        "$base/" > "$body"; then
        cleanup_smoke
        return 1
    fi

    if ! grep -Fq 'Clinic eCRF' "$body" \
        || ! grep -Fq 'Dane z badania w jednym, uporządkowanym procesie.' "$body" \
        || grep -Fq 'href="/login"' "$body"; then
        cleanup_smoke
        return 1
    fi

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        "$base/kontakt" > "$contact_body" \
        || ! grep -Fq 'Porozmawiajmy o Twoim badaniu.' "$contact_body"; then
        cleanup_smoke
        return 1
    fi

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        "$base/samouczki/" > "$studio_body" \
        || ! grep -Fq 'Przygotuj badanie krok po kroku.' "$studio_body" \
        || ! grep -Fq 'id="zmiana-i-eksport"' "$studio_body"; then
        cleanup_smoke
        return 1
    fi

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        "$base/studio/maker/" > "$studio_body" \
        || ! grep -Fq 'eCRF Maker' "$studio_body"; then
        cleanup_smoke
        return 1
    fi

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        "$base/studio/reader/" > "$studio_body" \
        || ! grep -Fq 'eCRF Studio Reader' "$studio_body"; then
        cleanup_smoke
        return 1
    fi

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        "$base/sitemap.xml" > "$sitemap_body" \
        || ! grep -Fq '<urlset' "$sitemap_body"; then
        cleanup_smoke
        return 1
    fi

    # The blog is optional: the public source release is built without its content.
    if grep -Fq "<loc>$base/blog</loc>" "$sitemap_body"; then
        newest_article="$(sed -n "s#.*<loc>\($base/blog/[a-z0-9-]*\)</loc>.*#\1#p" "$sitemap_body" | sed -n '1p')"
        if [ -z "$newest_article" ]; then
            cleanup_smoke
            return 1
        fi

        for blog_url in "$base/blog" "$base/blog/feed.xml" "$newest_article"; do
            if ! curl \
                --fail \
                --silent \
                --show-error \
                --location \
                --connect-timeout 5 \
                --max-time 20 \
                "$blog_url" > "$blog_body" \
                || ! grep -Fq "$newest_article" "$blog_body"; then
                cleanup_smoke
                return 1
            fi
        done

        # The rendered future states must have no address of their own.
        if curl \
            --fail \
            --silent \
            --location \
            --connect-timeout 5 \
            --max-time 20 \
            "$base/states/01/sitemap.xml" > "$blog_body"; then
            cleanup_smoke
            return 1
        fi
    fi

    if ! curl \
        --fail \
        --silent \
        --show-error \
        --location \
        --connect-timeout 5 \
        --max-time 20 \
        "$base/release.json" > "$release_body"; then
        cleanup_smoke
        return 1
    fi

    if ! grep -Fq '"release": "'"$RELEASE"'"' "$release_body"; then
        cleanup_smoke
        return 1
    fi

    cleanup_smoke
}

DEPLOY_PATH="${DEPLOY_PATH:-$(pwd)}"
COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.public.yml}"
PUBLIC_URL="${PUBLIC_URL:-https://clinic.strefaankiet.pl}"
PUBLIC_DOMAIN="${PUBLIC_DOMAIN:-clinic.strefaankiet.pl}"
ECRF_EDGE_NETWORK="${ECRF_EDGE_NETWORK:-web}"
ECRF_TRAEFIK_ENTRYPOINT="${ECRF_TRAEFIK_ENTRYPOINT:-websecure}"
ECRF_TRAEFIK_CERT_RESOLVER="${ECRF_TRAEFIK_CERT_RESOLVER:-le}"

: "${PUBLIC_IMAGE:?PUBLIC_IMAGE is required}"
: "${RELEASE:?RELEASE is required}"

EXPECTED_PUBLIC_IMAGE_PREFIX="${EXPECTED_PUBLIC_IMAGE_PREFIX:-${PUBLIC_IMAGE%@sha256:*}}"

case "$DEPLOY_PATH" in
    /*) ;;
    *) fail 'DEPLOY_PATH must be an absolute path.' ;;
esac

case "$DEPLOY_PATH" in
    *[!A-Za-z0-9_./-]*) fail 'DEPLOY_PATH contains unsupported characters.' ;;
esac

case "$PUBLIC_URL" in
    https://*) ;;
    *) fail 'PUBLIC_URL must use HTTPS.' ;;
esac

case "$PUBLIC_URL" in
    *[!A-Za-z0-9.:/_-]*) fail 'PUBLIC_URL contains unsupported characters.' ;;
esac

case "$PUBLIC_DOMAIN" in
    ''|*[!A-Za-z0-9.-]*) fail 'PUBLIC_DOMAIN contains unsupported characters.' ;;
esac

case "$ECRF_EDGE_NETWORK" in
    ''|*[!A-Za-z0-9_.-]*) fail 'ECRF_EDGE_NETWORK contains unsupported characters.' ;;
esac

is_valid_image_ref "$PUBLIC_IMAGE" "$EXPECTED_PUBLIC_IMAGE_PREFIX" \
    || fail "PUBLIC_IMAGE must be an immutable digest under $EXPECTED_PUBLIC_IMAGE_PREFIX."
is_valid_release "$RELEASE" || fail 'RELEASE contains unsupported characters or has an invalid length.'

cd "$DEPLOY_PATH"

[ -f "$COMPOSE_FILE" ] || fail "$COMPOSE_FILE is missing from the deployment bundle."

ECRF_PUBLIC_IMAGE="$PUBLIC_IMAGE"
ECRF_PUBLIC_RELEASE="$RELEASE"
export ECRF_PUBLIC_IMAGE ECRF_PUBLIC_RELEASE PUBLIC_DOMAIN ECRF_EDGE_NETWORK
export ECRF_TRAEFIK_ENTRYPOINT ECRF_TRAEFIK_CERT_RESOLVER

docker compose version >/dev/null
docker network inspect "$ECRF_EDGE_NETWORK" >/dev/null 2>&1 \
    || fail "External edge network does not exist: $ECRF_EDGE_NETWORK"
compose config --quiet

current_image="$(cat .deployed-public-image 2>/dev/null || true)"
current_release="$(cat .deployed-public-release 2>/dev/null || true)"
deployment_started=0

deployment_failure() {
    status="$?"
    trap - EXIT HUP INT TERM

    if [ "$status" -ne 0 ]; then
        log 'Deployment failed; collecting public-site diagnostics.'
        compose ps -a || true
        compose logs --no-color --tail=120 public || true

        if [ "$deployment_started" -eq 1 ]; then
            if is_valid_image_ref "$current_image" "$EXPECTED_PUBLIC_IMAGE_PREFIX" \
                && is_valid_release "$current_release"; then
                log "Restoring previous public release $current_release."
                ECRF_PUBLIC_IMAGE="$current_image"
                ECRF_PUBLIC_RELEASE="$current_release"
                export ECRF_PUBLIC_IMAGE ECRF_PUBLIC_RELEASE
                compose up -d --remove-orphans --wait --wait-timeout 120 public || true
            else
                log 'No previous public release exists; stopping the incomplete first deployment.'
                compose down --remove-orphans || true
            fi
        fi
    fi

    exit "$status"
}

trap deployment_failure EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

log "Pulling immutable public image for release $RELEASE."
docker pull "$PUBLIC_IMAGE"

deployment_started=1
compose up -d --remove-orphans --wait --wait-timeout 120 public

verify_running_image "$PUBLIC_IMAGE" || fail 'Public image verification failed.'
compose exec -T public wget --quiet --spider http://127.0.0.1:8080/healthz \
    || fail 'Internal public healthcheck failed.'

run_public_smoke || fail 'Public HTTPS smoke tests failed.'

if is_valid_image_ref "$current_image" "$EXPECTED_PUBLIC_IMAGE_PREFIX" \
    && is_valid_release "$current_release" \
    && [ "$current_image" != "$PUBLIC_IMAGE" ]; then
    write_state .previous-public-image "$current_image"
    write_state .previous-public-release "$current_release"
fi

write_state .public-image-prefix "$EXPECTED_PUBLIC_IMAGE_PREFIX"
write_state .deployed-public-image "$PUBLIC_IMAGE"
write_state .deployed-public-release "$RELEASE"

rm -f deployment-public-bundle.tgz
trap - EXIT HUP INT TERM

compose ps
log "Public deployment completed for release $RELEASE."
