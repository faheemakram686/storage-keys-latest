<?php

namespace Tests\Feature\CustomerApp;

use App\Enums\StorageUnitStatus;
use App\Models\AppImage;
use App\Models\Booking;
use App\Models\Contact;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\StorageUnit;
use App\Models\StorageUnitAssignment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\CreatesApplication;

/**
 * Customer app booking API (/customer-api/booking/...).
 *
 * Uses DatabaseTransactions only (no RefreshDatabase), so every test's rows
 * are rolled back and the local database is left as it was.
 */
class BookingApiTest extends BaseTestCase
{
    use CreatesApplication;
    use DatabaseTransactions;

    private const SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private string $stamp;
    private array $w;          // warehouse fixture ids
    private bool $orderPaid = false;
    private bool $gatewayDown = false;
    private int $orderMinor = 0;
    private string $orderRef = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->stamp = 'bk' . uniqid();

        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        // Most tests check the VAT-on-top amounts; the VAT-inclusive default
        // has its own test below.
        Config::set('booking.vat_inclusive', false);

        Config::set('services.ngenius.base_url', 'https://api-gateway.sandbox.ngenius-payments.com');
        Config::set('services.ngenius.outlet_reference', 'outlet-test');
        Config::set('services.ngenius.api_key', 'dGVzdA==');
        Config::set('services.ngenius.auth_url', 'https://api-gateway.sandbox.ngenius-payments.com/identity/auth/access-token');
        Config::set('booking.payment_methods', ['card']);
        Config::set('booking.vat_rate', 0.05);
        Config::set('booking.hold_minutes', 30);
        Config::set('booking.notify_email', null);

