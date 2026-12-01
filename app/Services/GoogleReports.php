<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Read-only calls to the Google Analytics 4 Data API and the Search Console API, signed in with a
 * service account (config services.google_analytics). The account must be added as a viewer of the
 * GA4 property and as a user of the Search Console property.
 */
class GoogleReports
{
    private const SCOPES = 'https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** @return list<string> the .env settings still missing for 'ga4' or 'gsc' */
    public function missing(string $service): array
    {
        $missing = [];
        if (!$this->keyPath()) {
            $missing[] = 'GOOGLE_APPLICATION_CREDENTIALS (path of the service account JSON key on the server)';
        }
        if ($service === 'ga4' && !config('services.google_analytics.ga4_property_id')) {
            $missing[] = 'GA4_PROPERTY_ID';
        }
        if ($service === 'gsc' && !config('services.google_analytics.gsc_site_url')) {
            $missing[] = 'GSC_SITE_URL (https://storagekeys.com/ or sc-domain:storagekeys.com, as shown in Search Console)';
        }

        return $missing;
    }

    /** GA4 runReport. */
    public function analytics(array $body): array
    {
        $property = preg_replace('/\D/', '', (string) config('services.google_analytics.ga4_property_id'));

        return $this->post('https://analyticsdata.googleapis.com/v1beta/properties/' . $property . ':runReport', $body);
    }

    /** Search Console searchAnalytics.query. */
    public function search(array $body): array
    {
        $site = rawurlencode((string) config('services.google_analytics.gsc_site_url'));

        return $this->post('https://searchconsole.googleapis.com/webmasters/v3/sites/' . $site . '/searchAnalytics/query', $body);
    }

    private function post(string $url, array $body): array
    {
        $response = Http::timeout(30)->withToken($this->token())->acceptJson()->post($url, $body);
        if (!$response->successful()) {
            throw new RuntimeException('Google returned HTTP ' . $response->status() . ': ' . ($response->json('error.message') ?: 'no details'));
        }

        return (array) $response->json();
    }

    private function keyPath(): ?string
    {
        $path = trim((string) config('services.google_analytics.credentials'));
        if ($path === '') {
            return null;
        }
        foreach ([$path, base_path($path)] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function token(): string
    {
        $key = json_decode((string) file_get_contents((string) $this->keyPath()), true);
        if (empty($key['client_email']) || empty($key['private_key'])) {
            throw new RuntimeException('The credentials file is not a service account JSON key.');
        }

        return Cache::remember('google-reports-token:' . md5($key['client_email'] . $key['private_key']), 3000, function () use ($key) {
            $now = time();
            $encode = static fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $unsigned = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $encode(json_encode([
                'iss' => $key['client_email'],
                'scope' => self::SCOPES,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));
            if (!openssl_sign($unsigned, $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('The private key in the credentials file could not be used.');
            }

            $response = Http::timeout(30)->asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned . '.' . $encode($signature),
            ]);
            if (!$response->successful() || !$response->json('access_token')) {
                throw new RuntimeException('Google sign-in failed: ' . ($response->json('error_description') ?: 'HTTP ' . $response->status()));
            }

            return (string) $response->json('access_token');
        });
    }
}
