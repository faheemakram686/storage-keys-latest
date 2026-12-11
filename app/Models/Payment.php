<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'customer_id',
        'contract_id',
        'order_id',
        'invoice_id',
        'payment_date',
        'amount_received',
        'payment_method',
        'note',
        'gateway_order_reference',
        'status',
        'is_deleted',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class, 'invoice_id', 'id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    /** payment_method is stored as 1 = Cash, 2 = Bank, anything else = Online (card / N-Genius). */
    public static function methodLabel($method): string
    {
        return match ((int) $method) {
            1 => 'Cash',
            2 => 'Bank',
            default => 'Online',
        };
    }

    public function setStatusAttribute($value)
    {
        if($value==0){
            $value=0;
        }
        if($value==1){
            $value=1;
        }
        $this->attributes['status'] =$value;
    }

    public function getStatusAttribute($value)
    {
        if($value==1){
            $getVal='Active';
        }
        if($value==0){
            $getVal='In-Active';
        }
        return $getVal;
    }
}
