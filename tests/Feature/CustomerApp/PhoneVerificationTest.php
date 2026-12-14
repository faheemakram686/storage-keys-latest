<?php

namespace Tests\Feature\CustomerApp;

use App\Models\Contact;
use App\Models\Customer;
use App\Services\Sms\SmsSender;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\CreatesApplication;

/**
 * Mobile number verification by SMS code (POST /phone/send-otp, /phone/verify-otp).
 * Runs inside a transaction; nothing is left in the database.
 */
class PhoneVerificationTest extends BaseTestCase
{
    use CreatesApplication;
    use DatabaseTransactions;

    private string $stamp;
    private object $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stamp = 'phv' . uniqid();
        $this->sms = new class extends SmsSender {
            public array $sent = [];
            public function isConfigured(): bool { return true; }
            public function send(string $to, string $message): bool { $this->sent[] = compact('to', 'message'); return true; }
        };
        $this->app->instance(SmsSender::class, $this->sms);
    }

    /** @test */
    public function a_customer_verifies_a_mobile_number_with_an_sms_code()
    {
        [$customer, $contact] = $this->makeCustomer();
        $tail = $this->tail();

        $this->postJson('/customer-api/customer/login', ['login' => $contact->email, 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('user.phone_verified', false)->assertJsonPath('user.email_is_private_relay', false);

        $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => 'call me'])
            ->assertStatus(422)->assertJsonPath('error_code', 'INVALID_PHONE')->assertJsonStructure(['errors' => ['phone']]);

        $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => '050 ' . $tail])
            ->assertOk()
            ->assertJsonPath('phone', '+97150' . $tail)
            ->assertJsonPath('already_verified', false)
            ->assertJsonPath('expires_in', 300)
            ->assertJsonPath('resend_in', 60);
        $this->assertCount(1, $this->sms->sent);
        $this->assertSame('+97150' . $tail, $this->sms->sent[0]['to']);
        preg_match('/\b(\d{6})\b/', $this->sms->sent[0]['message'], $m);
        $code = $m[1];

        // A second code within a minute is refused, with Retry-After.
        $wait = $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => '+971 50 ' . $tail])
            ->assertStatus(429)->assertJsonPath('error_code', 'TOO_MANY_REQUESTS');
        $this->assertGreaterThan(0, (int) $wait->headers->get('Retry-After'));
        $this->assertCount(1, $this->sms->sent);

        $this->asCustomer($contact)->postJson('/customer-api/phone/verify-otp', ['code' => '12'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['code']]);
        $wrong = $code === '111111' ? '222222' : '111111';
        $this->asCustomer($contact)->postJson('/customer-api/phone/verify-otp', ['code' => $wrong])
            ->assertStatus(422)->assertJsonPath('error_code', 'INVALID_CODE');

        $this->asCustomer($contact)->postJson('/customer-api/phone/verify-otp', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('phone_verified', true)
            ->assertJsonPath('phone', '+97150' . $tail)
            ->assertJsonPath('user.phone_verified', true);
        $this->assertNotNull(Contact::find($contact->id)->phone_verified_at);
        $this->assertSame('+97150' . $tail, Customer::find($customer->id)->phone);

        // The code works once.
        $this->asCustomer($contact)->postJson('/customer-api/phone/verify-otp', ['code' => $code])
            ->assertStatus(422)->assertJsonPath('error_code', 'CODE_EXPIRED');

        // Asking again for the same number needs no SMS.
        $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => '0' . '50' . $tail])
            ->assertOk()->assertJsonPath('already_verified', true);
        $this->assertCount(1, $this->sms->sent);

        // Sign-in by the verified number, and the flag in the sign-in answer.
        $this->postJson('/customer-api/customer/login', ['login' => '050' . $tail, 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('user.phone_verified', true);

        // A different number in the profile has to be verified again.
        $this->asCustomer($contact)->postJson('/customer-api/update-profile', [
            'first_name' => 'App', 'last_name' => 'Test', 'email' => $contact->email, 'phone' => '+971 50 ' . $tail,
        ])->assertOk()->assertJsonPath('user.phone_verified', true);
        $this->asCustomer($contact)->postJson('/customer-api/update-profile', [
            'first_name' => 'App', 'last_name' => 'Test', 'email' => $contact->email, 'phone' => '+971 55 ' . $this->tail(),
        ])->assertOk()->assertJsonPath('user.phone_verified', false);
        $this->assertNull(Contact::find($contact->id)->phone_verified_at);
    }

    /** @test */
    public function a_number_of_another_account_is_refused_but_one_left_by_a_deleted_customer_is_not()
    {
        $tail = $this->tail();
        [, $owner] = $this->makeCustomer(['phone' => '+971 50 ' . $tail]);
        [, $contact] = $this->makeCustomer();

        $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => '050' . $tail])
            ->assertStatus(409)->assertJsonPath('error_code', 'PHONE_IN_USE');
        $this->assertCount(0, $this->sms->sent);

        // Staff deleted the owner's customer: the number is free.
        Customer::where('id', $owner->customer_id)->update(['is_deleted' => 1]);
        $this->app['auth']->forgetGuards();
        $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => '050' . $tail])->assertOk();
    }

    /** @test */
    public function five_wrong_codes_end_the_code()
    {
        [, $contact] = $this->makeCustomer();
        $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => '+971 52 ' . $this->tail()])->assertOk();
        preg_match('/\b(\d{6})\b/', $this->sms->sent[0]['message'], $m);
        $wrong = $m[1] === '111111' ? '222222' : '111111';

        for ($i = 1; $i <= 4; $i++) {
            $this->asCustomer($contact)->postJson('/customer-api/phone/verify-otp', ['code' => $wrong])
                ->assertStatus(422)->assertJsonPath('error_code', 'INVALID_CODE');
        }
        $this->asCustomer($contact)->postJson('/customer-api/phone/verify-otp', ['code' => $wrong])
            ->assertStatus(429)->assertJsonPath('error_code', 'TOO_MANY_ATTEMPTS');
        $this->asCustomer($contact)->postJson('/customer-api/phone/verify-otp', ['code' => $m[1]])
            ->assertStatus(422)->assertJsonPath('error_code', 'CODE_EXPIRED');
    }

    /** @test */
    public function without_an_sms_provider_the_app_is_told_so()
    {
        $this->app->forgetInstance(SmsSender::class);
        Config::set('services.sms.driver', 'twilio');
        Config::set('services.sms.twilio.sid', null);
        [, $contact] = $this->makeCustomer();

        $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => '+971 50 ' . $this->tail()])
            ->assertStatus(503)->assertJsonPath('error_code', 'SMS_NOT_CONFIGURED');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->postJson('/customer-api/phone/send-otp', ['phone' => '+971 50 ' . $this->tail()])->assertStatus(401);
    }

    /** @test */
    public function twilio_gets_the_number_and_the_code()
    {
        $this->app->forgetInstance(SmsSender::class);
        Config::set('services.sms.driver', 'twilio');
        Config::set('services.sms.twilio', ['sid' => 'AC123', 'token' => 'tok', 'from' => 'StorageKeys', 'messaging_service_sid' => null]);
        Http::fake(['api.twilio.com/*' => Http::sequence()
            ->push(['sid' => 'SM1'], 201)
            ->push(['code' => 21211, 'message' => 'Invalid To'], 400)]);
        [, $contact] = $this->makeCustomer();
        $tail = $this->tail();

        $this->asCustomer($contact)->postJson('/customer-api/phone/send-otp', ['phone' => '+971 50 ' . $tail])->assertOk();

        Http::assertSent(fn ($request) => $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json'
            && $request['To'] === '+97150' . $tail
            && $request['From'] === 'StorageKeys'
            && preg_match('/StorageKeys verification code is \d{6}/', $request['Body']));

        // Twilio refuses: the app gets SMS_SEND_FAILED, not Twilio's message.
        [, $other] = $this->makeCustomer();
        $this->app['auth']->forgetGuards();
        $this->asCustomer($other)->postJson('/customer-api/phone/send-otp', ['phone' => '+971 56 ' . $this->tail()])
            ->assertStatus(503)->assertJsonPath('error_code', 'SMS_SEND_FAILED')->assertJsonMissing(['message' => 'Invalid To']);
    }

    /** @test */
    public function an_apple_relay_email_is_flagged()
    {
        [, $contact] = $this->makeCustomer(['email' => $this->stamp . '@privaterelay.appleid.com']);

        $this->postJson('/customer-api/customer/login', ['login' => $contact->email, 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('user.email_is_private_relay', true)->assertJsonPath('user.phone_verified', false);
    }

    // ----------------------------------------------------------------

    private function tail(): string
    {
        return (string) random_int(1000000, 9999999);
    }

    private function asCustomer(Contact $contact): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($contact->createToken('API TOKEN')->plainTextToken);
    }

    /** @return array{0: Customer, 1: Contact} */
    private function makeCustomer(array $values = []): array
    {
        $email = $values['email'] ?? ($this->stamp . uniqid() . '@example.test');
        $customer = new Customer();
        $customer->customer_type = 'individual';
        $customer->customer_name = 'App Test';
        $customer->email = $email;
        $customer->status = 1;
        $customer->is_deleted = 0;
        $customer->save();

        $contact = Contact::create([
            'customer_id' => $customer->id,
            'first_name' => 'App',
            'last_name' => 'Test',
            'email' => $email,
            'contact_type' => 'primary',
            'status' => 1,
        ]);
        $contact->password = Hash::make('secret123');
        if (isset($values['phone'])) {
            $contact->phone = $values['phone'];
        }
        $contact->save();

        return [$customer->fresh(), $contact->fresh()];
    }
}
