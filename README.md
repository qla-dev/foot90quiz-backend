# Foot90Quiz — Backend

Laravel 12 API + admin backend for **Foot90Quiz** (`90.qla.dev`), the football-trivia app.
This is the **backend** repo; the Expo/React Native client lives in a separate repo.

> Status: **plain Laravel scaffold** (fresh install). Domain features are built on top of this base.

## Stack

- **Laravel** 12 (PHP 8.2+)
- **SQLite** for local development (default `.env`); swap to MySQL/Postgres for production
- Planned: **Filament** (or Blade) admin panel, **Laravel Reverb / Pusher** for live multiplayer

## Planned features

- **Content admin** — manage question packs, categories, questions and daily challenges
- **Public API** — serve packs/questions to the native app, submit scores, leaderboards
- **Live multiplayer** — rooms + realtime events over Reverb/Pusher (modelled on the existing misery-index setup)
- **Seeders** — import the web app's `question-packs.js` into the database

## Local setup

```bash
composer install
cp .env.example .env        # already present after create-project
php artisan key:generate
php artisan migrate
php artisan serve           # http://127.0.0.1:8000
```

The default database is SQLite at `database/database.sqlite` (git-ignored). Nothing else is required to boot.

## Repo layout (monorepo-adjacent)

| Repo / folder | What it is |
|---|---|
| `backend/` (this repo) | Laravel API + admin |
| `native/` | Expo / React Native client |
| `webapp/` | Original web app (design reference) |

## License

Private project. All rights reserved.
