<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

class QuizNativeIdentity
{
    public function providers(): array
    {
        return array_values(array_filter(['apple', 'google'], $this->configured(...)));
    }

    public function configured(string $provider): bool
    {
        return match ($provider) {
            'apple' => (bool) config('services.quiz_native_oauth.apple'),
            'google' => (bool) config('services.quiz_native_oauth.google_web'),
            default => false,
        };
    }

    /** @return array{subject: string, name: ?string} */
    public function verify(string $provider, string $token, ?string $nonce = null): array
    {
        $apple = $provider === 'apple';
        $keysUrl = $apple ? 'https://appleid.apple.com/auth/keys' : 'https://www.googleapis.com/oauth2/v3/certs';
        $issuers = $apple ? ['https://appleid.apple.com'] : ['https://accounts.google.com', 'accounts.google.com'];
        $audiences = $apple ? [config('services.quiz_native_oauth.apple')] : [
            config('services.quiz_native_oauth.google_web'),
            config('services.quiz_native_oauth.google_ios'),
        ];

        try {
            $keys = Cache::remember("quiz-native-oauth-keys:{$provider}", now()->addMinutes(15), function () use ($keysUrl) {
                return Http::acceptJson()->withoutRedirecting()->timeout(5)->get($keysUrl)->throw()->json();
            });
            $claims = JWT::decode($token, JWK::parseKeySet($keys, 'RS256'));
        } catch (Throwable) {
            throw $this->invalidToken();
        }

        if (! in_array($claims->iss ?? null, $issuers, true)
            || ! in_array($claims->aud ?? null, array_filter($audiences), true)
            || ! is_int($claims->exp ?? null) || $claims->exp <= time()
            || ! is_string($claims->sub ?? null) || $claims->sub === '' || strlen($claims->sub) > 255
            || ($apple && ($nonce === null || ! is_string($claims->nonce ?? null)
                || ! hash_equals(hash('sha256', $nonce), $claims->nonce)))) {
            throw $this->invalidToken();
        }

        return [
            'subject' => $claims->sub,
            'name' => ! $apple && is_string($claims->name ?? null) ? $claims->name : null,
        ];
    }

    private function invalidToken(): ValidationException
    {
        return ValidationException::withMessages(['identityToken' => 'Sign-in could not be verified. Try again.']);
    }
}
