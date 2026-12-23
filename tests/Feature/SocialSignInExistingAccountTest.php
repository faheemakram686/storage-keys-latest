<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactSocialAccount;
use App\Models\Customer;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\CreatesApplication;

/**
 * A customer who signed up with the email form later uses "Sign in with
 * Google / Apple" with the same email: they must land in that same account,
 * on the app and on the website, and keep their password.
 */
class SocialSignInExistingAccountTest extends BaseTestCase
{
    use CreatesApplication;
    use DatabaseTransactions;

    private string $stamp;
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->stamp = 'slx' . uniqid();
        $this->fakeProviders();
    }

    /** @test */
    public function a_form_account_signs_in_with_google_and_apple_on_the_app()
    {
        $contact = $this->formSignUp($this->stamp . '@example.test');

        foreach (['google', 'apple'] as $provider) {
            $this->postJson('/customer-api/customer/social-login', [
                'provider' => $provider,
                'id_token' => $this->token($provider, ['email' => $contact->email]),
            ])->assertOk()
                ->assertJsonPath('is_new_account', false)
                ->assertJsonPath('has_password', true)
                ->assertJsonPath('user.id', $contact->id);
        }

        $this->assertSame(2, ContactSocialAccount::where('contact_id', $contact->id)->count());
        $this->assertSame(1, Contact::where('email', $contact->email)->count());
        $this->assertTrue(Hash::check('Secret123!', $contact->fresh()->password), 'The form password still works.');
    }

    /** @test */
    public function a_form_account_signs_in_with_google_on_the_website()
    {
        $contact = $this->formSignUp($this->stamp . '@example.test');

        $this->post(route('customer.google'), ['credential' => $this->token('google', ['email' => $contact->email])])
            ->assertRedirect('/customer/dashboard');

        $this->assertAuthenticatedAs($contact, 'contact');
    }

    /** @test */
    public function the_email_matches_whatever_its_capital_letters()
    {
        $contact = $this->formSignUp('Mixed.' . $this->stamp . '@Example.test');

        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $this->token('google', ['email' => strtolower($contact->email)]),
        ])->assertOk()->assertJsonPath('user.id', $contact->id);
    }

    /** @test */
    public function only_inactive_accounts_with_the_email_are_still_refused()
    {
        $contact = $this->formSignUp($this->stamp . '@example.test');
        $contact->customer->status = 0;
        $contact->customer->save();

        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $this->token('google', ['email' => $contact->email]),
        ])->assertStatus(403)->assertJsonPath('error_code', 'ACCOUNT_DISABLED');
    }

    /** The same records CustomerRegisterController creates after the OTP is verified. */
    private function formSignUp(string $email): Contact
    {
        $customer = Customer::create([
            'customer_type' => 'individual',
            'customer_name' => 'Form User',
            'company_name' => null,
            'status' => 1,
        ]);

        return Contact::create([
            'customer_id' => $customer->id,
            'first_name' => 'Form',
            'last_name' => 'User',
            'email' => $email,
            'password' => Hash::make('Secret123!'),
            'status' => 1,
            'contact_type' => 'primary',
        ])->fresh();
    }

    private function fakeProviders(): void
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        foreach ([getenv('OPENSSL_CONF') ?: null, dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf'] as $config) {
            if ($config && is_file($config)) {
                $options['config'] = $config;
                break;
            }
        }
        $resource = openssl_pkey_new($options);
        openssl_pkey_export($resource, $private, null, $options);
        $rsa = openssl_pkey_get_details($resource)['rsa'];
        $b64 = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $this->keys = ['private' => $private, 'kid' => 'kid-' . $this->stamp];
        $jwks = ['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $this->keys['kid'], 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]]];

        Config::set('services.google_signin.client_ids', ['google-client-id']);
        Config::set('services.google_signin.web_client_id', 'google-client-id');
        Config::set('services.apple_signin.client_ids', ['apple-client-id']);
        $urls = ['https://www.googleapis.com/oauth2/v3/certs', 'https://appleid.apple.com/auth/keys'];
        foreach ($urls as $url) {
            Cache::forget('social_jwks:' . md5($url));
        }
        Http::fake(array_fill_keys($urls, Http::response($jwks)));
    }

    private function token(string $provider, array $claims): string
    {
        $claims += [
            'sub' => $provider . '-' . $this->stamp,
            'iss' => $provider === 'google' ? 'https://accounts.google.com' : 'https://appleid.apple.com',
            'aud' => "{$provider}-client-id",
            'iat' => time(),
            'exp' => time() + 600,
            'email_verified' => true,
        ];

        return JWT::encode($claims, $this->keys['private'], 'RS256', $this->keys['kid']);
    }
}
