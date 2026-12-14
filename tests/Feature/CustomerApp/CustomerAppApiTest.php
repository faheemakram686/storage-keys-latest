<?php

namespace Tests\Feature\CustomerApp;

use App\Mail\Contact\CustomerOtpMail;
use App\Models\Contact;
use App\Models\ContactSocialAccount;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\MoveInRequest;
use App\Models\Payment;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Tests\CreatesApplication;

/**
 * Customer mobile app API (routes/customer_api.php).
 *
 * Uses DatabaseTransactions only (no RefreshDatabase), so every test's rows
 * are rolled back and the local database is left as it was.
 */
class CustomerAppApiTest extends BaseTestCase
{
    use CreatesApplication;
    use DatabaseTransactions;

    private string $stamp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stamp = 'capp' . uniqid();
    }

    // ---------------------------------------------------------------- login

    /** @test */
    public function login_with_email_still_works_with_the_old_email_field()
    {
        [, $contact] = $this->makeCustomer(['password' => 'secret123']);

        $this->postJson('/customer-api/customer/login', ['email' => $contact->email, 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('user.id', $contact->id)
            ->assertJsonStructure(['token', 'user' => ['customer']]);
    }

    /** @test */
    public function login_accepts_an_email_or_phone_number_in_the_login_field()
    {
        [, $contact] = $this->makeCustomer(['password' => 'secret123', 'phone' => '+971 50 ' . $this->uniquePhoneTail()]);
        $digits = preg_replace('/\D+/', '', $contact->phone);
        $national = '0' . substr($digits, 3);

        foreach ([$contact->email, $contact->phone, $digits, '00' . $digits, $national] as $login) {
            $this->postJson('/customer-api/customer/login', ['login' => $login, 'password' => 'secret123'])
                ->assertOk()
                ->assertJsonPath('user.id', $contact->id);
        }
    }

    /** @test */
    public function login_rejects_a_wrong_password_and_an_unknown_phone()
    {
        [, $contact] = $this->makeCustomer(['password' => 'secret123', 'phone' => '+971 50 ' . $this->uniquePhoneTail()]);

        $this->postJson('/customer-api/customer/login', ['login' => $contact->phone, 'password' => 'wrong-pass'])
            ->assertStatus(401)->assertJsonPath('status', false);

        $this->postJson('/customer-api/customer/login', ['login' => '+971 55 000 0000', 'password' => 'secret123'])
            ->assertStatus(401);
    }

    /** @test */
    public function login_by_phone_refuses_a_number_shared_by_two_contacts()
    {
        $phone = '+971 50 ' . $this->uniquePhoneTail();
        $this->makeCustomer(['password' => 'secret123', 'phone' => $phone]);
        $this->makeCustomer(['password' => 'secret123', 'phone' => $phone]);

        $this->postJson('/customer-api/customer/login', ['login' => $phone, 'password' => 'secret123'])
            ->assertStatus(401);
    }

    /** @test */
    public function login_requires_email_or_login()
    {
        $this->postJson('/customer-api/customer/login', ['password' => 'secret123'])
            ->assertStatus(401)
            ->assertJsonStructure(['errors' => ['login']]);
    }

    // --------------------------------------------------------------- signup

    /** @test */
    public function signup_with_a_phone_saves_it_on_the_new_contact_and_customer()
    {
        Mail::fake();
        $email = $this->stamp . '@example.test';
        $phone = '+971 52 ' . $this->uniquePhoneTail();

        $token = $this->postJson('/customer-api/customer/register', [
            'first_name' => 'Sara',
            'last_name' => 'Khan',
            'email' => $email,
            'phone' => $phone,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertOk()->json('verification_token');

        $otp = null;
        Mail::assertSent(CustomerOtpMail::class, function (CustomerOtpMail $mail) use (&$otp) {
            $otp = $mail->otpCode;

            return true;
        });

        $this->postJson('/customer-api/customer/verify-otp', ['verification_token' => $token, 'otp' => $otp])
            ->assertOk()
            ->assertJsonStructure(['token']);

        $contact = Contact::where('email', $email)->where('is_deleted', 0)->firstOrFail();
        $this->assertSame($phone, $contact->phone);
        $this->assertSame($phone, $contact->customer->phone);

        $this->postJson('/customer-api/customer/login', ['login' => $phone, 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('user.id', $contact->id);
    }

    // --------------------------------------------------------------- logout

    /** @test */
    public function logout_revokes_the_token()
    {
        [, $contact] = $this->makeCustomer();
        $token = $contact->createToken('API TOKEN')->plainTextToken;

        $this->withToken($token)->postJson('/customer-api/profile')->assertOk();
        $this->withToken($token)->postJson('/customer-api/logout')->assertOk()->assertJsonPath('status', true);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/customer-api/profile')->assertStatus(401);
    }

    /** @test */
    public function logout_all_devices_revokes_every_token()
    {
        [, $contact] = $this->makeCustomer();
        $first = $contact->createToken('API TOKEN')->plainTextToken;
        $contact->createToken('API TOKEN');

        $this->withToken($first)->postJson('/customer-api/logout', ['all_devices' => true])->assertOk();

        $this->assertSame(0, $contact->tokens()->count());
    }

    // ------------------------------------------------------------ dashboard

    /** @test */
    public function dashboard_returns_amount_due_and_next_due_invoice()
    {
        [$customer, $contact] = $this->makeCustomer();
        $later = $this->makeInvoice($customer, 300, now()->addDays(20)->toDateString());
        $sooner = $this->makeInvoice($customer, 735, now()->addDays(5)->toDateString());
        $partly = $this->makeInvoice($customer, 100, now()->addDays(30)->toDateString());
        $this->pay($partly, 40);
        $paid = $this->makeInvoice($customer, 50, now()->addDays(1)->toDateString());
        $this->pay($paid, 50);

        $response = $this->asCustomer($contact)->postJson('/customer-api/customer')->assertOk();

        $response->assertJsonPath('data.summary.currency', 'AED')
            ->assertJsonPath('data.summary.next_due_invoice.id', $sooner->id)
            ->assertJsonPath('data.summary.counts.invoices', 4)
            ->assertJsonPath('data.summary.counts.unpaid_invoices', 3)
            ->assertJsonPath('data.customer.id', $customer->id);
        $this->assertEquals(1095.0, $response->json('data.summary.amount_due'));
        // Keys the app already used are still there.
        $this->assertArrayHasKey('contract', $response->json('data'));
        $this->assertArrayHasKey('invoice', $response->json('data'));
        $this->assertNotNull($later);
    }

    // ------------------------------------------------------------- invoices

    /** @test */
    public function invoice_list_returns_tab_counts_and_filters_by_status()
    {
        [$customer, $contact] = $this->makeCustomer();
        $unpaid = $this->makeInvoice($customer, 100);
        $paid = $this->makeInvoice($customer, 200);
        $this->pay($paid, 200);

        $all = $this->asCustomer($contact)->postJson('/customer-api/invoice-list')->assertOk();
        $all->assertJsonPath('counts.all', 2)->assertJsonPath('counts.unpaid', 1)->assertJsonPath('counts.paid', 1);
        $this->assertCount(2, $all->json('Invoices'));
        $this->assertArrayHasKey('vat_amount', $all->json('Invoices.0'));

        $this->assertSame([$unpaid->id], collect($this->postJson('/customer-api/invoice-list', ['status' => 'unpaid'])->json('Invoices'))->pluck('id')->all());
        $this->assertSame([$paid->id], collect($this->postJson('/customer-api/invoice-list', ['status' => 'paid'])->json('Invoices'))->pluck('id')->all());
    }

    /** @test */
    public function invoice_detail_returns_totals_items_and_payments_for_own_invoice_only()
    {
        [$customer, $contact] = $this->makeCustomer();
        [$other] = $this->makeCustomer();
        $invoice = $this->makeInvoice($customer, 735, null, 700, 5);
        $this->insertRow('invoice_items', [
            'invoice_id' => $invoice->id, 'item_id' => 1, 'item_name' => 'Unit B-204', 'unit_price' => 700, 'quantity' => 1, 'total_price' => 700,
        ]);
        $this->pay($invoice, 235);
        $theirs = $this->makeInvoice($other, 10);

        $this->asCustomer($contact)->postJson('/customer-api/invoice-detail', ['invoice_id' => $invoice->id])
            ->assertOk()
            ->assertJsonPath('data.invoice.id', $invoice->id)
            ->assertJsonPath('data.totals.vat_amount', 35)
            ->assertJsonPath('data.totals.paid_amount', 235)
            ->assertJsonPath('data.totals.balance_amount', 500)
            ->assertJsonPath('data.invoice.invoice_items.0.item_name', 'Unit B-204')
            ->assertJsonCount(1, 'data.payments')
            ->assertJsonPath('data.payments.0.amount', 235)
            ->assertJsonPath('data.payments.0.payment_method_label', 'Online');

        $this->postJson('/customer-api/invoice-detail', ['invoice_id' => $theirs->id])->assertStatus(404);
    }

    /** @test */
    public function invoice_pdf_downloads_for_own_invoice_only()
    {
        [$customer, $contact] = $this->makeCustomer();
        [$other] = $this->makeCustomer();
        $invoice = $this->makeInvoice($customer, 100);
        $theirs = $this->makeInvoice($other, 100);

        $response = $this->asCustomer($contact)->get('/customer-api/invoice-pdf/' . $invoice->id);
        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());

        $this->getJson('/customer-api/invoice-pdf/' . $theirs->id)->assertStatus(404);
    }

    /** @test */
    public function pending_invoices_can_be_limited_to_one_contract()
    {
        [$customer, $contact] = $this->makeCustomer();
        $contractA = $this->makeContract($customer);
        $contractB = $this->makeContract($customer);
        $a = $this->makeInvoice($customer, 100, null, null, 0, $contractA);
        $this->makeInvoice($customer, 50, null, null, 0, $contractB);
        $paidA = $this->makeInvoice($customer, 70, null, null, 0, $contractA);
        $this->pay($paidA, 70);

        $this->asCustomer($contact)->postJson('/customer-api/pending-invoices')
            ->assertOk()->assertJsonPath('data.count', 2)->assertJsonPath('data.amount_due', 150);

        $this->postJson('/customer-api/pending-invoices', ['contract_id' => $contractA])
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.invoices.0.id', $a->id)
            ->assertJsonPath('data.invoices.0.balance_amount', 100);
    }

    // ----------------------------------------------------- move in / move out

    /** @test */
    public function move_in_request_is_saved_as_move_in()
    {
        [$customer, $contact] = $this->makeCustomer();
        $contract = $this->makeContract($customer);

        $id = $this->asCustomer($contact)->postJson('/customer-api/move-in-request', [
            'contract_id' => $contract, 'date' => now()->addDays(3)->toDateString(),
        ])->assertOk()->json('movieRequest.id');

        $this->assertSame(MoveInRequest::TYPE_MOVE_IN, MoveInRequest::find($id)->type);
    }

    /** @test */
    public function move_out_is_refused_while_the_contract_has_unpaid_invoices()
    {
        [$customer, $contact] = $this->makeCustomer();
        $contract = $this->makeContract($customer);
        $invoice = $this->makeInvoice($customer, 735, null, null, 0, $contract);

        $this->asCustomer($contact)->postJson('/customer-api/move-out-request', [
            'contract_id' => $contract, 'date' => now()->addDays(3)->toDateString(),
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'PENDING_INVOICES')
            ->assertJsonPath('pending_invoices.0.id', $invoice->id)
            ->assertJsonPath('amount_due', 735);

        $this->assertSame(0, MoveInRequest::where('contract_id', $contract)->count());

        $this->pay($invoice, 735);

        $id = $this->postJson('/customer-api/move-out-request', [
            'contract_id' => $contract, 'date' => now()->addDays(3)->toDateString(),
        ])->assertOk()->json('movieRequest.id');

        $this->assertSame(MoveInRequest::TYPE_MOVE_OUT, MoveInRequest::find($id)->type);
    }

    /** @test */
    public function move_requests_lists_own_requests_and_filters_by_type()
    {
        [$customer, $contact] = $this->makeCustomer();
        [$other, $otherContact] = $this->makeCustomer();
        $contract = $this->makeContract($customer);
        $otherContract = $this->makeContract($other);
        $date = now()->addDays(3)->toDateString();

        $this->asCustomer($otherContact)->postJson('/customer-api/move-in-request', ['contract_id' => $otherContract, 'date' => $date])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->asCustomer($contact)->postJson('/customer-api/move-in-request', ['contract_id' => $contract, 'date' => $date])->assertOk();
        $this->postJson('/customer-api/move-out-request', ['contract_id' => $contract, 'date' => $date])->assertOk();

        $this->postJson('/customer-api/move-requests')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson('/customer-api/move-requests', ['type' => 'move_out'])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'move_out');
    }

    /** @test */
    public function move_requests_show_progress_and_a_pending_one_can_be_cancelled()
    {
        [$customer, $contact] = $this->makeCustomer();
        [, $otherContact] = $this->makeCustomer();
        $contract = $this->makeContract($customer);
        $date = now()->addDays(3)->toDateString();

        $moveIn = $this->asCustomer($contact)->postJson('/customer-api/move-in-request', ['contract_id' => $contract, 'date' => $date])
            ->assertOk()->json('movieRequest.id');
        $moveOut = $this->postJson('/customer-api/move-out-request', ['contract_id' => $contract, 'date' => $date])
            ->assertOk()->json('movieRequest.id');

        // Staff record the move-in.
        $this->insertRow('move_ins', ['customer_id' => $customer->id, 'contract_id' => $contract, 'is_deleted' => 0, 'status' => 1]);

        $list = collect($this->postJson('/customer-api/move-requests')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('completed', $list[$moveIn]['progress']);
        $this->assertSame('pending', $list[$moveOut]['progress']);

        $this->postJson('/customer-api/move-request/cancel', ['id' => $moveIn])
            ->assertStatus(409)->assertJsonPath('error_code', 'MOVE_COMPLETED');

        $this->app['auth']->forgetGuards();
        $this->asCustomer($otherContact)->postJson('/customer-api/move-request/cancel', ['id' => $moveOut])->assertStatus(404);

        $this->app['auth']->forgetGuards();
        $this->asCustomer($contact)->postJson('/customer-api/move-request/cancel', ['id' => $moveOut])
            ->assertOk()->assertJsonPath('data.progress', 'cancelled');
        $this->postJson('/customer-api/move-request/cancel', ['id' => $moveOut])
            ->assertStatus(409)->assertJsonPath('error_code', 'ALREADY_CANCELLED');
    }

    /** @test */
    public function register_refuses_a_phone_number_another_account_uses()
    {
        Mail::fake();
        $tail = $this->uniquePhoneTail();
        $this->makeCustomer(['phone' => '+971 50 ' . $tail]);

        $this->postJson('/customer-api/customer/register', [
            'first_name' => 'Sara', 'last_name' => 'Khan',
            'email' => $this->stamp . 'dup@example.test',
            'phone' => '050' . $tail,
            'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertStatus(401)->assertJsonStructure(['errors' => ['phone']]);
    }

    /** @test */
    public function the_user_object_says_whether_a_password_is_set_and_change_password_needs_one()
    {
        [, $contact] = $this->makeCustomer(['password' => 'secret123']);
        $this->postJson('/customer-api/customer/login', ['login' => $contact->email, 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('user.has_password', true);

        [, $social] = $this->makeCustomer(['password' => null]);
        $this->asCustomer($social)->postJson('/customer-api/reset-password', [
            'current_password' => 'x', 'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertStatus(409)->assertJsonPath('error_code', 'PASSWORD_NOT_SET');
    }

    // ------------------------------------------------------------ contracts

    /** @test */
    public function contract_detail_and_pdf_are_only_for_the_owner()
    {
        [$customer, $contact] = $this->makeCustomer();
        [$other] = $this->makeCustomer();
        $mine = $this->makeContract($customer);
        $theirs = $this->makeContract($other);

        $this->asCustomer($contact)->postJson('/customer-api/contract-detail', ['contract_id' => $mine])
            ->assertOk()
            ->assertJsonPath('data.signature_url', null)
            ->assertJsonPath('data.contract.id', $mine)
            ->assertJsonPath('data.is_signed', false)
            ->assertJsonMissingPath('data.contract.user_rensonsible');

        $this->postJson('/customer-api/contract-detail', ['contract_id' => $theirs])->assertStatus(404);
        $this->getJson('/customer-api/contract-pdf/' . $theirs)->assertStatus(404);

        $pdf = $this->get('/customer-api/contract-pdf/' . $mine);
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    // ------------------------------------------------- payments and orders

    /** @test */
    public function payment_list_includes_the_invoice_number()
    {
        [$customer, $contact] = $this->makeCustomer();
        $invoice = $this->makeInvoice($customer, 100);
        $this->pay($invoice, 100);

        $this->asCustomer($contact)->postJson('/customer-api/payment-list')
            ->assertOk()
            ->assertJsonPath('Payments.0.invoice.invoice_no', $invoice->invoice_no)
            ->assertJsonPath('Payments.0.payment_method_label', 'Online');
    }

    /** @test */
    public function order_list_includes_the_order_items()
    {
        [$customer, $contact] = $this->makeCustomer();
        $orderId = $this->insertRow('orders', ['customer_id' => $customer->id, 'status' => 1, 'is_deleted' => 0, 'total_amount' => 52.5]);
        $this->insertRow('order_items', [
            'order_id' => $orderId, 'product_id' => 1, 'item_name' => 'Large box', 'qty' => 5, 'price' => 10, 'total' => 50, 'status' => 1,
        ]);

        $this->asCustomer($contact)->postJson('/customer-api/order-list')
            ->assertOk()
            ->assertJsonPath('Orders.0.id', $orderId)
            ->assertJsonPath('Orders.0.order_items.0.item_name', 'Large box');
    }

    /** @test */
    public function order_list_ignores_another_customers_id()
    {
        [$customer, $contact] = $this->makeCustomer();
        [$other] = $this->makeCustomer();
        $theirs = $this->insertRow('orders', ['customer_id' => $other->id, 'status' => 1, 'is_deleted' => 0]);

        $ids = collect($this->asCustomer($contact)->postJson('/customer-api/order-list', ['customer_id' => $other->id])
            ->assertOk()->json('Orders'))->pluck('id');

        $this->assertFalse($ids->contains($theirs));
        $this->assertNotNull($customer);
    }

    // -------------------------------------------------------------- profile

    /** @test */
    public function update_profile_saves_company_and_city_without_an_id()
    {
        [$customer, $contact] = $this->makeCustomer();

        $this->asCustomer($contact)->postJson('/customer-api/update-profile', [
            'first_name' => 'Ahmed', 'last_name' => 'Al Mansoori', 'email' => $contact->email,
            'phone' => '+971 50 123 4567', 'company_name' => 'Mansoori Trading LLC', 'city' => 'Dubai',
        ])->assertOk()->assertJsonPath('user.customer.company_name', 'Mansoori Trading LLC');

        $customer->refresh();
        $this->assertSame('Dubai', $customer->city);
        $this->assertSame('Mansoori Trading LLC', $customer->company_name);
    }

    /** @test */
    public function update_profile_rejects_an_email_used_by_another_contact()
    {
        [, $contact] = $this->makeCustomer();
        [, $otherContact] = $this->makeCustomer();

        $this->asCustomer($contact)->postJson('/customer-api/update-profile', [
            'first_name' => 'A', 'last_name' => 'B', 'email' => $otherContact->email, 'phone' => '0501234567',
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['email']]);
    }

    /** @test */
    public function update_profile_works_without_a_phone_and_refuses_another_accounts_number()
    {
        $tail = $this->uniquePhoneTail();
        [$customer, $contact] = $this->makeCustomer(['phone' => '+971 50 ' . $tail]);
        [, $other] = $this->makeCustomer(['phone' => '+971 55 ' . $tail]);

        // Company edit without a phone keeps the saved number.
        $this->asCustomer($contact)->postJson('/customer-api/update-profile', [
            'first_name' => 'Ahmed', 'last_name' => 'Ali', 'email' => $contact->email, 'company_name' => 'Ali Trading LLC',
        ])->assertOk()->assertJsonPath('user.phone', '+971 50 ' . $tail)->assertJsonPath('user.customer.company_name', 'Ali Trading LLC');
        $this->assertSame('+971 50 ' . $tail, $customer->fresh()->phone);

        // A customer without any phone can edit too.
        [, $noPhone] = $this->makeCustomer();
        $this->app['auth']->forgetGuards();
        $this->asCustomer($noPhone)->postJson('/customer-api/update-profile', [
            'first_name' => 'No', 'last_name' => 'Phone', 'email' => $noPhone->email, 'city' => 'Dubai',
        ])->assertOk()->assertJsonPath('user.phone', null);

        // Another account's number is refused with 422.
        $this->app['auth']->forgetGuards();
        $this->asCustomer($contact)->postJson('/customer-api/update-profile', [
            'first_name' => 'Ahmed', 'last_name' => 'Ali', 'email' => $contact->email, 'phone' => '055' . $tail,
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['phone']]);
        $this->assertSame('+971 55 ' . $tail, $other->fresh()->phone);
    }

    // --------------------------------------------------------- set password

    /** @test */
    public function set_password_works_only_when_the_account_has_none()
    {
        [, $contact] = $this->makeCustomer(['password' => null]);

        $this->asCustomer($contact)->postJson('/customer-api/set-password', [
            'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertOk();
        $this->assertTrue(Hash::check('newpass123', $contact->fresh()->password));

        $this->postJson('/customer-api/set-password', [
            'password' => 'another123', 'password_confirmation' => 'another123',
        ])->assertStatus(409)->assertJsonPath('error_code', 'PASSWORD_ALREADY_SET');
    }

    // --------------------------------------------------------- social login

    /** @test */
    public function social_login_answers_503_until_client_ids_are_set()
    {
        Config::set('services.google_signin.client_ids', []);

        $this->postJson('/customer-api/customer/social-login', ['provider' => 'google', 'id_token' => 'x'])
            ->assertStatus(503)->assertJsonPath('error_code', 'SOCIAL_LOGIN_NOT_CONFIGURED');
    }

    /** @test */
    public function social_login_creates_an_account_then_signs_the_same_person_in_again()
    {
        $keys = $this->fakeProviderKeys('google');
        $email = $this->stamp . '@gmail.test';

        $idToken = $this->idToken($keys, 'google', ['sub' => 'g-' . $this->stamp, 'email' => $email, 'given_name' => 'Ahmed', 'family_name' => 'Ali']);

        // No account yet: the app must ask "Personal or Business" first. Nothing is created.
        $this->postJson('/customer-api/customer/social-login', ['provider' => 'google', 'id_token' => $idToken])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ACCOUNT_TYPE_REQUIRED')
            ->assertJsonPath('profile.first_name', 'Ahmed')
            ->assertJsonPath('profile.last_name', 'Ali')
            ->assertJsonPath('profile.email', $email);
        $this->assertFalse(Contact::where('email', $email)->exists());

        $this->postJson('/customer-api/customer/social-login', ['provider' => 'google', 'id_token' => $idToken, 'account_type' => 'company'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['company_name']]);

        // The same id_token again with the answer.
        $first = $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $idToken,
            'account_type' => 'company',
            'company_name' => 'Ali Trading LLC',
        ])->assertOk()
            ->assertJsonPath('is_new_account', true)
            ->assertJsonPath('has_password', false)
            ->assertJsonPath('user.first_name', 'Ahmed')
            ->assertJsonPath('user.customer.customer_type', 'company')
            ->assertJsonPath('user.customer.company_name', 'Ali Trading LLC');

        $contactId = $first->json('user.id');
        $this->assertSame(1, ContactSocialAccount::where('contact_id', $contactId)->count());
        $this->assertSame('primary', Contact::find($contactId)->contact_type);

        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $this->idToken($keys, 'google', ['sub' => 'g-' . $this->stamp, 'email' => $email]),
        ])->assertOk()
            ->assertJsonPath('is_new_account', false)
            ->assertJsonPath('user.id', $contactId)
            ->assertJsonStructure(['token']);
    }

    /** @test */
    public function apple_login_links_an_existing_account_with_the_same_email()
    {
        $keys = $this->fakeProviderKeys('apple');
        [, $contact] = $this->makeCustomer(['password' => 'secret123']);

        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'apple',
            'id_token' => $this->idToken($keys, 'apple', ['sub' => 'a-' . $this->stamp, 'email' => $contact->email, 'email_verified' => 'true']),
        ])->assertOk()
            ->assertJsonPath('is_new_account', false)
            ->assertJsonPath('has_password', true)
            ->assertJsonPath('user.id', $contact->id);

        $this->assertTrue(ContactSocialAccount::where('provider', 'apple')->where('contact_id', $contact->id)->exists());
    }

    /** @test */
    public function social_login_rejects_tokens_for_another_app_expired_or_badly_signed()
    {
        $keys = $this->fakeProviderKeys('google');
        $otherKeys = $this->makeRsaKeys();
        $claims = ['sub' => 'g-' . $this->stamp, 'email' => $this->stamp . '@gmail.test'];

        $cases = [
            $this->idToken($keys, 'google', $claims + ['aud' => 'someone-elses-app']),
            $this->idToken($keys, 'google', $claims + ['exp' => time() - 3600]),
            $this->idToken($keys, 'google', $claims + ['iss' => 'https://evil.example']),
            $this->idToken(['private' => $otherKeys['private'], 'kid' => $keys['kid']], 'google', $claims),
            'not-a-jwt',
        ];

        foreach ($cases as $token) {
            $this->postJson('/customer-api/customer/social-login', ['provider' => 'google', 'id_token' => $token])
                ->assertStatus(401)->assertJsonPath('error_code', 'INVALID_SOCIAL_TOKEN');
        }

        $this->assertSame(0, ContactSocialAccount::where('provider_user_id', 'g-' . $this->stamp)->count());
    }

    /** @test */
    public function social_login_needs_a_verified_email_for_a_new_account()
    {
        $keys = $this->fakeProviderKeys('google');

        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $this->idToken($keys, 'google', ['sub' => 'g-' . $this->stamp, 'email' => $this->stamp . '@x.test', 'email_verified' => false]),
        ])->assertStatus(422)->assertJsonPath('error_code', 'SOCIAL_EMAIL_REQUIRED');
    }

    /** @test */
    public function social_login_reports_is_new_user_and_login_reports_has_password()
    {
        $keys = $this->fakeProviderKeys('google');

        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $this->idToken($keys, 'google', ['sub' => 'g-' . $this->stamp, 'email' => $this->stamp . '@gmail.test']),
            'account_type' => 'individual',
        ])->assertOk()->assertJsonPath('is_new_user', true)->assertJsonPath('is_new_account', true)
            ->assertJsonPath('user.has_password', false);

        [, $contact] = $this->makeCustomer(['password' => 'secret123']);
        $this->postJson('/customer-api/customer/login', ['login' => $contact->email, 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('has_password', true);
    }

    /** @test */
    public function social_login_refuses_a_disabled_account_with_403()
    {
        $keys = $this->fakeProviderKeys('apple');
        [$customer, $contact] = $this->makeCustomer(['password' => 'secret123']);
        $customer->status = 0;
        $customer->save();

        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'apple',
            'id_token' => $this->idToken($keys, 'apple', ['sub' => 'a-' . $this->stamp, 'email' => $contact->email]),
        ])->assertStatus(403)->assertJsonPath('error_code', 'ACCOUNT_DISABLED');

        $this->assertFalse(ContactSocialAccount::where('provider_user_id', 'a-' . $this->stamp)->exists());
    }

    /** @test */
    public function an_email_left_by_a_customer_deleted_in_admin_can_sign_up_again()
    {
        $keys = $this->fakeProviderKeys('google');

        // Staff deleted the customer in the admin panel: only the customer is flagged.
        $phone = '+971 50 ' . substr((string) hexdec(substr(md5($this->stamp), 0, 7)), 0, 3) . ' 7788';
        [$customer, $old] = $this->makeCustomer(['password' => 'secret123', 'phone' => $phone]);
        $customer->is_deleted = 1;
        $customer->save();
        $oldToken = $old->createToken('API TOKEN')->plainTextToken;

        // Its old email/password no longer signs in, in the app or on the website.
        $this->postJson('/customer-api/customer/login', ['login' => $old->email, 'password' => 'secret123'])
            ->assertStatus(401)->assertJsonMissing(['token']);
        $this->postJson('/customer-api/customer/login', ['login' => $phone, 'password' => 'secret123'])
            ->assertStatus(401);
        $this->post('/customer/login', ['email' => $old->email, 'password' => 'secret123']);
        $this->assertFalse($this->app['auth']->guard('contact')->check());
        $this->app['auth']->forgetGuards();

        // Sign-up no longer says "already taken" for that email.
        Mail::fake();
        $this->postJson('/customer-api/customer/register', [
            'first_name' => 'New', 'last_name' => 'Owner', 'email' => $old->email,
            'password' => 'secret123', 'password_confirmation' => 'secret123',
        ])->assertOk()->assertJsonStructure(['verification_token']);

        // Google sign-in with that email makes a new account instead of 403.
        $login = $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $this->idToken($keys, 'google', ['sub' => 'g-' . $this->stamp, 'email' => $old->email]),
            'account_type' => 'individual',
        ])->assertOk()->assertJsonPath('is_new_user', true);

        $this->assertNotEquals($old->id, $login->json('user.id'));
        $this->assertSame(1, (int) Contact::find($old->id)->is_deleted);
        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->postJson('/customer-api/profile')->assertStatus(401);

        // A customer switched off (not deleted) is still refused.
        [$off, $offContact] = $this->makeCustomer();
        $off->status = 0;
        $off->save();
        $this->flushHeaders();
        $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'google',
            'id_token' => $this->idToken($keys, 'google', ['sub' => 'g2-' . $this->stamp, 'email' => $offContact->email]),
            'account_type' => 'individual',
        ])->assertStatus(403)->assertJsonPath('error_code', 'ACCOUNT_DISABLED');
    }

    /** @test */
    public function an_apple_account_without_password_can_be_deleted_and_apple_is_revoked()
    {
        $keys = $this->fakeProviderKeys('apple');
        Config::set('services.apple_signin.team_id', 'TEAM123456');
        Config::set('services.apple_signin.key_id', 'KEY1234567');
        Config::set('services.apple_signin.private_key', $this->makeEcKey());
        Http::fake([
            'https://appleid.apple.com/auth/token' => Http::response(['access_token' => 'at', 'refresh_token' => 'rt-' . $this->stamp], 200),
            'https://appleid.apple.com/auth/revoke' => Http::response('', 200),
        ]);

        $login = $this->postJson('/customer-api/customer/social-login', [
            'provider' => 'apple',
            'id_token' => $this->idToken($keys, 'apple', ['sub' => 'a-' . $this->stamp, 'email' => $this->stamp . '@privaterelay.appleid.com']),
            'account_type' => 'individual',
        ])->assertOk()->assertJsonPath('has_password', false);
        $contactId = $login->json('user.id');
        $token = $login->json('token');

        $this->withToken($token)->postJson('/customer-api/profile')
            ->assertOk()->assertJsonPath('has_password', false)->assertJsonPath('social_providers', ['apple']);

        $this->withToken($token)->postJson('/customer-api/delete-account', ['reason' => 'moving_away'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['confirm']]);

        $this->withToken($token)->postJson('/customer-api/delete-account', [
            'reason' => 'moving_away',
            'confirm' => true,
            'apple_authorization_code' => 'code-from-apple',
        ])->assertOk()->assertJsonPath('status', true)->assertJsonPath('apple_revoked', true);

        $this->assertSame(1, (int) Contact::find($contactId)->is_deleted);
        $this->assertFalse(ContactSocialAccount::where('contact_id', $contactId)->exists());
        Http::assertSent(fn ($request) => $request->url() === 'https://appleid.apple.com/auth/revoke'
            && $request['token'] === 'rt-' . $this->stamp
            && $request['client_id'] === 'apple-client-id');
    }

    /** @test */
    public function an_account_with_a_password_still_needs_it_to_be_deleted()
    {
        [, $contact] = $this->makeCustomer(['password' => 'secret123']);

        $this->asCustomer($contact)->postJson('/customer-api/delete-account', ['reason' => 'moving_away', 'confirm' => true])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['password']]);
        $this->asCustomer($contact)->postJson('/customer-api/delete-account', ['reason' => 'moving_away', 'password' => 'wrong'])
            ->assertStatus(422);
        $this->asCustomer($contact)->postJson('/customer-api/delete-account', ['reason' => 'moving_away', 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('apple_revoked', false);
    }

    // --------------------------------------------------------------- helpers

    // --------------------------------------------------- endpoints added to the test pass

    /** @test */
    public function delete_account_reasons_lists_keys_and_labels()
    {
        [, $contact] = $this->makeCustomer();

        $this->asCustomer($contact)->getJson('/customer-api/delete-account-reasons')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonStructure(['data' => [['key', 'label']]]);
    }

    /** @test */
    public function resend_otp_waits_a_minute_then_sends_a_new_code()
    {
        Mail::fake();
        $token = $this->postJson('/customer-api/customer/register', [
            'first_name' => 'Omar',
            'last_name' => 'Ali',
            'email' => $this->stamp . 'otp@example.test',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertOk()->json('verification_token');

        $this->postJson('/customer-api/customer/resend-otp', ['verification_token' => $token])
            ->assertStatus(429);

        $this->travel(2)->minutes();
        $this->postJson('/customer-api/customer/resend-otp', ['verification_token' => $token])
            ->assertOk()->assertJsonPath('status', true);
        Mail::assertSent(CustomerOtpMail::class, 2);

        $this->postJson('/customer-api/customer/resend-otp', ['verification_token' => 'not-a-real-token'])
            ->assertStatus(429);
        $this->postJson('/customer-api/customer/resend-otp', [])
            ->assertStatus(401)->assertJsonStructure(['errors' => ['verification_token']]);
    }

    /** @test */
    public function sign_contract_accepts_a_png_once_and_refuses_other_files()
    {
        Storage::fake();
        [$customer, $contact] = $this->makeCustomer();
        $contractId = $this->makeContract($customer);
        $png = 'data:image/png;base64,' . base64_encode($this->tinyPng());

        // A PHP file dressed up as an image is refused and nothing is saved.
        $this->asCustomer($contact)->postJson('/customer-api/sign-contract', [
            'contract_id' => $contractId,
            'signed' => 'data:image/php;base64,' . base64_encode('<?php echo 1; ?>'),
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['signed']]);
        $this->assertSame([], Storage::allFiles());

        // The image type comes from the bytes: a real PNG labelled "php" is saved as .png.
        $this->postJson('/customer-api/sign-contract', [
            'contract_id' => $contractId,
            'signed' => 'data:image/php;base64,' . base64_encode($this->tinyPng()),
        ])->assertOk()->assertJsonPath('status', true);
        $saved = Storage::allFiles('public/uploads/contract_sign_images');
        $this->assertCount(1, $saved);
        $this->assertStringEndsWith('.png', $saved[0]);

        $this->postJson('/customer-api/sign-contract', ['contract_id' => $contractId, 'signed' => $png])
            ->assertStatus(409)->assertJsonPath('error_code', 'ALREADY_SIGNED');

        // Another customer's contract.
        [$other] = $this->makeCustomer();
        $this->postJson('/customer-api/sign-contract', ['contract_id' => $this->makeContract($other), 'signed' => $png])
            ->assertStatus(403);
    }

    /** @test */
    public function website_signing_needs_the_hashid_and_a_real_image()
    {
        Storage::fake();
        [$customer] = $this->makeCustomer();
        $contractId = $this->makeContract($customer);
        $png = 'data:image/png;base64,' . base64_encode($this->tinyPng());

        $this->post('/sign-contract', ['id' => $contractId, 'signed' => $png])
            ->assertOk()->assertJsonPath('errors', 'Contract not found.');
        $this->post('/sign-contract', ['id' => hashid_encode($contractId), 'signed' => 'data:image/php;base64,' . base64_encode('<?php ?>')])
            ->assertOk()->assertJsonMissingPath('success');
        $this->assertSame(0, (int) DB::table('contracts')->where('id', $contractId)->value('is_signed'));

        $this->post('/sign-contract', ['id' => hashid_encode($contractId), 'signed' => $png])
            ->assertOk()->assertJsonPath('success', 'Contract signed successfully');
        $this->assertSame(1, (int) DB::table('contracts')->where('id', $contractId)->value('is_signed'));

        $this->post('/sign-contract', ['id' => hashid_encode($contractId), 'signed' => $png])
            ->assertOk()->assertJsonPath('errors', 'This contract is already signed.');
    }

    /** @test */
    public function estimate_endpoints_list_documents_and_accept_only_safe_files()
    {
        Storage::fake();
        [$customer, $contact] = $this->makeCustomer();
        $docId = $this->insertRow('require_documents', ['title' => 'Emirates ID', 'is_deleted' => 0, 'status' => 1]);
        $estimateId = $this->insertRow('estimates', [
            'customer_id' => $customer->id,
            'status' => 3,
            'is_deleted' => 0,
            'require_documents' => (string) $docId,
        ]);

        $this->asCustomer($contact)->postJson('/customer-api/estimate-list')
            ->assertOk()->assertJsonPath('data.0.id', $estimateId);

        $this->postJson('/customer-api/estimate-required-documents', ['estimate_id' => $estimateId])
            ->assertOk()
            ->assertJsonPath('data.0.id', $docId)
            ->assertJsonPath('data.0.uploaded', false);
        $this->postJson('/customer-api/estimate-required-documents', [])->assertStatus(422);

        // A PHP script is refused, whatever its name.
        $script = UploadedFile::fake()->createWithContent('id.php', '<?php echo 1; ?>');
        $this->post('/customer-api/upload-estimate-documents', [
            'estimate_id' => $estimateId, 'id' => [$docId], 'files' => [$script],
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame([], Storage::allFiles());

        $pdf = UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $this->post('/customer-api/upload-estimate-documents', [
            'estimate_id' => $estimateId, 'id' => [$docId], 'files' => [$pdf],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', true);
        $saved = Storage::allFiles('public/files');
        $this->assertCount(1, $saved);
        $this->assertStringEndsWith('.pdf', $saved[0]);

        $this->postJson('/customer-api/estimate-required-documents', ['estimate_id' => $estimateId])
            ->assertJsonPath('data.0.uploaded', true);

        // Another customer's estimate.
        [, $other] = $this->makeCustomer();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->asCustomer($other)->postJson('/customer-api/estimate-required-documents', ['estimate_id' => $estimateId])
            ->assertStatus(404);
    }

    /** @test */
    public function pay_invoice_starts_a_payment_for_the_balance_of_own_invoice_only()
    {
        Config::set('services.ngenius.base_url', 'https://api-gateway.sandbox.ngenius-payments.com');
        Config::set('services.ngenius.outlet_reference', 'outlet-test');
        Config::set('services.ngenius.api_key', 'dGVzdA==');
        Config::set('services.ngenius.auth_url', 'https://api-gateway.sandbox.ngenius-payments.com/identity/auth/access-token');
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'access-token')) {
                return Http::response(['access_token' => 'test-token', 'expires_in' => 300], 200);
            }

            return Http::response([
                'reference' => 'ord-' . $this->stamp,
                '_links' => ['payment' => ['href' => 'https://paypage.sandbox.ngenius-payments.com/?code=abc']],
            ], 200);
        });

        [$customer, $contact] = $this->makeCustomer();
        $invoice = $this->makeInvoice($customer, 735);
        $this->pay($invoice, 235);

        $this->asCustomer($contact)->postJson('/customer-api/pay-invoice', ['invoice_id' => $invoice->id])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('payment_url', 'https://paypage.sandbox.ngenius-payments.com/?code=abc')
            ->assertJsonPath('amount', 500);

        $paid = $this->makeInvoice($customer, 100);
        $this->pay($paid, 100);
        $this->postJson('/customer-api/pay-invoice', ['invoice_id' => $paid->id])->assertStatus(422);

        [$other] = $this->makeCustomer();
        $this->postJson('/customer-api/pay-invoice', ['invoice_id' => $this->makeInvoice($other, 50)->id])
            ->assertStatus(404);
        $this->postJson('/customer-api/pay-invoice', [])->assertStatus(422);
    }

    private function tinyPng(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    }

    private function makeEcKey(): string
    {
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        foreach ([getenv('OPENSSL_CONF') ?: null, dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf'] as $config) {
            if ($config && is_file($config)) {
                $options['config'] = $config;
                break;
            }
        }
        $resource = openssl_pkey_new($options);
        $this->assertNotFalse($resource, 'Could not create an EC key for the test.');
        openssl_pkey_export($resource, $private, null, $options);

        return $private;
    }


    private function asCustomer(Contact $contact): self
    {
        return $this->withToken($contact->createToken('API TOKEN')->plainTextToken);
    }

    /** @return array{0: Customer, 1: Contact} */
    private function makeCustomer(array $contact = []): array
    {
        $email = $this->stamp . uniqid() . '@example.test';
        $customer = new Customer();
        $customer->customer_type = 'individual';
        $customer->customer_name = 'App Test';
        $customer->email = $email;
        $customer->status = 1;
        $customer->is_deleted = 0;
        $customer->save();

        $model = Contact::create([
            'customer_id' => $customer->id,
            'first_name' => 'App',
            'last_name' => 'Test',
            'email' => $email,
            'contact_type' => 'primary',
            'status' => 1,
        ]);
        if (array_key_exists('password', $contact)) {
            $model->password = $contact['password'] === null ? null : Hash::make($contact['password']);
        } else {
            $model->password = Hash::make('secret123');
        }
        if (isset($contact['phone'])) {
            $model->phone = $contact['phone'];
        }
        $model->save();

        return [$customer->fresh(), $model->fresh()];
    }

    private function makeInvoice(Customer $customer, float $total, ?string $due = null, ?float $subTotal = null, float $vat = 0, ?int $contractId = null): Invoice
    {
        $invoice = new Invoice();
        $invoice->customer_id = $customer->id;
        $invoice->contract_id = $contractId;
        $invoice->type = 'invoice';
        $invoice->invoice_no = 'INV-' . $this->stamp . uniqid();
        $invoice->invoice_date = now()->toDateString();
        $invoice->due_date = $due ?? now()->addDays(7)->toDateString();
        $invoice->sub_total = $subTotal ?? $total;
        $invoice->vat = $vat;
        $invoice->vat_type = 'exclusive';
        $invoice->grand_total = $total;
        $invoice->status = 1;
        $invoice->is_deleted = 0;
        $invoice->payment_status = Invoice::PAYMENT_PENDING;
        $invoice->save();

        return $invoice;
    }

    private function pay(Invoice $invoice, float $amount): void
    {
        Payment::create([
            'customer_id' => $invoice->customer_id,
            'invoice_id' => $invoice->id,
            'payment_date' => now()->toDateString(),
            'amount_received' => $amount,
            'payment_method' => 3, // Online
            'status' => 1,
            'is_deleted' => 0,
        ]);
    }

    private function makeContract(Customer $customer): int
    {
        return $this->insertRow('contracts', [
            'customer_id' => $customer->id,
            'subject' => 'Climate-Controlled Unit B-204',
            'contract_value' => 735,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'is_signed' => 0,
            'is_deleted' => 0,
            'status' => 1,
            'is_accepted' => 0,
            'template_id' => null,
        ]);
    }

    /** Inserts a row, filling any required column the test does not care about. */
    private function insertRow(string $table, array $values): int
    {
        foreach (DB::select("SHOW COLUMNS FROM `$table`") as $column) {
            if (
                array_key_exists($column->Field, $values)
                || $column->Null === 'YES'
                || $column->Default !== null
                || str_contains($column->Extra, 'auto_increment')
                || str_contains($column->Extra, 'GENERATED')
            ) {
                continue;
            }

            $type = strtolower($column->Type);
            if (str_contains($type, 'date') || str_contains($type, 'time')) {
                $values[$column->Field] = now();
            } elseif (preg_match('/int|decimal|double|float/', $type)) {
                $values[$column->Field] = 1;
            } else {
                $values[$column->Field] = 'test';
            }
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $id = DB::table($table)->insertGetId($values);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        return $id;
    }

    /** 7 random digits, so a test phone number never matches real local data. */
    private function uniquePhoneTail(): string
    {
        return (string) random_int(1000000, 9999999);
    }

    // ---- fake Google / Apple signing keys

    private function makeRsaKeys(): array
    {
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        foreach ([getenv('OPENSSL_CONF') ?: null, dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', dirname(PHP_BINARY) . '/extras/openssl/openssl.cnf'] as $config) {
            if ($config && is_file($config)) {
                $options['config'] = $config;
                break;
            }
        }

        $resource = openssl_pkey_new($options);
        $this->assertNotFalse($resource, 'Could not create an RSA key for the test.');
        openssl_pkey_export($resource, $private, null, $options);
        $details = openssl_pkey_get_details($resource);

        return ['private' => $private, 'n' => $details['rsa']['n'], 'e' => $details['rsa']['e']];
    }

    private function fakeProviderKeys(string $provider): array
    {
        $keys = $this->makeRsaKeys() + ['kid' => 'test-kid-' . $this->stamp];
        $b64 = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

        Config::set("services.{$provider}_signin.client_ids", ["{$provider}-client-id"]);
        $url = $provider === 'google' ? 'https://www.googleapis.com/oauth2/v3/certs' : 'https://appleid.apple.com/auth/keys';
        Cache::forget('social_jwks:' . md5($url));
        Http::fake([$url => Http::response(['keys' => [[
            'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $keys['kid'],
            'n' => $b64($keys['n']), 'e' => $b64($keys['e']),
        ]]])]);

        return $keys;
    }

    private function idToken(array $keys, string $provider, array $claims): string
    {
        $claims += [
            'iss' => $provider === 'google' ? 'https://accounts.google.com' : 'https://appleid.apple.com',
            'aud' => "{$provider}-client-id",
            'iat' => time(),
            'exp' => time() + 600,
            'email_verified' => true,
        ];

        return JWT::encode($claims, $keys['private'], 'RS256', $keys['kid']);
    }
}
