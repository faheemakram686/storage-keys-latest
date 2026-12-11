<?php

namespace App\Services\Auth;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Revokes a user's Sign in with Apple authorisation when they delete their
 * account, as Apple requires for accounts created with Sign in with Apple.
 *
 * The app sends a fresh authorization code from the Apple SDK. We exchange it
 * for a token, then revoke that token. Needs the Apple key settings in
 * config/services.php (apple_signin.team_id, key_id, private_key[_path]).
 * Never throws: a failed revoke must not stop the account deletion.
 */
class AppleTokenRevoker
{
    private const TOKEN_URL = 'https://appleid.apple.com/auth/token';
    private const REVOKE_URL = 'https://appleid.apple.com/auth/revoke';

    public function isConfigured(): bool
    {
        return $this->clientId() !== null
            && config('services.apple_signin.team_id')
            && config('services.apple_signin.key_id')
            && $this->privateKey() !== null;
    }

    /** @return bool true when Apple confirmed the revoke */
    public function revokeWithAuthorizationCode(string $authorizationCode): bool
    {
        if (!$this->isConfigured()) {
            Log::info('Apple token revoke skipped: Sign in with Apple key is not configured.');

            return false;
        }

        try {
            $clientId = $this->clientId();
            $secret = $this->clientSecret($clientId);

            $tokenResponse = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
                'client_id' => $clientId,
                'client_secret' => $secret,
                'code' => $authorizationCode,
                'grant_type' => 'authorization_code',
            ]);
            if (!$tokenResponse->successful()) {
                Log::warning('Apple token exchange failed', ['status' => $tokenResponse->status(), 'error' => $tokenResponse->json('error')]);

                return false;
            }

            $token = $tokenResponse->json('refresh_token') ?: $tokenResponse->json('access_token');
            $hint = $tokenResponse->json('refresh_token') ? 'refresh_token' : 'access_token';
            if (!$token) {
                return false;
            }

            $revoke = Http::asForm()->timeout(10)->post(self::REVOKE_URL, [
                'client_id' => $clientId,
                'client_secret' => $secret,
                'token' => $token,
                'token_type_hint' => $hint,
            ]);
            if (!$revoke->successful()) {
                Log::warning('Apple token revoke failed', ['status' => $revoke->status()]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Apple token revoke error', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** Short-lived ES256 client secret signed with the Sign in with Apple key. */
    private function clientSecret(string $clientId): string
    {
        $now = time();

        return JWT::encode([
            'iss' => (string) config('services.apple_signin.team_id'),
            'iat' => $now,
            'exp' => $now + 300,
            'aud' => 'https://appleid.apple.com',
            'sub' => $clientId,
        ], $this->privateKey(), 'ES256', (string) config('services.apple_signin.key_id'));
    }

    private function clientId(): ?string
    {
        $ids = (array) config('services.apple_signin.client_ids', []);

        return $ids[0] ?? null;
    }

    private function privateKey(): ?string
    {
        $key = trim((string) config('services.apple_signin.private_key'));
        if ($key === '') {
            $path = (string) config('services.apple_signin.private_key_path');
            if ($path !== '' && is_file($path)) {
                $key = trim((string) file_get_contents($path));
            }
        }
        if ($key === '') {
            return null;
        }

        // Allow the key on one line in .env with "\n" for line breaks.
        return str_replace('\n', "\n", $key);
    }
}
