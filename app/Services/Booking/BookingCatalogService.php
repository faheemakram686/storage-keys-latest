<?php

namespace App\Services\Booking;

use App\Enums\StorageUnitStatus;
use App\Models\Booking;
use App\Models\BookingUnit;
use App\Models\StorageUnit;
use App\Models\StorageUnitAssignment;
use App\Models\AppImage;
use App\Models\StorageUnitLevel;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the app can book: warehouses, floors and units, and whether each unit
 * is free right now.
 *
 * A unit is available when it is not deleted, not under maintenance, its
 * status is "vacant", no contract holds it, no other customer's unexpired
 * app booking holds it, and it has a price.
 */
class BookingCatalogService
{
    private ?array $lockerTypeIds = null;

    public function warehouses(): array
    {
        $warehouses = Warehouse::query()
            ->where('status', 1)
            ->where('is_deleted', 0)
            ->with('loc.city')
            ->orderBy('name')
            ->get();

        $units = $this->bookableUnitsQuery()
            ->whereIn('wh_id', $warehouses->pluck('id')->all() ?: [0])
            ->get();
        $available = $this->availabilityMap($units);
        $images = AppImage::urls($warehouses->map(fn ($w) => AppImage::warehouseSlot((int) $w->id))->all());

        return $warehouses->map(function ($warehouse) use ($units, $available, $images) {
            $mine = $units->where('wh_id', $warehouse->id);
            $totalSqft = $mine->sum(fn ($u) => $this->sizeSqft($u));
            $freeSqft = $mine->filter(fn ($u) => $available[$u->id] ?? false)->sum(fn ($u) => $this->sizeSqft($u));

            return [
                'id' => (int) $warehouse->id,
                'name' => (string) $warehouse->name,
                'location' => $this->locationLabel($warehouse),
                'total_sqft' => round($totalSqft, 2),
                'available_sqft' => round($freeSqft, 2),
                'availability_percent' => $totalSqft > 0 ? (int) round($freeSqft / $totalSqft * 100) : 0,
                'available_units' => $mine->filter(fn ($u) => $available[$u->id] ?? false)->count(),
                'image_url' => $images[AppImage::warehouseSlot((int) $warehouse->id)] ?? null,
                'active' => true,
            ];
        })->values()->all();
    }

    public function floors(Warehouse $warehouse, ?string $type): array
    {
        $units = $this->unitsOfType($this->bookableUnitsQuery()->where('wh_id', $warehouse->id)->get(), $type);
        $available = $this->availabilityMap($units);

        $levels = StorageUnitLevel::query()
            ->whereIn('id', $units->pluck('slevel_id')->filter()->unique()->all() ?: [0])
            ->where('is_deleted', 0)
            ->orderBy('id')
            ->get();
        $images = AppImage::urls($levels->map(fn ($l) => AppImage::floorSlot((int) $l->id))->all());

        return $levels->map(function ($level) use ($units, $available, $images) {
            $onFloor = $units->where('slevel_id', $level->id);
            $sqft = $onFloor->sum(fn ($u) => $this->sizeSqft($u));
            $price = $onFloor->sum(fn ($u) => (float) $u->price);
            $free = $onFloor->filter(fn ($u) => $available[$u->id] ?? false);

            return [
                'key' => (string) $level->id,
                'name' => (string) $level->name,
                'description' => (string) ($level->description ?? ''),
                'image_url' => $images[AppImage::floorSlot((int) $level->id)] ?? null,
                'rate_per_sqft_month' => $sqft > 0 ? round($price / $sqft, 2) : 0.0,
                'available_units' => $free->count(),
                'total_units' => $onFloor->count(),
                'available_sqft' => round($free->sum(fn ($u) => $this->sizeSqft($u)), 2),
            ];
        })->values()->all();
    }

    public function units(Warehouse $warehouse, ?string $floor, ?string $type, ?float $minSqft): array
    {
        $query = $this->bookableUnitsQuery()->where('wh_id', $warehouse->id)->with('storagesize');
        if ($floor !== null && $floor !== '') {
            $query->where('slevel_id', (int) $floor);
        }

        $units = $this->unitsOfType($query->orderBy('storage_unit_name')->get(), $type);
        if ($minSqft !== null && $minSqft > 0) {
            $units = $units->filter(fn ($u) => $this->sizeSqft($u) >= $minSqft);
        }

        $available = $this->availabilityMap($units);

        return $units->map(function ($unit) use ($available) {
            return $this->unitPayload($unit) + ['available' => (bool) ($available[$unit->id] ?? false)];
        })->values()->all();
    }

    public function unitPayload(StorageUnit $unit): array
    {
        return [
            'id' => (int) $unit->id,
            'code' => (string) $unit->storage_unit_name,
            'type' => $this->typeOf($unit),
            'floor' => $unit->slevel_id !== null ? (string) $unit->slevel_id : null,
            'size_sqft' => round($this->sizeSqft($unit), 2),
            'dimensions' => $this->dimensions($unit),
            'monthly_price' => round((float) $unit->price, 2),
        ];
    }

    /** Units that exist and are not deleted (availability is checked separately). */
    public function bookableUnitsQuery()
    {
        // The size name gives the unit's area (see sizeSqft), so load it with the units.
        return StorageUnit::query()->where('is_deleted', 0)->with('storagesize');
    }

