<?php

namespace App\Services\Auth;

use App\Models\Contact;
use App\Models\ContactSocialAccount;
use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a verified Google / Apple identity into a signed-in contact. Used by
 * the mobile API and by the website, so both treat an account the same way:
 *  1. the contact already linked to that Google/Apple account, or
 *  2. the active contact with the same (verified) email, which gets linked, or
 *  3. a new customer + primary contact. This needs an account type
 *     (individual / company), like the normal sign-up; without one nothing
 *     is created and the result is ACCOUNT_TYPE_REQUIRED.
 *
 * Contacts left over from a customer that staff deleted do not block the
 * email: they are retired and a new account is made (see OrphanContacts).
 */
class SocialSignIn
{
    public const OK = 'ok';
    public const EMAIL_REQUIRED = 'email_required';
    public const ACCOUNT_TYPE_REQUIRED = 'account_type_required';
    public const DISABLED = 'disabled';

    /**
     * @param  array  $identity  from SocialTokenVerifier::verify()
     * @param  array  $details  account_type, company_name, first_name, last_name (all optional)
     * @return array{result: string, contact: ?Contact, is_new: bool, profile: array}
     */
    public function resolve(string $provider, array $identity, array $details = []): array
    {
        $profile = [
            'first_name' => $this->firstName($identity, $details),
            'last_name' => $this->lastName($identity, $details),
            'email' => $identity['email'] ?? null,
        ];
        $isNew = false;
        $contact = $this->linkedContact($provider, $identity['sub']);

        if (!$contact) {
            if (empty($identity['email']) || !$identity['email_verified']) {
                return $this->result(self::EMAIL_REQUIRED, null, false, $profile);
            }

            // A customer deleted by staff no longer owns this email.
            OrphanContacts::retireForEmail($identity['email']);

            $contact = Contact::where('email', $identity['email'])->where('is_deleted', 0)->first();
            if ($contact && $this->isDisabled($contact)) {
                return $this->result(self::DISABLED, $contact, false, $profile);
            }

            if (!$contact && empty($details['account_type'])) {
                // Nothing is created yet: ask "Personal or Business" first.
                return $this->result(self::ACCOUNT_TYPE_REQUIRED, null, false, $profile);
            }

            DB::transaction(function () use (&$contact, &$isNew, $identity, $details, $provider) {
                if (!$contact) {
                    $contact = $this->createCustomer($identity, $details);
                    $isNew = true;
                }

                ContactSocialAccount::updateOrCreate(
                    ['provider' => $provider, 'provider_user_id' => $identity['sub']],
                    ['contact_id' => $contact->id, 'email' => $identity['email']]
                );
            });
        }

        if ($this->isDisabled($contact)) {
            return $this->result(self::DISABLED, $contact, false, $profile);
        }

        ContactSocialAccount::where('provider', $provider)
            ->where('provider_user_id', $identity['sub'])
            ->update(['last_login_at' => now()]);

        return $this->result(self::OK, $contact, $isNew, $profile);
    }

    /** A contact or customer switched off by staff cannot sign in. */
    public function isDisabled(Contact $contact): bool
    {
        if ((int) $contact->getRawOriginal('status') === 0) {
            return true;
        }

        $customer = $contact->customer;

        return $customer && ((int) $customer->getRawOriginal('is_deleted') === 1 || (int) $customer->getRawOriginal('status') === 0);
    }

    private function result(string $result, ?Contact $contact, bool $isNew, array $profile): array
    {
        return ['result' => $result, 'contact' => $contact, 'is_new' => $isNew, 'profile' => $profile];
    }

    /** The active contact already linked to this provider account, if any. */
    private function linkedContact(string $provider, string $providerUserId): ?Contact
    {
        $link = ContactSocialAccount::with('contact')
            ->where('provider', $provider)
            ->where('provider_user_id', $providerUserId)
            ->first();

        if (!$link) {
            return null;
        }

        if (!$link->contact || (int) $link->contact->is_deleted === 1) {
            // The account was deleted: drop the stale link and treat as new.
            $link->delete();

            return null;
        }

        if (OrphanContacts::isOrphan($link->contact)) {
            // Staff deleted the customer: retire the contact and its links.
            OrphanContacts::retire([(int) $link->contact->id]);

            return null;
        }

        return $link->contact;
    }

    /** First name sent by the client (Apple sends it only once), the token, or the email. */
    private function firstName(array $identity, array $details): string
    {
        $firstName = trim((string) (($details['first_name'] ?? '') ?: ($identity['first_name'] ?? '') ?: ''));

        return $firstName !== '' ? $firstName : Str::title(Str::before((string) ($identity['email'] ?? ''), '@'));
    }

    private function lastName(array $identity, array $details): string
    {
        return trim((string) (($details['last_name'] ?? '') ?: ($identity['last_name'] ?? '') ?: ''));
    }

    private function createCustomer(array $identity, array $details): Contact
    {
        $firstName = $this->firstName($identity, $details);
        $lastName = $this->lastName($identity, $details);
        $customerType = ($details['account_type'] ?? null) === 'company' ? 'company' : 'individual';
        $companyName = $customerType === 'company' ? (trim((string) ($details['company_name'] ?? '')) ?: null) : null;

        $customer = Customer::create([
            'customer_type' => $customerType,
            'customer_name' => trim($firstName . ' ' . $lastName),
            'company_name' => $companyName,
            'email' => $identity['email'],
            'status' => 1,
        ]);

        return Contact::create([
            'customer_id' => $customer->id,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $identity['email'],
            'password' => null,
            'status' => 1,
            'contact_type' => 'primary',
        ]);
    }
}
