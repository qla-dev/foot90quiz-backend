<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Foot90Pro;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class Foot90ProTest extends TestCase
{
    public function test_only_european_football_bypasses_subscription_verification(): void
    {
        config()->set('services.revenuecat.secret_key', 'fixture');
        Http::fake(['api.revenuecat.com/v1/subscribers/*' => Http::response([], 404)]);
        $user = new User;
        $user->id = 12;
        $service = new Foot90Pro;

        $service->authorizePack($user, 'europe');
        Http::assertNothingSent();

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('This question pack requires Foot90Pro.');
        $service->authorizePack($user, 'premier');
    }

    public function test_an_active_entitlement_unlocks_world_football(): void
    {
        config()->set('services.revenuecat.secret_key', 'fixture');
        config()->set('services.revenuecat.entitlement', 'Foot90Pro');
        Http::fake(['api.revenuecat.com/v1/subscribers/*' => Http::response([
            'subscriber' => ['entitlements' => [
                'Foot90Pro' => ['expires_date' => now()->addDay()->toIso8601String()],
            ]],
        ])]);
        $user = new User;
        $user->id = 12;

        (new Foot90Pro)->authorizePack($user, 'world');
        Http::assertSentCount(1);
    }

    public function test_entitlement_check_uses_the_public_sdk_key_without_a_secret(): void
    {
        config([
            'services.revenuecat.secret_key' => null,
            'services.revenuecat.public_key' => 'appl_fixture',
            'services.revenuecat.entitlement' => 'Foot90Pro',
        ]);
        Http::fake(['api.revenuecat.com/v1/subscribers/*' => Http::response([
            'subscriber' => ['entitlements' => ['Foot90Pro' => ['expires_date' => null]]],
        ])]);
        $user = new User;
        $user->id = 12;

        $status = (new Foot90Pro)->status($user);

        $this->assertTrue($status['active']);
        $this->assertStringStartsWith('foot90_', $status['appUserId']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer appl_fixture'));
    }
}