        $this->fakeGateway();
        $this->w = $this->makeCatalog();
    }

    // ---------------------------------------------------------------- catalog

    /** @test */
    public function config_lists_prices_documents_payment_methods_and_terms()
    {
        [, $contact] = $this->makeCustomer();

        $response = $this->asCustomer($contact)->getJson('/customer-api/booking/config')->assertOk();

        $response->assertJsonPath('currency', 'AED')
            ->assertJsonPath('vat_rate', 0.05)
            ->assertJsonPath('min_start_date', now()->toDateString())
            ->assertJsonPath('payment_methods', ['card'])
            ->assertJsonPath('documents.0.type', 'emirates_id')
            ->assertJsonPath('documents.0.required', true)
            ->assertJsonPath('document_rules.max_size_mb', 5);

        // Floats go out short even where php.ini sets serialize_precision to 17.
        $this->assertSame('-1', ini_get('serialize_precision'));
        $this->assertStringContainsString('"vat_rate":0.05,', $response->getContent());

        $freq = collect($response->json('billing_frequencies'))->keyBy('months');
        $this->assertEqualsWithDelta(0.10, $freq[6]['discount_rate'], 0.0001);
        $this->assertSame($this->w['term6'], $freq[6]['id']);

        $extras = collect($response->json('extras'))->keyBy('key');
        $this->assertEquals(75.0, $extras[(string) $this->w['tape']]['price']);

        $this->assertStringContainsString('Booking terms for App Test', $response->json('terms.html'));
        $this->assertNotSame('none', $response->json('terms.version'));
    }

    /** @test */
    public function warehouses_floors_and_units_show_availability()
    {
        [, $contact] = $this->makeCustomer();
        StorageUnit::whereKey($this->w['u3'])->update(['status' => StorageUnitStatus::OCCUPIED]);

        $warehouses = collect($this->asCustomer($contact)->getJson('/customer-api/booking/warehouses')->assertOk()->json('data'));
        $mine = $warehouses->firstWhere('id', $this->w['warehouse']);
        $this->assertNotNull($mine);
        $this->assertSame('Sharjah ' . $this->stamp, $mine['name']);
        $this->assertStringContainsString('Industrial Area 13', $mine['location']);
        $this->assertEquals(25 + 50 + 25 + 13, $mine['total_sqft']);
        $this->assertSame((int) round((25 + 50 + 13) / 113 * 100), $mine['availability_percent']);

        $floors = $this->asCustomer($contact)
            ->getJson("/customer-api/booking/warehouses/{$this->w['warehouse']}/floors?type=unit")
            ->assertOk()->json('data');
        $this->assertCount(1, $floors);
        $this->assertSame((string) $this->w['level'], $floors[0]['key']);
        $this->assertSame(3, $floors[0]['total_units']);
        $this->assertSame(2, $floors[0]['available_units']);
        $this->assertEquals(20.0, $floors[0]['rate_per_sqft_month']); // 2000 / 100 sq ft

        $units = collect($this->asCustomer($contact)
            ->getJson("/customer-api/booking/warehouses/{$this->w['warehouse']}/units?floor={$this->w['level']}&type=unit")
            ->assertOk()->json('data'))->keyBy('id');
        $this->assertCount(3, $units);
        $this->assertTrue($units[$this->w['u1']]['available']);
        $this->assertFalse($units[$this->w['u3']]['available']);
        $this->assertSame('unit', $units[$this->w['u1']]['type']);
        $this->assertEquals(25, $units[$this->w['u1']]['size_sqft']);
        $this->assertEquals(500, $units[$this->w['u1']]['monthly_price']);

        $lockers = $this->asCustomer($contact)
            ->getJson("/customer-api/booking/warehouses/{$this->w['warehouse']}/units?type=locker")
            ->assertOk()->json('data');
        $this->assertCount(1, $lockers);
        $this->assertSame('locker', $lockers[0]['type']);

        $this->asCustomer($contact)->getJson('/customer-api/booking/warehouses/999999999/units')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
    }

    /** @test */
    public function app_images_come_from_admin_uploads_with_design_defaults()
    {
        [, $contact] = $this->makeCustomer();

        // Nothing uploaded: the fixed screens show the design images, warehouses and floors none.
        $images = $this->asCustomer($contact)->getJson('/customer-api/booking/config')->assertOk()->json('images');
        $this->assertSame(['login_background', 'home_banner', 'type_unit', 'type_locker'], array_keys($images));
        $this->assertStringEndsWith('/sk-assets/app/type-locker.jpg', $images['type_locker']);
        foreach ($images as $url) {
            $this->assertFileExists(public_path(parse_url($url, PHP_URL_PATH)));
        }
        $warehouse = collect($this->asCustomer($contact)->getJson('/customer-api/booking/warehouses')->json('data'))
            ->firstWhere('id', $this->w['warehouse']);
        $this->assertNull($warehouse['image_url']);
        $this->assertNull($this->asCustomer($contact)
            ->getJson("/customer-api/booking/warehouses/{$this->w['warehouse']}/floors?type=unit")->json('data.0.image_url'));

        AppImage::create(['slot' => AppImage::warehouseSlot($this->w['warehouse']), 'path' => 'uploads/app-images/wh.jpg']);
        AppImage::create(['slot' => AppImage::floorSlot($this->w['level']), 'path' => 'uploads/app-images/floor.jpg']);
        AppImage::create(['slot' => 'type_locker', 'path' => 'uploads/app-images/locker.jpg']);

        $warehouse = collect($this->asCustomer($contact)->getJson('/customer-api/booking/warehouses')->json('data'))
            ->firstWhere('id', $this->w['warehouse']);
        $this->assertSame(url('/storage/uploads/app-images/wh.jpg'), $warehouse['image_url']);
        $this->asCustomer($contact)
            ->getJson("/customer-api/booking/warehouses/{$this->w['warehouse']}/floors?type=unit")
            ->assertJsonPath('data.0.image_url', url('/storage/uploads/app-images/floor.jpg'));
        $this->asCustomer($contact)->getJson('/customer-api/booking/config')
            ->assertJsonPath('images.type_locker', url('/storage/uploads/app-images/locker.jpg'))
            ->assertJsonPath('images.type_unit', asset('sk-assets/app/type-unit.jpg'));
    }

    /** @test */
    public function units_held_by_another_customer_are_shown_as_unavailable()
    {
        [, $first] = $this->makeCustomer();
        [, $second] = $this->makeCustomer();

        $this->asCustomer($first)->postJson('/customer-api/booking', $this->unitPayload([$this->w['u1']], 25))->assertCreated();

        $units = collect($this->asCustomer($second)
            ->getJson("/customer-api/booking/warehouses/{$this->w['warehouse']}/units?type=unit")
            ->json('data'))->keyBy('id');
        $this->assertFalse($units[$this->w['u1']]['available']);
        $this->assertTrue($units[$this->w['u2']]['available']);
    }

    // ------------------------------------------------------------------ guest

    /** @test */
    public function a_guest_can_fill_the_booking_form_and_books_after_signing_in()
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $warehouse = $this->w['warehouse'];

        // Before sign-in: settings, warehouses, floors, units and the price, with no token.
        $config = $this->getJson('/customer-api/booking/config')->assertOk();
        $config->assertJsonPath('currency', 'AED')->assertJsonPath('payment_methods', ['card']);
        $this->assertNotSame('none', $config->json('terms.version'));

        $this->assertNotNull(collect($this->getJson('/customer-api/booking/warehouses')->assertOk()->json('data'))
            ->firstWhere('id', $warehouse));
        $this->getJson("/customer-api/booking/warehouses/{$warehouse}/floors?type=unit")
            ->assertOk()->assertJsonPath('data.0.key', (string) $this->w['level']);
        $this->assertCount(3, $this->getJson("/customer-api/booking/warehouses/{$warehouse}/units?type=unit")
            ->assertOk()->json('data'));

        $payload = $this->unitPayload([$this->w['u1'], $this->w['u2']], 75);
        $this->postJson('/customer-api/booking/quote', $payload)
            ->assertOk()->assertJsonPath('total', 8688.75);

        // A bad or revoked token on these screens is treated as a guest, not refused.
        $this->withToken('1|not-a-real-token')->getJson('/customer-api/booking/config')->assertOk();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        // Holding units and every later step still need the customer's token.
        $this->postJson('/customer-api/booking', $payload)->assertStatus(401);
        $this->getJson('/customer-api/booking')->assertStatus(401);

        // After sign-in the app sends the same selection.
        [, $contact] = $this->makeCustomer();
        $this->asCustomer($contact)->postJson('/customer-api/booking', $payload)
            ->assertStatus(201)->assertJsonPath('status', 'draft');

        // A signed-in customer still gets the config, with their name in the terms.
        $this->asCustomer($contact)->getJson('/customer-api/booking/config')
            ->assertOk()->assertJsonPath('currency', 'AED');
    }

    /** @test */
    public function the_size_name_gives_the_unit_area_when_width_and_length_disagree_or_are_empty()
    {
        // Live data: the size is named "100 SQFT" while width/length are in metres (3 x 3), or empty.
        $size = fn (string $name) => $this->insertRow('storage_unit_sizes', [
            'unit_type_name' => $name, 'width' => '0', 'length' => '0', 'height' => '0',
            'no_of_units' => '0', 'status' => 1, 'is_deleted' => 0,
        ]);
        $metres = $this->w['u1'];
        StorageUnit::whereKey($metres)->update(['ssize_id' => $size('100 SQFT'), 'width' => '3', 'length' => '3']);
        $empty = $this->w['u3'];
        StorageUnit::whereKey($empty)->update(['ssize_id' => $size('274 SQFT'), 'width' => '', 'length' => '']);
        StorageUnit::whereKey($this->w['u2'])->update(['ssize_id' => $size('Medium')]); // a name with no area

        $units = collect($this->getJson("/customer-api/booking/warehouses/{$this->w['warehouse']}/units?type=unit")
            ->assertOk()->json('data'))->keyBy('id');
        $this->assertEquals(100, $units[$metres]['size_sqft']);
        $this->assertEquals(274, $units[$empty]['size_sqft']);
        $this->assertEquals(50, $units[$this->w['u2']]['size_sqft']); // no size name: width x length

        // The space check uses the same sizes, so a 100 sq ft unit covers 60 sq ft.
        [, $contact] = $this->makeCustomer();
        $this->asCustomer($contact)->postJson('/customer-api/booking', $this->unitPayload([$metres], 60))
            ->assertStatus(201)->assertJsonPath('quote.capacity_sqft', 100);
    }

    // ------------------------------------------------------------------ quote

    /** @test */
    public function quote_matches_the_documented_formula()
    {
        [, $contact] = $this->makeCustomer();

        $quote = $this->asCustomer($contact)->postJson('/customer-api/booking/quote', [
            'warehouse_id' => $this->w['warehouse'],
            'type' => 'unit',
            'unit_ids' => [$this->w['u1'], $this->w['u2']],
            'billing_months' => 6,
            'extras' => [(string) $this->w['tape'], (string) $this->w['insurance']],
            'start_date' => now()->addDays(3)->toDateString(),
        ])->assertOk()->json();

        $this->assertEquals(75, $quote['capacity_sqft']);
        $this->assertEquals(20.0, $quote['rate_per_sqft_month']);
        $this->assertEquals(1500, $quote['monthly_rent']);
        $this->assertEquals(9000, $quote['rent']);
        $this->assertEquals(0.10, $quote['discount_rate']);
        $this->assertEquals(900, $quote['discount']);
        $this->assertEquals(175, $quote['extras']);
        $this->assertEquals(8275, $quote['subtotal']);
        $this->assertEquals(413.75, $quote['vat']);
        $this->assertEquals(8688.75, $quote['total']);
        $this->assertSame('AED', $quote['currency']);
        $this->assertCount(2, $quote['extras_breakdown']);

        $this->assertSame(0, Booking::where('customer_id', $contact->customer_id)->count());
    }

    /** @test */
    public function with_vat_inclusive_prices_the_total_contains_the_vat_and_the_invoice_says_so()
    {
        Config::set('booking.vat_inclusive', true);
        [, $contact] = $this->makeCustomer();

        $this->getJson('/customer-api/booking/config')->assertOk()->assertJsonPath('vat_inclusive', true);

        $quote = $this->asCustomer($contact)->postJson('/customer-api/booking/quote', [
            'warehouse_id' => $this->w['warehouse'],
            'type' => 'unit',
            'unit_ids' => [$this->w['u1'], $this->w['u2']],
            'billing_months' => 6,
            'extras' => [(string) $this->w['tape'], (string) $this->w['insurance']],
            'start_date' => now()->addDays(3)->toDateString(),
        ])->assertOk()->json();

        // 9000 rent - 900 discount + 175 extras = 8275, VAT already inside.
        $this->assertEquals(8275, $quote['subtotal']);
        $this->assertTrue($quote['vat_inclusive']);
        $this->assertEquals(394.05, $quote['vat']);             // 8275 - 8275 / 1.05
        $this->assertEquals(7880.95, $quote['total_excl_vat']);
        $this->assertEquals(8275, $quote['total']);

        // The invoice charges the same total and shows the VAT inside it.
        $id = $this->createBooking($contact);
        $this->uploadEmiratesId($contact, $id);
        $version = $this->asCustomer($contact)->getJson("/customer-api/booking/{$id}/agreement")->json('terms_version');
        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => self::SIGNATURE,
            'terms_accepted' => true,
            'open_ended_accepted' => true,
            'terms_version' => $version,
        ])->assertOk();

        $invoice = Invoice::find(Booking::find($id)->invoice_id);
        $this->assertSame('inclusive', $invoice->vat_type);
        $this->assertEquals(8275, $invoice->sub_total);
        $this->assertEquals(8275, $invoice->grand_total);
        $this->assertEquals(394.05, $invoice->vatAmount());
        $this->assertEquals(7880.95, $invoice->taxableSubtotal());
    }

    /** @test */
    public function quote_rejects_a_bad_selection_with_422()
    {
        [, $contact] = $this->makeCustomer();
        $base = [
            'warehouse_id' => $this->w['warehouse'],
            'type' => 'unit',
            'unit_ids' => [$this->w['u1']],
            'billing_months' => 1,
            'start_date' => now()->toDateString(),
        ];

        $this->asCustomer($contact)->postJson('/customer-api/booking/quote', ['start_date' => now()->subDay()->toDateString()] + $base)
            ->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['start_date']]);
        $this->asCustomer($contact)->postJson('/customer-api/booking/quote', ['billing_months' => 5] + $base)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['billing_months']]);
        $this->asCustomer($contact)->postJson('/customer-api/booking/quote', ['unit_ids' => [$this->w['locker']]] + $base)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['unit_ids']]);
        $this->asCustomer($contact)->postJson('/customer-api/booking/quote', ['type' => 'locker', 'unit_ids' => [$this->w['locker'], $this->w['u1']]] + $base)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['unit_ids']]);
        $this->asCustomer($contact)->postJson('/customer-api/booking/quote', ['extras' => ['nope']] + $base)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['extras']]);
        $this->asCustomer($contact)->postJson('/customer-api/booking/quote', [])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['warehouse_id', 'type', 'unit_ids', 'billing_months', 'start_date']]);
    }

    // ----------------------------------------------------------------- create

    /** @test */
    public function create_holds_the_units_and_returns_the_reference()
    {
        [, $contact] = $this->makeCustomer();

        $response = $this->asCustomer($contact)
            ->postJson('/customer-api/booking', $this->unitPayload([$this->w['u1'], $this->w['u2']], 60))
            ->assertCreated();

        $id = $response->json('booking_id');
        $response->assertJsonPath('status', 'draft')
            ->assertJsonPath('reference', 'SK-' . now()->format('Y') . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT))
            ->assertJsonPath('required_documents', ['emirates_id'])
            ->assertJsonPath('quote.total', 8688.75)
            ->assertJsonPath('created', true);
        $this->assertNotNull($response->json('hold_expires_at'));

        $this->assertSame(2, DB::table('booking_units')->where('booking_id', $id)->whereNull('released_at')->count());
        $this->assertSame(2, StorageUnitAssignment::where('source_type', Booking::class)->where('source_id', $id)
            ->where('hold_type', StorageUnitAssignment::HOLD_SOFT)->whereNull('released_at')->count());
    }

    /** @test */
    public function a_unit_held_by_someone_else_returns_409_with_the_taken_ids()
    {
        [, $first] = $this->makeCustomer();
        [, $second] = $this->makeCustomer();

        $this->asCustomer($first)->postJson('/customer-api/booking', $this->unitPayload([$this->w['u1']], 25))->assertCreated();

        $this->asCustomer($second)
            ->postJson('/customer-api/booking', $this->unitPayload([$this->w['u1'], $this->w['u2']], 60))
            ->assertStatus(409)
            ->assertJsonPath('code', 'UNIT_UNAVAILABLE')
            ->assertJsonPath('unavailable_unit_ids', [$this->w['u1']]);
    }

    /** @test */
    public function creating_the_same_booking_again_returns_the_existing_one()
    {
        [, $contact] = $this->makeCustomer();
        $payload = $this->unitPayload([$this->w['u1'], $this->w['u2']], 60);

        $first = $this->asCustomer($contact)->postJson('/customer-api/booking', $payload)->assertCreated()->json('booking_id');
        $this->asCustomer($contact)->postJson('/customer-api/booking', $payload)
            ->assertOk()->assertJsonPath('booking_id', $first)->assertJsonPath('created', false);

        // Same Idempotency-Key, even with another body, returns the first booking.
        $keyed = $this->asCustomer($contact)->withHeaders(['Idempotency-Key' => 'k-' . $this->stamp])
            ->postJson('/customer-api/booking', $this->lockerPayload())->assertCreated()->json('booking_id');
        $this->asCustomer($contact)->withHeaders(['Idempotency-Key' => 'k-' . $this->stamp])
            ->postJson('/customer-api/booking', $this->lockerPayload())
            ->assertOk()->assertJsonPath('booking_id', $keyed);

        $this->assertSame(2, Booking::where('customer_id', $contact->customer_id)->count());
    }

    /** @test */
    public function units_must_cover_the_space_needed()
    {
        [, $contact] = $this->makeCustomer();

        $this->asCustomer($contact)->postJson('/customer-api/booking', $this->unitPayload([$this->w['u1']], 60))
            ->assertStatus(422)->assertJsonStructure(['errors' => ['unit_ids']]);
        $this->asCustomer($contact)->postJson('/customer-api/booking', $this->unitPayload([$this->w['u1']], 10))
            ->assertStatus(422)->assertJsonStructure(['errors' => ['space_needed_sqft']]);

        // Lockers skip the space step.
        $this->asCustomer($contact)->postJson('/customer-api/booking', $this->lockerPayload())
            ->assertCreated()->assertJsonPath('status', 'draft');
    }

    /** @test */
    public function bookings_are_private_to_their_customer()
    {
        [, $owner] = $this->makeCustomer();
        [, $other] = $this->makeCustomer();
        $id = $this->createBooking($owner);

        $this->asCustomer($other)->getJson("/customer-api/booking/{$id}")
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asCustomer($other)->deleteJson("/customer-api/booking/{$id}")->assertStatus(403);
        $this->asCustomer($owner)->getJson('/customer-api/booking/999999999')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson("/customer-api/booking/{$id}")->assertStatus(401);
    }

    // -------------------------------------------------------------- documents

    /** @test */
    public function documents_move_the_booking_forward_and_are_reused_next_time()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->createBooking($contact);

        $this->asCustomer($contact)->post("/customer-api/booking/{$id}/documents", [
            'type' => 'emirates_id',
            'file' => UploadedFile::fake()->create('eid.exe', 10, 'application/x-msdownload'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonStructure(['errors' => ['file']]);

        $this->asCustomer($contact)->post("/customer-api/booking/{$id}/documents", [
            'type' => 'emirates_id',
            'file' => UploadedFile::fake()->create('big.pdf', 6 * 1024, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonStructure(['errors' => ['file']]);

        $this->asCustomer($contact)->post("/customer-api/booking/{$id}/documents", [
            'type' => 'passport',
            'file' => UploadedFile::fake()->create('passport.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('documents_pending', Booking::find($id)->status);

        $this->asCustomer($contact)->post("/customer-api/booking/{$id}/documents", [
            'type' => 'emirates_id',
            'file' => UploadedFile::fake()->create('eid.pdf', 180, 'application/pdf'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('type', 'emirates_id')
            ->assertJsonPath('file_name', 'eid.pdf')
            ->assertJsonPath('uploaded', true)
            ->assertJsonPath('status', 'awaiting_signature');

        $doc = DB::table('booking_documents')->where('booking_id', $id)->where('type', 'emirates_id')->first();
        Storage::disk('local')->assertExists($doc->path);

        $state = collect($this->asCustomer($contact)->getJson("/customer-api/booking/{$id}")->json('documents'))->keyBy('type');
        $this->assertTrue($state['emirates_id']['uploaded']);
        $this->assertFalse($state['trade_licence']['uploaded']);

        $this->asCustomer($contact)->deleteJson("/customer-api/booking/{$id}/documents/passport")
            ->assertOk()->assertJsonPath('deleted', true);
        $this->asCustomer($contact)->deleteJson("/customer-api/booking/{$id}/documents/passport")->assertStatus(404);
        $this->assertSame('awaiting_signature', Booking::find($id)->status);

        // A later booking sees the Emirates ID already on file.
        $this->asCustomer($contact)->deleteJson("/customer-api/booking/{$id}")->assertOk();
        $next = $this->asCustomer($contact)->postJson('/customer-api/booking', $this->lockerPayload())->assertCreated();
        $next->assertJsonPath('already_on_file', ['emirates_id']);
    }

    // ---------------------------------------------------------- agreement/sign

    /** @test */
    public function agreement_shows_the_booking_and_filled_in_terms()
    {
        [, $contact] = $this->makeCustomer(['phone' => '+971 50 1234567']);
        $id = $this->createBooking($contact);

        $this->asCustomer($contact)->getJson("/customer-api/booking/{$id}/agreement")
            ->assertOk()
            ->assertJsonPath('customer.name', 'App Test')
            ->assertJsonPath('customer.phone', '+971 50 1234567')
            ->assertJsonPath('warehouse', 'Sharjah ' . $this->stamp)
            ->assertJsonPath('billing_months', 6)
            ->assertJsonPath('quote.total', 8688.75)
            ->assertJsonPath('pdf_url', null)
            ->assertJsonPath('signed', false)
            ->assertJsonCount(2, 'units');

        $html = $this->asCustomer($contact)->getJson("/customer-api/booking/{$id}/agreement")->json('terms_html');
        $this->assertStringContainsString('Booking terms for App Test', $html);
        $this->assertStringContainsString('A-01', $html);
    }

    /** @test */
    public function signing_needs_documents_both_checkboxes_and_a_signature()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->createBooking($contact);

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => self::SIGNATURE,
            'terms_accepted' => true,
            'open_ended_accepted' => true,
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['documents']]);

        $this->uploadEmiratesId($contact, $id);

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => self::SIGNATURE,
            'terms_accepted' => true,
            'open_ended_accepted' => false,
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['open_ended_accepted']]);

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => 'not-an-image',
            'terms_accepted' => true,
            'open_ended_accepted' => true,
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['signature']]);

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => self::SIGNATURE,
            'terms_accepted' => true,
            'open_ended_accepted' => true,
            'terms_version' => 'old-version',
        ])->assertStatus(422)->assertJsonStructure(['errors' => ['terms_version']]);

        $this->assertNull(Booking::find($id)->contract_id);
    }

    /** @test */
    public function signing_creates_the_contract_and_invoice_and_books_the_units()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->createBooking($contact);
        $this->uploadEmiratesId($contact, $id);
        $version = $this->asCustomer($contact)->getJson("/customer-api/booking/{$id}/agreement")->json('terms_version');

        $signed = $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => self::SIGNATURE,
            'terms_accepted' => true,
            'open_ended_accepted' => true,
            'terms_version' => $version,
        ])->assertOk()
            ->assertJsonPath('signed', true)
            ->assertJsonPath('status', 'awaiting_payment')
            ->json();

        $booking = Booking::find($id);
        $this->assertSame($signed['contract_id'], (int) $booking->contract_id);
        $this->assertSame(hashid_encode($booking->contract_id), $signed['contract_hashid']);
        $this->assertStringContainsString('/storage/uploads/contract_sign_images/', $signed['signature_url']);
        Storage::assertExists('public/uploads/contract_sign_images/' . $booking->signature_image);
        $this->assertNotNull($booking->terms_accepted_at);
        $this->assertNotNull($booking->open_ended_accepted_at);

        $contract = DB::table('contracts')->find($booking->contract_id);
        $this->assertSame(1, (int) $contract->is_signed);
        $this->assertSame(3, (int) $contract->status);
        $this->assertSame($this->w['template'], (int) $contract->template_id);

        $estimate = DB::table('estimates')->find($booking->estimate_id);
        $this->assertSame(3, (int) $estimate->status);
        $this->assertSame(2, DB::table('estimate_storage_units')->where('estimate_id', $estimate->id)->count());

        $invoice = Invoice::find($booking->invoice_id);
        $this->assertEquals(8275, $invoice->sub_total);
        $this->assertEquals(5, $invoice->vat);
        $this->assertEquals(8688.75, $invoice->grand_total);
        $this->assertSame((int) $booking->contract_id, (int) $invoice->contract_id);
        $items = DB::table('invoice_items')->where('invoice_id', $invoice->id)->get();
        $this->assertSame(['addon', 'addon', 'storage_unit', 'storage_unit'], $items->pluck('category')->sort()->values()->all());
        $this->assertEquals(8275, round($items->sum('total_price'), 2));

        foreach ([$this->w['u1'], $this->w['u2']] as $unitId) {
            $this->assertSame(StorageUnitStatus::BOOKED_NOT_PAID, StorageUnit::find($unitId)->status);
        }

        // The contract shows up in the existing app lists.
        $contracts = $this->asCustomer($contact)->postJson('/customer-api/contract-list')->assertOk()->json();
        $this->assertStringContainsString('App booking ' . $booking->reference, json_encode($contracts));

        // The existing contract PDF endpoint works for it.
        $pdf = $this->asCustomer($contact)->get('/customer-api/contract-pdf/' . $booking->contract_id);
        $pdf->assertOk();
        $this->assertStringContainsString('pdf', strtolower((string) $pdf->headers->get('content-type')));

        // Signing twice returns the same contract.
        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => self::SIGNATURE, 'terms_accepted' => true, 'open_ended_accepted' => true,
        ])->assertOk()->assertJsonPath('contract_id', (int) $booking->contract_id);
        $this->assertSame(1, DB::table('contracts')->where('subject', 'App booking ' . $booking->reference)->count());

        // Documents are locked after signing.
        $this->asCustomer($contact)->deleteJson("/customer-api/booking/{$id}/documents/emirates_id")
            ->assertStatus(409)->assertJsonPath('code', 'ALREADY_SIGNED');
    }

    // ---------------------------------------------------------------- payment

    /** @test */
    public function paying_and_verifying_activates_the_booking()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->signedBooking($contact);
        $booking = Booking::find($id);

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/pay", ['method' => 'apple_pay'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['method']]);

        $pay = $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/pay", ['method' => 'card'])
            ->assertOk()
            ->assertJsonPath('invoice_id', (int) $booking->invoice_id)
            ->assertJsonPath('amount', 8688.75)
            ->assertJsonPath('currency', 'AED')
            ->assertJsonPath('payment_url', 'https://paypage.sandbox.ngenius-payments.com/?code=abc')
            ->json();
        $this->assertSame($this->orderRef, $pay['order_reference']);
        $this->assertNotNull(Booking::find($id)->payment_started_at);

        // Not paid yet.
        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/verify-payment", ['order_reference' => $pay['order_reference']])
            ->assertOk()->assertJsonPath('paid', false)->assertJsonPath('status', 'awaiting_payment');

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/verify-payment", ['order_reference' => 'someone-elses'])
            ->assertStatus(422);

        $this->orderPaid = true;
        $this->orderMinor = 868875;

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/verify-payment", ['order_reference' => $pay['order_reference']])
            ->assertOk()
            ->assertJsonPath('paid', true)
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('reference', $booking->reference)
            ->assertJsonPath('paid_via', 'Card')
            ->assertJsonPath('paid_amount', 8688.75)
            ->assertJsonPath('invoice_id', (int) $booking->invoice_id)
            ->assertJsonPath('contract_id', (int) $booking->contract_id)
            ->assertJsonPath('start_date', now()->addDays(3)->toDateString());

        $invoice = Invoice::find($booking->invoice_id);
        $invoice->load(array_keys(Invoice::paymentStatusRelations()));
        $this->assertSame(Invoice::PAYMENT_PAID, $invoice->resolvePaymentStatusValue());
        $this->assertSame(1, Payment::where('invoice_id', $booking->invoice_id)->where('is_deleted', 0)->count());
        foreach ([$this->w['u1'], $this->w['u2']] as $unitId) {
            $this->assertSame(StorageUnitStatus::BOOKED, StorageUnit::find($unitId)->status);
        }

        // Verify again is harmless; paid bookings cannot be cancelled or paid again.
        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/verify-payment")->assertOk()->assertJsonPath('paid', true);
        $this->assertSame(1, Payment::where('invoice_id', $booking->invoice_id)->where('is_deleted', 0)->count());
        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/pay", ['method' => 'card'])
            ->assertStatus(409)->assertJsonPath('code', 'BOOKING_ACTIVE');
        $this->asCustomer($contact)->deleteJson("/customer-api/booking/{$id}")
            ->assertStatus(409)->assertJsonPath('code', 'BOOKING_ACTIVE');

        $payments = $this->asCustomer($contact)->postJson('/customer-api/payment-list')->assertOk()->json();
        $this->assertStringContainsString((string) $booking->invoice_id, json_encode($payments));

        $list = $this->asCustomer($contact)->getJson('/customer-api/booking')->assertOk()->json('data');
        $this->assertSame('active', collect($list)->firstWhere('booking_id', $id)['status']);

        // "open" lists only unfinished bookings.
        $open = $this->asCustomer($contact)->postJson('/customer-api/booking', $this->lockerPayload())->assertCreated()->json('booking_id');
        $ids = collect($this->asCustomer($contact)->getJson('/customer-api/booking?status=open')->assertOk()->json('data'))->pluck('booking_id')->all();
        $this->assertSame([$open], $ids);
    }

    /** @test */
    public function an_app_payment_in_the_browser_returns_to_the_app_through_its_deep_link()
    {
        Config::set('booking.payment_methods', ['card', 'apple_pay', 'google_pay']);
        Config::set('booking.app_return_url', 'storagekeys://payment-result');
        [, $contact] = $this->makeCustomer();
        $id = $this->signedBooking($contact);

        $this->getJson('/customer-api/booking/config')->assertOk()
            ->assertJsonPath('payment_methods', ['card', 'apple_pay', 'google_pay']);

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/pay", ['method' => 'apple_pay', 'return_to' => 'browser'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['return_to']]);

        $pay = $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/pay", ['method' => 'apple_pay', 'return_to' => 'app'])
            ->assertOk()->assertJsonPath('method', 'apple_pay')->json();

        // N-Genius is told to come back to the booking's return page.
        Http::assertSent(function ($request) use ($id) {
            if ($request->method() !== 'POST' || !str_contains($request->url(), '/orders')) {
                return false;
            }
            $attrs = $request->data()['merchantAttributes'] ?? [];

            return str_ends_with($attrs['redirectUrl'] ?? '', "/customer-api/booking/{$id}/payment-return")
                && str_ends_with($attrs['cancelUrl'] ?? '', "/customer-api/booking/{$id}/payment-return?cancelled=1");
        });

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $deepLink = fn (string $query) => e('storagekeys://payment-result?booking_id=' . $id . $query);

        // A reference from another booking tells nothing.
        $this->get("/customer-api/booking/{$id}/payment-return?ref=someone-elses")
            ->assertOk()->assertSee($deepLink('&status=unknown'), false);

        // Cancelled on the payment page.
        $this->get("/customer-api/booking/{$id}/payment-return?cancelled=1")
            ->assertOk()->assertSee($deepLink('&status=cancelled'), false);

        // Back without paying: N-Genius still says STARTED, so the app checks with verify-payment.
        $this->get("/customer-api/booking/{$id}/payment-return?ref=" . $pay['order_reference'])
            ->assertOk()->assertSee($deepLink('&status=pending&order_reference=' . $pay['order_reference']), false);
        $this->assertSame(Booking::STATUS_AWAITING_PAYMENT, Booking::find($id)->status);

        // Paid: the page confirms the payment itself, before the app asks.
        $this->orderPaid = true;
        $this->orderMinor = 868875;
        $this->get("/customer-api/booking/{$id}/payment-return?ref=" . $pay['order_reference'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Payment received')
            ->assertSee($deepLink('&status=paid&order_reference=' . $pay['order_reference']), false);
        $this->assertSame(Booking::STATUS_ACTIVE, Booking::find($id)->status);
        $this->assertSame(1, Payment::where('invoice_id', Booking::find($id)->invoice_id)->where('is_deleted', 0)->count());

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/verify-payment", ['order_reference' => $pay['order_reference']])
            ->assertOk()->assertJsonPath('paid', true)->assertJsonPath('paid_via', 'Apple Pay');
        $this->assertSame(1, Payment::where('invoice_id', Booking::find($id)->invoice_id)->where('is_deleted', 0)->count());

        // An unknown booking.
        $this->get('/customer-api/booking/999999999/payment-return?ref=x')
            ->assertOk()->assertSee(e('storagekeys://payment-result?booking_id=999999999&status=unknown'), false);
    }

    /** @test */
    public function staff_see_the_app_booking_and_its_documents_on_the_contract()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->signedBooking($contact);
        $booking = Booking::with('documents')->find($id);
        $doc = $booking->documents->firstWhere('type', 'emirates_id');
        $this->assertNotNull($doc);

        // Not signed in as staff: no document, even with a customer token.
        // (A real request starts on the web guard; earlier app calls in this test switched it.)
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->get('/admin/booking-document/' . $doc->id)->assertRedirect();
        $this->asCustomer($contact)->get('/admin/booking-document/' . $doc->id)->assertRedirect();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        // Staff need a role for the admin menu.
        $typeId = $this->insertRow('types', ['name' => 'app' . $this->stamp, 'alias' => 'app']);
        $roleId = $this->insertRow('roles', ['name' => 'Staff ' . $this->stamp, 'is_admin' => 0, 'is_default' => 0, 'type_id' => $typeId]);
        DB::table('role_user')->insert(['user_id' => $this->w['user'], 'role_id' => $roleId]);
        $staff = \App\Models\User::find($this->w['user']);
        $page = $this->actingAs($staff, 'web')->get('/admin/contract/detail/' . $booking->contract_id)->assertOk();
        $page->assertSee('App booking')
            ->assertSee($booking->reference)
            ->assertSee('Waiting for payment')
            ->assertSee('Emirates ID')
            ->assertSee('eid.pdf')
            ->assertSee('Unpaid')
            ->assertSee(route('booking-document.show', $doc->id), false);

        $view = $this->actingAs($staff, 'web')->get('/admin/booking-document/' . $doc->id)->assertOk();
        $this->assertSame('application/pdf', $view->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', (string) $view->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $view->headers->get('X-Content-Type-Options'));

        $download = $this->actingAs($staff, 'web')->get('/admin/booking-document/' . $doc->id . '?download=1')->assertOk();
        $this->assertStringStartsWith('attachment; filename="eid.pdf"', (string) $download->headers->get('Content-Disposition'));

        $this->actingAs($staff, 'web')->get('/admin/booking-document/999999999')->assertNotFound();

        // Contracts list: the Source filter and the data behind the "APP" badge.
        $appIds = collect($this->actingAs($staff, 'web')->getJson('/admin/get-contracts?source=app')->assertOk()->json())->pluck('id');
        $this->assertTrue($appIds->contains($booking->contract_id));
        $row = collect($this->actingAs($staff, 'web')->getJson('/admin/get-contracts')->assertOk()->json())->firstWhere('id', $booking->contract_id);
        $this->assertSame($booking->reference, $row['app_booking']['reference']);
        $staffIds = collect($this->actingAs($staff, 'web')->getJson('/admin/get-contracts?source=staff')->assertOk()->json())->pluck('id');
        $this->assertFalse($staffIds->contains($booking->contract_id));

        $this->actingAs($staff, 'web')->get('/admin/contract?source=app')->assertOk()
            ->assertSee('<option value="app" selected', false)
            ->assertSee('source: "app"', false);
        $this->actingAs($staff, 'web')->get('/admin/contract?source=<script>')->assertOk()
            ->assertSee('<option value="all" selected', false)
            ->assertDontSee('<script>"', false);
    }

    /** @test */
    public function paying_before_signing_is_refused()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->createBooking($contact);

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/pay", ['method' => 'card'])
            ->assertStatus(409)->assertJsonPath('code', 'NOT_SIGNED');
    }

    /** @test */
    public function a_payment_recorded_elsewhere_activates_the_booking_on_next_read()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->signedBooking($contact);
        $booking = Booking::find($id);

        // For example the N-Genius webhook recorded the payment.
        Payment::create([
            'customer_id' => $booking->customer_id,
            'invoice_id' => $booking->invoice_id,
            'contract_id' => $booking->contract_id,
            'payment_date' => now()->toDateString(),
            'amount_received' => 8688.75,
            'payment_method' => 3,
            'status' => 1,
            'is_deleted' => 0,
        ]);

        $this->asCustomer($contact)->getJson("/customer-api/booking/{$id}")
            ->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('paid', true);
    }

    // ---------------------------------------------------------- expiry/cancel

    /** @test */
    public function an_expired_hold_releases_the_units_and_returns_410()
    {
        [, $contact] = $this->makeCustomer();
        [, $other] = $this->makeCustomer();
        $id = $this->createBooking($contact);
        Booking::whereKey($id)->update(['hold_expires_at' => now()->subMinute()]);

        $this->asCustomer($contact)->getJson("/customer-api/booking/{$id}")
            ->assertOk()->assertJsonPath('status', 'expired');
        $this->asCustomer($contact)->post("/customer-api/booking/{$id}/documents", [
            'type' => 'emirates_id',
            'file' => UploadedFile::fake()->create('eid.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(410)->assertJsonPath('code', 'HOLD_EXPIRED');

        $this->assertSame(0, StorageUnitAssignment::where('source_type', Booking::class)->where('source_id', $id)->whereNull('released_at')->count());
        $this->asCustomer($other)->postJson('/customer-api/booking', $this->unitPayload([$this->w['u1'], $this->w['u2']], 60))
            ->assertCreated();
    }

    /** @test */
    public function the_expiry_command_releases_a_signed_but_unpaid_booking()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->signedBooking($contact);
        $booking = Booking::find($id);
        Booking::whereKey($id)->update(['hold_expires_at' => now()->subMinute()]);

        $this->artisan('booking:expire-holds')->assertExitCode(0);

        $this->assertSame('expired', Booking::find($id)->status);
        $this->assertSame(1, (int) DB::table('contracts')->where('id', $booking->contract_id)->value('is_deleted'));
        $this->assertSame(1, (int) DB::table('invoices')->where('id', $booking->invoice_id)->value('is_deleted'));
        $this->assertSame(0, StorageUnitAssignment::where('source_type', \App\Models\Contract::class)
            ->where('source_id', $booking->contract_id)->whereNull('released_at')->count());
        foreach ([$this->w['u1'], $this->w['u2']] as $unitId) {
            $this->assertSame(StorageUnitStatus::VACANT, StorageUnit::find($unitId)->status);
        }
    }

    /** @test */
    public function a_started_payment_keeps_the_units_while_the_gateway_does_not_answer()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->signedBooking($contact);
        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/pay", ['method' => 'card'])->assertOk();
        $holdOver = ['hold_expires_at' => now()->subMinute(), 'payment_started_at' => now()->subHours(3)];
        Booking::whereKey($id)->update($holdOver);

        // The customer paid, but N-Genius is down when the hold runs out.
        $this->gatewayDown = true;
        $this->artisan('booking:expire-holds')->assertExitCode(0);
        $booking = Booking::find($id);
        $this->assertSame('awaiting_payment', $booking->status);
        $this->assertSame(0, (int) DB::table('invoices')->where('id', $booking->invoice_id)->value('is_deleted'));
        $this->assertSame(StorageUnitStatus::BOOKED_NOT_PAID, StorageUnit::find($this->w['u1'])->status);

        // N-Genius answers again: the payment is found and the booking goes active.
        $this->gatewayDown = false;
        $this->orderPaid = true;
        $this->orderMinor = 868875;
        $this->artisan('booking:expire-holds')->assertExitCode(0);
        $this->assertSame('active', Booking::find($id)->status);
    }

    /** @test */
    public function an_unanswered_payment_is_released_after_a_day()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->signedBooking($contact);
        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/pay", ['method' => 'card'])->assertOk();
        Booking::whereKey($id)->update(['hold_expires_at' => now()->subMinute(), 'payment_started_at' => now()->subHours(25)]);

        $this->gatewayDown = true;
        $this->artisan('booking:expire-holds')->assertExitCode(0);

        $this->assertSame('expired', Booking::find($id)->status);
        $this->assertSame(StorageUnitStatus::VACANT, StorageUnit::find($this->w['u1'])->status);
    }

    /** @test */
    public function cancelling_releases_the_units()
    {
        [, $contact] = $this->makeCustomer();
        $id = $this->signedBooking($contact);
        $booking = Booking::find($id);

        $this->asCustomer($contact)->deleteJson("/customer-api/booking/{$id}")
            ->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('cancelled', true);

        $this->assertSame(1, (int) DB::table('contracts')->where('id', $booking->contract_id)->value('is_deleted'));
        $this->assertSame(StorageUnitStatus::VACANT, StorageUnit::find($this->w['u1'])->status);

        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => self::SIGNATURE, 'terms_accepted' => true, 'open_ended_accepted' => true,
        ])->assertStatus(409)->assertJsonPath('code', 'BOOKING_CANCELLED');

        // Cancelling again is harmless.
        $this->asCustomer($contact)->deleteJson("/customer-api/booking/{$id}")->assertOk()->assertJsonPath('status', 'cancelled');
    }

    // ---------------------------------------------------------------- helpers

    private function createBooking(Contact $contact): int
    {
        return (int) $this->asCustomer($contact)
            ->postJson('/customer-api/booking', $this->unitPayload([$this->w['u1'], $this->w['u2']], 60))
            ->assertCreated()
            ->json('booking_id');
    }

    private function signedBooking(Contact $contact): int
    {
        $id = $this->createBooking($contact);
        $this->uploadEmiratesId($contact, $id);
        $this->asCustomer($contact)->postJson("/customer-api/booking/{$id}/sign", [
            'signature' => self::SIGNATURE,
            'terms_accepted' => true,
            'open_ended_accepted' => true,
        ])->assertOk();

        return $id;
    }

    private function uploadEmiratesId(Contact $contact, int $id): void
    {
        $this->asCustomer($contact)->post("/customer-api/booking/{$id}/documents", [
            'type' => 'emirates_id',
            'file' => UploadedFile::fake()->create('eid.pdf', 50, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();
    }

    private function unitPayload(array $unitIds, float $space): array
    {
        return [
            'warehouse_id' => $this->w['warehouse'],
            'type' => 'unit',
            'space_needed_sqft' => $space,
            'unit_ids' => $unitIds,
            'start_date' => now()->addDays(3)->toDateString(),
            'billing_months' => 6,
            'extras' => [(string) $this->w['tape'], (string) $this->w['insurance']],
        ];
    }

    private function lockerPayload(): array
    {
        return [
            'warehouse_id' => $this->w['warehouse'],
            'type' => 'locker',
            'unit_ids' => [$this->w['locker']],
            'start_date' => now()->toDateString(),
            'billing_months' => 1,
        ];
    }

    private function asCustomer(Contact $contact)
    {
        $this->app['auth']->forgetGuards();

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
        $model->password = Hash::make('secret123');
        if (isset($contact['phone'])) {
            $model->phone = $contact['phone'];
        }
        $model->save();

        return [$customer->fresh(), $model->fresh()];
    }

    /** Warehouse with one floor, three units (25, 50, 25 sq ft) and a locker, plus prices and a template. */
    private function makeCatalog(): array
    {
        $ids = [];
        $ids['user'] = $this->insertRow('users', [
            'first_name' => 'Staff', 'last_name' => 'User',
            'email' => $this->stamp . '@staff.test', 'password' => Hash::make('x'),
        ]);
        Config::set('booking.staff_user_id', $ids['user']);

        $ids['location'] = $this->insertRow('locations', [
            'loc_name' => 'Industrial Area 13, Sharjah', 'city_id' => 1, 'country_id' => 1,
            'lat' => '25.3', 'lang' => '55.4', 'status' => 1, 'is_deleted' => 0,
        ]);
        $ids['warehouse'] = $this->insertRow('warehouses', [
            'name' => 'Sharjah ' . $this->stamp, 'loc_id' => $ids['location'],
            'description' => 'Test', 'status' => 1, 'is_deleted' => 0,
        ]);
        $ids['level'] = $this->insertRow('storage_unit_levels', [
            'name' => 'Ground Floor', 'description' => 'Drive-up loading', 'status' => 1, 'is_deleted' => 0,
        ]);
        $unitType = $this->insertRow('storage_types', ['name' => 'Standard ' . $this->stamp, 'description' => 'x', 'status' => 1, 'is_deleted' => 0]);
        $lockerType = $this->insertRow('storage_types', ['name' => 'Locker ' . $this->stamp, 'description' => 'x', 'status' => 1, 'is_deleted' => 0]);

        $unit = fn (string $name, int $type, string $w, string $l, int $price) => $this->insertRow('storage_units', [
            'storage_unit_name' => $name, 'wh_id' => $ids['warehouse'], 'stype_id' => $type,
            'slevel_id' => $ids['level'], 'width' => $w, 'length' => $l, 'height' => '8',
            'price' => $price, 'status' => StorageUnitStatus::VACANT, 'is_maintenance' => 0, 'is_deleted' => 0,
        ]);
        $ids['u1'] = $unit('A-01', $unitType, '5', '5', 500);
        $ids['u2'] = $unit('A-02', $unitType, '5', '10', 1000);
        $ids['u3'] = $unit('A-03', $unitType, '5', '5', 500);
        $ids['locker'] = $unit('L-01', $lockerType, '3.25', '4', 185);

        DB::table('term_lengths')->update(['status' => 0]);
        $ids['term1'] = $this->insertRow('term_lengths', ['title' => 'Monthly', 'term_period' => 1, 'discount_percentage' => 0, 'status' => 1, 'is_deleted' => 0]);
        $ids['term6'] = $this->insertRow('term_lengths', ['title' => 'Every 6 months', 'term_period' => 6, 'discount_percentage' => 10, 'status' => 1, 'is_deleted' => 0]);
        $ids['term12'] = $this->insertRow('term_lengths', ['title' => 'Yearly', 'term_period' => 12, 'discount_percentage' => 15, 'status' => 1, 'is_deleted' => 0]);

        $ids['tape'] = $this->insertRow('addons', ['name' => 'Tape', 'price' => 75, 'category' => 'packing', 'status' => 1, 'is_deleted' => 0]);
        $ids['insurance'] = $this->insertRow('addons', ['name' => 'Insurance', 'price' => 100, 'category' => 'insurance', 'status' => 1, 'is_deleted' => 0]);

        $ids['template'] = $this->insertRow('contract_templates', [
            'temp_title' => 'App booking terms',
            'temp_body' => '<p>Booking terms for {{contact.full_name}}. Units: {{unit_no}}. Start {{start_date}}.</p>',
            'status' => 1, 'is_deleted' => 0, 'updated_at' => now(), 'created_at' => now(),
        ]);
        Config::set('booking.contract_template_id', $ids['template']);

        return $ids;
    }

    private function fakeGateway(): void
    {
        $this->orderRef = 'ord-' . $this->stamp;

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, 'access-token')) {
                return Http::response(['access_token' => 'test-token', 'expires_in' => 300], 200);
            }

            if ($request->method() === 'POST' && str_contains($url, '/orders')) {
                return Http::response([
                    'reference' => $this->orderRef,
                    '_links' => ['payment' => ['href' => 'https://paypage.sandbox.ngenius-payments.com/?code=abc']],
                ], 200);
            }

            if ($this->gatewayDown) {
                return Http::response(['message' => 'Service unavailable'], 503);
            }

            if (str_contains($url, '/orders/' . $this->orderRef)) {
                $state = $this->orderPaid ? 'CAPTURED' : 'STARTED';

                return Http::response([
                    'reference' => $this->orderRef,
                    'amount' => ['currencyCode' => 'AED', 'value' => $this->orderMinor ?: 868875],
                    '_embedded' => ['payment' => [[
                        'state' => $state,
                        'amount' => ['currencyCode' => 'AED', 'value' => $this->orderMinor ?: 868875],
                    ]]],
                ], 200);
            }

            return Http::response(['ok' => true], 200);
        });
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
}
