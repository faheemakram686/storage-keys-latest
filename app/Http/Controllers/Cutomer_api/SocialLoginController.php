<?php

namespace App\Http\Controllers\Cutomer_api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactSocialAccount;
use App\Models\Customer;
use App\Services\Auth\OrphanContacts;
use App\Services\Auth\SocialTokenVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Mobile API: sign in with Google or Apple.
 *
 * The app signs the user in with the provider's SDK and sends the ID token
 * here. We verify it, then:
 *  1. sign in the contact already linked to that Google/Apple account, or
 *  2. link the active contact with the same (verified) email and sign in, or
 *  3. create a new customer + primary contact and sign in. A new account
 *     needs account_type (individual / company), like the normal sign-up:
 *     without it the server answers 422 ACCOUNT_TYPE_REQUIRED and creates
 *     nothing, so the app can ask "Personal or Business" and send the same
 *     id_token again with the answer.
 *
 * Contacts left over from a customer that staff deleted do not block the
 * email: they are retired and a new account is made (see OrphanContacts).
 */
class SocialLoginController extends Controller
{
    public function login(Request $request, SocialTokenVerifier $verifier)
    {
        $validator = Validator::make($request->all(), [
            'provider' => 'required|in:' . implode(',', ContactSocialAccount::PROVIDERS),
            'id_token' => 'required|string|max:8192',
            // Apple sends the name to the app only on the first sign-in.
            'first_name' => 'nullable|string|max:100',
            'last_name' => 'nullable|string|max:100',
            // Used only when this sign-in creates the account, as in /customer/register.
            'account_type' => 'nullable|in:individual,company',
            'company_name' => 'required_if:account_type,company|nullable|string|max:150',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $provider = $request->input('provider');
        if (!$verifier->isConfigured($provider)) {
            return response()->json([
                'status' => false,
                'message' => ucfirst($provider) . ' sign-in is not available yet.',
                'error_code' => 'SOCIAL_LOGIN_NOT_CONFIGURED',
            ], 503);
        }

        try {
            $identity = $verifier->verify($provider, $request->input('id_token'));
        } catch (\RuntimeException $e) {
            Log::info('Customer social login rejected', ['provider' => $provider, 'reason' => $e->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Could not verify your ' . ucfirst($provider) . ' sign-in. Please try again.',
                'error_code' => 'INVALID_SOCIAL_TOKEN',
            ], 401);
        }

        $isNew = false;
        $contact = $this->linkedContact($provider, $identity['sub']);

        if (!$contact) {
            if (empty($identity['email']) || !$identity['email_verified']) {
                return response()->json([
                    'status' => false,
                    'message' => 'Your ' . ucfirst($provider) . ' account did not share a verified email address.',
                    'error_code' => 'SOCIAL_EMAIL_REQUIRED',
                ], 422);
            }

            // A customer deleted by staff no longer owns this email.
            OrphanContacts::retireForEmail($identity['email']);

            $contact = Contact::where('email', $identity['email'])->where('is_deleted', 0)->first();
            if ($contact && $this->isDisabled($contact)) {
                return $this->disabledResponse();
            }

            if (!$contact && !$request->filled('account_type')) {
                // Nothing is created yet: the app asks "Personal or Business",
                // then sends the same id_token again with account_type.
                return response()->json([
                    'status' => false,
                    'message' => 'Please choose a personal or business account.',
                    'error_code' => 'ACCOUNT_TYPE_REQUIRED',
                    'profile' => [
                        'first_name' => $this->firstName($identity, $request),
                        'last_name' => $this->lastName($identity, $request),
                        'email' => $identity['email'],
                    ],
                ], 422);
            }

            DB::transaction(function () use (&$contact, &$isNew, $identity, $request, $provider) {
                if (!$contact) {
                    $contact = $this->createCustomer($identity, $request);
                    $isNew = true;
                }

                ContactSocialAccount::updateOrCreate(
                    ['provider' => $provider, 'provider_user_id' => $identity['sub']],
                    ['contact_id' => $contact->id, 'email' => $identity['email']]
                );
            });
        }

        if ($this->isDisabled($contact)) {
            return $this->disabledResponse();
        }

        ContactSocialAccount::where('provider', $provider)
            ->where('provider_user_id', $identity['sub'])
            ->update(['last_login_at' => now()]);

        $contact->load('customer');
        $hasPassword = !empty($contact->getRawOriginal('password'));
        $contact->setAttribute('has_password', $hasPassword);

        return response()->json([
            'user' => $contact,
            'status' => true,
            'message' => $isNew ? 'Account created successfully' : 'Customer Logged In Successfully',
            'token' => $contact->createToken('API TOKEN')->plainTextToken,
            'is_new_user' => $isNew,
            // Same value as is_new_user, kept for builds that read it.
            'is_new_account' => $isNew,
            'has_password' => $hasPassword,
        ], 200);
    }

    /** A contact or customer switched off by staff cannot sign in. */
    private function isDisabled(Contact $contact): bool
    {
        if ((int) $contact->getRawOriginal('status') === 0) {
            return true;
        }

        $customer = $contact->customer;

        return $customer && ((int) $customer->getRawOriginal('is_deleted') === 1 || (int) $customer->getRawOriginal('status') === 0);
    }

    private function disabledResponse()
    {
        return response()->json([
            'status' => false,
            'message' => 'This account is disabled. Please contact StorageKeys support.',
            'error_code' => 'ACCOUNT_DISABLED',
        ], 403);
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

    /** First name from the app (Apple sends it only once), the token, or the email. */
    private function firstName(array $identity, Request $request): string
    {
        $firstName = trim((string) ($request->input('first_name') ?: ($identity['first_name'] ?? '') ?: ''));

        return $firstName !== '' ? $firstName : Str::title(Str::before((string) $identity['email'], '@'));
    }

    private function lastName(array $identity, Request $request): string
    {
        return trim((string) ($request->input('last_name') ?: ($identity['last_name'] ?? '') ?: ''));
    }

    private function createCustomer(array $identity, Request $request): Contact
    {
        $firstName = $this->firstName($identity, $request);
        $lastName = $this->lastName($identity, $request);
        $customerType = $request->input('account_type') === 'company' ? 'company' : 'individual';
        $companyName = $customerType === 'company' ? (trim((string) $request->input('company_name')) ?: null) : null;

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
