<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class Foot90Pro
{
    public function status(User $user): array
    {
        $apiKey = config('services.revenuecat.secret_key') ?: config('services.revenuecat.public_key');
        if (! $apiKey) {
            return ['appUserId' => null, 'active' => false];
        }

        $appUserId = 'foot90_'.hash_hmac('sha256', (string) $user->getKey(), config('app.key'));
        try {
            $response = Http::acceptJson()->withToken($apiKey)->connectTimeout(3)->timeout(6)
                ->get('https://api.revenuecat.com/v1/subscribers/'.$appUserId);
        } catch (ConnectionException) {
            abort(503, 'Foot90Pro verification is temporarily unavailable.');
        }
        if ($response->notFound()) {
            return ['appUserId' => $appUserId, 'active' => false];
        }
        abort_unless($response->successful(), 503, 'Foot90Pro verification is temporarily unavailable.');

        $entitlements = $response->json('subscriber.entitlements', []);
        $entitlement = $entitlements[config('services.revenuecat.entitlement')] ?? null;
        $active = is_array($entitlement) && array_key_exists('expires_date', $entitlement)
            && ($entitlement['expires_date'] === null
                || CarbonImmutable::parse($entitlement['expires_date'])->isFuture()
                || (isset($entitlement['grace_period_expires_date'])
                    && CarbonImmutable::parse($entitlement['grace_period_expires_date'])->isFuture()));

        return ['appUserId' => $appUserId, 'active' => $active];
    }

    public function authorizePack(User $user, string $pack): void
    {
        abort_if($pack !== 'europe' && ! $this->status($user)['active'], 403, 'This question pack requires Foot90Pro.');
    }
}
