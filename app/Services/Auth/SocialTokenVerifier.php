<?php

namespace App\Services\Auth;

use App\Models\ContactSocialAccount;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Checks a Google or Apple ID token sent by the mobile app: signature
 * (provider's public keys), issuer, audience (our client IDs) and expiry.
 */
class SocialTokenVerifier
{
    private const PROVIDERS = [
        ContactSocialAccount::PROVIDER_GOOGLE => [
            'jwks_url' => 'https://www.googleapis.com/oauth2/v3/certs',
            'issuers' => ['accounts.google.com', 'https://accounts.google.com'],
            'config' => 'services.google_signin.client_ids',
        ],
        ContactSocialAccount::PROVIDER_APPLE => [
            'jwks_url' => 'https://appleid.apple.com/auth/keys',
            'issuers' => ['https://appleid.apple.com'],
            'config' => 'services.apple_signin.client_ids',
        ],
    ];

    public function isConfigured(string $provider): bool
    {
        return isset(self::PROVIDERS[$provider]) && !empty($this->clientIds($provider));
    }

    /** Client IDs a token may be issued for: the app's, plus the website's for Google. */
    public function clientIds(string $provider): array
    {
        if (!isset(self::PROVIDERS[$provider])) {
            return [];
        }

        $ids = (array) config(self::PROVIDERS[$provider]['config']);
        if ($provider === ContactSocialAccount::PROVIDER_GOOGLE) {
            $ids[] = (string) config('services.google_signin.web_client_id');
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * @return array{sub: string, email: ?string, email_verified: bool, first_name: ?string, last_name: ?string}
     *
     * @throws RuntimeException when the token is not valid for this app.
     */
    public function verify(string $provider, string $idToken): array
    {
        $settings = self::PROVIDERS[$provider] ?? null;
        if (!$settings) {
            throw new RuntimeException('Unsupported provider.');
        }

        try {
            $claims = $this->decode($idToken, $settings['jwks_url'], false);
        } catch (\UnexpectedValueException $e) {
            // The provider may have rotated its keys since we cached them.
            if (!str_contains($e->getMessage(), '"kid"')) {
                throw new RuntimeException('Invalid ID token: ' . $e->getMessage(), 0, $e);
            }
            $claims = $this->decode($idToken, $settings['jwks_url'], true);
        }

        if (!in_array($claims['iss'] ?? null, $settings['issuers'], true)) {
            throw new RuntimeException('Invalid ID token issuer.');
        }

        $audiences = (array) ($claims['aud'] ?? []);
        if (!array_intersect($audiences, $this->clientIds($provider))) {
            throw new RuntimeException('ID token was not issued for this app.');
        }

        if (empty($claims['sub'])) {
            throw new RuntimeException('ID token has no subject.');
        }

        $emailVerified = $claims['email_verified'] ?? false;

        return [
            'sub' => (string) $claims['sub'],
            'email' => isset($claims['email']) ? strtolower(trim((string) $claims['email'])) : null,
            'email_verified' => $emailVerified === true || $emailVerified === 'true',
            'first_name' => $claims['given_name'] ?? null,
            'last_name' => $claims['family_name'] ?? null,
        ];
    }

    private function decode(string $idToken, string $jwksUrl, bool $freshKeys): array
    {
        $keys = JWK::parseKeySet($this->jwks($jwksUrl, $freshKeys), 'RS256');

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = 60;
        try {
            return (array) JWT::decode($idToken, $keys);
        } catch (\UnexpectedValueException $e) {
            if (!$freshKeys) {
                throw $e;
            }
            throw new RuntimeException('Invalid ID token: ' . $e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            throw new RuntimeException('Invalid ID token: ' . $e->getMessage(), 0, $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }
    }

    /** The provider's public keys, cached for six hours. */
    private function jwks(string $url, bool $fresh = false): array
    {
        $jwks = $fresh ? null : Cache::get('social_jwks:' . md5($url));
        if (is_array($jwks) && !empty($jwks['keys'])) {
            return $jwks;
        }

        $response = Http::timeout(10)->acceptJson()->get($url);
        $jwks = $response->successful() ? $response->json() : null;
        if (!is_array($jwks) || empty($jwks['keys'])) {
            throw new RuntimeException('Could not load the sign-in provider keys.');
        }

        Cache::put('social_jwks:' . md5($url), $jwks, now()->addHours(6));

        return $jwks;
    }
}
