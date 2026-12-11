<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ChatGptPlan
{
    private const ISSUER = 'https://auth.openai.com';

    private const API = 'https://api.openai.com/v1';

    private const PLAN_SCOPES = ['chatgpt.tokens.use.direct', 'resource.invoke'];

    public function configured(): bool
    {
        return filled(config('services.chatgpt_plan.client_id')) && filled(config('services.chatgpt_plan.callback'));
    }

    public function authorize(array $attempt): string
    {
        return self::ISSUER.'/api/accounts/authorize?'.http_build_query([
            'client_id' => config('services.chatgpt_plan.client_id'),
            'redirect_uri' => config('services.chatgpt_plan.callback'),
            'response_type' => 'code',
            'scope' => implode(' ', ['openid', 'email', 'offline_access', ...self::PLAN_SCOPES]),
            'resource' => self::API,
            'state' => $attempt['state'],
            'nonce' => $attempt['nonce'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $attempt['verifier'], true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $code, array $attempt): ?array
    {
        $tokens = $this->tokens([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $attempt['verifier'],
            'redirect_uri' => config('services.chatgpt_plan.callback'),
        ]);
        $keys = Cache::remember('foot90-chatgpt-signing-keys', now()->addMinutes(10),
            fn () => Http::timeout(10)->get(self::ISSUER.'/.well-known/jwks.json')->throw()->json());
        $identity = JWT::decode($tokens['id_token'] ?? '', JWK::parseKeySet($keys, 'RS256'));
        $clientId = config('services.chatgpt_plan.client_id');
        $audiences = (array) ($identity->aud ?? []);
        if (($identity->iss ?? null) !== self::ISSUER || ! in_array($clientId, $audiences, true) ||
            (count($audiences) > 1 && ($identity->azp ?? null) !== $clientId) ||
            ($identity->nonce ?? null) !== $attempt['nonce'] || empty($identity->sub) || empty($identity->exp)) {
            throw new RuntimeException('Unverified ChatGPT account.');
        }

        if (! $this->hasPlanAccess($tokens)) {
            return null;
        }

        return $this->credentials($tokens) + ['account' => $identity->email ?? 'ChatGPT account'];
    }

    public function renew(array $connection): array
    {
        $tokens = $this->tokens(['grant_type' => 'refresh_token', 'refresh_token' => $connection['refresh']]);
        if (isset($tokens['scope']) && ! $this->hasPlanAccess($tokens)) {
            throw new RuntimeException('ChatGPT plan permission has changed.');
        }

        return $this->credentials($tokens, $connection['refresh']) + $connection;
    }

    public function draft(string $accessToken, array $messages, bool $daily): string
    {
        $client = Http::withToken($accessToken)->connectTimeout(10)->timeout(90);
        $model = config('services.chatgpt_plan.model');
        if (! $model) {
            $model = collect($client->get(self::API.'/models')->throw()->json('models') ?? [])
                ->first(fn (array $model) => ($model['visibility'] ?? null) === 'list' && filled($model['slug'] ?? null))['slug'] ?? null;
        }
        if (! $model) {
            throw new RuntimeException('No model is available to this ChatGPT account.');
        }

        $format = 'For drafts, return a JSON array of objects with prompt, options (four strings), answer (correct option index, 0 to 3), fact (answer explanation), difficulty (1 easy, 2 medium, 3 hard), and cat (category). Use plausible distractors and exactly one correct answer.';
        $context = $daily
            ? 'Write original questions exclusive to the daily round. A full round has exactly 2 easy, 2 medium and 6 hard questions. Limit each prompt to 400 characters and each fact to 600.'
            : 'Draft questions for the football question bank. Limit each prompt to 500 characters and each fact to 1500.';
        $response = $client->accept('text/event-stream')->withOptions(['stream' => true, 'read_timeout' => 40])
            ->post(self::API.'/responses', [
                'model' => $model,
                'instructions' => "You help Foot90 Quiz admins draft football trivia. Never claim to save or publish. {$context} {$format} Limit each option to 200 characters. Return only JSON when drafting questions, or concise text when answering other questions. Avoid guessing about football facts.",
                'input' => $messages,
                'store' => false,
                'stream' => true,
            ])->throw();

        $stream = $response->toPsrResponse()->getBody();
        $text = '';
        try {
            while (! $stream->eof()) {
                $line = Utils::readLine($stream);
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }
                $event = json_decode(trim(substr($line, 5)), true);
                $type = $event['type'] ?? null;
                if ($type === 'response.output_text.delta') {
                    $text .= $event['delta'] ?? '';
                }
                if ($type === 'response.completed' && trim($text) !== '') {
                    return $text;
                }
                if (strlen($text) > 60000 || in_array($type, ['response.failed', 'response.incomplete', 'error'], true)) {
                    break;
                }
            }
        } finally {
            $stream->close();
        }

        throw new RuntimeException('ChatGPT did not complete the draft.');
    }

    private function tokens(array $params): array
    {
        $client = Http::asForm()->acceptJson()->timeout(20);
        $clientId = config('services.chatgpt_plan.client_id');
        $secret = config('services.chatgpt_plan.client_secret');
        if ($secret && config('services.chatgpt_plan.auth_method') === 'client_secret_basic') {
            $client->withBasicAuth($clientId, $secret);
        } else {
            $params['client_id'] = $clientId;
            if ($secret) {
                $params['client_secret'] = $secret;
            }
        }

        return $client->post(self::ISSUER.'/api/accounts/oauth/token', $params + ['resource' => self::API])->throw()->json();
    }

    private function hasPlanAccess(array $tokens): bool
    {
        return array_diff(self::PLAN_SCOPES, preg_split('/\s+/', trim($tokens['scope'] ?? ''))) === [];
    }

    private function credentials(array $tokens, ?string $previousRefresh = null): array
    {
        if (empty($tokens['access_token']) || (int) ($tokens['expires_in'] ?? 0) < 1) {
            throw new RuntimeException('ChatGPT did not issue usable access.');
        }

        return [
            'access' => $tokens['access_token'],
            'refresh' => $tokens['refresh_token'] ?? $previousRefresh,
            'expires' => now()->timestamp + (int) $tokens['expires_in'],
        ];
    }
}
