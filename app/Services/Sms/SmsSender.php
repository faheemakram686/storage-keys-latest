<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends text messages. The provider is set in .env (SMS_DRIVER):
 *  - "twilio": Twilio's REST API (TWILIO_SID, TWILIO_TOKEN, and TWILIO_FROM
 *    or TWILIO_MESSAGING_SERVICE_SID). UAE numbers need a registered sender.
 *  - "log": writes the message to the log instead of sending it. For local
 *    work and tests only; on production it counts as "not configured".
 */
class SmsSender
{
    public function driver(): string
    {
        return strtolower((string) config('services.sms.driver', 'log'));
    }

    public function isConfigured(): bool
    {
        return match ($this->driver()) {
            'twilio' => config('services.sms.twilio.sid')
                && config('services.sms.twilio.token')
                && (config('services.sms.twilio.from') || config('services.sms.twilio.messaging_service_sid')),
            'log' => !app()->environment('production'),
            default => false,
        };
    }

    /** @return bool true when the provider accepted the message */
    public function send(string $to, string $message): bool
    {
        try {
            return match ($this->driver()) {
                'twilio' => $this->sendWithTwilio($to, $message),
                'log' => $this->sendToLog($to, $message),
                default => false,
            };
        } catch (\Throwable $e) {
            Log::error('SMS could not be sent', ['to' => self::mask($to), 'driver' => $this->driver(), 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function sendWithTwilio(string $to, string $message): bool
    {
        $sid = (string) config('services.sms.twilio.sid');
        $form = ['To' => $to, 'Body' => $message];
        if ($service = config('services.sms.twilio.messaging_service_sid')) {
            $form['MessagingServiceSid'] = $service;
        } else {
            $form['From'] = (string) config('services.sms.twilio.from');
        }

        $response = Http::asForm()
            ->withBasicAuth($sid, (string) config('services.sms.twilio.token'))
            ->timeout(15)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", $form);

        if (!$response->successful()) {
            Log::error('SMS rejected by Twilio', [
                'to' => self::mask($to),
                'status' => $response->status(),
                'code' => $response->json('code'),
                'message' => $response->json('message'),
            ]);

            return false;
        }

        return true;
    }

    private function sendToLog(string $to, string $message): bool
    {
        Log::info('SMS (log driver, not sent)', ['to' => $to, 'message' => $message]);

        return true;
    }

    public static function mask(string $phone): string
    {
        return strlen($phone) > 6 ? substr($phone, 0, 4) . str_repeat('*', strlen($phone) - 7) . substr($phone, -3) : '***';
    }
}
