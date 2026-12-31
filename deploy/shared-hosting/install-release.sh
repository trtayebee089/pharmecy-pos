#!/usr/bin/env bash
# Runs ON THE SERVER inside ~/pharnix/releases/<time>/ (deploy.sh calls it after unpacking).
# Args: base stamp php api_docroot pos_docroot keep_releases
set -euo pipefail
BASE="${1/#\~/$HOME}"; STAMP="$2"; PHP="$3"; API_DOCROOT="${4/#\~/$HOME}"; POS_DOCROOT="${5/#\~/$HOME}"; KEEP="$6"
REL="$BASE/releases/$STAMP"

# The PHP the libraries were installed for (composer's own platform check).
if ! "$PHP" -r 'require $argv[1];' "$REL/api/vendor/composer/platform_check.php" >/dev/null 2>&1; then
  echo "This PHP ($("$PHP" -r 'echo PHP_VERSION;')) is too old for the release:" >&2
  "$PHP" -r 'require $argv[1];' "$REL/api/vendor/composer/platform_check.php" 2>&1 | head -3 >&2
  echo "Set PHP_BIN to a newer one (e.g. /opt/alt/php84/usr/bin/php) and set the same version for both subdomains in the panel." >&2
  exit 1
fi

# Shared between releases: settings and uploaded files.
mkdir -p "$BASE/shared/storage"/{app/public,framework/{cache/data,sessions,views},logs}
ln -sfn "$BASE/shared/storage" "$REL/api/storage"
FIRST=""
if [ ! -f "$BASE/shared/.env" ]; then
  cp "$REL/api/.env.production.example" "$BASE/shared/.env"
  chmod 600 "$BASE/shared/.env"
  FIRST=1
fi
# The app key is generated here on the server, written straight into the shared file, never shown.
if ! grep -qE '^APP_KEY=base64:.+' "$BASE/shared/.env"; then
  KEY="$(cd "$REL/api" && "$PHP" artisan key:generate --show --no-ansi)" || { echo "Could not generate the app key." >&2; exit 1; }
  case "$KEY" in base64:*) ;; *) echo "Could not generate the app key." >&2; exit 1 ;; esac
  sed -i "s|^APP_KEY=.*|APP_KEY=$KEY|" "$BASE/shared/.env"
fi
if [ -n "$FIRST" ]; then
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

# Web PHP for this app only: with a CloudLinux alt-PHP binary (/opt/alt/php84/...), give the API folder
# the same version via its own .htaccess, so the rest of the site keeps whatever version it has.
ALT="$(printf %s "$PHP" | sed -n 's|^/opt/alt/php\([0-9][0-9]\)/.*|\1|p')"
if [ -n "$ALT" ]; then
  HT="$REL/api/public/.htaccess"
  { printf '# PHP %s for this app only (set by install-release.sh)\nAddHandler application/x-httpd-alt-php%s___lsphp .php\n\n' "${ALT:0:1}.${ALT:1}" "$ALT"; cat "$HT"; } > "$HT.new" && mv "$HT.new" "$HT"
fi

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
