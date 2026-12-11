# Foot90Quiz API

Laravel serves the Expo app from `/api` and uses the MariaDB connection set in
the backend environment. The production base URL is
`https://foot90quiz.app/backend/api`.

`POST /api/guest` issues a Sanctum bearer token. The token authorizes profile
updates, matches, and live room membership. The leaderboard and health check
are public. Laravel grades answers, manages World token debits, and sends
clients the current match or room snapshot.

## Multiplayer realtime

Set `BROADCAST_CONNECTION=pusher` and the four `PUSHER_APP_*` settings in the
server environment. Active room members can authorize their own private
`foot90-room` channel with a Sanctum token. Events tell clients to fetch a new
snapshot after a room change is committed. Polling covers disconnects, missing
configuration, and round timers. Rebuild the Laravel config cache after changing
the environment.

## Social sign-in

Native builds use Apple identity tokens on iOS and Google identity tokens on
Android and iOS. Enable Sign in with Apple on the Foot90 Apple App ID
`90.qla.dev`. For Google, place the Foot90 web and iOS OAuth client IDs in
`QUIZ_GOOGLE_NATIVE_WEB_CLIENT_ID` and `QUIZ_GOOGLE_NATIVE_IOS_CLIENT_ID`.
The API verifies the signed tokens against each provider's public keys.

Configure a Google OAuth Web client and an Apple Sign in with Apple Services ID for
Foot90 Quiz. Register the HTTPS callback URLs listed in `.env.example` and set the
matching client IDs and secrets in the production environment. Apple's client secret
is the signed Apple client-secret JWT and needs rotation before it expires.
Deploy the API and run its migration on the configured production MariaDB.
The client only enables providers with server-side configuration.

The first connection upgrades the guest player in place. An already registered
provider opens its existing player account. Guest progress stays separate in
that case, and signing out returns to the guest session on that device.

## Foot90Pro subscriptions

The API reads the `Foot90Pro` entitlement from RevenueCat using Foot90's public
SDK key. Set `QUIZ_REVENUECAT_PUBLIC_KEY` to override it for another project.
Existing deployments can still use `QUIZ_REVENUECAT_SECRET_KEY` if configured.

## Schema and question catalogue

Run `php artisan migrate --force` against the configured production MariaDB
when deploying changes. Run `php artisan db:seed --class=QuestionSeeder --force`
to import or refresh the 420 legacy questions. The seeder upserts by question ID.
Matches keep their own copy of the questions they started with.

Run `php artisan db:seed --class=LeagueQuestionSeeder --force` to install just the
six competition packs on the configured production connection. This upserts the
separate league catalogue and leaves the European and World questions intact.

Laravel owns the question catalogue. Open `/admin` to browse and edit all eight
packs. After migrating, run `php artisan quiz-admin:password qla.dev` to create the
admin or change their password. The command prompts for the password and stores
its hash in the `quiz_admins` table. The web edition reads its European and World
packs from `/api/questions`.

Use `/admin/daily` to write and publish 2 easy, 2 medium and 6 hard questions
exclusively for a Sarajevo calendar date. The published questions live with the
daily round and are shared by online and offline play. Players can refresh
their offline download after new dates are published. Run
`php artisan db:seed --class=DailyQuizPlanSeeder --force` to publish the original
December 12–14 rounds from `database/seeders/daily-rounds.json`.

## CMS drafting with ChatGPT

Open **AI drafts** after signing in to the quiz admin. **Draft JSON** can be
copied or applied to the editor and then reviewed before saving. There is also
a JSON paste workflow for drafts created outside the CMS.

The sidebar's chat uses an approved Sign in with ChatGPT client with plan-usage
permission. For hosted access, use the [OpenAI partner interest form](https://openai.com/form/sign-in-with-chatgpt-interest/).
Once approved, register `https://foot90quiz.app/admin/chatgpt/callback` and set
the matching `CHATGPT_PLAN_CLIENT_ID` and `CHATGPT_PLAN_CALLBACK` environment
variables. Set `CHATGPT_PLAN_CLIENT_SECRET` and `CHATGPT_PLAN_CLIENT_AUTH`
according to the issued OAuth client. An optional `CHATGPT_PLAN_MODEL` pins a
model slug. Rebuild Laravel's config cache after configuring the connection.

## API smoke checks

Country standings use the client IP Laravel sees at sign-in and save its two-letter country code. Existing players without a country can acquire one on their next authenticated request. The default lookup service is Country.is. Set `QUIZ_COUNTRY_URL` to an IP-to-country endpoint with the same response format to use a different provider.

Start Laravel locally with `php artisan serve` to exercise the API using the
configured MariaDB connection. Set `EXPO_PUBLIC_API_URL` in the native dev
environment to the API base URL. A device using the public endpoint needs a
valid TLS certificate for `foot90quiz.app`.
