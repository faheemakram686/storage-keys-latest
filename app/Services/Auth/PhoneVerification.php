<?php

namespace App\Services\Auth;

use App\Models\Contact;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Proves by SMS code that a phone number belongs to the signed-in contact.
 *
 * Rules: 6-digit code, valid 5 minutes, 5 wrong tries per code. A new code
 * at most once a minute and 5 times an hour per account, and 5 times an
 * hour per phone number (so nobody can flood someone else's phone).
 */
class PhoneVerification
{
    public const CODE_TTL_SECONDS = 300;
    public const RESEND_SECONDS = 60;
    public const SENDS_PER_HOUR = 5;
    public const MAX_TRIES = 5;

    public function __construct(private SmsSender $sms)
    {
    }

    /**
     * @return array{status:int, body:array, retry_after?:int}
     */
    public function sendCode(Contact $contact, string $rawPhone): array
    {
        $phone = PhoneNumbers::toInternational($rawPhone);
        if (!$phone) {
            return $this->fail(422, 'Please enter a valid mobile number, for example +971 50 123 4567.', 'INVALID_PHONE', ['phone' => ['Please enter a valid mobile number, for example +971 50 123 4567.']]);
        }

        if ($this->isVerified($contact, $phone)) {
            return ['status' => 200, 'body' => [
                'status' => true,
                'message' => 'This number is already verified.',
                'phone' => $phone,
                'already_verified' => true,
            ]];
        }

        if (PhoneNumbers::usedByAnotherAccount($phone, (int) $contact->id)) {
            return $this->fail(409, 'This mobile number is already used by another account.', 'PHONE_IN_USE');
        }

        if (!$this->sms->isConfigured()) {
            return $this->fail(503, 'Phone verification is not available right now. Please try again later.', 'SMS_NOT_CONFIGURED');
        }

        $limits = [
            ['phone-otp-wait:' . $contact->id, 1, self::RESEND_SECONDS],
            ['phone-otp-account:' . $contact->id, self::SENDS_PER_HOUR, 3600],
            ['phone-otp-number:' . PhoneNumbers::digits($phone), self::SENDS_PER_HOUR, 3600],
        ];
        foreach ($limits as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = max(1, RateLimiter::availableIn($key));

                return $this->fail(429, 'Please wait ' . $wait . ' seconds before asking for a new code.', 'TOO_MANY_REQUESTS', null, $wait);
            }
        }

        $code = (string) random_int(100000, 999999);
        if (!$this->sms->send($phone, "Your StorageKeys verification code is {$code}. It expires in 5 minutes.")) {
            return $this->fail(503, 'We could not send the code by SMS. Please try again later.', 'SMS_SEND_FAILED');
        }

        foreach ($limits as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }
        Cache::put($this->cacheKey($contact), [
            'phone' => $phone,
            'hash' => Hash::make($code),
            'tries' => 0,
            'expires_at' => now()->addSeconds(self::CODE_TTL_SECONDS)->getTimestamp(),
        ], self::CODE_TTL_SECONDS);

        return ['status' => 200, 'body' => [
            'status' => true,
            'message' => 'We sent a 6-digit code to ' . SmsSender::mask($phone) . '.',
            'phone' => $phone,
            'already_verified' => false,
            'expires_in' => self::CODE_TTL_SECONDS,
            'resend_in' => self::RESEND_SECONDS,
        ]];
    }

    /**
     * @return array{status:int, body:array, retry_after?:int}
     */
    public function verifyCode(Contact $contact, string $code): array
    {
        $pending = Cache::get($this->cacheKey($contact));
        if (!$pending || $pending['expires_at'] < now()->getTimestamp()) {
            Cache::forget($this->cacheKey($contact));

            return $this->fail(422, 'This code has expired. Please ask for a new code.', 'CODE_EXPIRED', ['code' => ['This code has expired. Please ask for a new code.']]);
        }

        if (!Hash::check($code, $pending['hash'])) {
            $pending['tries']++;
            if ($pending['tries'] >= self::MAX_TRIES) {
                Cache::forget($this->cacheKey($contact));

                return $this->fail(429, 'Too many wrong codes. Please ask for a new code.', 'TOO_MANY_ATTEMPTS');
            }
            Cache::put($this->cacheKey($contact), $pending, max(1, $pending['expires_at'] - now()->getTimestamp()));

            return $this->fail(422, 'The code is not correct.', 'INVALID_CODE', ['code' => ['The code is not correct.']]);
        }

        // The number may have been taken by another account in the meantime.
        if (PhoneNumbers::usedByAnotherAccount($pending['phone'], (int) $contact->id)) {
            Cache::forget($this->cacheKey($contact));

            return $this->fail(409, 'This mobile number is already used by another account.', 'PHONE_IN_USE');
        }

        DB::transaction(function () use ($contact, $pending) {
            $contact->phone = $pending['phone'];
            $contact->phone_verified_at = now();
            $contact->save();

            if (in_array($contact->contact_type, ['primary', 'Primary'], true) && $contact->customer) {
                $contact->customer()->update(['phone' => $pending['phone']]);
            }
        });
        Cache::forget($this->cacheKey($contact));
        Log::info('Customer phone verified', ['contact_id' => $contact->id, 'phone' => SmsSender::mask($pending['phone'])]);

        $contact->refresh()->load('customer');

        return ['status' => 200, 'body' => [
            'status' => true,
            'message' => 'Your mobile number is verified.',
            'phone' => $contact->phone,
            'phone_verified' => true,
            'user' => $contact,
        ]];
    }

    private function isVerified(Contact $contact, string $phone): bool
    {
        return !empty($contact->phone_verified_at)
            && PhoneNumbers::matches(PhoneNumbers::digits($phone), PhoneNumbers::digits((string) $contact->phone));
    }

    private function cacheKey(Contact $contact): string
    {
        return 'phone-otp-code:' . $contact->id;
    }

    private function fail(int $status, string $message, string $code, ?array $errors = null, ?int $retryAfter = null): array
    {
        $body = ['status' => false, 'message' => $message, 'error_code' => $code];
        if ($errors) {
            $body['errors'] = $errors;
        }
        if ($retryAfter) {
            $body['retry_after'] = $retryAfter;
        }

        return ['status' => $status, 'body' => $body] + ($retryAfter ? ['retry_after' => $retryAfter] : []);
    }
}
