<?php

namespace App\Support;

use App\Models\Core\Auth\User;
use App\Models\Core\Setting\Setting;
use App\Models\Tenant\Attendance\AttendanceDetails;
use Illuminate\Support\Facades\DB;

/**
 * Work locations for the automatic punch-out.
 *
 * The admin sets each site's point and radius (Admin → Settings → Work
 * locations). A site applies to the departments chosen for it, or to every
 * department when none is chosen. While an employee is punched in, the app
 * reports the phone's position; once the employee has been outside the
 * radius for the grace time, the open punch is closed at the time of the
 * first reading outside.
 *
 * Kept as one setting: context "attendance", name "work_locations", value a
 * JSON list of sites. Readings are not stored: only the time of the first
 * reading outside the radius is kept, for the open punch, until the punch is
 * closed or the employee is back inside.
 */
class WorkLocation
{
    private const NAME = 'work_locations';
    private const CONTEXT = 'attendance';

    public const DEFAULT_RADIUS_M = 200;
    public const DEFAULT_GRACE_MINUTES = 10;
    /** Readings less accurate than this are ignored. */
    public const MAX_ACCURACY_M = 100;
    public const REASON = 'left_work_location';

    /** @return array<int, array{id:int,name:string,latitude:float,longitude:float,radius_m:int,grace_minutes:int,enabled:bool,department_ids:int[]}> */
    public static function all(): array
    {
        $value = Setting::query()
            ->where('context', self::CONTEXT)
            ->where('name', self::NAME)
            ->whereNull('settingable_type')
            ->value('value');

        $sites = json_decode((string) $value, true);

        return is_array($sites) ? array_values(array_filter(array_map([self::class, 'clean'], $sites))) : [];
    }

    /** @param array<int, array> $sites */
    public static function save(array $sites): void
    {
        $clean = [];
        $nextId = 1;
        foreach ($sites as $site) {
            if ($site = self::clean($site)) {
                $clean[] = $site;
                $nextId = max($nextId, $site['id'] + 1);
            }
        }
        // Rows added in the admin page have no id yet.
        foreach ($clean as &$site) {
            if ($site['id'] <= 0) {
                $site['id'] = $nextId++;
            }
        }
        unset($site);

        $setting = Setting::query()
            ->where('context', self::CONTEXT)
            ->where('name', self::NAME)
            ->whereNull('settingable_type')
            ->first() ?? new Setting(['name' => self::NAME, 'context' => self::CONTEXT]);

        $setting->value = json_encode($clean);
        $setting->save();
    }

    /** The site that applies to this employee: one for their department, else one for everyone. */
    public static function forEmployee(User $user): ?array
    {
        $departmentId = (int) DB::table('department_user')
            ->where('user_id', $user->id)
            ->whereNull('end_date')
            ->value('department_id');

        $sites = self::all();
        foreach ($sites as $site) {
            if ($departmentId && in_array($departmentId, $site['department_ids'], true)) {
                return $site;
            }
        }
        foreach ($sites as $site) {
            if (!$site['department_ids']) {
                return $site;
            }
        }

        return null;
    }

    /** Distance in metres between two points (haversine). */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** Cache key for the first reading outside the radius, per open punch. */
    public static function outsideKey(AttendanceDetails $punch): string
    {
        return 'work-location-outside-' . $punch->id;
    }

    /** Whether a punch was closed by the automatic punch-out, and why. */
    public static function autoInfo(?AttendanceDetails $punch): array
    {
        $data = $punch && $punch->out_ip_data ? json_decode((string) $punch->out_ip_data, true) : null;
        $auto = is_array($data) && !empty($data['auto_punched_out']);

        return [
            'auto_punched_out' => $auto,
            'reason' => $auto ? ($data['reason'] ?? self::REASON) : null,
        ];
    }

    private static function clean($site): ?array
    {
        if (!is_array($site)) {
            return null;
        }
        $lat = $site['latitude'] ?? null;
        $lng = $site['longitude'] ?? null;
        $name = trim((string) ($site['name'] ?? ''));
        if (!is_numeric($lat) || !is_numeric($lng) || $name === '' || abs($lat) > 90 || abs($lng) > 180) {
            return null;
        }

        return [
            'id' => (int) ($site['id'] ?? 0),
            'name' => mb_substr($name, 0, 100),
            'latitude' => round((float) $lat, 7),
            'longitude' => round((float) $lng, 7),
            'radius_m' => max(50, min(5000, (int) ($site['radius_m'] ?? self::DEFAULT_RADIUS_M) ?: self::DEFAULT_RADIUS_M)),
            'grace_minutes' => max(0, min(120, (int) ($site['grace_minutes'] ?? self::DEFAULT_GRACE_MINUTES))),
            'enabled' => filter_var($site['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'department_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($site['department_ids'] ?? []))))),
        ];
    }
}
