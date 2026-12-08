<?php

namespace Tests\Feature;

use App\Services\QuizOAuth;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class QuizOAuthTest extends TestCase
{
    public function test_providers_are_hidden_until_configured(): void
    {
        config(['services.quiz_oauth' => []]);

        $this->getJson('/api/auth/providers')->assertOk()->assertExactJson(['providers' => []]);
    }

    public function test_google_uses_pkce_and_accepts_the_identity_from_its_token_endpoint(): void
    {
        $this->setProvider('google');
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response([
            'id_token' => $this->token(),
        ])]);

        $oauth = app(QuizOAuth::class);
        parse_str(parse_url($oauth->authorize('google', 'state', 'expected-nonce', 'verifier'), PHP_URL_QUERY), $params);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame('state', $params['state']);
        $this->assertSame(['google'], $oauth->available());
        $this->assertSame('provider-user', $oauth->subject('google', 'code', 'expected-nonce', 'verifier'));
        Http::assertSent(fn (Request $request) => $request['code_verifier'] === 'verifier'
            && $request['grant_type'] === 'authorization_code');
    }

    public function test_apple_uses_its_own_callback_and_token_endpoints(): void
    {
        $this->setProvider('apple');
        Http::preventStrayRequests();
        Http::fake(['https://appleid.apple.com/auth/token' => Http::response([
            'id_token' => $this->token(['iss' => 'https://appleid.apple.com']),
        ])]);

        $oauth = app(QuizOAuth::class);
        parse_str(parse_url($oauth->authorize('apple', 'state', 'expected-nonce', 'unused'), PHP_URL_QUERY), $params);
        $this->assertSame('form_post', $params['response_mode']);
        $this->assertSame('https://example.test/apple', $params['redirect_uri']);
        $this->assertSame('provider-user', $oauth->subject('apple', 'code', 'expected-nonce', 'unused'));
        Http::assertSent(fn (Request $request) => ! isset($request['code_verifier']));
    }

    #[DataProvider('invalidClaims')]
    public function test_wrong_identity_claims_are_rejected(array $claim): void
    {
        $this->setProvider('google');
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response([
            'id_token' => $this->token($claim),
        ])]);

        $this->expectException(RuntimeException::class);
        app(QuizOAuth::class)->subject('google', 'code', 'expected-nonce', 'verifier');
    }

    public static function invalidClaims(): array
    {
        return [
            'wrong nonce' => [['nonce' => 'another-attempt']],
            'wrong client' => [['aud' => 'other-client']],
            'wrong issuer' => [['iss' => 'https://invalid.example']],
            'expired' => [['exp' => 1]],
            'missing subject' => [['sub' => null]],
        ];
    }

    private function setProvider(string $provider): void
    {
        config([
            'services.quiz_oauth' => [
                $provider => [
                    'client_id' => 'quiz-client',
                    'client_secret' => 'test-secret',
                    'redirect_uri' => "https://example.test/{$provider}",
                ],
            ],
        ]);
    }

    private function token(array $overrides = []): string
    {
        $json = json_encode(array_replace([
            'iss' => 'https://accounts.google.com',
            'aud' => 'quiz-client',
            'nonce' => 'expected-nonce',
            'exp' => time() + 60,
            'sub' => 'provider-user',
        ], $overrides), JSON_THROW_ON_ERROR);

        return 'header.'.rtrim(strtr(base64_encode($json), '+/', '-_'), '=').'.signature';
    }
}
