#!/bin/bash
# Server-side deploy for 45s. Runs ON the wkapp.com server (account wkappc5),
# from the clone at ~/repos/45s-2026, after ~/bin/deploy-45 has pulled main.
#
# What it does:
#   1. composer install (no dev deps) into the clone's vendor/
#   2. creates public_html/45/server/config.php from ~/secrets/45.env if missing
#   3. copies the app into public_html/45 (never deletes anything)
#   4. runs the idempotent schema + migrations in sql/
#   5. purges the InMotion NGINX cache and checks /45/health
#
# Trigger it from anywhere with GitHub Actions (push to main, or "Run
# workflow" on the Deploy action), or by hand: ssh wkapp '~/bin/deploy-45'
set -euo pipefail

REPO="$HOME/repos/45s-2026"
DEST="$HOME/public_html/45"
PHP="$HOME/bin/php"
COMPOSER="$HOME/bin/composer"
SECRETS="$HOME/secrets/45.env"

cd "$REPO"
echo "Deploying 45s $(git log -1 --format='%h %s')"

"$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet

mkdir -p "$DEST/server"
if [ ! -f "$DEST/server/config.php" ]; then
  echo "Creating server/config.php from $SECRETS"
  set -a; . "$SECRETS"; set +a
  "$PHP" -r '
    $cfg = [
      "app_env" => "production",
      "base_path" => "/45",
      "db" => [
        "dsn" => sprintf("mysql:host=%s;port=3306;dbname=%s;charset=utf8mb4", getenv("DB_HOST"), getenv("DB_NAME")),
        "username" => getenv("DB_USER"),
        "password" => getenv("DB_PASS"),
      ],
      "session" => ["cookie_name" => "fortyfives_sid", "secure" => true, "httponly" => true, "samesite" => "Lax"],
      "auth" => ["google_client_id" => "", "facebook_app_id" => "", "apple_service_id" => ""],
    ];
    file_put_contents($argv[1], "<?php\n\nreturn " . var_export($cfg, true) . ";\n");
  ' "$DEST/server/config.php"
  chmod 600 "$DEST/server/config.php"
fi

# Copy the app. No --delete: stale files are harmless and blocked by
# .htaccess, and config.php must never be touched.
rsync -rl --checksum --omit-dir-times --chmod=D755,F644 \
  --exclude='.git/' \
  --exclude='.github/' \
  --exclude='.claude/' \
  --exclude='.phpunit.cache/' \
  --exclude='tests/' \
  --exclude='frontend/' \
  --exclude='docs/' \
  --exclude='server/config.php' \
  --exclude='*.ps1' \
  "$REPO/" "$DEST/"

# Schema and migrations are all IF NOT EXISTS, so they are safe every deploy.
cd "$DEST"
for f in schema.sql $(cd sql && ls migrate_*.sql); do
  echo "SQL: $f"
  "$PHP" sql/run_migration.php "$f" >/dev/null
done

cpapi2 Nginx DMP action=purge current_user="$USER" >/dev/null 2>&1 || true

# ModSecurity on this host answers 406 to curl's default user agent.
status=$(curl -s -o /dev/null -w '%{http_code}' -A 'Mozilla/5.0 45s-deploy-check' https://wkapp.com/45/health || true)
echo "Health check: HTTP $status"
[ "$status" = "200" ] || { echo "Health check failed" >&2; exit 1; }
echo "Done: https://wkapp.com/45/"
