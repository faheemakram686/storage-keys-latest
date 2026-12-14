<?php

namespace App\Services\Auth;

use App\Models\Contact;
use Illuminate\Support\Collection;

/**
 * Phone number rules shared by sign-up, sign-in and phone verification.
 * Numbers are compared by digits, so "+971 50 123 4567", "00971501234567"
 * and "0501234567" are the same number.
 */
class PhoneNumbers
{
    /** Country code used for local numbers such as 0501234567 (UAE). */
    public const DEFAULT_COUNTRY_CODE = '971';

    public static function digits(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
    }

    /**
     * Two numbers match when they are equal, or when one is the other with
     * a country code in front (trunk "0" ignored), e.g. 971501234567 and
     * 0501234567. The shorter one needs at least 7 digits.
     */
    public static function matches(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }

        $a = ltrim($a, '0');
        $b = ltrim($b, '0');

        return min(strlen($a), strlen($b)) >= 7
            && (str_ends_with($a, $b) || str_ends_with($b, $a));
    }

    /**
     * The number in international format (+971501234567), or null when it
     * cannot be a phone number. "+" or "00" means a country code is given;
     * a number starting with a single 0 is taken as a UAE number.
     */
    public static function toInternational(string $phone): ?string
    {
        $phone = trim($phone);
        if ($phone === '' || preg_match('/[^\d\s()+\-.]/', $phone)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        if (str_starts_with($phone, '+')) {
            // Country code given.
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = self::DEFAULT_COUNTRY_CODE . substr($digits, 1);
        } elseif (!str_starts_with($digits, self::DEFAULT_COUNTRY_CODE) && strlen($digits) === 9) {
            // 501234567: a UAE mobile without the trunk 0.
            $digits = self::DEFAULT_COUNTRY_CODE . $digits;
        }

        if (strlen($digits) < 8 || strlen($digits) > 15 || str_starts_with($digits, '0')) {
            return null;
        }

        return '+' . $digits;
    }

    /** Active contacts that use this number, in any format. */
    public static function contactsUsing(string $phone, ?int $exceptContactId = null): Collection
    {
        $digits = self::digits($phone);
        if (strlen($digits) < 7) {
            return collect();
        }

        return Contact::query()
            ->with('customer')
            ->where('is_deleted', 0)
            ->when($exceptContactId, fn ($q) => $q->where('id', '!=', $exceptContactId))
            ->whereNotNull('phone')
            ->whereRaw(
                "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ?",
                ['%' . substr($digits, -4)]
            )
            ->get()
            ->filter(fn (Contact $contact) => self::matches($digits, self::digits((string) $contact->phone)))
            ->values();
    }

    /** True when another live account (its customer not deleted) uses this number. */
    public static function usedByAnotherAccount(string $phone, int $contactId): bool
    {
        return self::contactsUsing($phone, $contactId)
            ->contains(fn (Contact $contact) => !OrphanContacts::isOrphan($contact));
    }
}
