#!/bin/bash
# Server-side deploy for 45s. Runs ON the wkapp.com server (account wkappc5),
# from the clone at ~/repos/45s-2026, after ~/bin/deploy-45 has pulled main.
#
# Two addresses, one database:
#   https://wkapp.com/45/      ~/public_html/45   the old address
#   https://45s.wkapp.com/     ~/45s              the new one; its web folder is
#                                                 ~/45s/public, so code, config
#                                                 and vendor are off the web
# The new one is deployed only once ~/45s exists (docs/move-to-45s.md).
#
# What it does:
#   1. composer install (no dev deps) into the clone's vendor/
#   2. for each address: creates server/config.php from ~/secrets/45.env if
#      missing, and copies the app in (never deletes anything)
#   3. runs the idempotent schema + migrations in sql/, once
#   4. purges the InMotion NGINX cache and checks /health at each address
#
# Trigger it from anywhere with GitHub Actions (push to main, or "Run
# workflow" on the Deploy action), or by hand: ssh wkapp '~/bin/deploy-45'
set -euo pipefail

REPO="$HOME/repos/45s-2026"
OLD="$HOME/public_html/45"
NEW="$HOME/45s"

# What wkapp.com/45/ does: "serve" the game, or "redirect" to 45s.wkapp.com.
# Changing this line and deploying is the move; changing it back undoes it.
OLD_ADDRESS=serve

PHP="$HOME/bin/php"
COMPOSER="$HOME/bin/composer"
SECRETS="$HOME/secrets/45.env"

cd "$REPO"
echo "Deploying 45s $(git log -1 --format='%h %s')"

"$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet

# install_app <folder> <base path>
install_app() {
  local dest="$1" base="$2"
  mkdir -p "$dest/server"
  if [ ! -f "$dest/server/config.php" ]; then
    echo "Creating $dest/server/config.php from $SECRETS"
    (
      set -a; . "$SECRETS"; set +a
      umask 077
      BASE_PATH="$base" "$PHP" -r '
        $cfg = [
          "app_env" => "production",
          "base_path" => (string) getenv("BASE_PATH"),
          "db" => [
            "dsn" => sprintf("mysql:host=%s;port=3306;dbname=%s;charset=utf8mb4", getenv("DB_HOST"), getenv("DB_NAME")),
            "username" => getenv("DB_USER"),
            "password" => getenv("DB_PASS"),
          ],
          "session" => ["cookie_name" => "fortyfives_sid", "secure" => true, "httponly" => true, "samesite" => "Lax"],
          "auth" => ["google_client_id" => "", "facebook_app_id" => "", "apple_service_id" => ""],
        ];
        file_put_contents($argv[1], "<?php\n\nreturn " . var_export($cfg, true) . ";\n");
      ' "$dest/server/config.php"
    )
    chmod 600 "$dest/server/config.php"
  fi

  # Copy the app. No --delete: stale files are harmless and off the web or
  # blocked by .htaccess, and config.php must never be touched. cPanel may add
  # lines to the new address's public/.htaccess; those are kept below.
  local live="$dest/public/.htaccess" handler=""
  if [ -f "$live" ]; then
    handler=$(sed -n '/^# php -- BEGIN cPanel-generated handler/,/^# php -- END cPanel-generated handler/p' "$live")
  fi
  rsync -rl --checksum --omit-dir-times --chmod=D755,F644 \
    --exclude='.git/' \
    --exclude='.github/' \
    --exclude='.claude/' \
    --exclude='.phpunit.cache/' \
    --exclude='tests/' \
    --exclude='frontend/' \
    --exclude='docs/' \
    --exclude='server/config.php' \
    --exclude='/.htaccess' \
    --exclude='*.ps1' \
    "$REPO/" "$dest/"
  if [ -n "$handler" ]; then
    printf '\n%s\n' "$handler" >> "$live"
  fi
}

case "$OLD_ADDRESS" in
  serve)    old_htaccess="$REPO/.htaccess" ;;
  redirect) old_htaccess="$REPO/scripts/old-address.htaccess"
            [ -d "$NEW" ] || { echo "OLD_ADDRESS=redirect, but $NEW isn't there" >&2; exit 1; } ;;
  *)        echo "OLD_ADDRESS must be serve or redirect" >&2; exit 1 ;;
esac

# The new address first, so a redirect never points at an old version.
if [ -d "$NEW" ]; then
  install_app "$NEW" ""
fi
# The old address's whole folder is on the web, so its rules go in before its code.
mkdir -p "$OLD"
[ -f "$OLD/.htaccess" ] || install -m 644 "$REPO/.htaccess" "$OLD/.htaccess"
install_app "$OLD" "/45"

# Schema and migrations are all IF NOT EXISTS, so they are safe every deploy.
cd "$OLD"
for f in schema.sql $(cd sql && ls migrate_*.sql); do
  echo "SQL: $f"
  "$PHP" sql/run_migration.php "$f" >/dev/null
done

cpapi2 Nginx DMP action=purge current_user="$USER" >/dev/null 2>&1 || true

# check <url>: is the game answering there?
# ModSecurity on this host answers 406 to curl's default user agent.
check() {
  local status
  status=$(curl -s -o /dev/null -w '%{http_code}' -A 'Mozilla/5.0 45s-deploy-check' "$1" || true)
  echo "Health check $1: HTTP $status"
  [ "$status" = "200" ]
}

if [ -d "$NEW" ]; then
  check https://45s.wkapp.com/health || { echo "New address isn't answering; wkapp.com/45/ not switched" >&2; exit 1; }
fi
install -m 644 "$old_htaccess" "$OLD/.htaccess"
cpapi2 Nginx DMP action=purge current_user="$USER" >/dev/null 2>&1 || true
check https://wkapp.com/45/health || { echo "Health check failed" >&2; exit 1; }
echo "Done: wkapp.com/45/ is set to $OLD_ADDRESS"
