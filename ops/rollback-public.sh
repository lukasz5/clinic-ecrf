#!/bin/sh

set -eu

umask 077

fail() {
    printf '[rollback-public] ERROR: %s\n' "$*" >&2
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

ROLLBACK_PUBLIC_IMAGE="${ROLLBACK_PUBLIC_IMAGE:-$(cat .previous-public-image 2>/dev/null || true)}"
ROLLBACK_PUBLIC_RELEASE="${ROLLBACK_PUBLIC_RELEASE:-$(cat .previous-public-release 2>/dev/null || true)}"
EXPECTED_PUBLIC_IMAGE_PREFIX="${EXPECTED_PUBLIC_IMAGE_PREFIX:-$(cat .public-image-prefix 2>/dev/null || true)}"

[ -n "$ROLLBACK_PUBLIC_IMAGE" ] || fail 'No previous or explicit public image is available.'
[ -n "$ROLLBACK_PUBLIC_RELEASE" ] || fail 'No previous or explicit public release is available.'
[ -n "$EXPECTED_PUBLIC_IMAGE_PREFIX" ] || fail 'The expected public image prefix is unavailable.'

current_image="$(cat .deployed-public-image 2>/dev/null || true)"
[ "$ROLLBACK_PUBLIC_IMAGE" != "$current_image" ] || fail 'The requested public image is already deployed.'

printf '[rollback-public] Deploying public release %s.\n' "$ROLLBACK_PUBLIC_RELEASE"

PUBLIC_IMAGE="$ROLLBACK_PUBLIC_IMAGE" \
RELEASE="$ROLLBACK_PUBLIC_RELEASE" \
EXPECTED_PUBLIC_IMAGE_PREFIX="$EXPECTED_PUBLIC_IMAGE_PREFIX" \
DEPLOY_PATH="$DEPLOY_PATH" \
exec sh "$DEPLOY_PATH/ops/deploy-public.sh"
