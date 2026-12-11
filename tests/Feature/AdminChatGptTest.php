<?php

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminChatGptTest extends TestCase
{
    use RefreshDatabase;

    public function test_draft_sidebar_requires_normal_admin_login_and_supports_json_without_a_plan(): void
    {
        Http::preventStrayRequests();
        $this->get('/admin/chatgpt/connect')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertDontSee('AI drafts');
        $this->login();
        $this->get('/admin/questions/new')->assertOk()->assertSee('AI drafts')->assertSee('Paste or edit JSON')
            ->assertDontSee('Continue with ChatGPT');
        $this->postJson('/admin/chatgpt/message', [])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_approved_chatgpt_connection_requires_plan_consent_and_only_returns_drafts(): void
    {
        $this->login();
        config(['services.chatgpt_plan' => [
            'client_id' => 'oaiapp_test',
            'callback' => 'http://localhost/admin/chatgpt/callback',
            'model' => null,
        ]]);

        $opensslConfig = tempnam(sys_get_temp_dir(), 'foot90-openssl-');
        file_put_contents($opensslConfig, "[req]\ndistinguished_name = dn\n[dn]\ncommonName = Foot90 test\n");
        try {
            $privateKey = openssl_pkey_new([
                'config' => $opensslConfig, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048,
            ]);
            $this->assertNotFalse($privateKey);
        } finally {
            unlink($opensslConfig);
        }
        $rsa = openssl_pkey_get_details($privateKey)['rsa'];
        $keys = ['keys' => [[
            'alg' => 'RS256', 'kty' => 'RSA', 'kid' => 'test-key',
            'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]];
        $scope = 'openid email offline_access';
        $attempt = [];
        $draft = 'Example draft';
        Http::fake(function (Request $request) use (&$attempt, &$scope, $privateKey, $keys, $draft) {
            return match ($request->url()) {
                'https://auth.openai.com/api/accounts/oauth/token' => Http::response([
                    'id_token' => JWT::encode([
                        'iss' => 'https://auth.openai.com', 'aud' => 'oaiapp_test', 'sub' => 'test-account',
                        'email' => 'editor@example.invalid', 'nonce' => $attempt['nonce'], 'exp' => now()->addMinutes(5)->timestamp,
                    ], $privateKey, 'RS256', 'test-key'),
                    'scope' => $scope, 'access_token' => 'fake-plan-access', 'refresh_token' => 'fake-refresh', 'expires_in' => 3600,
                ]),
                'https://auth.openai.com/.well-known/jwks.json' => Http::response($keys),
                'https://api.openai.com/v1/models' => Http::response(['models' => [['visibility' => 'list', 'slug' => 'available-model']]]),
                'https://api.openai.com/v1/responses' => Http::response(
                    'data: '.json_encode(['type' => 'response.output_text.delta', 'delta' => $draft])."\n\n".'data: {"type":"response.completed"}'."\n\n",
                    200, ['Content-Type' => 'text/event-stream'],
                ),
            };
        });

        $connect = '/admin/chatgpt/connect?screen=daily&day=2026-12-15';
        $return = '/admin/daily?ai=1&day=2026-12-15';
        parse_str(parse_url($this->get($connect)->headers->get('Location'), PHP_URL_QUERY), $attempt);
        $this->assertSame('S256', $attempt['code_challenge_method']);
        $this->assertStringContainsString('chatgpt.tokens.use.direct', $attempt['scope']);
        $this->get('/admin/chatgpt/callback?code=first&state='.urlencode($attempt['state']))->assertRedirect($return);
        $this->get($return)->assertSee('did not grant permission');
        $this->postJson('/admin/chatgpt/message', [])->assertForbidden();

        $scope .= ' resource.invoke chatgpt.tokens.use.direct';
        parse_str(parse_url($this->get($connect)->headers->get('Location'), PHP_URL_QUERY), $attempt);
        $callback = '/admin/chatgpt/callback?code=second&state='.urlencode($attempt['state']);
        $this->get($callback)->assertRedirect($return);
        $this->get($return)->assertSee('editor@example.invalid')->assertDontSee('fake-plan-access');

        $this->postJson('/admin/chatgpt/message', ['daily' => true, 'messages' => [['role' => 'user', 'content' => 'Draft one question.']]])
            ->assertExactJson(['text' => $draft]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openai.com/v1/responses'
            && $request->hasHeader('Authorization', 'Bearer fake-plan-access')
            && $request['stream'] === true && $request['store'] === false);
        $this->assertDatabaseCount('daily_quiz_plans', 0);
        $this->assertDatabaseCount('questions', 0);

        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'draft-test-password']);
        $this->postJson('/admin/chatgpt/message', [])->assertForbidden();
    }

    private function login(): void
    {
        $this->artisan('quiz-admin:password')->expectsQuestion('Dashboard password', 'draft-test-password')->assertSuccessful();
        $this->post('/admin/login', ['username' => 'qla.dev', 'password' => 'draft-test-password'])->assertRedirect('/admin');
    }
}
