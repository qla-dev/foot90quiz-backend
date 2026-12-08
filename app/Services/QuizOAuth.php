<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class QuizOAuth
{
    private const PROVIDERS = [
        'google' => [
            'issuer' => 'https://accounts.google.com',
            'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
        ],
        'apple' => [
            'issuer' => 'https://appleid.apple.com',
            'authorize' => 'https://appleid.apple.com/auth/authorize',
            'token' => 'https://appleid.apple.com/auth/token',
        ],
    ];

    public function available(): array
    {
        return array_values(array_filter(array_keys(self::PROVIDERS), $this->configured(...)));
    }

    public function configured(string $provider): bool
    {
        $config = config("services.quiz_oauth.{$provider}", []);

        return isset(self::PROVIDERS[$provider])
            && ! empty($config['client_id'])
            && ! empty($config['client_secret'])
            && str_starts_with($config['redirect_uri'] ?? '', 'https://');
    }

    public function authorize(string $provider, string $state, string $nonce, string $verifier): string
    {
        $config = config("services.quiz_oauth.{$provider}");
        $params = [
            'client_id' => $config['client_id'],
            'redirect_uri' => $config['redirect_uri'],
            'response_type' => 'code',
            'state' => $state,
            'nonce' => $nonce,
        ];

        if ($provider === 'google') {
            $params += [
                'scope' => 'openid',
                'code_challenge_method' => 'S256',
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
                'prompt' => 'select_account',
            ];
        } else {
            $params['response_mode'] = 'form_post';
        }

        return self::PROVIDERS[$provider]['authorize'].'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function subject(string $provider, string $code, string $nonce, string $verifier): string
    {
        $config = config("services.quiz_oauth.{$provider}");
        $params = [
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'redirect_uri' => $config['redirect_uri'],
            'grant_type' => 'authorization_code',
            'code' => $code,
        ];
        if ($provider === 'google') {
            $params['code_verifier'] = $verifier;
        }

        // Accept ID tokens exclusively from the provider's TLS-protected token endpoint.
        // OpenID Connect Core §3.1.3.7 permits TLS validation in this code-exchange flow.
        $response = Http::asForm()->acceptJson()->withoutRedirecting()->timeout(10)
            ->post(self::PROVIDERS[$provider]['token'], $params);
        $token = $response->json('id_token');
        $parts = is_string($token) ? explode('.', $token) : [];
        $body = count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/'), true) : false;
        $claims = $body !== false ? json_decode($body, true) : null;
        $issuer = $claims['iss'] ?? null;
        $subject = $claims['sub'] ?? null;

        if (! $response->successful()
            || ($issuer !== self::PROVIDERS[$provider]['issuer'] && ! ($provider === 'google' && $issuer === 'accounts.google.com'))
            || ($claims['aud'] ?? null) !== $config['client_id']
            || ! is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
            || ! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])
            || ! is_string($subject) || $subject === '' || strlen($subject) > 255) {
            throw new RuntimeException('The provider did not verify this sign-in.');
        }

        return $subject;
    }
}
