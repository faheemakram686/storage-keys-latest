<?php

namespace App\Services\Booking;

use App\Models\Addon;
use App\Models\Booking;
use App\Models\StorageUnit;
use App\Models\TermLength;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/**
 * Server-side booking price (the app only shows what this returns).
 *
 *   monthly_rent = sum of the selected units' monthly price
 *   rent         = monthly_rent × billing_months
 *   discount     = rent × discount_rate      (from the term length)
 *   subtotal     = rent − discount + extras  (add-ons are a one-off flat price)
 *
 * VAT inclusive (config booking.vat_inclusive, the default): prices already
 * contain VAT, so
 *   total        = subtotal
 *   vat          = subtotal − subtotal ÷ (1 + vat_rate)   (the VAT inside it)
 * VAT exclusive:
 *   vat          = subtotal × vat_rate
 *   total        = subtotal + vat
 */
class BookingPricingService
{
    public function __construct(private BookingCatalogService $catalog)
    {
    }

    public function vatRate(): float
    {
        return (float) config('booking.vat_rate', 0.05);
    }

    public function vatInclusive(): bool
    {
        return (bool) config('booking.vat_inclusive', true);
    }

    public function currency(): string
    {
        return (string) config('booking.currency', 'AED');
    }

    /** @return Collection<int, TermLength> */
    public function termLengths(): Collection
    {
        return TermLength::query()
            ->where('status', 1)
            ->where('is_deleted', 0)
            ->where('term_period', '>', 0)
            ->orderBy('term_period')
            ->orderBy('id')
            ->get()
            ->unique(fn ($t) => (int) $t->term_period)
            ->values();
    }

    public function billingFrequencies(): array
    {
        return $this->termLengths()->map(function ($term) {
            $months = (int) $term->term_period;

            return [
                'id' => (int) $term->id,
                'months' => $months,
                'label' => trim((string) $term->title) !== '' ? trim((string) $term->title) : $this->frequencyLabel($months),
                'discount_rate' => round(((float) $term->discount_percentage) / 100, 4),
            ];
        })->all();
    }

    /** @return Collection<int, Addon> */
    public function addons(): Collection
    {
        return Addon::query()
            ->where('status', 1)
            ->where('is_deleted', 0)
            ->orderBy('name')
            ->get();
    }

    public function extrasCatalog(): array
    {
        return $this->addons()->map(fn ($addon) => [
            'key' => (string) $addon->id,
            'label' => (string) $addon->name,
            'category' => (string) $addon->category,
            'price' => round((float) $addon->price, 2),
        ])->values()->all();
    }

