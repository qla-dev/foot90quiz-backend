# Foot90Quiz API

Laravel serves the Expo app from `/api` and uses the MariaDB connection set in
the backend environment. The production base URL is
`https://foot90quiz.app/backend/api`.

`POST /api/guest` issues a Sanctum bearer token. The token authorizes profile
updates, matches, and live room membership. The leaderboard and health check
are public. Laravel grades answers, manages World token debits, and sends
clients the current match or room snapshot. Room clients poll every two seconds.

## Social sign-in

Configure a Google OAuth Web client and an Apple Sign in with Apple Services ID for
Foot90 Quiz. Register the HTTPS callback URLs listed in `.env.example` and set the
matching client IDs and secrets in the production environment. Apple's client secret
is the signed Apple client-secret JWT and needs rotation before it expires.
Deploy the API and run its migration on the configured production MariaDB.
The client only enables providers with server-side configuration.

The first connection upgrades the guest player in place. An already registered
provider opens its existing player account. Guest progress stays separate in
that case, and signing out returns to the guest session on that device.

## Schema and question catalogue

Run `php artisan migrate --force` against the configured production MariaDB
when deploying changes. Run `php artisan db:seed --class=QuestionSeeder --force`
to import or refresh the 420 legacy questions. The seeder upserts by question ID.
Matches keep their own copy of the questions they started with.

Run `php artisan db:seed --class=LeagueQuestionSeeder --force` to install just the
six competition packs on the configured production connection. This upserts the
separate league catalogue and leaves the European and World questions intact.

To regenerate the seed from the sibling `webapp` checkout, run
`node scripts/import-questions.cjs` from `backend`. The generated catalogue is
included here so the server can seed without the web checkout.

## API smoke checks

Start Laravel locally with `php artisan serve` to exercise the API using the
configured MariaDB connection. Set `EXPO_PUBLIC_API_URL` in the native dev
environment to the API base URL. A device using the public endpoint needs a
valid TLS certificate for `foot90quiz.app`.
