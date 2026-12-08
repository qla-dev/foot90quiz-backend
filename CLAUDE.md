# CLAUDE.md — Foot90Quiz backend (notes for future agents)

Laravel 12 API + admin backend for **Foot90Quiz** (`90.qla.dev`), the football-trivia app.

## Identity & hosting

| | |
|---|---|
| Repo | `qla-dev/foot90quiz-backend` (**public**) |
| Live URL | **https://foot90quiz.app/backend** |
| Framework | Laravel 12 (PHP 8.2+) |
| Prod DB | **MariaDB 10.11** on the shared host — connection name `mysql`, database `bonacome_foot` |
| App Store | App `Foot90 Quiz - Football Trivia`, Apple ID `6844634828`, bundle `90.qla.dev` |
| Frontend | Expo / React Native, separate repo (sibling `native/` folder locally) |

### ⚠️ Credentials — never commit them
This repo is **public**. All secrets (`APP_KEY`, the prod `DB_PASSWORD`, etc.) live **only in `.env`**, which is git-ignored. Do **not** write DB credentials, API keys, or the prod password into any tracked file (README, CLAUDE.md, config, migrations, seeders). The prod DB host/user/password are in the local/server `.env` — read them from there if you need them.

## Deploy / redeploy

Hosted on shared hosting (cPanel-style). Deployment is a **git pull on the server**, triggered by hitting a PHP endpoint — the same pattern as the other qla.dev backends (`gta-backend`, `mahala-backend`, `hideya-backend`, …):

```
https://foot90quiz.app/backend/redeploy.php
```

`public/redeploy.php` runs, in order: `git pull --ff-only` → `composer install --no-dev` → `artisan migrate --force` → route/view/cache rebuild. It auto-finds CLI PHP, uses the committed `composer.phar` if the host has no global Composer, and streams progress as plain text. It is **unauthenticated** (matching siblings) — add a `?token=` guard here if that ever matters.

**Workflow to ship a change:** commit + push to `master`, then open `…/backend/redeploy.php` in a browser (or `curl` it) and watch the log.

## Hosting layout

- Root **`.htaccess`** rewrites all requests into `public/` (so the app serves correctly from the `/backend` path). Do not delete it.
- `public/.htaccess` is the stock Laravel front-controller rewrite.
- `composer.phar` is committed so redeploy works on hosts without global Composer.

## Local development

```bash
composer install
php artisan key:generate      # if .env has no APP_KEY
php artisan migrate
php artisan serve             # http://127.0.0.1:8000
```

The repo ships with a default SQLite `.env.example`. The real `.env` on this machine is already pointed at the **prod MariaDB** (`bonacome_foot`) — so `php artisan migrate` here runs against production. If you want a throwaway local DB, switch `DB_CONNECTION=sqlite` in `.env` first. Verified working: `php artisan db:show` connects to MariaDB 10.11 (currently 0 app tables).

## Planned domain work (not built yet)

- **Content admin** (Filament or Blade): question packs, categories, questions, daily challenges.
- **Public API**: serve packs/questions to the native app; submit scores; leaderboards.
- **Live multiplayer**: rooms + realtime events over **Laravel Reverb / Pusher**, modelled on the existing misery-index / GTA-phone setup.
- **Seeder**: import the web app's `question-packs.js` (in the sibling `webapp/` repo) into the DB.
