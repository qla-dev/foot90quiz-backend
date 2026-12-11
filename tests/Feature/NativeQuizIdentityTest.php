<?php

namespace Tests\Feature;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class NativeQuizIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_need_a_connected_account_for_all_gameplay_endpoints(): void
    {
        $guest = User::factory()->create()->createToken('guest')->plainTextToken;
        $this->withToken($guest)->getJson('/api/profile')->assertOk()->assertJsonPath('signInMethods', []);

        foreach ([
            ['POST', '/api/matches'],
            ['POST', '/backend/api/matches'],
            ['POST', '/api/matches/a2122570-4538-47dc-9996-8fb677f80dbb/answer'],
            ['POST', '/api/party/questions'],
            ['GET', '/api/offline/catalog/europe'],
            ['POST', '/api/offline/matches'],
            ['POST', '/api/rooms'],
            ['GET', '/api/rooms/ABC123'],
            ['POST', '/api/rooms/ABC123/join'],
            ['POST', '/api/rooms/ABC123/realtime/auth'],
        ] as [$method, $url]) {
            $this->json($method, $url)->assertForbidden()->assertJsonPath('code', 'sign_in_required');
        }
    }

    public function test_apple_sign_in_requires_a_session_bound_nonce_and_upgrades_the_guest(): void
    {
        $user = User::factory()->create(['name' => User::DEFAULT_PLAYER_NAME]);
        $guestToken = $user->createToken('guest')->plainTextToken;
        $otherToken = User::factory()->create()->createToken('guest')->plainTextToken;
        config(['services.quiz_native_oauth.apple' => '90.qla.dev']);
        $key = $this->providerKey('https://appleid.apple.com/auth/keys');

        $apple = $this->withToken($guestToken)->postJson('/api/auth/native/apple/start')->assertOk();
        $claims = ['iss' => 'https://appleid.apple.com', 'aud' => '90.qla.dev', 'nonce' => hash('sha256', $apple->json('nonce'))];
        $payload = ['ticket' => $apple->json('ticket'), 'identityToken' => $this->token($key, $claims), 'name' => 'Lea  Novak'];

        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->postJson('/api/auth/native/apple', $payload)->assertGone();
        $this->app['auth']->forgetGuards();
        $this->withToken($guestToken)->postJson('/api/auth/native/apple', [
            ...$payload, 'identityToken' => $this->token($key, [...$claims, 'nonce' => 'wrong']),
        ])->assertUnprocessable();
        $accountToken = $this->postJson('/api/auth/native/apple', $payload)
            ->assertOk()->assertJsonPath('switchedAccount', false)->json('token');

        $this->assertDatabaseHas('quiz_social_identities', ['user_id' => $user->id, 'provider' => 'apple']);
        $this->assertDatabaseMissing('quiz_social_attempts', ['ticket_hash' => hash('sha256', $payload['ticket'])]);
        $this->app['auth']->forgetGuards();
        $this->withToken($guestToken)->getJson('/api/profile')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($accountToken)->getJson('/api/profile')->assertOk()->assertJsonPath('id', $user->id)
            ->assertJsonPath('name', 'Lea Novak')->assertJsonPath('signInMethods', ['apple']);
    }

    public function test_google_accepts_the_mobile_client_and_reuses_an_existing_account(): void
    {
        $key = $this->providerKey('https://www.googleapis.com/oauth2/v3/certs');
        config([
            'services.quiz_country_url' => 'https://country.example',
            'services.quiz_native_oauth.google_web' => 'foot90-web',
            'services.quiz_native_oauth.google_ios' => 'foot90-ios',
        ]);
        Http::fake([
            'https://country.example/8.8.8.8' => Http::response(['country' => 'BA']),
            'https://country.example/1.1.1.1' => Http::response(['country' => 'IT']),
        ]);
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8']);
        $claims = ['iss' => 'https://accounts.google.com', 'aud' => 'foot90-ios', 'name' => 'Amir Hadžić'];
        $first = User::factory()->create(['name' => User::DEFAULT_PLAYER_NAME]);
        $guest = $first->createToken('guest')->plainTextToken;

        $this->withToken($guest)->postJson('/api/auth/native/google', [
            'identityToken' => $this->token($key, [...$claims, 'aud' => 'another-app']),
        ])->assertUnprocessable();
        $this->postJson('/api/auth/native/google', ['identityToken' => $this->token($key, $claims), 'name' => 'Fallback'])
            ->assertOk()->assertJsonPath('switchedAccount', false);
        $this->assertSame('BA', $first->refresh()->country_code);
        $this->assertSame('Amir Hadžić', $first->name);
        $first->update(['name' => 'My nickname']);

        $this->app['auth']->forgetGuards();
        $this->withServerVariables(['REMOTE_ADDR' => '1.1.1.1']);
        $second = User::factory()->create()->createToken('guest')->plainTextToken;
        $token = $this->withToken($second)->postJson('/api/auth/native/google', [
            'identityToken' => $this->token($key, [...$claims, 'aud' => 'foot90-web']),
        ])->assertOk()->assertJsonPath('switchedAccount', true)->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/profile')->assertOk()->assertJsonPath('id', $first->id)
            ->assertJsonPath('countryCode', 'IT')->assertJsonPath('name', 'My nickname');
    }

    private function providerKey(string $url): OpenSSLAsymmetricKey
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $bundledConfig = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (PHP_OS_FAMILY === 'Windows' && is_file($bundledConfig)) {
            $options['config'] = $bundledConfig;
        }
        $key = openssl_pkey_new($options);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        Http::preventStrayRequests();
        Http::fake([$url => Http::response(['keys' => [[
            'kid' => 'fixture',
            'kty' => 'RSA',
            'alg' => 'RS256',
            'n' => JWT::urlsafeB64Encode($rsa['n']),
            'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]])]);

        return $key;
    }

    private function token(OpenSSLAsymmetricKey $key, array $claims): string
    {
        return JWT::encode($claims + ['exp' => time() + 60, 'sub' => 'test-subject'], $key, 'RS256', 'fixture');
    }
}
