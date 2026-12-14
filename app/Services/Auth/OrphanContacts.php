<?php

namespace App\Services\Auth;

use App\Models\Contact;
use App\Models\ContactSocialAccount;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Contacts left behind when staff delete a customer.
 *
 * Deleting a customer in the admin panel flags only the customer, so its
 * contacts still hold their email address. Those contacts cannot be used:
 * the customer is gone. Without this, the email can neither sign up again
 * ("already used") nor sign in with Google or Apple ("account disabled").
 */
class OrphanContacts
{
    /** True when the contact's customer was deleted or no longer exists. */
    public static function isOrphan(Contact $contact): bool
    {
        $customer = $contact->relationLoaded('customer')
            ? $contact->customer
            : Customer::find($contact->customer_id);

        return !$customer || (int) $customer->getRawOriginal('is_deleted') === 1;
    }

    /** True when a live contact (one whose customer still exists) uses this email. */
    public static function emailInUse(string $email): bool
    {
        return Contact::with('customer')
            ->where('email', $email)
            ->where('is_deleted', 0)
            ->get()
            ->contains(fn (Contact $contact) => !self::isOrphan($contact));
    }

    /**
     * Flag the orphaned contacts with this email as deleted, sign them out and
     * drop their Google/Apple links, so a new account can use the email.
     * Their contracts and invoices stay with the deleted customer.
     *
     * @return int how many contacts were retired
     */
    public static function retireForEmail(string $email): int
    {
        $ids = Contact::with('customer')
            ->where('email', $email)
            ->where('is_deleted', 0)
            ->get()
            ->filter(fn (Contact $contact) => self::isOrphan($contact))
            ->pluck('id')
            ->all();

        return self::retire($ids);
    }

    /**
     * Flag these contacts as deleted, sign them out and drop their Google/Apple links.
     *
     * @param  int[]  $ids
     * @return int how many contacts were retired
     */
    public static function retire(array $ids): int
    {
        if (empty($ids)) {
            return 0;
        }

        Contact::whereIn('id', $ids)->update(['is_deleted' => 1, 'status' => 0]);
        ContactSocialAccount::whereIn('contact_id', $ids)->delete();
        DB::table('personal_access_tokens')
            ->where('tokenable_type', Contact::class)
            ->whereIn('tokenable_id', $ids)
            ->delete();

        Log::info('Retired contacts of deleted customers so the email can sign up again', ['contact_ids' => $ids]);

        return count($ids);
    }
}
