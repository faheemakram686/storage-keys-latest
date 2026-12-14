<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Contact extends Authenticatable
{

    use HasFactory, Notifiable, HasApiTokens;


    protected $table = 'contacts';

    protected $guard = "contact";

    protected $fillable = [
        'customer_id', 'first_name', 'last_name', 'email', 'password', 'status', 'contact_type'
    ];

    protected $hidden = ['password',  'remember_token'];

    protected $casts = [
        'created_at'  => 'datetime:Y-m-d H:00',
        'phone_verified_at' => 'datetime',
    ];

    /** Sent with every contact so the app knows when to ask for a mobile number. */
    protected $appends = ['phone_verified', 'email_is_private_relay'];

    /** The phone number was proved by SMS code (POST /phone/verify-otp). */
    public function getPhoneVerifiedAttribute(): bool
    {
        return !empty($this->attributes['phone_verified_at'] ?? null) && !empty($this->attributes['phone'] ?? null);
    }

    /** Apple "Hide My Email" address: mail reaches the customer only through Apple's relay. */
    public function getEmailIsPrivateRelayAttribute(): bool
    {
        return str_ends_with(strtolower((string) ($this->attributes['email'] ?? '')), '@privaterelay.appleid.com');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'id');
    }

    public function socialAccounts()
    {
        return $this->hasMany(ContactSocialAccount::class, 'contact_id', 'id');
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