    /**
     * Validate a selection (used by /quote and by create) and price it.
     *
     * @return array{quote: array, units: Collection, term: TermLength, addons: Collection, warehouse: Warehouse, type: string, start_date: string}
     *
     * @throws BookingException
     */
    public function priceSelection(array $input): array
    {
        $validator = Validator::make($input, [
            'warehouse_id' => 'required|integer',
            'type' => 'required|in:unit,locker',
            'unit_ids' => 'required|array|min:1|max:50',
            'unit_ids.*' => 'integer|distinct',
            'billing_months' => 'required|integer|min:1',
            'extras' => 'sometimes|nullable|array|max:50',
            'extras.*' => 'string|distinct',
            'start_date' => 'required|date_format:Y-m-d',
        ]);
        if ($validator->fails()) {
            throw BookingException::validation($validator->errors()->toArray());
        }

        $errors = [];

        $warehouse = Warehouse::query()
            ->where('id', (int) $input['warehouse_id'])
            ->where('status', 1)
            ->where('is_deleted', 0)
            ->first();
        if (!$warehouse) {
            $errors['warehouse_id'][] = 'The selected warehouse is not available.';
        }

        $startDate = Carbon::createFromFormat('Y-m-d', $input['start_date'])->startOfDay();
        if ($startDate->lt(now()->startOfDay())) {
            $errors['start_date'][] = 'The start date cannot be in the past.';
        }

        $type = (string) $input['type'];
        $unitIds = array_values(array_unique(array_map('intval', $input['unit_ids'])));
        $units = $this->catalog->bookableUnitsQuery()->whereIn('id', $unitIds)->get()->keyBy('id');

        $missing = array_values(array_diff($unitIds, $units->keys()->map(fn ($id) => (int) $id)->all()));
        if ($missing) {
            $errors['unit_ids'][] = 'Unknown units: ' . implode(', ', $missing) . '.';
        }
        if ($warehouse) {
            $elsewhere = $units->filter(fn ($u) => (int) $u->wh_id !== (int) $warehouse->id)->keys()->all();
            if ($elsewhere) {
                $errors['unit_ids'][] = 'Units ' . implode(', ', $elsewhere) . ' are not in the selected warehouse.';
            }
        }
        $wrongType = $units->filter(fn ($u) => $this->catalog->typeOf($u) !== $type)->keys()->all();
        if ($wrongType) {
            $errors['unit_ids'][] = 'Units ' . implode(', ', $wrongType) . ' are not of type ' . $type . '.';
        }
        if ($type === Booking::TYPE_LOCKER && count($unitIds) !== 1) {
            $errors['unit_ids'][] = 'A locker booking takes exactly one locker.';
        }
        $unpriced = $units->filter(fn ($u) => (float) $u->price <= 0)->keys()->all();
        if ($unpriced) {
            $errors['unit_ids'][] = 'Units ' . implode(', ', $unpriced) . ' have no price and cannot be booked.';
        }

        $months = (int) $input['billing_months'];
        $term = $this->termLengths()->first(fn ($t) => (int) $t->term_period === $months);
        if (!$term) {
            $errors['billing_months'][] = 'This billing frequency is not offered.';
        }

        $extraKeys = array_values(array_map('strval', $input['extras'] ?? []));
        $addons = $this->addons()->keyBy(fn ($a) => (string) $a->id);
        $unknownExtras = array_values(array_diff($extraKeys, $addons->keys()->all()));
        if ($unknownExtras) {
            $errors['extras'][] = 'Unknown extras: ' . implode(', ', $unknownExtras) . '.';
        }

        if ($errors) {
            throw BookingException::validation($errors);
        }

        $orderedUnits = collect($unitIds)->map(fn ($id) => $units->get($id))->values();
        $chosenAddons = collect($extraKeys)->map(fn ($key) => $addons->get($key))->values();

        return [
            'quote' => $this->quote($orderedUnits, $term, $chosenAddons),
            'units' => $orderedUnits,
            'term' => $term,
            'addons' => $chosenAddons,
            'warehouse' => $warehouse,
            'type' => $type,
            'start_date' => $startDate->toDateString(),
        ];
    }

    /**
     * @param  Collection<int, StorageUnit>  $units
     * @param  Collection<int, Addon>  $addons
     */
    public function quote(Collection $units, TermLength $term, Collection $addons): array
    {
        $capacity = round($units->sum(fn ($u) => $this->catalog->sizeSqft($u)), 2);
        $monthly = round($units->sum(fn ($u) => (float) $u->price), 2);
        $months = (int) $term->term_period;
        $discountRate = round(((float) $term->discount_percentage) / 100, 4);

        $rent = round($monthly * $months, 2);
        $discount = round($rent * $discountRate, 2);
        $breakdown = $addons->map(fn ($a) => [
            'key' => (string) $a->id,
            'label' => (string) $a->name,
            'amount' => round((float) $a->price, 2),
        ])->values()->all();
        $extras = round(array_sum(array_column($breakdown, 'amount')), 2);
        $subtotal = round($rent - $discount + $extras, 2);
        $vatRate = $this->vatRate();
        $inclusive = $this->vatInclusive();
        $vat = $inclusive
            ? round($subtotal - $subtotal / (1 + $vatRate), 2)
            : round($subtotal * $vatRate, 2);
        $total = $inclusive ? $subtotal : round($subtotal + $vat, 2);

        return [
            'capacity_sqft' => $capacity,
            'rate_per_sqft_month' => $capacity > 0 ? round($monthly / $capacity, 2) : 0.0,
            'monthly_rent' => $monthly,
            'billing_months' => $months,
            'term_length_id' => (int) $term->id,
            'rent' => $rent,
            'discount_rate' => $discountRate,
            'discount' => $discount,
            'extras' => $extras,
            'extras_breakdown' => $breakdown,
            'subtotal' => $subtotal,
            'vat_rate' => $vatRate,
            'vat_inclusive' => $inclusive,
            'vat' => $vat,
            'total_excl_vat' => round($total - $vat, 2),
            'total' => $total,
            'currency' => $this->currency(),
        ];
    }

    private function frequencyLabel(int $months): string
    {
        if ($months === 1) {
            return 'Monthly';
        }
        if ($months === 12) {
            return 'Yearly';
        }

        return 'Every ' . $months . ' months';
    }
}
