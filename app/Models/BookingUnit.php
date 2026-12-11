<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A storage unit reserved by an app booking. */
class BookingUnit extends Model
{
    protected $table = 'booking_units';

    protected $fillable = ['booking_id', 'storage_unit_id', 'monthly_price', 'size_sqft', 'released_at'];

    protected $casts = [
        'monthly_price' => 'float',
        'size_sqft' => 'float',
        'released_at' => 'datetime',
    ];

    public function booking()
    {
        return $this->belongsTo(Booking::class, 'booking_id', 'id');
    }

    public function storageUnit()
    {
        return $this->belongsTo(StorageUnit::class, 'storage_unit_id', 'id');
    }
}
