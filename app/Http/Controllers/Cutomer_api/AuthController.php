<?php

namespace App\Http\Controllers\Cutomer_api;

use App\Mail\Contact\ContactPasswordResetMail;
use App\Models\Contact;
use App\Services\Auth\OrphanContacts;
use App\Models\ContactSocialAccount;
use App\Models\Contract;
use App\Models\Core\Auth\Profile;

use App\Models\Core\Auth\User;
use App\Models\Customer;
use App\Models\CustomerAccountDeletion;
use App\Models\Invoice;
use App\Services\Auth\AppleTokenRevoker;
use App\Services\Auth\CustomerOtpService;
use App\Services\Auth\PasswordResetService;
use App\Services\CustomerApp\CustomerAppService;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;

class AuthController extends Controller
{
    private const OTP_EMAIL_FAILED_MESSAGE = 'We could not send your verification code right now. Please try again in a few minutes.';
    private const GENERIC_ERROR_MESSAGE = 'Something went wrong. Please try again in a few minutes.';

    private $otpService;

    public function __construct(CustomerOtpService $otpService)
    {
        $this->otpService = $otpService;
    }

    public function dashboardApi(Request $request)
    {
        try {

            $customer = Customer::with('primaryContact')->find($request->id);
            $contract = Contract::query();
            $contract = $contract->where('customer_id',$request->id);
            $contract = $contract->where('is_deleted',0);
            $data['contract'] = $contract->latest('id')->first();

            $invoice = Invoice::query();
            $invoice = $invoice->where('customer_id',$request->id);
            $invoice = $invoice->where('is_deleted',0);
            $data['invoice'] = $invoice->latest('id')->first();

            // Home screen figures (added for the app; the keys above are unchanged).
            $data['customer'] = $customer;
            $data['summary'] = app(CustomerAppService::class)->dashboardSummary((int) $request->id);


            return response()->json([
                'data' => $data,
                'status' => true,
                'message' => 'Customer data',
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app auth error', ['error' => $th->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
                'error_code' => 'SERVER_ERROR',
            ], 500);

        }
    }

    public function getCustomer(Request $request)
    {
        try {

            $customer = Customer::with('primaryContact')->find($request->id);
            $contact = $request->user();
            return response()->json([
                'data' => $customer,
                'status' => true,
                'message' => 'Customer data',
                // false for Google/Apple accounts that never set a password:
                // offer "Set a password" (POST /set-password) instead of "Change password".
                'has_password' => $contact instanceof Contact && !empty($contact->getRawOriginal('password')),
                'social_providers' => $contact instanceof Contact
                    ? ContactSocialAccount::where('contact_id', $contact->id)->pluck('provider')->unique()->values()
                    : [],
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app auth error', ['error' => $th->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
                'error_code' => 'SERVER_ERROR',
            ], 500);

        }
    }
    public function createUser(Request $request)
    {

        try {
            //Validated
            $validateUser = Validator::make($request->all(),
                [
                    'name' => 'required',
                    'email' => 'required|email|unique:users,email',
                    'password' => 'required',
                ]);

            if($validateUser->fails()){
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validateUser->errors()
                ], 401);
            }

            $user = User::create([
                'first_name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'status_id' =>1,
            ]);

