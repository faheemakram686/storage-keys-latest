<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * A storage unit / locker booking made by a customer in the mobile app.
 */
class Booking extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_DOCUMENTS_PENDING = 'documents_pending';
    public const STATUS_AWAITING_SIGNATURE = 'awaiting_signature';
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    /** Statuses in which the booking still reserves its units. */
    public const HOLDING_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_DOCUMENTS_PENDING,
        self::STATUS_AWAITING_SIGNATURE,
        self::STATUS_AWAITING_PAYMENT,
    ];

    public const TYPE_UNIT = 'unit';
    public const TYPE_LOCKER = 'locker';

    /** A started card payment keeps the units reserved for at least this long. */
    public const PAYMENT_GRACE_MINUTES = 60;

    protected $table = 'bookings';

    protected $fillable = [
        'reference', 'customer_id', 'contact_id', 'warehouse_id', 'type', 'space_needed_sqft',
        'start_date', 'billing_months', 'term_length_id', 'extras', 'quote', 'status',
        'hold_expires_at', 'idempotency_key', 'estimate_id', 'contract_id', 'invoice_id',
        'terms_version', 'terms_accepted_at', 'open_ended_accepted_at', 'signature_image',
        'signed_at', 'payment_method', 'payment_started_at', 'paid_at', 'cancelled_at',
    ];

    protected $casts = [
        'extras' => 'array',
        'quote' => 'array',
        'space_needed_sqft' => 'float',
        'billing_months' => 'integer',
        'hold_expires_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'open_ended_accepted_at' => 'datetime',
        'signed_at' => 'datetime',
        'payment_started_at' => 'datetime',
        'paid_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function units()
    {
        return $this->hasMany(BookingUnit::class, 'booking_id', 'id');
    }

    public function documents()
    {
        return $this->hasMany(BookingDocument::class, 'booking_id', 'id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id', 'id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id', 'id');
    }

    public function contract()
    {
        return $this->belongsTo(Contract::class, 'contract_id', 'id');
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'id');
    }

    public function isHolding(): bool
    {
        return in_array($this->status, self::HOLDING_STATUSES, true);
    }

    /**
     * When the hold really ends: the hold time, or later while a started
     * payment may still be completing on the N-Genius page.
     */
    public function effectiveHoldExpiry(): ?Carbon
    {
        $expiry = $this->hold_expires_at ? Carbon::parse($this->hold_expires_at) : null;
        if ($this->payment_started_at) {
            $grace = Carbon::parse($this->payment_started_at)->addMinutes(self::PAYMENT_GRACE_MINUTES);
            if (!$expiry || $grace->greaterThan($expiry)) {
                $expiry = $grace;
            }
        }

        return $expiry;
    }

    public function holdHasExpired(): bool
    {
        $expiry = $this->effectiveHoldExpiry();

        return $this->isHolding() && $expiry && $expiry->isPast();
    }

    /** Bookings whose hold still reserves their units right now. */
    public function scopeHoldingNow($query)
    {
        $graceStart = now()->subMinutes(self::PAYMENT_GRACE_MINUTES);

        return $query->whereIn('status', self::HOLDING_STATUSES)
            ->where(function ($q) use ($graceStart) {
                $q->where('hold_expires_at', '>', now())
                    ->orWhere('payment_started_at', '>', $graceStart);
            });
    }
}
