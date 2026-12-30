<?php

namespace App\Support;

use App\Helpers\Traits\SettingKeyHelper;
use Carbon\Carbon;

/**
 * Dates and times for the employee app. Attendance is stored in UTC; the app
 * shows it in the employee's time zone: the app's `timeZone` parameter or
 * X-Timezone header, else the admin's time zone setting, else Asia/Dubai.
 */
class EmployeeAppTime
{
    use SettingKeyHelper;

    public static function zone(): string
    {
        $candidates = [request('timeZone'), request()->header('X-Timezone')];

        try {
            $candidates[] = (new static())->getSettingFromKey('app')('time_zone');
        } catch (\Throwable $e) {
            $candidates[] = null;
        }

        foreach ($candidates as $zone) {
            if (is_string($zone)) {
                $zone = trim($zone);
                if ($zone !== '' && $zone !== 'UTC' && in_array($zone, timezone_identifiers_list(), true)) {
                    return $zone;
                }
            }
        }

        return 'Asia/Dubai';
    }

    /**
     * A stored UTC time as the app shows it: date, time and full timestamp.
     *
     * @return array{date: string, time: string, datetime: string, timezone: string}|null
     */
    public static function stamp($utc): ?array
    {
        if (!$utc) {
            return null;
        }

        $zone = static::zone();
        $local = Carbon::parse($utc, 'UTC')->timezone($zone);

        return [
            'date' => $local->toDateString(),
            'day' => $local->locale('en')->dayName,
            'time' => $local->format('H:i'),
            'datetime' => $local->toIso8601String(),
            'timezone' => $zone,
        ];
    }
}
