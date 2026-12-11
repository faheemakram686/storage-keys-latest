<?php

namespace App\Services\Booking;

use RuntimeException;

/**
 * An expected booking failure that the API returns as a JSON error:
 * { "message": "...", "code": "...", ...extra } with the given HTTP status,
 * or { "message": "...", "errors": {...} } for 422 validation failures.
 */
class BookingException extends RuntimeException
{
    public int $status;
    public ?string $errorCode;
    public array $extra;

    public function __construct(int $status, string $message, ?string $errorCode = null, array $extra = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->extra = $extra;
    }

    public static function validation(array $errors, ?string $message = null): self
    {
        $first = collect($errors)->flatten()->first();

        return new self(422, $message ?? (string) ($first ?: 'The given data was invalid.'), null, ['errors' => $errors]);
    }

    public static function unitUnavailable(array $unitIds): self
    {
        return new self(409, 'Some of the selected units are no longer available.', 'UNIT_UNAVAILABLE', [
            'unavailable_unit_ids' => array_values(array_map('intval', $unitIds)),
        ]);
    }

    public static function holdExpired(): self
    {
        return new self(410, 'This booking has expired and its units were released. Please choose your units again.', 'HOLD_EXPIRED');
    }

    public function toArray(): array
    {
        $body = ['message' => $this->getMessage()];
        if ($this->errorCode !== null) {
            $body['code'] = $this->errorCode;
        }

        return array_merge($body, $this->extra);
    }
}