            return response()->json([
                'user' => $user,
                'status' => true,
                'message' => 'Customer Created Successfully',
                'token' => $user->createToken("API TOKEN")->plainTextToken
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app auth error', ['error' => $th->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
                'error_code' => 'SERVER_ERROR',
            ], 500);
        }
    }

     public function registerCustomer(Request $request)
    {
        try {
            // Honeypot: bots often fill hidden "website" fields.
            if (filled($request->input('website'))) {
                return response()->json([
                    'status' => true,
                    'message' => ' Your Account Registered Successfully',
                ], 200);
            }

            $validated = Validator::make($request->all(),
            [
                'first_name'    => 'required|string|max:100',
                'last_name'     => 'required|string|max:100',
                'company_name'  => 'nullable|string|max:150',
                'customer_type' => 'nullable|in:individual,company',
                'account_type'  => 'nullable|in:individual,company',
                'email'         => ['required', 'email', function ($attribute, $value, $fail) {
                    // Contacts of a customer deleted by staff do not keep the email.
                    if (OrphanContacts::emailInUse((string) $value)) {
                        $fail('The email has already been taken.');
                    }
                }],
                'phone'         => ['nullable', 'string', 'max:40', 'regex:/^\+?[0-9\s\-()]{7,20}$/'],
                'password'      => 'required|confirmed|min:8',
            ]);
              if($validated->fails()){
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validated->errors()
                ], 401);
            }

            $data = $validated->validated();

            // One phone number per account, otherwise signing in by phone cannot tell them apart.
            if (!empty($data['phone']) && $this->phoneInUse((string) $data['phone'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => ['phone' => ['This phone number is already used by another account.']],
                ], 401);
            }

            $customerType = $data['account_type']
                ?? $data['customer_type']
                ?? (!empty($data['company_name']) ? 'company' : 'individual');
            $firstName = trim($data['first_name']);
            $lastName = trim($data['last_name']);
            $companyName = $customerType === 'company' ? trim((string) ($data['company_name'] ?? '')) : null;

            // Reject obvious random bot names (e.g. mMh4wNZqyD) with no vowels / spaces.
            foreach ([$firstName, $lastName, (string) $companyName] as $label) {
                if ($label !== '' && $this->looksLikeBotName($label)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'validation error',
                        'errors' => ['first_name' => ['Please enter a valid name.']],
                    ], 401);
                }
            }

            // Prepare registration data
            $registrationData = [
                'customer_type' => $customerType,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company_name' => $companyName,
                'email' => $data['email'],
                'phone' => isset($data['phone']) ? trim($data['phone']) : null,
                'password' => $data['password']
            ];

            // Create pending registration and generate OTP
            $result = $this->otpService->createPendingRegistration($registrationData);
            
            // Send OTP email
            $customerName = trim($firstName . ' ' . $lastName);
            if (!$this->otpService->trySendOtp($data['email'], $result['otp'], $customerName)) {
                // No code was sent, so drop the pending row and let the customer start again.
                $this->otpService->deletePendingRegistration($result['verification_token']);

                return response()->json([
                    'status' => false,
                    'message' => self::OTP_EMAIL_FAILED_MESSAGE,
                    'error_code' => 'EMAIL_SEND_FAILED'
                ], 503);
            }

            // Mask email for response
            $maskedEmail = $this->otpService->maskEmail($data['email']);

            return response()->json([
                'status' => true,
                'verification_token' => $result['verification_token'],
                'email_masked' => $maskedEmail,
                'expires_in' => 60,
                'message' => 'OTP has been sent to your email address.'
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app registration failed', ['exception' => $th]);

            return response()->json([
                'status' => false,
                'message' => self::GENERIC_ERROR_MESSAGE
            ], 500);
        }

    }

    /**
     * Heuristic for gibberish auto-generated names (random alphanumeric strings).
     */
    private function looksLikeBotName(string $value): bool
    {
        $value = trim($value);
        if (strlen($value) < 6) {
            return false;
        }

        // No spaces and no vowels = likely random ID.
        if (!preg_match('/\s/u', $value) && !preg_match('/[aeiouAEIOU]/u', $value)) {
            return true;
        }

        // Mixed-case alphanumeric blob with digits and no space (e.g. mMh4wNZqyD).
        if (
            strlen($value) >= 8
            && !preg_match('/\s/u', $value)
            && preg_match('/^[A-Za-z0-9]+$/u', $value)
            && preg_match('/[A-Z]/u', $value)
            && preg_match('/[a-z]/u', $value)
            && preg_match('/[0-9]/u', $value)
        ) {
            return true;
        }

        return false;
    }


    /**
     * Mobile API: send a password reset email to a customer.
     * Reuses the web reset flow - the emailed link opens the existing
     * customer reset-password web page.
     */
    public function forgotPasswordCustomer(Request $request, PasswordResetService $passwordResetService)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => ['required', 'email'],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validator->errors(),
                ], 401);
            }

            $contact = $passwordResetService->findContactByEmail($request->email);

            // Always return a generic success to avoid leaking which emails exist.
            if (!$contact) {
                return response()->json([
                    'status' => true,
                    'message' => 'If the email exists, a password reset link has been sent.',
                ], 200);
            }

            $token = $passwordResetService->createToken($contact->email);

            $resetUrl = URL::signedRoute('customer.password.reset', [
                'token' => $token,
                'email' => $contact->email,
            ]);

            Mail::to($contact)->send(new ContactPasswordResetMail($contact, $resetUrl));

            return response()->json([
                'status' => true,
                'message' => 'If the email exists, a password reset link has been sent.',
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app auth error', ['error' => $th->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
                'error_code' => 'SERVER_ERROR',
            ], 500);
        }
    }

    public function loginCustomer(Request $request)
    {
        try {
            // "login" takes an email or a phone number. "email" is still accepted
            // so app builds that send it keep working.
            $validateUser = Validator::make($request->all(),
                [
                    'login' => 'required_without:email|nullable|string|max:255',
                    'email' => 'required_without:login|nullable|email',
                    'password' => 'required'
                ]);

            if($validateUser->fails()){
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validateUser->errors()
                ], 401);
            }

            $identifier = trim((string) ($request->input('login') ?: $request->input('email')));
            $user = $this->findContactForLogin($identifier);

            if (!$user || empty($user->password) || !Hash::check((string) $request->input('password'), $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Email/phone and password do not match our records.',
                ], 401);
            }

            $user->load('customer');
            $user->setAttribute('has_password', true);

            return response()->json([
                'user' => $user,
                'status' => true,
                'message' => 'Customer Logged In Successfully',
                'token' => $user->createToken("API TOKEN")->plainTextToken,
                'has_password' => true,
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app auth error', ['error' => $th->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
                'error_code' => 'SERVER_ERROR',
            ], 500);

        }
    }

    /**
     * Find the active contact for an email address or a phone number.
     * Phone numbers are compared by digits only, so "+971 50 123 4567",
     * "00971501234567" and "0501234567" match the same contact. A phone
     * number shared by more than one contact signs nobody in.
     */
    private function findContactForLogin(string $identifier): ?Contact
    {
        if ($identifier === '') {
            return null;
        }

        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            // A contact whose customer was deleted in the admin panel cannot sign in.
            return Contact::with('customer')
                ->where('email', $identifier)
                ->where('is_deleted', 0)
                ->get()
                ->first(fn (Contact $contact) => !OrphanContacts::isOrphan($contact));
        }

        $digits = self::phoneDigits($identifier);
        if (strlen($digits) < 7) {
            return null;
        }

        $matches = Contact::with('customer')
            ->where('is_deleted', 0)
            ->whereNotNull('phone')
            ->whereRaw(
                "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ?",
                ['%' . substr($digits, -4)]
            )
            ->get()
            ->filter(function (Contact $contact) use ($digits) {
                return self::phonesMatch($digits, self::phoneDigits((string) $contact->phone))
                    && !OrphanContacts::isOrphan($contact);
            });

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** True when an active contact already has this phone number (any format). */
    private function phoneInUse(string $phone): bool
    {
        $digits = self::phoneDigits($phone);
        if (strlen($digits) < 7) {
            return false;
        }

        return Contact::where('is_deleted', 0)
            ->whereNotNull('phone')
            ->whereRaw(
                "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ?",
                ['%' . substr($digits, -4)]
            )
            ->get()
            ->contains(fn (Contact $contact) => self::phonesMatch($digits, self::phoneDigits((string) $contact->phone)));
    }

    /** Digits only, without an international "00" prefix. */
    private static function phoneDigits(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        return str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
    }

    /**
     * Two numbers match when they are equal, or when one is the other with
     * a country code in front (trunk "0" ignored), e.g. 971501234567 and
     * 0501234567. The shorter one needs at least 7 digits.
     */
    private static function phonesMatch(string $a, string $b): bool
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
     * Mobile API: reasons the app can show on the delete account screen.
     */
    public function deleteAccountReasons()
    {
        $reasons = collect(CustomerAccountDeletion::REASONS)
            ->map(fn ($label, $key) => ['key' => $key, 'label' => $label])
            ->values();

        return response()->json([
            'data' => $reasons,
            'status' => true,
            'message' => 'Account deletion reasons',
        ], 200);
    }

    /**
     * Mobile API: the logged-in customer deletes their own account.
     * The contact is flagged is_deleted (records such as contracts and
     * invoices are kept). Deleting the primary contact closes the whole
     * customer account. All API tokens of the affected contacts are revoked.
     */
    public function deleteAccount(Request $request)
    {
        try {
            $contact = $request->user();

            if (!$contact instanceof Contact || $contact->is_deleted) {
                return response()->json([
                    'status' => false,
                    'message' => 'Unauthorized',
                ], 401);
            }

            // Accounts made with Google/Apple may have no password: they confirm instead.
            $hasPassword = !empty($contact->getRawOriginal('password'));

            $validator = Validator::make($request->all(), [
                'password' => $hasPassword ? ['required', 'string'] : ['nullable', 'string'],
                'confirm'  => $hasPassword ? ['nullable'] : ['required', 'accepted'],
                'reason'   => ['required', 'in:' . implode(',', array_keys(CustomerAccountDeletion::REASONS))],
                'comments' => ['required_if:reason,other', 'nullable', 'string', 'max:1000'],
                'apple_authorization_code' => ['nullable', 'string', 'max:2048'],
            ], [
                'confirm.required' => 'Please confirm that you want to delete your account.',
                'confirm.accepted' => 'Please confirm that you want to delete your account.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validator->errors(),
                ], 422);
            }

            if ($hasPassword && !Hash::check((string) $request->password, $contact->getAuthPassword())) {
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => ['password' => ['The password is incorrect.']],
                ], 422);
            }

            $hadApple = ContactSocialAccount::where('contact_id', $contact->id)
                ->where('provider', ContactSocialAccount::PROVIDER_APPLE)
                ->exists();

            DB::transaction(function () use ($request, $contact) {
                CustomerAccountDeletion::create([
                    'customer_id' => $contact->customer_id,
                    'contact_id'  => $contact->id,
                    'email'       => $contact->email,
                    'reason'      => $request->reason,
                    'comments'    => $request->comments,
                    'ip_address'  => $request->ip(),
                    'user_agent'  => substr((string) $request->userAgent(), 0, 255),
                ]);

                $contactIds = [$contact->id];

                if ($contact->contact_type === 'primary') {
                    $customer = Customer::find($contact->customer_id);
                    if ($customer) {
                        $customer->is_deleted = 1;
                        $customer->status = 0;
                        $customer->save();
                    }

                    $contactIds = Contact::where('customer_id', $contact->customer_id)->pluck('id')->all();
                }

                Contact::whereIn('id', $contactIds)->update(['is_deleted' => 1, 'status' => 0]);

                // Free the Google/Apple accounts so they could sign up again later.
                ContactSocialAccount::whereIn('contact_id', $contactIds)->delete();

                DB::table('personal_access_tokens')
                    ->where('tokenable_type', Contact::class)
                    ->whereIn('tokenable_id', $contactIds)
                    ->delete();
            });

            // Apple requires revoking Sign in with Apple when the account is deleted.
            $appleRevoked = false;
            $code = trim((string) $request->input('apple_authorization_code'));
            if ($hadApple && $code !== '') {
                $appleRevoked = app(AppleTokenRevoker::class)->revokeWithAuthorizationCode($code);
            }

            return response()->json([
                'status' => true,
                'message' => 'Your account has been deleted successfully.',
                'apple_revoked' => $appleRevoked,
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app auth error', ['error' => $th->getMessage()]);

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong. Please try again.',
                'error_code' => 'SERVER_ERROR',
            ], 500);
        }
    }

    /**
     * Verify OTP and create customer account (Mobile API)
     */
    public function verifyCustomerOtp(Request $request)
    {
        try {
            $validated = Validator::make($request->all(), [
                'verification_token' => 'required|string',
                'otp' => 'required|digits:4',
            ]);

            if ($validated->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validated->errors()
                ], 401);
            }

            $data = $validated->validated();
            
            // Verify OTP
            $registrationData = $this->otpService->verifyOtp($data['verification_token'], $data['otp']);

            if (!$registrationData) {
                // Check if token still exists to provide better error message
                $pending = $this->otpService->getPendingRegistration($data['verification_token']);
                
                if (!$pending) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Registration session not found. Please register again.'
                    ], 404);
                }
                
                if ($pending->isExpired()) {
                    return response()->json([
                        'status' => false,
                        'message' => 'OTP code has expired. Please request a new one.',
                        'error_code' => 'OTP_EXPIRED'
                    ], 401);
                }
                
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid OTP code. Please check and try again.',
                    'error_code' => 'OTP_INVALID'
                ], 401);
            }

            // Create customer account
            $customer = null;
            $contact = null;
            
            DB::transaction(function () use ($registrationData, &$customer, &$contact) {
                OrphanContacts::retireForEmail($registrationData['email']);

                $customer = Customer::create([
                    'customer_type' => $registrationData['customer_type'],
                    'customer_name' => trim($registrationData['first_name'] . ' ' . $registrationData['last_name']),
                    'company_name' => $registrationData['company_name'],
                    'email'        => $registrationData['email'],
                    'phone'        => $registrationData['phone'] ?? null,
                    'status'       => 1, // Active - OTP verified
                ]);

                $contact = Contact::create([
                    'customer_id' => $customer->id,
                    'first_name'  => $registrationData['first_name'],
                    'last_name'   => $registrationData['last_name'],
                    'email'       => $registrationData['email'],
                    'password'    => Hash::make($registrationData['password']),
                    'status'      => 1, // Active - OTP verified
                    'contact_type' => 'primary',
                ]);

                if (!empty($registrationData['phone'])) {
                    $contact->phone = $registrationData['phone'];
                    $contact->save();
                }
            });

            // Delete pending registration
            $this->otpService->deletePendingRegistration($data['verification_token']);

            // Load customer relationship for response
            $contact->load('customer');

            return response()->json([
                'user' => $contact,
                'status' => true,
                'message' => 'Account created successfully. You can now login.',
                'token' => $contact->createToken("API TOKEN")->plainTextToken
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app OTP verification failed', ['exception' => $th]);

            return response()->json([
                'status' => false,
                'message' => self::GENERIC_ERROR_MESSAGE
            ], 500);
        }
    }

    /**
     * Resend OTP (Mobile API)
     */
    public function resendCustomerOtp(Request $request)
    {
        try {
            $validated = Validator::make($request->all(), [
                'verification_token' => 'required|string',
            ]);

            if ($validated->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'validation error',
                    'errors' => $validated->errors()
                ], 401);
            }

            $token = $validated->validated()['verification_token'];

            // Check rate limit
            if (!$this->otpService->canResendOtp($token)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Please wait before requesting another OTP.',
                    'retry_after' => 60
                ], 429);
            }

            // Resend OTP
            $result = $this->otpService->resendOtp($token);

            if (!$result) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid verification token or unable to resend OTP.'
                ], 400);
            }

            // Send new OTP email
            if (!$this->otpService->trySendOtp($result['email'], $result['otp'], $result['customer_name'])) {
                return response()->json([
                    'status' => false,
                    'message' => self::OTP_EMAIL_FAILED_MESSAGE,
                    'error_code' => 'EMAIL_SEND_FAILED'
                ], 503);
            }

            return response()->json([
                'status' => true,
                'expires_in' => 60,
                'message' => 'New OTP has been sent to your email.'
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Customer app OTP resend failed', ['exception' => $th]);

            return response()->json([
                'status' => false,
                'message' => self::GENERIC_ERROR_MESSAGE
            ], 500);
        }
    }
}
