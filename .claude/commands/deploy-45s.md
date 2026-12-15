# Deploy 45s

Deploy the 45 app to production at https://wkapp.com/45/

## How

Deploys happen from GitHub, so they work from any machine:

1. Run tests locally: `php vendor/bin/phpunit`
2. Commit and push to `main`. The **Deploy** GitHub Action runs the tests
   again and then deploys. Watch it with `gh run watch -R bdchartr/45s-2026`.

To redeploy `main` without a new commit: `gh workflow run deploy.yml -R bdchartr/45s-2026`,
or `./scripts/deploy.sh` (needs the `wkapp` ssh alias).

## What the deploy does (on the server)

`~/bin/deploy-45` pulls `main` into `~/repos/45s-2026`, then runs
`scripts/server-deploy.sh`: composer install, copy into
`~/public_html/45` (no deletes, `server/config.php` untouched), run
`sql/schema.sql` + every `sql/migrate_*.sql` (all idempotent), purge the
NGINX cache, check `/45/health`.

## Schema changes

Put them in a `sql/migrate_*.sql` file using `IF NOT EXISTS` so it is
safe to re-run; the deploy runs them automatically.

## Post-deploy smoke check

1. Open https://wkapp.com/45/ — should redirect to lobby (200)
2. `GET /45/api/auth/me` — JSON with `csrf_token`
3. `GET /45/health` — `{"status":"ok"}`
4. Log in, create a 4-player game (3 AI seats), verify bidding starts and AI plays within ~4 s

## Development notes

- **All HTML edits go in `public/`** — the root `.htaccess` rewrites `/45/game.html` → `public/game.html`
- **PHP classes** live under `app/` (PSR-4); `public/index.php` bootstraps Slim
- **API routes**: `app/Infrastructure/Http/Routes.php`
- **Game logic**: `app/Application/Services/GameRuntimeService.php` and `app/Domain/Rules/`
- **AI logic**: `app/Infrastructure/AI/AlgorithmicMoveProvider.php`
- CSRF token from `GET /api/auth/me`; send as `X-CSRF-Token` on state-changing POSTs

## Server details

| Item | Value |
|------|-------|
| SSH | `wkappc5@wkapp.com` port 2222 (alias `wkapp`) |
| Repo clone | /home/wkappc5/repos/45s-2026 |
| Web root | /home/wkappc5/public_html/45 |
| URL | https://wkapp.com/45/ |
| PHP config | server/config.php (not in git, made from ~/secrets/45.env) |
| DB | wkappc5_45 (user wkappc5_45svc) |
| GitHub secret | WKAPP_DEPLOY_KEY (forced-command key, can only run ~/bin/deploy-45) |
