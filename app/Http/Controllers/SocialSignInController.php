<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\QuizOAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
            'native' => $input['native'],
            'state_hash' => hash('sha256', $state),
            'ticket_hash' => hash('sha256', $ticket),
            'nonce' => $nonce,
            'verifier' => $verifier,
            'expires_at' => now()->addMinutes(10),
        ]);

        return response()->json([
            'url' => $oauth->authorize($provider, $state, $nonce, $verifier),
            'ticket' => $ticket,
        ])->header('Cache-Control', 'no-store');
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

    public function finish(Request $request)
    {
        $input = $request->validate(['ticket' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);

        return DB::transaction(function () use ($input) {
            $attempt = DB::table('quiz_social_attempts')
                ->where('ticket_hash', hash('sha256', $input['ticket']))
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
            $identities = DB::table('quiz_social_identities');
            $alreadyLinked = (clone $identities)->where('user_id', $source->id)->exists();
            $identity = (clone $identities)->where([
                'provider' => $attempt->provider, 'subject_hash' => $attempt->subject_hash,
            ]);

            // The two unique keys arbitrate concurrent attempts from different devices.
            if (! (clone $identity)->exists()) {
                (clone $identities)->insertOrIgnore([
                    'user_id' => $source->id,
                    'provider' => $attempt->provider,
                    'subject_hash' => $attempt->subject_hash,
                ]);
            }
            $owner = $identity->lockForUpdate()->first();
            abort_unless($owner, 409, 'A different account is already connected with this provider.');
            $switched = (int) $owner->user_id !== $source->id;
            abort_if($switched && $alreadyLinked, 409, 'This sign-in method belongs to another player.');

            $user = $switched ? User::findOrFail($owner->user_id) : $source;
            // A first sign-in upgrades the guest in place. Old guest tokens must no longer grant access.
            if (! $switched && ! $alreadyLinked) {
                $source->tokens()->delete();
            } elseif (! $switched) {
                $session->delete();
            }

            $token = $user->createToken('quiz account')->plainTextToken;
            DB::table('quiz_social_attempts')->where('id', $attempt->id)->update([
                'status' => 'complete',
                'sealed_token' => Crypt::encryptString($token),
                'switched_account' => $switched,
            ]);

            return response()->json(['token' => $token, 'switchedAccount' => $switched])
                ->header('Cache-Control', 'no-store');
        }, 3);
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
