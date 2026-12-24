#!/bin/sh

set -eu

umask 077

fail() {
    printf '[rollback] ERROR: %s\n' "$*" >&2
    exit 1
}

DEPLOY_PATH="${DEPLOY_PATH:-$(pwd)}"

case "$DEPLOY_PATH" in
    /*) ;;
    *) fail 'DEPLOY_PATH must be an absolute path.' ;;
esac

case "$DEPLOY_PATH" in
    *[!A-Za-z0-9_./-]*) fail 'DEPLOY_PATH contains unsupported characters.' ;;
esac

cd "$DEPLOY_PATH"

ROLLBACK_APP_IMAGE="${ROLLBACK_APP_IMAGE:-$(cat .previous-app-image 2>/dev/null || true)}"
ROLLBACK_WEB_IMAGE="${ROLLBACK_WEB_IMAGE:-$(cat .previous-web-image 2>/dev/null || true)}"
ROLLBACK_RELEASE="${ROLLBACK_RELEASE:-$(cat .previous-release 2>/dev/null || true)}"

[ -n "$ROLLBACK_APP_IMAGE" ] || fail 'No previous or explicit app image is available.'
[ -n "$ROLLBACK_WEB_IMAGE" ] || fail 'No previous or explicit web image is available.'
[ -n "$ROLLBACK_RELEASE" ] || fail 'No previous or explicit release identifier is available.'

EXPECTED_APP_IMAGE_PREFIX="${EXPECTED_APP_IMAGE_PREFIX:-$(cat .app-image-prefix 2>/dev/null || true)}"
EXPECTED_WEB_IMAGE_PREFIX="${EXPECTED_WEB_IMAGE_PREFIX:-$(cat .web-image-prefix 2>/dev/null || true)}"

[ -n "$EXPECTED_APP_IMAGE_PREFIX" ] || fail 'The expected app image prefix is unavailable.'
[ -n "$EXPECTED_WEB_IMAGE_PREFIX" ] || fail 'The expected web image prefix is unavailable.'

current_app="$(cat .deployed-app-image 2>/dev/null || true)"
current_web="$(cat .deployed-web-image 2>/dev/null || true)"

if [ "$ROLLBACK_APP_IMAGE" = "$current_app" ] && [ "$ROLLBACK_WEB_IMAGE" = "$current_web" ]; then
    fail 'The requested image pair is already deployed.'
fi

printf '[rollback] Deploying controlled release %s without schema rollback.\n' "$ROLLBACK_RELEASE"

APP_IMAGE="$ROLLBACK_APP_IMAGE" \
WEB_IMAGE="$ROLLBACK_WEB_IMAGE" \
RELEASE="$ROLLBACK_RELEASE" \
EXPECTED_APP_IMAGE_PREFIX="$EXPECTED_APP_IMAGE_PREFIX" \
EXPECTED_WEB_IMAGE_PREFIX="$EXPECTED_WEB_IMAGE_PREFIX" \
RUN_MIGRATIONS=false \
DEPLOY_PATH="$DEPLOY_PATH" \
exec sh "$DEPLOY_PATH/ops/deploy.sh"
