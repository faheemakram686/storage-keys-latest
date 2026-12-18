<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, SparkPost and others. This file provides a same default
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],
    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],
    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],
    'sparkpost' => [
        'secret' => env('SPARKPOST_SECRET'),
    ],
    'ngenius' => [
        'base_url' => env('NGENIUS_BASE_URL', 'https://api-gateway.sandbox.ngenius-payments.com'),
        'auth_url' => env('NGENIUS_AUTH_URL', 'https://api-gateway.sandbox.ngenius-payments.com/identity/auth/access-token'),
        'api_key' => env('NGENIUS_API_KEY'),
        'outlet_reference' => env('NGENIUS_OUTLET_REFERENCE'),
        // Sandbox: ni — Production: networkinternational
        'realm' => env('NGENIUS_REALM', 'ni'),
        // Optional public site base or full URL. Path is always forced to /redirect-response.
        'callback_url' => env('NGENIUS_CALLBACK_URL'),
        'webhook_header' => env('NGENIUS_WEBHOOK_HEADER', 'X-Webhook-Token'),
        'webhook_secret' => env('NGENIUS_WEBHOOK_SECRET'),
    ],


    /*
     * Socialite Credentials
     * Redirect URL's need to be the same as specified on each network you set up this application on
     * as well as conform to the route:
     * http://localhost/public/login/SERVICE
     * Where service can github, facebook, twitter, google, linkedin, or bitbucket
     * Docs: https://github.com/laravel/socialite
     * Make sure 'scopes' and 'with' are arrays, if their are none, use empty arrays []
     */
    'bitbucket' => [
        'active' => env('BITBUCKET_ACTIVE'),
        'client_id' => env('BITBUCKET_CLIENT_ID'),
        'client_secret' => env('BITBUCKET_CLIENT_SECRET'),
        'redirect' => env('BITBUCKET_REDIRECT'),
        'scopes' => [],
        'with' => [],
    ],

    'facebook' => [
        'active' => env('FACEBOOK_ACTIVE'),
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT'),
        'scopes' => [],
        'with' => [],
        'fields' => [],
    ],

    'github' => [
        'active' => env('GITHUB_ACTIVE'),
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT'),
        'scopes' => [],
        'with' => [],
    ],

    'google' => [
        'active' => env('GOOGLE_ACTIVE'),
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT'),
        'scopes' => [],
        'with' => [],
    ],

    'linkedin' => [
        'active' => env('LINKEDIN_ACTIVE'),
        'client_id' => env('LINKEDIN_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
        'redirect' => env('LINKEDIN_REDIRECT'),
        'scopes' => [],
        'with' => [],
        'fields' => [],
    ],

    'twitter' => [
        'active' => env('TWITTER_ACTIVE'),
        'client_id' => env('TWITTER_CLIENT_ID'),
        'client_secret' => env('TWITTER_CLIENT_SECRET'),
        'redirect' => env('TWITTER_REDIRECT'),
        'scopes' => [],
        'with' => [],
    ],

    'mcp_blog' => [
        'token' => env('MCP_BLOG_TOKEN'),
    ],

    // Read-only Google data for the MCP analytics tools. credentials = path of the service account JSON key.
    'google_analytics' => [
        'credentials' => env('GOOGLE_APPLICATION_CREDENTIALS'),
        'ga4_property_id' => env('GA4_PROPERTY_ID'),
        'gsc_site_url' => env('GSC_SITE_URL'),
    ],

    'google_sheets' => [
        'webhook_url' => env('GOOGLE_SHEETS_WEBHOOK_URL'),
    ],

    'recaptcha' => [
        'site_key' => env('RECAPTCHA_SITE_KEY', env('INVISIBLE_RECAPTCHA_SITEKEY')),
        'secret_key' => env('RECAPTCHA_SECRET_KEY', env('INVISIBLE_RECAPTCHA_SECRETKEY')),
    ],

    // Mobile app sign-in. Comma-separated OAuth client IDs the ID token may be issued
    // for: Google iOS/Android/web client IDs, Apple app bundle ID / Services ID.
    // Text messages (phone verification codes). See App\Services\Sms\SmsSender.
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'twilio' => [
            'sid' => env('TWILIO_SID'),
            'token' => env('TWILIO_TOKEN'),
            'from' => env('TWILIO_FROM'),
            'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
        ],
    ],

    'google_signin' => [
        'client_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOOGLE_SIGNIN_CLIENT_IDS', ''))))),
        // The "Web application" OAuth client used by the website's
        // "Continue with Google" button. Its JavaScript origins must list
        // https://storagekeys.com. Empty = the button is hidden.
        'web_client_id' => trim((string) env('GOOGLE_SIGNIN_WEB_CLIENT_ID', '')),
    ],
    'apple_signin' => [
        // ID tokens from the iOS app carry the app's bundle ID as "aud".
        'client_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('APPLE_SIGNIN_CLIENT_IDS', 'com.storagekeys.customer.app'))))),
        // Optional: lets account deletion revoke the user's Apple sign-in
        // (Apple Developer > Keys > a key with "Sign in with Apple" enabled).
        'team_id' => env('APPLE_SIGNIN_TEAM_ID'),
        'key_id' => env('APPLE_SIGNIN_KEY_ID'),
        // The .p8 key's contents, or a path to the .p8 file.
        'private_key' => env('APPLE_SIGNIN_PRIVATE_KEY'),
        'private_key_path' => env('APPLE_SIGNIN_PRIVATE_KEY_PATH'),
    ],
];
