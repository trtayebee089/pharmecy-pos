#!/usr/bin/env bash
# Runs ON THE SERVER inside ~/pharnix/releases/<time>/ (deploy.sh calls it after unpacking).
# Args: base stamp php api_docroot pos_docroot keep_releases
set -euo pipefail
BASE="${1/#\~/$HOME}"; STAMP="$2"; PHP="$3"; API_DOCROOT="${4/#\~/$HOME}"; POS_DOCROOT="${5/#\~/$HOME}"; KEEP="$6"
REL="$BASE/releases/$STAMP"

"$PHP" -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' \
  || { echo "PHP 8.3+ needed on the command line; set PHP_BIN (found $("$PHP" -r 'echo PHP_VERSION;'))." >&2; exit 1; }

# Shared between releases: settings and uploaded files.
mkdir -p "$BASE/shared/storage"/{app/public,framework/{cache/data,sessions,views},logs}
ln -sfn "$BASE/shared/storage" "$REL/api/storage"
if [ ! -f "$BASE/shared/.env" ]; then
  cp "$REL/api/.env.production.example" "$BASE/shared/.env"
  chmod 600 "$BASE/shared/.env"
  # The app key is generated here on the server and written straight into the shared file.
  KEY="$(cd "$REL/api" && "$PHP" artisan key:generate --show --no-ansi)"
  sed -i "s|^APP_KEY=.*|APP_KEY=$KEY|" "$BASE/shared/.env"
  echo
  echo "FIRST DEPLOY: replace every <account> and CHANGE_ME in $BASE/shared/.env (database names,"
  echo "user, password), then run the same deploy command again. Nothing is live yet."
  exit 0
fi
ln -sfn "$BASE/shared/.env" "$REL/api/.env"
if grep -vE '^[[:space:]]*#' "$BASE/shared/.env" | grep -qE '<account>|CHANGE_ME'; then
  echo "$BASE/shared/.env still has <account> or CHANGE_ME values: fill them in, then deploy again. Nothing changed." >&2
  exit 1
fi

cd "$REL/api"
"$PHP" artisan package:discover --ansi >/dev/null
"$PHP" artisan migrate --database=central --path=database/migrations/central --force
"$PHP" artisan tenants:migrate
"$PHP" artisan storage:link --force >/dev/null 2>&1 || true
"$PHP" artisan optimize:clear >/dev/null

# Go live: point current and the docroots at this release (old docroot content is moved aside).
ln -sfn "$REL" "$BASE/current"
for pair in "$API_DOCROOT:$BASE/current/api/public" "$POS_DOCROOT:$BASE/current/pos"; do
  DOCROOT="${pair%%:*}"; TARGET="${pair#*:}"
  if [ -e "$DOCROOT" ] && [ ! -L "$DOCROOT" ]; then
    mv "$DOCROOT" "$DOCROOT.before-pharnix-$STAMP"
    echo "Moved the old $DOCROOT aside to $DOCROOT.before-pharnix-$STAMP"
  fi
  mkdir -p "$(dirname "$DOCROOT")"
  ln -sfn "$TARGET" "$DOCROOT"
done

# Keep the newest releases only.
ls -1dt "$BASE"/releases/*/ | tail -n +"$((KEEP + 1))" | xargs -r rm -rf
echo "Live: release $STAMP"