    /**
     * @param  Collection<int, StorageUnit>  $units
     * @return array<int, bool>  unit id => available
     */
    public function availabilityMap(Collection $units, ?int $excludeBookingId = null, bool $locking = false): array
    {
        $ids = $units->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (empty($ids)) {
            return [];
        }

        $hardHeld = array_flip($this->hardHeldUnitIds($ids));
        $bookingHeld = array_flip($this->bookingHeldUnitIds($ids, $excludeBookingId, $locking));

        $map = [];
        foreach ($units as $unit) {
            $id = (int) $unit->id;
            $map[$id] = (int) $unit->is_deleted === 0
                && !$unit->is_maintenance
                && StorageUnitStatus::normalize($unit->status) === StorageUnitStatus::VACANT
                && (float) $unit->price > 0
                && !isset($hardHeld[$id])
                && !isset($bookingHeld[$id]);
        }

        return $map;
    }

    /** @return array<int> */
    public function hardHeldUnitIds(array $unitIds): array
    {
        return StorageUnitAssignment::query()
            ->whereIn('storage_unit_id', $unitIds ?: [0])
            ->where('hold_type', StorageUnitAssignment::HOLD_HARD)
            ->whereNull('released_at')
            ->pluck('storage_unit_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Units reserved by app bookings whose hold has not run out.
     *
     * @return array<int>
     */
    public function bookingHeldUnitIds(array $unitIds, ?int $excludeBookingId = null, bool $locking = false): array
    {
        $query = BookingUnit::query()
            ->whereIn('storage_unit_id', $unitIds ?: [0])
            ->whereNull('released_at')
            ->whereHas('booking', function ($q) use ($excludeBookingId) {
                $q->holdingNow();
                if ($excludeBookingId) {
                    $q->where('id', '!=', $excludeBookingId);
                }
            });

        if ($locking) {
            // A locking read sees rows other transactions have just committed.
            $query->sharedLock();
        }

        return $query->pluck('storage_unit_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function typeOf(StorageUnit $unit): string
    {
        return in_array((int) $unit->stype_id, $this->lockerTypeIds(), true)
            ? Booking::TYPE_LOCKER
            : Booking::TYPE_UNIT;
    }

    /**
     * @param  Collection<int, StorageUnit>  $units
     * @return Collection<int, StorageUnit>
     */
    public function unitsOfType(Collection $units, ?string $type): Collection
    {
        if ($type !== Booking::TYPE_UNIT && $type !== Booking::TYPE_LOCKER) {
            return $units->values();
        }

        return $units->filter(fn ($u) => $this->typeOf($u) === $type)->values();
    }

    /** Square feet in one square metre. */
    private const SQFT_PER_SQM = 10.7639;

    /**
     * The unit's floor area in square feet.
     *
     * The admin's size name ("100 SQFT", "15 sq ft", "9 SQM") is the size the
     * customer is sold, so it wins. Unit width/length are a fallback only: on
     * the live data they are often in metres or left empty.
     */
    public function sizeSqft(StorageUnit $unit): float
    {
        $named = self::sqftFromSizeName(optional($unit->storagesize)->unit_type_name);
        if ($named !== null) {
            return $named;
        }

        $width = (float) preg_replace('/[^0-9.]/', '', (string) $unit->width);
        $length = (float) preg_replace('/[^0-9.]/', '', (string) $unit->length);

        return max(0.0, $width * $length);
    }

    /** Square feet from a size name such as "100 SQFT", "15 sq. ft", "9 SQM" or "12 m²"; null when it names no area. */
    public static function sqftFromSizeName($name): ?float
    {
        $name = trim((string) $name);
        if ($name === '' || !preg_match('/(\d+(?:[.,]\d+)?)\s*(.*)$/u', $name, $m)) {
            return null;
        }

        $value = (float) str_replace(',', '.', $m[1]);
        $unit = strtolower(preg_replace('/[\s.\-_]+/', '', $m[2]));
        if ($value <= 0) {
            return null;
        }

        if (preg_match('/^(sqft|sqfeet|sqfoot|squarefeet|squarefoot|ft2|ft²|sft)/u', $unit)) {
            return round($value, 2);
        }
        if (preg_match('/^(sqm|sqmeter|sqmetre|squaremeter|squaremetre|m2|m²)/u', $unit)) {
            return round($value * self::SQFT_PER_SQM, 2);
        }

        return null;
    }

    public function dimensions(StorageUnit $unit): ?string
    {
        $sizeName = optional($unit->storagesize)->unit_type_name;
        if ($sizeName !== null && trim((string) $sizeName) !== '') {
            return trim((string) $sizeName);
        }

        $parts = array_values(array_filter([
            $unit->width, $unit->length, $unit->height,
        ], fn ($v) => $v !== null && trim((string) $v) !== ''));

        return $parts ? implode(' × ', array_map('trim', $parts)) : null;
    }

    public function locationLabel(Warehouse $warehouse): string
    {
        $loc = $warehouse->loc;
        if (!$loc) {
            return '';
        }

        $name = trim((string) $loc->loc_name);
        $city = trim((string) optional($loc->city)->city_name);
        if ($city !== '' && stripos($name, $city) === false) {
            return trim($name . ', ' . $city, ', ');
        }

        return $name;
    }

    /** @return array<int> */
    public function lockerTypeIds(): array
    {
        if ($this->lockerTypeIds === null) {
            $keyword = trim((string) config('booking.locker_type_keyword', 'locker'));
            $this->lockerTypeIds = $keyword === ''
                ? []
                : DB::table('storage_types')
                    ->where('name', 'like', '%' . $keyword . '%')
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
        }

        return $this->lockerTypeIds;
    }
}
