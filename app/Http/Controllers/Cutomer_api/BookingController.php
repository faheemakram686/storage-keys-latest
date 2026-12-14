<?php

namespace App\Http\Controllers\Cutomer_api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Contact;
use App\Models\Warehouse;
use App\Services\Booking\BookingCatalogService;
use App\Services\Booking\BookingException;
use App\Services\Booking\BookingPricingService;
use App\Services\Booking\BookingService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Customer app booking: /customer-api/booking/...
 * See docs/StorageKeys-Customer-App-API-Guide.pdf, "Booking".
 */
class BookingController extends Controller
{
    public function __construct(
        private BookingService $bookings,
        private BookingCatalogService $catalog,
        private BookingPricingService $pricing
    ) {
    }

    public function config(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->bookings->config($this->optionalContact($request)));
    }

    public function warehouses(Request $request): JsonResponse
    {
        return $this->run(fn () => ['data' => $this->catalog->warehouses()]);
    }

    public function floors(Request $request, $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $this->validateQuery($request, ['type' => 'sometimes|nullable|in:unit,locker']);

            return ['data' => $this->catalog->floors($this->warehouse($id), $request->query('type'))];
        });
    }

    public function units(Request $request, $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $this->validateQuery($request, [
                'floor' => 'sometimes|nullable|integer',
                'type' => 'sometimes|nullable|in:unit,locker',
                'min_sqft' => 'sometimes|nullable|numeric|min:0',
                'start_date' => 'sometimes|nullable|date_format:Y-m-d',
            ]);
            $minSqft = $request->query('min_sqft');

            return ['data' => $this->catalog->units(
                $this->warehouse($id),
                $request->query('floor'),
                $request->query('type'),
                $minSqft !== null && $minSqft !== '' ? (float) $minSqft : null
            )];
        });
    }

    public function quote(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->pricing->priceSelection($this->bookingInput($request))['quote']);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $result = $this->bookings->create(
                $this->contact($request),
                $this->bookingInput($request) + ['space_needed_sqft' => $request->input('space_needed_sqft')],
                $request->header('Idempotency-Key')
            );

            $booking = $result['booking'];
            if (!$result['created'] && !$booking->isHolding()) {
                // The earlier booking for this key is finished; tell the app why.
                $this->bookings->assertOpen($booking);
            }

            return response()->json(
                $this->bookings->createdPayload($booking) + ['created' => $result['created']],
                $result['created'] ? 201 : 200
            );
        });
    }

    public function index(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $this->validateQuery($request, [
                // "open" = every unfinished booking (draft … awaiting_payment).
                'status' => 'sometimes|nullable|in:' . implode(',', [
                    'open',
                    Booking::STATUS_DRAFT, Booking::STATUS_DOCUMENTS_PENDING, Booking::STATUS_AWAITING_SIGNATURE,
                    Booking::STATUS_AWAITING_PAYMENT, Booking::STATUS_ACTIVE, Booking::STATUS_CANCELLED,
                    Booking::STATUS_EXPIRED,
                ]),
            ]);

            return ['data' => $this->bookings->listFor($this->contact($request), $request->query('status'))];
        });
    }

    public function show(Request $request, $id): JsonResponse
    {
        return $this->run(fn () => $this->bookings->present($this->booking($request, $id)));
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        return $this->run(fn () => $this->bookings->cancel($this->booking($request, $id)));
    }

    public function uploadDocument(Request $request, $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $booking = $this->booking($request, $id);
            $file = $request->file('file');

            return $this->bookings->uploadDocument($booking, ['type' => $request->input('type')], is_array($file) ? null : $file);
        });
    }

    public function deleteDocument(Request $request, $id, $type): JsonResponse
    {
        return $this->run(fn () => $this->bookings->deleteDocument($this->booking($request, $id), (string) $type));
    }

    public function agreement(Request $request, $id): JsonResponse
    {
        return $this->run(fn () => $this->bookings->agreement($this->booking($request, $id)));
    }

    public function sign(Request $request, $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $booking = $this->booking($request, $id);
            $file = $request->file('signature');

            return $this->bookings->sign($booking, [
                'signature' => is_string($request->input('signature')) ? $request->input('signature') : null,
                'terms_accepted' => $request->input('terms_accepted'),
                'open_ended_accepted' => $request->input('open_ended_accepted'),
                'terms_version' => $request->input('terms_version'),
            ], is_array($file) ? null : $file);
        });
    }

    public function pay(Request $request, $id): JsonResponse
    {
        return $this->run(fn () => $this->bookings->pay($this->booking($request, $id), [
            'method' => $request->input('method', 'card'),
            'return_to' => $request->input('return_to'),
        ]));
    }

    /**
     * Public page N-Genius opens after a payment started with return_to=app.
     * It confirms the payment and sends the shopper back to the app.
     */
    public function paymentReturn(Request $request, $id)
    {
        $ref = (string) $request->query('ref', '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $ref)) {
            $ref = '';
        }

        $result = $this->bookings->paymentReturn((int) $id, $ref, $request->boolean('cancelled'));

        $base = (string) config('booking.app_return_url', 'storagekeys://payment-result');
        $appUrl = $base . (str_contains($base, '?') ? '&' : '?') . http_build_query(array_filter([
            'booking_id' => $result['booking_id'],
            'status' => $result['status'],
            'order_reference' => $result['order_reference'],
        ], fn ($v) => $v !== '' && $v !== null));

        return response()
            ->view('booking.app-payment-return', ['appUrl' => $appUrl, 'status' => $result['status']])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function verifyPayment(Request $request, $id): JsonResponse
    {
        return $this->run(fn () => $this->bookings->verifyPayment($this->booking($request, $id), [
            'order_reference' => $request->input('order_reference'),
        ]));
    }

    // ------------------------------------------------------------------

    /** Runs an action and turns booking errors into the documented JSON errors. */
    private function run(Closure $action): JsonResponse
    {
        try {
            $result = $action();

            return $result instanceof JsonResponse ? $result : response()->json($result, 200);
        } catch (BookingException $e) {
            return response()->json($e->toArray(), $e->status);
        } catch (\Throwable $e) {
            Log::error('Customer app booking error', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return response()->json(['message' => 'Something went wrong. Please try again.', 'code' => 'SERVER_ERROR'], 500);
        }
    }

    private function contact(Request $request): Contact
    {
        $user = $request->user();
        if (!$user instanceof Contact || !$user->customer_id) {
            throw new BookingException(401, 'Unauthenticated.');
        }

        return $user;
    }

    /**
     * The signed-in customer on a public booking endpoint, or null for a guest.
     * A token is optional there; a staff token or a bad token counts as a guest.
     */
    private function optionalContact(Request $request): ?Contact
    {
        $user = $request->user() ?? $request->user('sanctum');

        return $user instanceof Contact && $user->customer_id ? $user : null;
    }

    private function booking(Request $request, $id): Booking
    {
        if (!ctype_digit((string) $id)) {
            throw new BookingException(404, 'Booking not found.', 'NOT_FOUND');
        }

        return $this->bookings->findForCustomer((int) $id, $this->contact($request));
    }

    private function warehouse($id): Warehouse
    {
        $warehouse = ctype_digit((string) $id)
            ? Warehouse::query()->where('id', (int) $id)->where('status', 1)->where('is_deleted', 0)->first()
            : null;
        if (!$warehouse) {
            throw new BookingException(404, 'Warehouse not found.', 'NOT_FOUND');
        }

        return $warehouse;
    }

    private function bookingInput(Request $request): array
    {
        return [
            'warehouse_id' => $request->input('warehouse_id'),
            'type' => $request->input('type'),
            'unit_ids' => $request->input('unit_ids'),
            'billing_months' => $request->input('billing_months'),
            'extras' => $request->input('extras', []),
            'start_date' => $request->input('start_date'),
        ];
    }

    private function validateQuery(Request $request, array $rules): void
    {
        $validator = Validator::make($request->query(), $rules);
        if ($validator->fails()) {
            throw BookingException::validation($validator->errors()->toArray());
        }
    }
}
