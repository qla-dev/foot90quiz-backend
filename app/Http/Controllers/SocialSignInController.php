<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PlayerCountry;
use App\Services\QuizNativeIdentity;
use App\Services\QuizOAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class SocialSignInController extends Controller
{
    public function providers(QuizOAuth $oauth): array
    {
        $available = $oauth->available();

        return ['providers' => $available && $this->storageReady() ? $available : []];
    }

    public function start(Request $request, QuizOAuth $oauth, string $provider): JsonResponse
    {
        abort_unless($oauth->configured($provider) && $this->storageReady(), 503, 'This sign-in method is unavailable.');
        $input = $request->validate(['native' => ['required', 'boolean']]);
        $attempt = $this->createAttempt($request, $provider, $input['native'], 'pending');

        return response()->json([
            'url' => $oauth->authorize($provider, $attempt['state'], $attempt['nonce'], $attempt['verifier']),
            'ticket' => $attempt['ticket'],
        ])->header('Cache-Control', 'no-store');
    }

    public function nativeProviders(QuizNativeIdentity $identity): array
    {
        return ['providers' => $this->storageReady() ? $identity->providers() : []];
    }

    public function startApple(Request $request, QuizNativeIdentity $identity): JsonResponse
    {
        abort_unless($identity->configured('apple') && $this->storageReady(), 503, 'Apple sign-in is unavailable.');
        $attempt = $this->createAttempt($request, 'apple', true, 'native');

        return response()->json(['ticket' => $attempt['ticket'], 'nonce' => $attempt['nonce']])
            ->header('Cache-Control', 'no-store');
    }

    public function nativeSignIn(Request $request, QuizNativeIdentity $identity, PlayerCountry $countries, string $provider): JsonResponse
    {
        abort_unless($identity->configured($provider) && $this->storageReady(), 503, 'This sign-in method is unavailable.');
        $rules = [
            'identityToken' => ['required', 'string', 'max:8192'],
            'name' => ['nullable', 'string', 'max:255'],
        ];
        if ($provider === 'apple') {
            $rules['ticket'] = ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'];
        }
        $input = $request->validate($rules);
        $actor = $request->user();
        $session = $actor->currentAccessToken();
        abort_unless($session instanceof PersonalAccessToken, 401);

        $appleAttempt = null;
        $nonce = null;
        if ($provider === 'apple') {
            $appleAttempt = DB::table('quiz_social_attempts')
                ->where('user_id', $actor->id)->where('session_id', $session->id)
                ->where('provider', 'apple')->where('status', 'native')
                ->where('ticket_hash', hash('sha256', $input['ticket']));
            $nonce = (clone $appleAttempt)->where('expires_at', '>', now())->value('nonce');
            abort_unless($nonce, 410, 'Sign-in expired. Try again.');
        }
        $verified = $identity->verify($provider, $input['identityToken'], $nonce);
        $subjectHash = hash('sha256', $verified['subject']);
        // Apple provides the full name through the native credential on initial consent.
        $name = mb_substr(Str::squish($verified['name'] ?: ($input['name'] ?? '')), 0, 100);
        $country = $countries->resolve($request);

        return DB::transaction(function () use ($actor, $session, $provider, $subjectHash, $appleAttempt, $country, $name) {
            if ($appleAttempt !== null) {
                abort_unless($appleAttempt->where('expires_at', '>', now())->delete(), 410, 'Sign-in expired. Try again.');
            }
            $source = User::query()->lockForUpdate()->findOrFail($actor->id);
            $validSession = $source->tokens()->whereKey($session->id)->lockForUpdate()->first();
            abort_unless($validSession && (! $validSession->expires_at || $validSession->expires_at->isFuture()), 401);

            return response()->json($this->linkIdentity($source, $validSession, $provider, $subjectHash, $country, $name))
                ->header('Cache-Control', 'no-store');
        }, 3);
    }

    private function createAttempt(Request $request, string $provider, bool $native, string $status): array
    {
        $session = $request->user()->currentAccessToken();
        abort_unless($session instanceof PersonalAccessToken, 401);

        $state = bin2hex(random_bytes(32));
        $ticket = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));

        DB::table('quiz_social_attempts')->where('expires_at', '<=', now())->delete();
        DB::table('quiz_social_attempts')->insert([
            'user_id' => $request->user()->id,
            'session_id' => $session->id,
            'provider' => $provider,
            'native' => $native,
            'status' => $status,
            'state_hash' => hash('sha256', $state),
            'ticket_hash' => hash('sha256', $ticket),
            'nonce' => $nonce,
            'verifier' => $verifier,
            'expires_at' => now()->addMinutes(10),
        ]);

        return compact('state', 'nonce', 'verifier', 'ticket');
    }

    public function callback(Request $request, QuizOAuth $oauth, string $provider)
    {
        abort_unless($oauth->configured($provider), 404);
        $state = $request->input('state');
        abort_unless(is_string($state) && preg_match('/\A[a-f0-9]{64}\z/', $state), 400);

        $attempt = DB::table('quiz_social_attempts')
            ->where('state_hash', hash('sha256', $state))
            ->where('provider', $provider)
            ->where('expires_at', '>', now())
            ->first();
        abort_unless($attempt, 400, 'This sign-in has expired.');

        $query = DB::table('quiz_social_attempts')->where('id', $attempt->id);
        $claimed = (clone $query)->where('status', 'pending')->update(['status' => 'exchanging']);
        if ($claimed) {
            $code = $request->input('code');
            if ($request->has('error') || ! is_string($code) || $code === '' || strlen($code) > 4096) {
                $query->update(['status' => 'failed']);
            } else {
                try {
                    $subject = $oauth->subject($provider, $code, $attempt->nonce, $attempt->verifier);
                    $query->update(['status' => 'ready', 'subject_hash' => hash('sha256', $subject)]);
                } catch (Throwable) {
                    // Provider exception messages can include secrets from the token exchange.
                    $query->update(['status' => 'failed']);
                }
            }
        }

        if ($attempt->native) {
            return redirect()->away('the90thminutequiz://profile', 303, ['Cache-Control' => 'no-store']);
        }

        return response(
            '<!doctype html><html lang="en"><meta charset="utf-8"><title>Foot90 Quiz</title>'
            .'<p>Return to Foot90 Quiz to finish signing in.</p></html>',
            200,
            ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'"],
        );
    }

    public function finish(Request $request, PlayerCountry $countries)
    {
        $input = $request->validate(['ticket' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);
        $country = $countries->resolve($request);

        return DB::transaction(function () use ($input, $country) {
            $attempt = DB::table('quiz_social_attempts')
                ->where('ticket_hash', hash('sha256', $input['ticket']))
                ->where('status', '!=', 'native')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();
            abort_unless($attempt, 410, 'Sign-in expired. Try again.');
            abort_if($attempt->status === 'failed', 422, 'Sign-in was canceled or could not be verified.');

            if ($attempt->status === 'complete') {
                return response()->json([
                    'token' => Crypt::decryptString($attempt->sealed_token),
                    'switchedAccount' => (bool) $attempt->switched_account,
                ])->header('Cache-Control', 'no-store');
            }

            if ($attempt->status !== 'ready') {
                return response()->json(['pending' => true], 202)->header('Cache-Control', 'no-store');
            }

            $source = User::query()->lockForUpdate()->findOrFail($attempt->user_id);
            $session = $source->tokens()->whereKey($attempt->session_id)->lockForUpdate()->first();
            abort_unless($session && (! $session->expires_at || $session->expires_at->isFuture()), 401, 'Start sign-in again.');
            $result = $this->linkIdentity($source, $session, $attempt->provider, $attempt->subject_hash, $country);
            DB::table('quiz_social_attempts')->where('id', $attempt->id)->update([
                'status' => 'complete',
                'sealed_token' => Crypt::encryptString($result['token']),
                'switched_account' => $result['switchedAccount'],
            ]);

            return response()->json($result)
                ->header('Cache-Control', 'no-store');
        }, 3);
    }

    private function linkIdentity(User $source, PersonalAccessToken $session, string $provider, string $subjectHash, ?string $country, string $name = ''): array
    {
        $identities = DB::table('quiz_social_identities');
        $alreadyLinked = (clone $identities)->where('user_id', $source->id)->exists();
        $identity = (clone $identities)->where([
            'provider' => $provider, 'subject_hash' => $subjectHash,
        ]);

        // The two unique keys arbitrate concurrent attempts from different devices.
        if (! (clone $identity)->exists()) {
            (clone $identities)->insertOrIgnore([
                'user_id' => $source->id,
                'provider' => $provider,
                'subject_hash' => $subjectHash,
            ]);
        }
        $owner = $identity->lockForUpdate()->first();
        abort_unless($owner, 409, 'A different account is already connected with this provider.');
        $switched = (int) $owner->user_id !== $source->id;
        abort_if($switched && $alreadyLinked, 409, 'This sign-in method belongs to another player.');

        $user = $switched ? User::query()->lockForUpdate()->findOrFail($owner->user_id) : $source;
        // A first sign-in upgrades the guest in place. Old guest tokens must no longer grant access.
        if (! $switched && ! $alreadyLinked) {
            $source->tokens()->delete();
        } elseif (! $switched) {
            $session->delete();
        }

        if ($country !== null && $user->country_code !== $country) {
            $user->country_code = $country;
        }
        if ($name !== '' && $user->name === User::DEFAULT_PLAYER_NAME) {
            $user->name = $name;
        }
        if ($user->isDirty()) {
            $user->save();
        }
        $token = $user->createToken('quiz account')->plainTextToken;

        return ['token' => $token, 'switchedAccount' => $switched];
    }

    public function logout(Request $request)
    {
        $session = $request->user()->currentAccessToken();
        abort_unless($session instanceof PersonalAccessToken, 401);
        $session->delete();

        return ['signedOut' => true];
    }

    private function storageReady(): bool
    {
        return Schema::hasTable('quiz_social_identities') && Schema::hasTable('quiz_social_attempts');
    }
}
