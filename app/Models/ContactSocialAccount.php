<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A Google or Apple account linked to a customer contact (mobile app sign-in).
 */
class ContactSocialAccount extends Model
{
    public const PROVIDER_GOOGLE = 'google';
    public const PROVIDER_APPLE = 'apple';

    public const PROVIDERS = [self::PROVIDER_GOOGLE, self::PROVIDER_APPLE];

    protected $table = 'contact_social_accounts';

    protected $fillable = [
        'contact_id',
        'provider',
        'provider_user_id',
        'email',
        'last_login_at',
    ];

    protected $casts = [
        'last_login_at' => 'datetime',
    ];

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id', 'id');
    }
}
