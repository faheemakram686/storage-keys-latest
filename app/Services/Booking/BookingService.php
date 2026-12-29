<?php

namespace App\Services\Booking;

use App\Http\Controllers\Backend\ContractController;
use App\Models\Addon;
use App\Models\AddonPriceEstimate;
use App\Models\AppImage;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingUnit;
use App\Models\Contact;
use App\Models\Contract;
use App\Models\ContractTemplate;
use App\Models\Estimate;
use App\Models\EstimateStorageUnit;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\StorageUnit;
use App\Models\StorageUnitAssignment;
use App\Models\TermLength;
use App\Models\User;
use App\Repo\InvoiceClass;
use App\Services\InvoiceNgeniusPaymentService;
use App\Services\NgeniusPaymentService;
use App\Services\StorageUnitStatusService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The app booking flow:
 *
 *   create (hold units) → documents → sign (creates estimate, contract and
 *   invoice) → pay (N-Genius hosted page) → verify (invoice paid, booking active)
 *
 * A booking reserves its units until hold_expires_at. When the hold runs out,
 * or the customer cancels, the units, the contract hold and the unpaid
 * invoice are released.
 */
class BookingService
{
    private const SIGNATURE_DIR = 'public/uploads/contract_sign_images/';
    private const DOCUMENT_DIR = 'booking_documents/';
    private const MAX_SIGNATURE_BYTES = 2 * 1024 * 1024;

    private const PAID_VIA = [
        'card' => 'Card',
        'apple_pay' => 'Apple Pay',
        'google_pay' => 'Google Pay',
        'samsung_pay' => 'Samsung Pay',
    ];

    public function __construct(
        private BookingCatalogService $catalog,
        private BookingPricingService $pricing,
        private StorageUnitStatusService $unitStatus,
        private NgeniusPaymentService $gateway,
        private InvoiceNgeniusPaymentService $invoicePayments
    ) {
    }

    // ------------------------------------------------------------------
    // Config
    // ------------------------------------------------------------------

    /** Booking settings for the form. $contact is null for a guest who has not signed in yet. */
    public function config(?Contact $contact): array
    {
        $terms = $this->terms(null, $contact);

        return [
            'currency' => $this->pricing->currency(),
            'vat_rate' => $this->pricing->vatRate(),
            'vat_inclusive' => $this->pricing->vatInclusive(),
            'extras' => $this->pricing->extrasCatalog(),
            'billing_frequencies' => $this->pricing->billingFrequencies(),
            'min_space_sqft' => (float) config('booking.min_space_sqft', 25),
            'min_start_date' => now()->toDateString(),
            'hold_minutes' => $this->holdMinutes(),
            'documents' => $this->documentTypes(),
            'document_rules' => [
                'max_size_mb' => (int) config('booking.document_max_size_mb', 5),
                'mime' => array_values(config('booking.document_mimes', [])),
            ],
            'payment_methods' => $this->paymentMethods(),
            'images' => $this->appImages(),
            'terms' => ['version' => $terms['version'], 'html' => $terms['html']],
        ];
    }

    /**
     * Photos for the fixed app screens (Admin → App Images), as full URLs:
     * login_background, home_banner, type_unit and type_locker.
     *
     * @return array<string, string>
     */
    private function appImages(): array
    {
        return AppImage::urls(array_keys(AppImage::SCREENS));
    }

    // ------------------------------------------------------------------
    // Lookup, refresh and expiry
    // ------------------------------------------------------------------

    /** @throws BookingException 404 / 403 */
    public function findForCustomer(int $bookingId, Contact $contact): Booking
    {
        $booking = Booking::query()->find($bookingId);
        if (!$booking) {
            throw new BookingException(404, 'Booking not found.', 'NOT_FOUND');
        }
        if ((int) $booking->customer_id !== (int) $contact->customer_id) {
            throw new BookingException(403, 'This booking belongs to another customer.', 'FORBIDDEN');
        }

        return $this->refresh($booking);
    }

    /**
     * Bring a booking up to date: activate it when its invoice has been paid
     * (for example by the N-Genius webhook), or expire it when its hold ran out.
     */
    public function refresh(Booking $booking): Booking
    {
        if (!$booking->isHolding()) {
            return $booking;
        }

        if ($booking->invoice_id && $this->invoiceIsPaid($booking)) {
            return $this->activate($booking);
        }

        if ($booking->holdHasExpired()) {
            // A started payment may still have gone through: ask the gateway first.
            if ($booking->payment_started_at && $booking->invoice_id) {
                $state = $this->confirmWithGateway($booking, 'Paid via mobile app booking (N-Genius, hold check)');
                if ($state['paid']) {
                    return $this->activate($booking);
                }
                // Still running, or N-Genius did not answer: the customer may have paid,
                // so keep the units and ask again on the next run, for up to a day.
                if (($state['pending'] || $state['error'])
                    && Carbon::parse($booking->payment_started_at)->gt(now()->subDay())) {
                    return $booking;
                }
            }

            $this->release($booking, Booking::STATUS_EXPIRED);
        }

        return $booking->refresh();
    }

