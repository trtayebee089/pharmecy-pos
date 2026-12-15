#!/usr/bin/env bash
# Deploys Pharnix (API + POS) to shared hosting over SSH. Run from the repository root:
#
#   DEPLOY_HOST=hive-hosting \
#   API_DOCROOT='~/domains/hivelabsbd.com/public_html/pharnix-api' \
#   POS_DOCROOT='~/domains/hivelabsbd.com/public_html/pharnix' \
#   bash deploy/shared-hosting/deploy.sh
#
# DEPLOY_HOST is an alias in ~/.ssh/config. Optional: REMOTE_BASE (default ~/pharnix),
# PHP_BIN (default php; e.g. /opt/alt/php83/usr/bin/php), API_URL, KEEP_RELEASES (default 3),
# DRY_RUN=<file.tgz> (build the release into that file and stop; nothing is uploaded).
# Deploys the committed HEAD only. Server layout:
#   ~/pharnix/releases/<time>/{api,pos}   ~/pharnix/shared/{.env,storage}   ~/pharnix/current -> release
# The docroots become links to current/api/public and current/pos; whatever was there before
# is moved aside (<docroot>.before-pharnix-<time>), never deleted.
set -euo pipefail

: "${DEPLOY_HOST:?set DEPLOY_HOST to the ssh alias of the hosting account}"
: "${API_DOCROOT:?set API_DOCROOT to the pharnix-api subdomain folder}"
: "${POS_DOCROOT:?set POS_DOCROOT to the pharnix subdomain folder}"
REMOTE_BASE="${REMOTE_BASE:-~/pharnix}"
PHP_BIN="${PHP_BIN:-php}"
API_URL="${API_URL:-https://pharnix-api.hivelabsbd.com}"
KEEP_RELEASES="${KEEP_RELEASES:-3}"

ROOT="$(git rev-parse --show-toplevel)"
STAMP="$(date +%Y%m%d%H%M%S)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

if [ -n "$(git -C "$ROOT" status --porcelain -- api pos deploy)" ]; then
  echo "Uncommitted changes in api/, pos/ or deploy/: commit first (only HEAD is deployed)." >&2
  exit 1
fi

echo "==> API: export $(git -C "$ROOT" rev-parse --short HEAD) and install production libraries"
git -C "$ROOT" archive HEAD api | tar -x -C "$WORK"
(cd "$WORK/api" && composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --quiet)
rm -rf "$WORK/api/storage" "$WORK/api/tests" "$WORK/api/public/storage"
git -C "$ROOT" show HEAD:deploy/shared-hosting/env.production.example > "$WORK/api/.env.production.example"

echo "==> POS: build for $API_URL"
(cd "$ROOT/pos" && NUXT_PUBLIC_API_BASE="$API_URL/api/pos/v1" NUXT_PUBLIC_USE_MOCKS=false \
  npx nuxi generate >/dev/null)
mkdir -p "$WORK/pos"
cp -r "$ROOT/pos/.output/public/." "$WORK/pos/"
git -C "$ROOT" show HEAD:deploy/shared-hosting/pos.htaccess > "$WORK/pos/.htaccess"

# From the commit, not the working folder: always Unix line endings.
git -C "$ROOT" show HEAD:deploy/shared-hosting/install-release.sh > "$WORK/install-release.sh"
tar -czf "$WORK/release.tgz" -C "$WORK" api pos install-release.sh
if [ -n "${DRY_RUN:-}" ]; then
  cp "$WORK/release.tgz" "$DRY_RUN"
  echo "DRY_RUN: release written to $DRY_RUN (nothing uploaded)"
  exit 0
fi

echo "==> Upload release $STAMP"
ssh "$DEPLOY_HOST" "mkdir -p $REMOTE_BASE/releases/$STAMP $REMOTE_BASE/shared"
scp -q "$WORK/release.tgz" "$DEPLOY_HOST:$REMOTE_BASE/releases/$STAMP/release.tgz"

echo "==> Install on the server"
ssh "$DEPLOY_HOST" "cd $REMOTE_BASE/releases/$STAMP && tar -xzf release.tgz && rm release.tgz && bash install-release.sh '$REMOTE_BASE' '$STAMP' '$PHP_BIN' '$API_DOCROOT' '$POS_DOCROOT' '$KEEP_RELEASES'"

echo "==> Check"
curl -fsS -o /dev/null -w "API /up: %{http_code}\n" "$API_URL/up" || echo "API /up did not answer yet (DNS or SSL may still be pending)."
