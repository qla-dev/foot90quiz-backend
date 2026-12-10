<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PlayerCountry
{
    public function resolve(Request $request): ?string
    {
        $ip = $request->ip();
        $endpoint = config('services.quiz_country_url');
        if (! $endpoint || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }

        $key = 'quiz.country.'.hash_hmac('sha256', $ip, (string) config('app.key'));
        $country = Cache::remember($key, now()->addHour(), function () use ($endpoint, $ip) {
            try {
                $response = Http::acceptJson()->connectTimeout(1)->timeout(2)->get(rtrim($endpoint, '/').'/'.rawurlencode($ip));
                $country = $response->successful() ? $response->json('country') : null;
            } catch (ConnectionException) {
                return '';
            }

            return is_string($country) && preg_match('/\A[A-Z]{2}\z/', $country) && ! in_array($country, ['XX', 'ZZ'], true) ? $country : '';
        });

        return $country ?: null;
    }

    public function forPlayer(Request $request): ?string
    {
        $user = $request->user();
        if ($user->country_code !== null) {
            return $user->country_code;
        }

        $country = $this->resolve($request);
        if ($country === null) {
            return null;
        }

        // A simultaneous sign-in may already have saved a newer location.
        $updated = User::whereKey($user->id)->whereNull('country_code')->update(['country_code' => $country]);

        return $updated ? $country : $user->fresh()?->country_code;
    }
}
