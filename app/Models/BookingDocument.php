<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A document (Emirates ID, passport, trade licence) uploaded for an app booking. */
class BookingDocument extends Model
{
    protected $table = 'booking_documents';

    protected $fillable = ['booking_id', 'customer_id', 'type', 'path', 'file_name', 'mime', 'size_bytes'];

    protected $casts = [
        'size_bytes' => 'integer',
    ];

    public function booking()
    {
        return $this->belongsTo(Booking::class, 'booking_id', 'id');
    }
}
