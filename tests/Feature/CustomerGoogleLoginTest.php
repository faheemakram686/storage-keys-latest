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
 * Website "Continue with Google" (routes customer.google*). Tokens are real
 * RS256 JWTs signed with a test key that the faked Google JWKS publishes.
 */
class CustomerGoogleLoginTest extends BaseTestCase
{
    use CreatesApplication;
    use DatabaseTransactions;

    private string $stamp;
    private array $keys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stamp = 'gweb' . uniqid();
        $this->keys = $this->fakeGoogleKeys();
    }

    /** @test */
    public function the_button_shows_only_when_a_web_client_id_is_set()
    {
        $this->get('/customer-login')->assertOk()
            ->assertSee('data-client_id="web-client-id"', false)
            ->assertSee(route('customer.google'), false);
        $this->get('/customer/register')->assertOk()->assertSee('data-client_id="web-client-id"', false);

        Config::set('services.google_signin.web_client_id', '');
        $this->get('/customer-login')->assertOk()->assertDontSee('accounts.google.com/gsi/client', false);
    }

    /** @test */
    public function an_existing_customer_is_signed_in_and_linked()
    {
        $contact = $this->makeContact();

        $this->post(route('customer.google'), ['credential' => $this->token(['email' => $contact->email])])
            ->assertRedirect('/customer/dashboard');

        $this->assertAuthenticatedAs($contact, 'contact');
        $this->assertTrue(ContactSocialAccount::where('contact_id', $contact->id)->where('provider', 'google')->exists());
    }

    /** @test */
    public function an_admin_page_remembered_in_the_session_is_not_where_a_customer_lands()
    {
        $contact = $this->makeContact();

        $this->withSession(['url.intended' => url('/admin/dashboard')])
            ->post(route('customer.google'), ['credential' => $this->token(['email' => $contact->email])])
            ->assertRedirect('/customer/dashboard');
        auth('contact')->logout();

        $this->withSession(['url.intended' => url('/booking')])
            ->post(route('customer.login.post'), ['email' => $contact->email, 'password' => 'secret123'])
            ->assertRedirect(url('/booking'));
        auth('contact')->logout();

        $this->withSession(['url.intended' => url('/admin/users')])
            ->post(route('customer.login.post'), ['email' => $contact->email, 'password' => 'secret123'])
            ->assertRedirect('/customer/dashboard');
        $this->assertAuthenticatedAs($contact, 'contact');
    }

    /** @test */
    public function a_new_customer_chooses_an_account_type_then_is_signed_in()
    {
        $email = $this->stamp . '@gmail.test';

        $this->post(route('customer.google'), ['credential' => $this->token(['email' => $email, 'given_name' => 'Sara', 'family_name' => 'Khan'])])
            ->assertRedirect(route('customer.google.account-type'));
        $this->assertFalse(Contact::where('email', $email)->exists());
        $this->assertGuest('contact');

        $this->get(route('customer.google.account-type'))->assertOk()->assertSee('Sara Khan')->assertSee($email);

        $this->post(route('customer.google.create'), ['customer_type' => 'company'])
            ->assertSessionHasErrors('company_name');

        $this->post(route('customer.google.create'), ['customer_type' => 'company', 'company_name' => 'Khan Traders'])
            ->assertRedirect('/customer/dashboard');

        $contact = Contact::where('email', $email)->firstOrFail();
        $this->assertAuthenticatedAs($contact, 'contact');
        $this->assertSame('company', $contact->customer->customer_type);
        $this->assertSame('Khan Traders', $contact->customer->company_name);

        // Nothing left waiting: the form cannot make a second account.
        auth('contact')->logout();
        $this->post(route('customer.google.create'), ['customer_type' => 'individual'])
            ->assertRedirect(route('customer.login'))->assertSessionHasErrors('google');
        $this->assertSame(1, Contact::where('email', $email)->count());
    }

    /** @test */
    public function bad_tokens_and_disabled_accounts_are_refused()
    {
        $this->post(route('customer.google'), ['credential' => 'not-a-token'])
            ->assertRedirect(route('customer.login'))->assertSessionHasErrors('google');

        $this->post(route('customer.google'), ['credential' => $this->token(['email' => 'x@gmail.test', 'aud' => 'someone-else'])])
            ->assertRedirect(route('customer.login'))->assertSessionHasErrors('google');

        $contact = $this->makeContact();
        $contact->customer->status = 0;
        $contact->customer->save();
        $this->post(route('customer.google'), ['credential' => $this->token(['email' => $contact->email])])
            ->assertRedirect(route('customer.login'))->assertSessionHasErrors('google');

        $this->assertGuest('contact');
    }

    /** @test */
    public function the_app_still_accepts_its_own_client_ids()
    {
        Config::set('services.google_signin.client_ids', ['android-client-id']);
        $contact = $this->makeContact();

        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $this->token(['email' => $contact->email, 'aud' => 'android-client-id']),
        ])->assertOk()->assertJsonPath('user.id', $contact->id);
    }

    /** @test */
    public function customers_are_never_sent_to_the_admin_login()
    {
        // Signed out: a customer page asks for the customer sign-in.
        $this->get('/customer/dashboard')->assertRedirect(route('customer.login'));

        // Signed in: the sign-in page goes to the customer dashboard.
        $this->actingAs($this->makeContact(), 'contact')
            ->get('/customer-login')->assertRedirect('/customer/dashboard');
    }

    /** @test */
    public function an_expired_customer_form_returns_to_the_page_with_a_message()
    {
        $request = \Illuminate\Http\Request::create(route('customer.google'), 'POST', ['credential' => 'x']);
        $request->headers->set('referer', url('/customer-login'));
        $request->setLaravelSession($this->app['session.store']);
        $request->setRouteResolver(fn () => $this->app['router']->getRoutes()->match($request));

        $response = $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)
            ->render($request, new \Illuminate\Session\TokenMismatchException());

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(url('/customer-login'), $response->getTargetUrl());
        $this->assertTrue($this->app['session.store']->get('errors')->has('session'));
    }

    private function makeContact(): Contact
    {
        $email = $this->stamp . uniqid() . '@example.test';
        $customer = new Customer();
        $customer->customer_type = 'individual';
        $customer->customer_name = 'Web Test';
        $customer->email = $email;
        $customer->status = 1;
        $customer->is_deleted = 0;
        $customer->save();

        $contact = Contact::create([
            'customer_id' => $customer->id,
            'first_name' => 'Web',
            'last_name' => 'Test',
            'email' => $email,
            'contact_type' => 'primary',
            'status' => 1,
        ]);
        $contact->password = Hash::make('secret123');
        $contact->save();

        return $contact->fresh();
    }

    private function fakeGoogleKeys(): array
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
        $kid = 'kid-' . $this->stamp;

        // Only the website's client ID: the app's IDs are not needed for it.
        Config::set('services.google_signin.client_ids', []);
        Config::set('services.google_signin.web_client_id', 'web-client-id');
        $url = 'https://www.googleapis.com/oauth2/v3/certs';
        Cache::forget('social_jwks:' . md5($url));
        Http::fake([$url => Http::response(['keys' => [[
            'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid, 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e']),
        ]]])]);

        return ['private' => $private, 'kid' => $kid];
    }

    private function token(array $claims): string
    {
        $claims += [
            'sub' => 'g-' . $this->stamp,
            'iss' => 'https://accounts.google.com',
            'aud' => 'web-client-id',
            'iat' => time(),
            'exp' => time() + 600,
            'email_verified' => true,
        ];

        return JWT::encode($claims, $this->keys['private'], 'RS256', $this->keys['kid']);
    }
}