    /** Expire every booking whose hold has run out. Returns how many expired. */
    public function expireOverdue(): int
    {
        $count = 0;
        $graceStart = now()->subMinutes(Booking::PAYMENT_GRACE_MINUTES);

        Booking::query()
            ->whereIn('status', Booking::HOLDING_STATUSES)
            ->where('hold_expires_at', '<=', now())
            ->where(function ($q) use ($graceStart) {
                $q->whereNull('payment_started_at')->orWhere('payment_started_at', '<=', $graceStart);
            })
            ->orderBy('id')
            ->chunkById(100, function ($bookings) use (&$count) {
                foreach ($bookings as $booking) {
                    try {
                        $after = $this->refresh($booking);
                        if ($after->status === Booking::STATUS_EXPIRED) {
                            $count++;
                        }
                    } catch (\Throwable $e) {
                        Log::error('Booking hold expiry failed', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
                    }
                }
            });

        return $count;
    }

    /** @throws BookingException when the booking can no longer be changed */
    public function assertOpen(Booking $booking): void
    {
        if ($booking->status === Booking::STATUS_EXPIRED) {
            throw BookingException::holdExpired();
        }
        if ($booking->status === Booking::STATUS_CANCELLED) {
            throw new BookingException(409, 'This booking was cancelled.', 'BOOKING_CANCELLED');
        }
        if ($booking->status === Booking::STATUS_ACTIVE) {
            throw new BookingException(409, 'This booking is already paid and active.', 'BOOKING_ACTIVE');
        }
    }

    // ------------------------------------------------------------------
    // Create and hold
    // ------------------------------------------------------------------

    /**
     * @return array{booking: Booking, created: bool}
     *
     * @throws BookingException
     */
    public function create(Contact $contact, array $input, ?string $idempotencyKey): array
    {
        $idempotencyKey = $idempotencyKey !== null ? substr(trim($idempotencyKey), 0, 100) : null;
        $customerId = (int) $contact->customer_id;

        if ($idempotencyKey) {
            $existing = Booking::query()
                ->where('customer_id', $customerId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                return ['booking' => $this->refresh($existing), 'created' => false];
            }
        }

        $priced = $this->pricing->priceSelection($input);
        $type = $priced['type'];
        $units = $priced['units'];

        $spaceNeeded = null;
        if ($type === Booking::TYPE_UNIT) {
            $min = (float) config('booking.min_space_sqft', 25);
            $validator = Validator::make($input, [
                'space_needed_sqft' => 'required|numeric|min:' . $min . '|max:1000000',
            ]);
            if ($validator->fails()) {
                throw BookingException::validation($validator->errors()->toArray());
            }
            $spaceNeeded = round((float) $input['space_needed_sqft'], 2);
            if ($priced['quote']['capacity_sqft'] + 0.001 < $spaceNeeded) {
                throw BookingException::validation([
                    'unit_ids' => ['The selected units give ' . $priced['quote']['capacity_sqft']
                        . ' sq ft. Pick units that add up to at least ' . $spaceNeeded . ' sq ft.'],
                ]);
            }
        }

        $unitIds = $units->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        // The same selection while a hold is still running returns that booking.
        $same = $this->findSameHold($customerId, $unitIds);
        if ($same) {
            return ['booking' => $same, 'created' => false];
        }

        // Fail before holding anything if app bookings have no staff owner.
        $this->staffUserId();

        $booking = DB::transaction(function () use ($contact, $customerId, $priced, $type, $unitIds, $spaceNeeded, $idempotencyKey) {
            // Lock the unit rows so two customers cannot hold the same unit.
            $locked = StorageUnit::query()->whereIn('id', $unitIds)->orderBy('id')->lockForUpdate()->get();
            $available = $this->catalog->availabilityMap($locked, null, true);
            $taken = array_keys(array_filter($available, fn ($free) => !$free));
            if ($taken) {
                throw BookingException::unitUnavailable($taken);
            }

            $booking = Booking::create([
                'customer_id' => $customerId,
                'contact_id' => (int) $contact->id,
                'warehouse_id' => (int) $priced['warehouse']->id,
                'type' => $type,
                'space_needed_sqft' => $spaceNeeded,
                'start_date' => $priced['start_date'],
                'billing_months' => (int) $priced['term']->term_period,
                'term_length_id' => (int) $priced['term']->id,
                'extras' => $priced['addons']->map(fn ($a) => (string) $a->id)->values()->all(),
                'quote' => $priced['quote'],
                'status' => Booking::STATUS_DRAFT,
                'hold_expires_at' => now()->addMinutes($this->holdMinutes()),
                'idempotency_key' => $idempotencyKey,
            ]);
            $booking->reference = 'SK-' . now()->format('Y') . '-' . str_pad((string) $booking->id, 5, '0', STR_PAD_LEFT);
            $booking->save();

            foreach ($priced['units'] as $unit) {
                BookingUnit::create([
                    'booking_id' => $booking->id,
                    'storage_unit_id' => (int) $unit->id,
                    'monthly_price' => round((float) $unit->price, 2),
                    'size_sqft' => round($this->catalog->sizeSqft($unit), 2),
                ]);
            }

            // Soft assignment: shows staff that an app booking is holding the unit.
            $this->unitStatus->syncSoftAssignments($booking, $unitIds, $customerId);

            return $booking;
        });

        return ['booking' => $booking->refresh(), 'created' => true];
    }

    private function findSameHold(int $customerId, array $sortedUnitIds): ?Booking
    {
        $candidates = Booking::query()
            ->where('customer_id', $customerId)
            ->holdingNow()
            ->with(['units' => fn ($q) => $q->whereNull('released_at')])
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $candidate) {
            $ids = $candidate->units->pluck('storage_unit_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($ids === $sortedUnitIds) {
                return $this->refresh($candidate);
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Documents
    // ------------------------------------------------------------------

    public function documentTypes(): array
    {
        return array_values(array_map(fn ($d) => [
            'type' => (string) $d['type'],
            'label' => (string) $d['label'],
            'required' => (bool) $d['required'],
        ], config('booking.documents', [])));
    }

    public function requiredDocumentTypes(): array
    {
        return array_values(array_map(
            fn ($d) => $d['type'],
            array_filter($this->documentTypes(), fn ($d) => $d['required'])
        ));
    }

    /** A document of this type the customer uploaded for an earlier booking. */
    public function documentOnFile(int $customerId, string $type, ?int $excludeBookingId = null): ?BookingDocument
    {
        $query = BookingDocument::query()
            ->where('customer_id', $customerId)
            ->where('type', $type)
            ->orderByDesc('id');
        if ($excludeBookingId) {
            $query->where('booking_id', '!=', $excludeBookingId);
        }

        foreach ($query->limit(5)->get() as $doc) {
            if (Storage::disk('local')->exists($doc->path)) {
                return $doc;
            }
        }

        return null;
    }

    /** One row per document type: uploaded for this booking, or on file from before. */
    public function documentsState(Booking $booking): array
    {
        $uploaded = $booking->documents()->get()->keyBy('type');

        return array_map(function ($type) use ($booking, $uploaded) {
            $doc = $uploaded->get($type['type']);
            $onFile = $doc ? null : $this->documentOnFile((int) $booking->customer_id, $type['type'], (int) $booking->id);

            return [
                'type' => $type['type'],
                'label' => $type['label'],
                'required' => $type['required'],
                'uploaded' => (bool) $doc,
                'already_on_file' => (bool) $onFile,
                'file_name' => $doc ? $doc->file_name : null,
                'size_bytes' => $doc ? (int) $doc->size_bytes : null,
            ];
        }, $this->documentTypes());
    }

    /** @throws BookingException */
    public function uploadDocument(Booking $booking, array $input, ?UploadedFile $file): array
    {
        $this->assertOpen($booking);
        if ($booking->signed_at) {
            throw new BookingException(409, 'The agreement is already signed, so documents can no longer change.', 'ALREADY_SIGNED');
        }

        $types = array_column($this->documentTypes(), 'type');
        $maxKb = (int) config('booking.document_max_size_mb', 5) * 1024;
        $validator = Validator::make($input + ['file' => $file], [
            'type' => 'required|string|in:' . implode(',', $types),
            'file' => 'required|file|max:' . $maxKb . '|mimetypes:' . implode(',', config('booking.document_mimes', [])),
        ], [
            'file.max' => 'The file may not be larger than ' . (int) config('booking.document_max_size_mb', 5) . ' MB.',
            'file.mimetypes' => 'The file must be a PDF, JPG or PNG.',
        ]);
        if ($validator->fails()) {
            throw BookingException::validation($validator->errors()->toArray());
        }

        $type = (string) $input['type'];
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $path = $file->storeAs(
            self::DOCUMENT_DIR . (int) $booking->customer_id,
            Str::uuid()->toString() . '.' . $extension,
            'local'
        );
        if (!$path) {
            throw new BookingException(500, 'The file could not be saved. Please try again.', 'UPLOAD_FAILED');
        }

        $previous = $booking->documents()->where('type', $type)->first();
        $fileName = Str::limit(basename((string) $file->getClientOriginalName()), 180, '') ?: ($type . '.' . $extension);

        $doc = BookingDocument::updateOrCreate(
            ['booking_id' => $booking->id, 'type' => $type],
            [
                'customer_id' => (int) $booking->customer_id,
                'path' => $path,
                'file_name' => $fileName,
                'mime' => (string) $file->getMimeType(),
                'size_bytes' => (int) $file->getSize(),
            ]
        );

        if ($previous && $previous->path !== $path) {
            $this->deleteStoredFileIfUnused($previous->path);
        }

        $this->syncDocumentStatus($booking);

        return [
            'type' => $doc->type,
            'file_name' => $doc->file_name,
            'size_bytes' => (int) $doc->size_bytes,
            'uploaded' => true,
            'status' => $booking->status,
        ];
    }

    /** @throws BookingException */
    public function deleteDocument(Booking $booking, string $type): array
    {
        $this->assertOpen($booking);
        if ($booking->signed_at) {
            throw new BookingException(409, 'The agreement is already signed, so documents can no longer change.', 'ALREADY_SIGNED');
        }
        if (!in_array($type, array_column($this->documentTypes(), 'type'), true)) {
            throw new BookingException(404, 'Unknown document type.', 'NOT_FOUND');
        }

        $doc = $booking->documents()->where('type', $type)->first();
        if (!$doc) {
            throw new BookingException(404, 'No document of this type was uploaded for this booking.', 'NOT_FOUND');
        }

        $path = $doc->path;
        $doc->delete();
        $this->deleteStoredFileIfUnused($path);
        $this->syncDocumentStatus($booking);

        return ['type' => $type, 'deleted' => true, 'status' => $booking->status];
    }

    private function deleteStoredFileIfUnused(string $path): void
    {
        if (!BookingDocument::query()->where('path', $path)->exists()) {
            Storage::disk('local')->delete($path);
        }
    }

    private function requiredDocumentsMissing(Booking $booking): array
    {
        $state = collect($this->documentsState($booking))->keyBy('type');

        return array_values(array_filter(
            $this->requiredDocumentTypes(),
            fn ($type) => !($state[$type]['uploaded'] ?? false) && !($state[$type]['already_on_file'] ?? false)
        ));
    }

    private function syncDocumentStatus(Booking $booking): void
    {
        if (!in_array($booking->status, [Booking::STATUS_DRAFT, Booking::STATUS_DOCUMENTS_PENDING, Booking::STATUS_AWAITING_SIGNATURE], true)) {
            return;
        }

        $booking->status = $this->requiredDocumentsMissing($booking)
            ? Booking::STATUS_DOCUMENTS_PENDING
            : Booking::STATUS_AWAITING_SIGNATURE;
        $booking->save();
    }

    // ------------------------------------------------------------------
    // Agreement and signing
    // ------------------------------------------------------------------

    public function agreement(Booking $booking): array
    {
        if ($booking->status === Booking::STATUS_EXPIRED) {
            throw BookingException::holdExpired();
        }
        if ($booking->status === Booking::STATUS_CANCELLED) {
            throw new BookingException(409, 'This booking was cancelled.', 'BOOKING_CANCELLED');
        }

        $contact = $booking->contact ?: Contact::query()->find($booking->contact_id);
        $terms = $this->terms($booking, $contact);
        $units = $booking->units()->with('storageUnit')->get();

        return [
            'booking_id' => (int) $booking->id,
            'reference' => $booking->reference,
            'status' => $booking->status,
            'customer' => $this->customerPayload($booking, $contact),
            'warehouse' => (string) optional($booking->warehouse)->name,
            'units' => $units->map(fn ($row) => [
                'id' => (int) $row->storage_unit_id,
                'code' => (string) optional($row->storageUnit)->storage_unit_name,
                'size_sqft' => (float) $row->size_sqft,
                'monthly_price' => (float) $row->monthly_price,
            ])->values()->all(),
            'start_date' => $this->dateString($booking->start_date),
            'end_date' => $this->endDate($booking),
            'billing_months' => (int) $booking->billing_months,
            'quote' => $booking->quote,
            'terms_version' => $terms['version'],
            'terms_html' => $terms['html'],
            'signed' => (bool) $booking->signed_at,
            'pdf_url' => $booking->contract_id ? url('customer-api/contract-pdf/' . $booking->contract_id) : null,
        ];
    }

    /**
     * Sign the agreement: stores the signature and, in one transaction,
     * creates the estimate, the signed contract (which hard-holds the units)
     * and the invoice.
     *
     * @throws BookingException
     */
    public function sign(Booking $booking, array $input, ?UploadedFile $signatureFile): array
    {
        $this->assertOpen($booking);

        if ($booking->signed_at && $booking->contract_id) {
            return $this->signatureResponse($booking->refresh());
        }

        $validator = Validator::make($input, [
            'terms_accepted' => 'required|accepted',
            'open_ended_accepted' => 'required|accepted',
            'terms_version' => 'sometimes|nullable|string|max:50',
        ], [
            'terms_accepted.accepted' => 'Please accept the terms and conditions.',
            'open_ended_accepted.accepted' => 'Please accept the open-ended agreement.',
        ]);
        $errors = $validator->fails() ? $validator->errors()->toArray() : [];

        $contact = $booking->contact ?: Contact::query()->find($booking->contact_id);
        $terms = $this->terms($booking, $contact);
        $sentVersion = isset($input['terms_version']) ? trim((string) $input['terms_version']) : '';
        if ($sentVersion !== '' && $sentVersion !== $terms['version']) {
            $errors['terms_version'][] = 'The agreement has changed. Please read it again before signing.';
        }

        $missing = $this->requiredDocumentsMissing($booking);
        if ($missing) {
            $errors['documents'][] = 'Please upload: ' . implode(', ', $this->documentLabels($missing)) . '.';
        }

        $image = null;
        try {
            $image = $this->signatureImage($input['signature'] ?? null, $signatureFile);
        } catch (BookingException $e) {
            $errors['signature'][] = $e->getMessage();
        }

        if ($errors) {
            throw BookingException::validation($errors);
        }

        $staffUserId = $this->staffUserId();
        $fileName = uniqid() . bin2hex(random_bytes(4)) . '.' . $image['extension'];
        Storage::put(self::SIGNATURE_DIR . $fileName, $image['bytes']);

        try {
            $invoiceId = DB::transaction(function () use ($booking, $contact, $terms, $staffUserId, $fileName) {
                $booking = Booking::query()->lockForUpdate()->find($booking->id);
                if ($booking->signed_at && $booking->contract_id) {
                    return null;
                }

                $rows = $booking->units()->whereNull('released_at')->orderBy('id')->get();
                $unitIds = $rows->pluck('storage_unit_id')->map(fn ($id) => (int) $id)->all();
                $units = StorageUnit::query()->whereIn('id', $unitIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $available = $this->catalog->availabilityMap($units->values(), (int) $booking->id, true);
                $taken = array_keys(array_filter($available, fn ($free) => !$free));
                if ($taken || count($units) !== count($unitIds)) {
                    throw BookingException::unitUnavailable($taken ?: array_values(array_diff($unitIds, $units->keys()->all())));
                }

                $quote = $booking->quote;
                $term = TermLength::query()->find($booking->term_length_id);
                $addons = Addon::query()->whereIn('id', $booking->extras ?: [0])->get()->keyBy('id');
                $customer = $booking->customer;

                $estimate = new Estimate();
                $estimate->su_id = $unitIds[0];
                $estimate->user_id = $staffUserId;
                $estimate->customer_id = $booking->customer_id;
                $estimate->r_date = $this->dateString($booking->start_date);
                $estimate->company_name = optional($customer)->company_name;
                $estimate->lead_type = 'Mobile App';
                $estimate->f_name = optional($contact)->first_name;
                $estimate->l_name = optional($contact)->last_name;
                $estimate->email = optional($contact)->email;
                $estimate->phone = optional($contact)->phone ?: optional($customer)->phone;
                $estimate->term_length = (string) $booking->term_length_id;
                $estimate->unit_price = (string) $rows->sum('monthly_price');
                $estimate->addon = $addons->isEmpty() ? null : $addons->keys()->implode(',');
                $estimate->estimate_date = now()->toDateString();
                $estimate->expiry_date = now()->toDateString();
                $estimate->status = 3;
                $estimate->save();

                foreach ($rows as $row) {
                    $esu = new EstimateStorageUnit();
                    $esu->estimate_id = $estimate->id;
                    $esu->storage_unit_id = $row->storage_unit_id;
                    $esu->unit_price = (string) $row->monthly_price;
                    $esu->save();
                }
                foreach ($quote['extras_breakdown'] ?? [] as $extra) {
                    $ape = new AddonPriceEstimate();
                    $ape->estimate_id = $estimate->id;
                    $ape->addon_id = (int) $extra['key'];
                    $ape->price = (string) $extra['amount'];
                    $ape->save();
                }

                $contract = new Contract();
                $contract->customer_id = $booking->customer_id;
                $contract->estimate_id = $estimate->id;
                $contract->template_id = $terms['template_id'];
                $contract->user_id = $staffUserId;
                $contract->subject = 'App booking ' . $booking->reference;
                $contract->contract_value = (string) ($quote['subtotal'] ?? 0);
                $contract->contract_type = 'App Booking';
                $contract->start_date = $this->dateString($booking->start_date);
                $contract->end_date = $this->endDate($booking);
                $contract->description = 'Booked in the customer app. Reference ' . $booking->reference
                    . '. Terms version ' . $terms['version'] . ' accepted, open-ended agreement accepted.';
                $contract->sign_image = $fileName;
                $contract->status = 3;
                $contract->is_accepted = 1;
                $contract->is_signed = 1;
                $contract->save();

                $this->unitStatus->hardHoldContract($contract, $rows->map(fn ($row) => [
                    'storage_unit_id' => (int) $row->storage_unit_id,
                    'unit_price' => (float) $row->monthly_price,
                ])->all());

                $invoice = $this->createInvoice($booking, $contract, $term, $units, $rows, $addons, $staffUserId);

                $this->unitStatus->recalculateForContract($contract, 'invoice.created');

                $booking->estimate_id = $estimate->id;
                $booking->contract_id = $contract->id;
                $booking->invoice_id = $invoice->id;
                $booking->terms_version = $terms['version'];
                $booking->terms_accepted_at = now();
                $booking->open_ended_accepted_at = now();
                $booking->signature_image = $fileName;
                $booking->signed_at = now();
                $booking->status = Booking::STATUS_AWAITING_PAYMENT;
                $booking->hold_expires_at = now()->addMinutes($this->holdMinutes());
                $booking->save();

                $this->attachDocumentsOnFile($booking);

                return $invoice->id;
            });
        } catch (\Throwable $e) {
            Storage::delete(self::SIGNATURE_DIR . $fileName);
            throw $e;
        }

        if ($invoiceId) {
            try {
                (new InvoiceClass())->syncInvoiceToZapier($invoiceId);
            } catch (\Throwable $e) {
                Log::warning('App booking invoice QuickBooks sync failed', ['invoice_id' => $invoiceId, 'error' => $e->getMessage()]);
            }
        } else {
            Storage::delete(self::SIGNATURE_DIR . $fileName);
        }

        return $this->signatureResponse($booking->refresh());
    }

    private function createInvoice(
        Booking $booking,
        Contract $contract,
        ?TermLength $term,
        Collection $units,
        Collection $rows,
        Collection $addons,
        int $staffUserId
    ): Invoice {
        $quote = $booking->quote;
        $months = (int) $booking->billing_months;
        $discountRate = (float) ($quote['discount_rate'] ?? 0);

        $invoice = new Invoice();
        $invoice->customer_id = $booking->customer_id;
        $invoice->contract_id = $contract->id;
        $invoice->user_id = $staffUserId;
        $invoice->type = 'contract';
        $invoice->recurring = '0';
        $invoice->invoice_no = Invoice::generateInvoiceNumber();
        $invoice->invoice_date = now()->toDateString();
        $invoice->due_date = now()->toDateString();
        $invoice->sub_total = (float) $quote['subtotal'];
        $invoice->vat = round($this->pricing->vatRate() * 100, 2);
        // Same VAT basis as the quote the customer accepted (older quotes
        // have no flag and were VAT exclusive).
        $invoice->vat_type = !empty($quote['vat_inclusive']) ? 'inclusive' : 'exclusive';
        $invoice->grand_total = (float) $quote['total'];
        $invoice->note = 'Customer app booking ' . $booking->reference . '. Covers '
            . $months . ' month' . ($months === 1 ? '' : 's') . ' from ' . $this->dateString($booking->start_date) . '.';
        $invoice->status = 1;
        $invoice->save();

        foreach ($rows as $row) {
            $unit = $units->get((int) $row->storage_unit_id);
            $unitPrice = round((float) $row->monthly_price * (1 - $discountRate), 2);

            $item = new InvoiceItem();
            $item->invoice_id = $invoice->id;
            $item->item_id = (int) ($term->id ?? $booking->term_length_id ?? 0);
            $item->category = 'storage_unit';
            $item->item_name = 'Storage unit ' . optional($unit)->storage_unit_name
                . ($term && $term->title ? ' (' . $term->title . ')' : ' (' . $months . ' months)');
            $item->quantity = $months;
            $item->unit = 'month';
            $item->unit_price = $unitPrice;
            $item->total_price = round($unitPrice * $months, 2);
            $item->save();
        }

        foreach ($quote['extras_breakdown'] ?? [] as $extra) {
            $addon = $addons->get((int) $extra['key']);

            $item = new InvoiceItem();
            $item->invoice_id = $invoice->id;
            $item->item_id = (int) $extra['key'];
            $item->category = 'addon';
            $item->item_name = (string) (optional($addon)->name ?? $extra['label'] ?? 'Add-on');
            $item->quantity = 1;
            $item->unit = '';
            $item->unit_price = (float) $extra['amount'];
            $item->total_price = (float) $extra['amount'];
            $item->save();
        }

        return $invoice;
    }

    /** Copy required documents the customer already has on file onto this booking. */
    private function attachDocumentsOnFile(Booking $booking): void
    {
        $have = $booking->documents()->pluck('type')->all();
        foreach ($this->documentTypes() as $type) {
            if (in_array($type['type'], $have, true)) {
                continue;
            }
            $onFile = $this->documentOnFile((int) $booking->customer_id, $type['type'], (int) $booking->id);
            if ($onFile) {
                BookingDocument::create([
                    'booking_id' => $booking->id,
                    'customer_id' => $booking->customer_id,
                    'type' => $type['type'],
                    'path' => $onFile->path,
                    'file_name' => $onFile->file_name,
                    'mime' => $onFile->mime,
                    'size_bytes' => $onFile->size_bytes,
                ]);
            }
        }
    }

    /**
     * @return array{bytes: string, extension: string}
     *
     * @throws BookingException
     */
    private function signatureImage($value, ?UploadedFile $file): array
    {
        if ($file) {
            if (!$file->isValid() || $file->getSize() > self::MAX_SIGNATURE_BYTES) {
                throw new BookingException(422, 'The signature image must be a PNG or JPG up to 2 MB.');
            }
            $bytes = (string) file_get_contents($file->getRealPath());
        } elseif (is_string($value) && trim($value) !== '') {
            $data = trim($value);
            if (str_contains($data, ';base64,')) {
                $data = substr($data, strpos($data, ';base64,') + 8);
            }
            $bytes = base64_decode(preg_replace('/\s+/', '', $data), true);
            if ($bytes === false) {
                throw new BookingException(422, 'The signature is not valid base64.');
            }
        } else {
            throw new BookingException(422, 'Please sign the agreement.');
        }

        if (strlen($bytes) === 0 || strlen($bytes) > self::MAX_SIGNATURE_BYTES) {
            throw new BookingException(422, 'The signature image must be a PNG or JPG up to 2 MB.');
        }

        $info = @getimagesizefromstring($bytes);
        $extension = match ($info[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            default => null,
        };
        if (!$extension) {
            throw new BookingException(422, 'The signature image must be a PNG or JPG up to 2 MB.');
        }

        return ['bytes' => $bytes, 'extension' => $extension];
    }

    private function signatureResponse(Booking $booking): array
    {
        return [
            'signed' => true,
            'booking_id' => (int) $booking->id,
            'status' => $booking->status,
            'contract_id' => (int) $booking->contract_id,
            'contract_hashid' => hashid_encode((int) $booking->contract_id),
            'invoice_id' => $booking->invoice_id ? (int) $booking->invoice_id : null,
            'signature_url' => $booking->signature_image
                ? url('storage/uploads/contract_sign_images/' . $booking->signature_image)
                : null,
            'hold_expires_at' => $this->iso($booking->hold_expires_at),
        ];
    }

    // ------------------------------------------------------------------
    // Payment
    // ------------------------------------------------------------------

    /** @throws BookingException */
    public function pay(Booking $booking, array $input): array
    {
        $this->assertOpen($booking);

        $validator = Validator::make($input, [
            'method' => 'required|string|in:' . implode(',', array_keys(self::PAID_VIA)),
            'return_to' => 'nullable|string|in:webview,app',
        ]);
        if ($validator->fails()) {
            throw BookingException::validation($validator->errors()->toArray());
        }
        $method = (string) $input['method'];
        if (!in_array($method, $this->paymentMethods(), true)) {
            throw BookingException::validation(['method' => ['This payment method is not available yet.']]);
        }

        if ($booking->status !== Booking::STATUS_AWAITING_PAYMENT || !$booking->invoice_id) {
            throw new BookingException(409, 'Please sign the agreement before paying.', 'NOT_SIGNED');
        }

        $invoice = Invoice::query()->where('id', $booking->invoice_id)->where('is_deleted', 0)->first();
        $contract = Contract::query()->where('id', $booking->contract_id)->where('is_deleted', 0)->first();
        if (!$invoice || !$contract) {
            throw BookingException::holdExpired();
        }

        // Re-check at pay time: the contract must still hold every unit.
        $unitIds = $booking->units()->whereNull('released_at')->pluck('storage_unit_id')->map(fn ($id) => (int) $id)->all();
        $heldByContract = StorageUnitAssignment::query()
            ->where('source_type', Contract::class)
            ->where('source_id', $contract->id)
            ->where('hold_type', StorageUnitAssignment::HOLD_HARD)
            ->whereNull('released_at')
            ->pluck('storage_unit_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $lost = array_values(array_diff($unitIds, $heldByContract));
        if ($lost) {
            throw BookingException::unitUnavailable($lost);
        }

        $invoice->load(array_keys(Invoice::paymentStatusRelations()));
        $invoice->syncPaymentStatus();
        $balance = round($invoice->balanceAmount(), 2);
        if ($balance <= 0) {
            return ['paid' => true] + $this->activationPayload($this->activate($booking));
        }

        $invoice->loadMissing(['customer.primaryContact']);
        if (!$invoice->customer) {
            throw new BookingException(422, 'Customer details are missing for this booking.', 'CUSTOMER_MISSING');
        }

        $orderOptions = [
            'merchant_order_reference' => $this->gateway->uniqueMerchantOrderReference($invoice->invoice_no, (int) $invoice->id),
            'cancel_url' => url('invoice-to-customer/' . hashid_encode($invoice->id)),
            'include_saved_card' => false,
        ];
        // return_to=app: the page is opened in Safari / a Chrome Custom Tab (needed
        // for Apple Pay and Google Pay), so N-Genius returns to a page that
        // confirms the payment and opens the app again.
        if (($input['return_to'] ?? null) === 'app') {
            $returnUrl = url('customer-api/booking/' . $booking->id . '/payment-return');
            $orderOptions['redirect_url'] = $returnUrl;
            $orderOptions['cancel_url'] = $returnUrl . '?cancelled=1';
        }

        $response = $this->gateway->createOrder($balance, $this->pricing->currency(), 1, $invoice->customer, $orderOptions);

        $paymentUrl = $response['_links']['payment']['href'] ?? null;
        $orderReference = (string) ($response['reference'] ?? '');
        if (!$paymentUrl || $orderReference === '') {
            throw new BookingException(502, 'The payment could not be started. Please try again.', 'PAYMENT_GATEWAY_ERROR');
        }

        $this->invoicePayments->recordAttempt($invoice, $orderReference, $balance, InvoicePaymentAttempt::SOURCE_MOBILE, false);

        $booking->payment_method = $method;
        $booking->payment_started_at = now();
        $booking->hold_expires_at = now()->addMinutes($this->holdMinutes());
        $booking->save();

        return [
            'booking_id' => (int) $booking->id,
            'invoice_id' => (int) $invoice->id,
            'amount' => $balance,
            'currency' => $this->pricing->currency(),
            'method' => $method,
            'payment_url' => $paymentUrl,
            'order_reference' => $orderReference,
            'hold_expires_at' => $this->iso($booking->hold_expires_at),
        ];
    }

    /**
     * N-Genius sends the shopper here after paying in Safari / a Chrome Custom
     * Tab. Confirms the payment with N-Genius (the reference must belong to the
     * booking) and gives the status for the app's deep link: paid, pending,
     * failed, cancelled or unknown. The app still calls verify-payment.
     *
     * @return array{booking_id:int,status:string,order_reference:string}
     */
    public function paymentReturn(int $bookingId, string $reference, bool $cancelled): array
    {
        $result = ['booking_id' => $bookingId, 'status' => 'unknown', 'order_reference' => ''];

        $booking = Booking::query()->find($bookingId);
        if (!$booking || !$booking->invoice_id) {
            return $result;
        }
        if ($booking->status === Booking::STATUS_ACTIVE) {
            return ['status' => 'paid'] + $result;
        }
        if ($cancelled && $reference === '') {
            return ['status' => 'cancelled'] + $result;
        }

        $attempt = $reference !== '' ? InvoicePaymentAttempt::findByOrderReference($reference) : null;
        if (!$attempt || (int) $attempt->invoice_id !== (int) $booking->invoice_id) {
            return $result;
        }
        $result['order_reference'] = $reference;

        if ($booking->status !== Booking::STATUS_AWAITING_PAYMENT) {
            return $result;
        }

        try {
            $state = $this->confirmWithGateway($booking, 'Paid via mobile app booking (N-Genius, verified)', $reference);
            if ($state['paid']) {
                $this->activate($booking);

                return ['status' => 'paid'] + $result;
            }
            if ($state['error'] || $state['pending']) {
                return ['status' => 'pending'] + $result;
            }
        } catch (\Throwable $e) {
            Log::warning('Booking payment return could not confirm', ['booking_id' => $bookingId, 'error' => $e->getMessage()]);

            return ['status' => 'pending'] + $result;
        }

        return ['status' => $cancelled ? 'cancelled' : 'failed'] + $result;
    }

    /** @throws BookingException */
    public function verifyPayment(Booking $booking, array $input): array
    {
        if ($booking->status === Booking::STATUS_ACTIVE) {
            return ['paid' => true] + $this->activationPayload($booking);
        }
        $this->assertOpen($booking);

        if (!$booking->invoice_id) {
            throw new BookingException(409, 'Please sign the agreement before paying.', 'NOT_SIGNED');
        }

        $reference = isset($input['order_reference']) ? trim((string) $input['order_reference']) : '';
        if ($reference !== '') {
            $attempt = InvoicePaymentAttempt::findByOrderReference($reference);
            if (!$attempt || (int) $attempt->invoice_id !== (int) $booking->invoice_id) {
                throw BookingException::validation(['order_reference' => ['This payment reference does not belong to this booking.']]);
            }
        }

        $state = $this->confirmWithGateway($booking, 'Paid via mobile app booking (N-Genius, verified)', $reference ?: null);

        if ($state['paid']) {
            return ['paid' => true] + $this->activationPayload($this->activate($booking));
        }
        if ($state['error']) {
            throw new BookingException(502, 'The payment could not be verified right now. Please try again.', 'PAYMENT_GATEWAY_ERROR');
        }

        return [
            'paid' => false,
            'status' => $booking->status,
            'reference' => $booking->reference,
            'message' => $state['pending']
                ? 'The payment is still being processed. Please check again shortly.'
                : ($state['started'] ? 'The payment was not completed. You can try again.' : 'No payment has been started for this booking.'),
            'payment_state' => $state['payment_state'],
            'hold_expires_at' => $this->iso($booking->hold_expires_at),
        ];
    }

    /**
     * @return array{paid: bool, pending: bool, error: bool, started: bool, payment_state: ?string}
     */
    private function confirmWithGateway(Booking $booking, string $note, ?string $reference = null): array
    {
        $result = ['paid' => false, 'pending' => false, 'error' => false, 'started' => false, 'payment_state' => null];

        $invoice = Invoice::query()->where('id', $booking->invoice_id)->where('is_deleted', 0)->first();
        if (!$invoice) {
            return $result;
        }
        if ($this->invoiceIsPaid($booking)) {
            $result['paid'] = true;

            return $result;
        }

        $reference = $reference ?: $invoice->invoice_ref;
        if (!$reference) {
            return $result;
        }
        $result['started'] = true;

        $confirm = $this->invoicePayments->confirmByReference($invoice, $reference, $note);
        if (!empty($confirm['success'])) {
            $result['paid'] = true;

            return $result;
        }

        $result['error'] = ($confirm['message'] ?? '') === 'Unable to verify payment';
        $result['pending'] = ($confirm['status'] ?? '') === 'pending';
        $result['payment_state'] = $confirm['payment_state'] ?? null;

        return $result;
    }

    private function invoiceIsPaid(Booking $booking): bool
    {
        $invoice = Invoice::query()->where('id', $booking->invoice_id)->where('is_deleted', 0)->first();
        if (!$invoice) {
            return false;
        }
        $invoice->load(array_keys(Invoice::paymentStatusRelations()));

        return $invoice->resolvePaymentStatusValue() === Invoice::PAYMENT_PAID;
    }

    /** The invoice is paid: the booking becomes active and its units booked. */
    private function activate(Booking $booking): Booking
    {
        DB::transaction(function () use ($booking) {
            $locked = Booking::query()->lockForUpdate()->find($booking->id);
            if ($locked->status === Booking::STATUS_ACTIVE) {
                return;
            }

            $locked->status = Booking::STATUS_ACTIVE;
            $locked->paid_at = $locked->paid_at ?: now();
            $locked->save();

            $this->releaseSoftAssignments($locked);

            $contract = Contract::query()->find($locked->contract_id);
            if ($contract) {
                $this->unitStatus->recalculateForContract($contract, 'payment.synced');
            }
        });

        $booking->refresh();
        $this->notifyStaff($booking);

        return $booking;
    }

    private function activationPayload(Booking $booking): array
    {
        $payment = Payment::query()
            ->where('invoice_id', $booking->invoice_id)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->first();

        return [
            'status' => $booking->status,
            'booking_id' => (int) $booking->id,
            'reference' => $booking->reference,
            'paid_via' => self::PAID_VIA[$booking->payment_method] ?? 'Card',
            'paid_amount' => $payment
                ? round((float) Payment::query()->where('invoice_id', $booking->invoice_id)->where('is_deleted', 0)->sum('amount_received'), 2)
                : (float) ($booking->quote['total'] ?? 0),
            'paid_at' => $this->iso($booking->paid_at),
            'invoice_id' => $booking->invoice_id ? (int) $booking->invoice_id : null,
            'contract_id' => $booking->contract_id ? (int) $booking->contract_id : null,
            'contract_hashid' => $booking->contract_id ? hashid_encode((int) $booking->contract_id) : null,
            'start_date' => $this->dateString($booking->start_date),
        ];
    }

    // ------------------------------------------------------------------
    // Cancel and release
    // ------------------------------------------------------------------

    /** @throws BookingException */
    public function cancel(Booking $booking): array
    {
        if ($booking->status === Booking::STATUS_ACTIVE) {
            throw new BookingException(409, 'A paid booking cannot be cancelled here. Please contact us.', 'BOOKING_ACTIVE');
        }

        if ($booking->isHolding()) {
            // Never cancel underneath a payment that went through or is still running.
            if ($booking->payment_started_at && $booking->invoice_id) {
                $state = $this->confirmWithGateway($booking, 'Paid via mobile app booking (N-Genius, cancel check)');
                if ($state['paid']) {
                    $this->activate($booking);
                    throw new BookingException(409, 'This booking was paid, so it is now active.', 'BOOKING_ACTIVE');
                }
                if ($state['pending'] || $state['error']) {
                    throw new BookingException(409, 'A payment for this booking is still being processed. Please try again in a few minutes.', 'PAYMENT_IN_PROGRESS');
                }
            }

            $this->release($booking, Booking::STATUS_CANCELLED);
        }

        $booking->refresh();

        return [
            'booking_id' => (int) $booking->id,
            'reference' => $booking->reference,
            'status' => $booking->status,
            'cancelled' => $booking->status === Booking::STATUS_CANCELLED,
        ];
    }

    /** Free the units and remove the unpaid contract, estimate and invoice. */
    private function release(Booking $booking, string $status): void
    {
        DB::transaction(function () use ($booking, $status) {
            $locked = Booking::query()->lockForUpdate()->find($booking->id);
            if (!$locked || !$locked->isHolding()) {
                return;
            }

            $locked->units()->whereNull('released_at')->update(['released_at' => now()]);
            $this->releaseSoftAssignments($locked);

            if ($locked->contract_id) {
                $contract = Contract::query()->find($locked->contract_id);
                if ($contract) {
                    $contract->is_deleted = 1;
                    $contract->save();
                    $this->unitStatus->releaseByContract($contract, 'booking.' . $status);
                }
            }

            if ($locked->invoice_id) {
                $invoice = Invoice::query()->find($locked->invoice_id);
                $hasPayments = Payment::query()->where('invoice_id', $locked->invoice_id)->where('is_deleted', 0)->exists();
                if ($invoice && !$hasPayments) {
                    $invoice->is_deleted = 1;
                    $invoice->save();
                }
            }

            if ($locked->estimate_id) {
                DB::table('estimates')->where('id', $locked->estimate_id)->update(['is_deleted' => 1, 'updated_at' => now()]);
            }

            $locked->status = $status;
            if ($status === Booking::STATUS_CANCELLED) {
                $locked->cancelled_at = now();
            }
            $locked->save();
        });

        $booking->refresh();
    }

    private function releaseSoftAssignments(Booking $booking): void
    {
        StorageUnitAssignment::query()
            ->where('source_type', Booking::class)
            ->where('source_id', $booking->id)
            ->whereNull('released_at')
            ->update(['released_at' => now(), 'hard_hold_key' => null]);
    }

    // ------------------------------------------------------------------
    // Read models
    // ------------------------------------------------------------------

    public function present(Booking $booking): array
    {
        $booking->loadMissing(['warehouse', 'units.storageUnit']);

        return [
            'booking_id' => (int) $booking->id,
            'reference' => $booking->reference,
            'status' => $booking->status,
            'hold_expires_at' => $booking->isHolding() ? $this->iso($booking->effectiveHoldExpiry()) : null,
            'selection' => [
                'warehouse_id' => (int) $booking->warehouse_id,
                'warehouse' => (string) optional($booking->warehouse)->name,
                'type' => $booking->type,
                'space_needed_sqft' => $booking->space_needed_sqft !== null ? (float) $booking->space_needed_sqft : null,
                'unit_ids' => $booking->units->pluck('storage_unit_id')->map(fn ($id) => (int) $id)->values()->all(),
                'units' => $booking->units->map(fn ($row) => [
                    'id' => (int) $row->storage_unit_id,
                    'code' => (string) optional($row->storageUnit)->storage_unit_name,
                    'floor' => optional($row->storageUnit)->slevel_id !== null ? (string) $row->storageUnit->slevel_id : null,
                    'size_sqft' => (float) $row->size_sqft,
                    'monthly_price' => (float) $row->monthly_price,
                ])->values()->all(),
                'start_date' => $this->dateString($booking->start_date),
                'billing_months' => (int) $booking->billing_months,
                'extras' => array_values(array_map('strval', $booking->extras ?: [])),
            ],
            'quote' => $booking->quote,
            'documents' => $this->documentsState($booking),
            'required_documents' => $this->requiredDocumentTypes(),
            'signed' => (bool) $booking->signed_at,
            'signed_at' => $this->iso($booking->signed_at),
            'contract_id' => $booking->contract_id ? (int) $booking->contract_id : null,
            'contract_hashid' => $booking->contract_id ? hashid_encode((int) $booking->contract_id) : null,
            'invoice_id' => $booking->invoice_id ? (int) $booking->invoice_id : null,
            'paid' => $booking->status === Booking::STATUS_ACTIVE,
            'paid_at' => $this->iso($booking->paid_at),
            'cancelled_at' => $this->iso($booking->cancelled_at),
            'created_at' => $this->iso($booking->created_at),
        ];
    }

    public function createdPayload(Booking $booking): array
    {
        $docs = $this->documentsState($booking);

        return [
            'booking_id' => (int) $booking->id,
            'reference' => $booking->reference,
            'status' => $booking->status,
            'hold_expires_at' => $booking->isHolding() ? $this->iso($booking->effectiveHoldExpiry()) : null,
            'quote' => $booking->quote,
            'required_documents' => $this->requiredDocumentTypes(),
            'already_on_file' => array_values(array_map(
                fn ($d) => $d['type'],
                array_filter($docs, fn ($d) => $d['already_on_file'])
            )),
            'documents' => $docs,
        ];
    }

    public function listFor(Contact $contact, ?string $status): array
    {
        $query = Booking::query()
            ->where('customer_id', (int) $contact->customer_id)
            ->with('warehouse')
            ->orderByDesc('id')
            ->limit(100);
        if ($status === 'open') {
            $query->whereIn('status', Booking::HOLDING_STATUSES);
        } elseif ($status) {
            $query->where('status', $status);
        }

        $items = $query->get()->map(function ($booking) {
            $booking = $this->refresh($booking);

            return [
                'booking_id' => (int) $booking->id,
                'reference' => $booking->reference,
                'status' => $booking->status,
                'type' => $booking->type,
                'warehouse' => (string) optional($booking->warehouse)->name,
                'start_date' => $this->dateString($booking->start_date),
                'billing_months' => (int) $booking->billing_months,
                'total' => (float) ($booking->quote['total'] ?? 0),
                'currency' => (string) ($booking->quote['currency'] ?? $this->pricing->currency()),
                'hold_expires_at' => $booking->isHolding() ? $this->iso($booking->effectiveHoldExpiry()) : null,
                'contract_id' => $booking->contract_id ? (int) $booking->contract_id : null,
                'invoice_id' => $booking->invoice_id ? (int) $booking->invoice_id : null,
                'created_at' => $this->iso($booking->created_at),
            ];
        });

        // A hold can expire (or a payment land) while refreshing: keep the filter true.
        if ($status === 'open') {
            $items = $items->filter(fn ($b) => in_array($b['status'], Booking::HOLDING_STATUSES, true));
        } elseif ($status) {
            $items = $items->filter(fn ($b) => $b['status'] === $status);
        }

        return $items->values()->all();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Agreement text from the contract template, with this customer's (and,
     * when given, this booking's) values filled in.
     *
     * @return array{version: string, html: string, template_id: ?int}
     */
    public function terms(?Booking $booking, ?Contact $contact): array
    {
        $template = $this->template();
        if (!$template) {
            return ['version' => 'none', 'html' => '', 'template_id' => null];
        }

        $version = $template->id . '-' . ($template->updated_at ? Carbon::parse($template->updated_at)->format('YmdHis') : '0');

        $contract = new Contract();
        $contract->customer_id = $contact ? $contact->customer_id : null;
        $contract->setRelation('contractTemplate', clone $template);
        $contract->setRelation('customer', $contact ? $contact->customer : null);
        $contract->setRelation('userRensonsible', null);
        $contract->setRelation('contractStorageUnits', collect());

        if ($booking) {
            $contract->id = $booking->contract_id;
            $contract->subject = 'App booking ' . $booking->reference;
            $contract->contract_value = (string) ($booking->quote['subtotal'] ?? '');
            $contract->start_date = $this->dateString($booking->start_date);
            $contract->end_date = $this->endDate($booking);
            $contract->setRelation('estimate', $this->previewEstimate($booking));
        } else {
            $contract->setRelation('estimate', null);
        }

        try {
            $html = app(ContractController::class)->renderTemplateHtml($contract);
        } catch (\Throwable $e) {
            Log::warning('Booking agreement render failed', ['error' => $e->getMessage()]);
            $html = (string) $template->temp_body;
        }

        return ['version' => $version, 'html' => $html, 'template_id' => (int) $template->id];
    }

    private function previewEstimate(Booking $booking): Estimate
    {
        $estimate = new Estimate();
        $estimate->term_length = (string) $booking->term_length_id;
        $estimate->setRelation('termLength', $booking->term_length_id ? TermLength::query()->find($booking->term_length_id) : null);

        $units = $booking->units()->with('storageUnit.storagesize')->get();
        $estimate->setRelation('estimateStorageUnits', $units->map(function ($row) {
            $esu = new EstimateStorageUnit();
            $esu->storage_unit_id = $row->storage_unit_id;
            $esu->unit_price = (string) $row->monthly_price;
            $esu->setRelation('storageunit', $row->storageUnit);

            return $esu;
        }));

        $addons = Addon::query()->whereIn('id', $booking->extras ?: [0])->get()->keyBy('id');
        $estimate->setRelation('estimateAddon', collect($booking->quote['extras_breakdown'] ?? [])->map(function ($extra) use ($addons) {
            $row = new AddonPriceEstimate();
            $row->addon_id = (int) $extra['key'];
            $row->price = (string) $extra['amount'];
            $row->setRelation('addon', $addons->get((int) $extra['key']));

            return $row;
        }));

        return $estimate;
    }

    private function template(): ?ContractTemplate
    {
        $configured = config('booking.contract_template_id');
        $query = ContractTemplate::query()->where('is_deleted', 0);
        if ($configured) {
            $template = (clone $query)->where('id', (int) $configured)->first();
            if ($template) {
                return $template;
            }
        }

        return $query->where('status', 1)->orderByDesc('id')->first();
    }

    /** @throws BookingException when no staff user exists to own app contracts */
    public function staffUserId(): int
    {
        $configured = (int) config('booking.staff_user_id');
        if ($configured > 0 && User::query()->whereKey($configured)->exists()) {
            return $configured;
        }

        try {
            $admin = User::query()
                ->whereHas('roles', fn ($q) => $q->where('name', 'App Admin'))
                ->orderBy('id')
                ->value('id');
            if ($admin) {
                return (int) $admin;
            }
        } catch (\Throwable $e) {
            // Role missing: fall through to the first user.
        }

        $first = User::query()->orderBy('id')->value('id');
        if (!$first) {
            throw new BookingException(500, 'Booking is not configured yet. Please contact support.', 'NOT_CONFIGURED');
        }

        return (int) $first;
    }

    private function customerPayload(Booking $booking, ?Contact $contact): array
    {
        $customer = $booking->customer;
        $name = trim(optional($contact)->first_name . ' ' . optional($contact)->last_name);

        return [
            'name' => $name !== '' ? $name : (string) optional($customer)->customer_name,
            'email' => (string) (optional($contact)->email ?: optional($customer)->email),
            'phone' => (string) (optional($contact)->phone ?: optional($customer)->phone ?: optional($customer)->mobile),
            'company_name' => optional($customer)->company_name,
        ];
    }

    private function notifyStaff(Booking $booking): void
    {
        $to = trim((string) config('booking.notify_email'));
        if ($to === '') {
            return;
        }

        try {
            $total = number_format((float) ($booking->quote['total'] ?? 0), 2);
            Mail::raw(
                "A customer booked and paid in the app.\n\n"
                . "Reference: {$booking->reference}\n"
                . "Customer ID: {$booking->customer_id}\n"
                . 'Warehouse: ' . optional($booking->warehouse)->name . "\n"
                . 'Start date: ' . $this->dateString($booking->start_date) . "\n"
                . "Contract ID: {$booking->contract_id}\n"
                . "Invoice ID: {$booking->invoice_id}\n"
                . "Total: {$total} " . ($booking->quote['currency'] ?? 'AED') . "\n",
                fn ($m) => $m->to($to)->subject('New app booking ' . $booking->reference)
            );
        } catch (\Throwable $e) {
            Log::warning('Booking notification email failed', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }
    }

    private function documentLabels(array $types): array
    {
        $labels = collect($this->documentTypes())->pluck('label', 'type');

        return array_map(fn ($t) => (string) ($labels[$t] ?? $t), $types);
    }

    public function paymentMethods(): array
    {
        $methods = array_values(array_intersect(
            (array) config('booking.payment_methods', ['card']),
            array_keys(self::PAID_VIA)
        ));

        return $methods ?: ['card'];
    }

    private function holdMinutes(): int
    {
        return max(5, (int) config('booking.hold_minutes', 30));
    }

    private function endDate(Booking $booking): string
    {
        return Carbon::parse($this->dateString($booking->start_date))
            ->addMonthsNoOverflow((int) $booking->billing_months)
            ->subDay()
            ->toDateString();
    }

    private function dateString($value): ?string
    {
        if (!$value) {
            return null;
        }

        return Carbon::parse($value)->toDateString();
    }

    private function iso($value): ?string
    {
        return $value ? Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
