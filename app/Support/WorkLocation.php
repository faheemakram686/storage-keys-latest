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
 * radius for the grace time, the open punch is closed at the time they
 * first left (see AutoPunchOut and EmployeeAppWorkLocationController).
 *
 * Kept as one setting: context "attendance", name "work_locations", value a
 * JSON list of sites.
 */
class WorkLocation
{
    private const NAME = 'work_locations';
    private const CONTEXT = 'attendance';
    /** Employees who may punch in from anywhere (work from home). */
    private const REMOTE_NAME = 'work_from_home_users';

    public const DEFAULT_RADIUS_M = 200;
    public const DEFAULT_GRACE_MINUTES = 10;
    /** Readings less accurate than this are ignored. */
    public const MAX_ACCURACY_M = 100;
    public const REASON = 'left_work_location';

    /** @return array<int, array{id:int,name:string,latitude:float,longitude:float,radius_m:int,grace_minutes:int,enabled:bool,punch_in_inside_only:bool,department_ids:int[]}> */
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

    /** @return int[] ids of the employees who may punch in from anywhere */
    public static function remoteUserIds(): array
    {
        $value = Setting::query()
            ->where('context', self::CONTEXT)
            ->where('name', self::REMOTE_NAME)
            ->whereNull('settingable_type')
            ->value('value');

        $ids = json_decode((string) $value, true);

        return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];
    }

    /** @param int[] $ids */
    public static function saveRemoteUserIds(array $ids): void
    {
        $setting = Setting::query()
            ->where('context', self::CONTEXT)
            ->where('name', self::REMOTE_NAME)
            ->whereNull('settingable_type')
            ->first() ?? new Setting(['name' => self::REMOTE_NAME, 'context' => self::CONTEXT]);

        $setting->value = json_encode(array_values(array_unique(array_filter(array_map('intval', $ids)))));
        $setting->save();
    }

    /**
     * Whether this employee may punch in here. Returns null when allowed, or
     * the message to show. Only a site with "punch in only inside" on limits
     * punching in; employees on the work-from-home list may punch in anywhere.
     * A reading counts as inside when it is within the radius plus its
     * accuracy (at most MAX_ACCURACY_M), so a weak GPS fix at the door is not
     * refused.
     */
    public static function punchInRefusal(User $user, $latitude, $longitude, $accuracy = null): ?string
    {
        $site = self::forEmployee($user);
        if (!$site || !$site['punch_in_inside_only'] || in_array((int) $user->id, self::remoteUserIds(), true)) {
            return null;
        }
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return "Turn on location to punch in. You can punch in only at {$site['name']}.";
        }

        $slack = is_numeric($accuracy) ? min(max((float) $accuracy, 0), self::MAX_ACCURACY_M) : 0;
        $distance = self::distance((float) $latitude, (float) $longitude, $site['latitude'], $site['longitude']);
        if ($distance <= $site['radius_m'] + $slack) {
            return null;
        }

        $away = $distance >= 1000 ? round($distance / 1000, 1) . ' km' : (int) round($distance) . ' m';

        return "You are {$away} away from {$site['name']}. You can punch in only at the work location.";
    }

    /** Latitude, longitude and accuracy sent with a punch: as fields (the app) or in ip_data.coordinate (the web page). */
    public static function readingFrom(\Illuminate\Http\Request $request): array
    {
        $ipData = $request->input('ip_data');
        if (is_string($ipData)) {
            $ipData = json_decode($ipData, true);
        }
        $coordinate = is_array($ipData) ? ($ipData['coordinate'] ?? []) : [];

        return [
            $request->input('latitude', $coordinate['lat'] ?? null),
            $request->input('longitude', $coordinate['lng'] ?? null),
            $request->input('accuracy_m', $coordinate['accuracy'] ?? null),
        ];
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

    /** Whether a punch was closed by the automatic punch-out, and why. */
    public static function autoInfo(?AttendanceDetails $punch): array
    {
        $data = $punch && $punch->out_ip_data ? json_decode((string) $punch->out_ip_data, true) : null;
        $auto = is_array($data) && !empty($data['auto_punched_out']);

        return [
            'auto_punched_out' => $auto,
            'reason' => $auto ? ($data['reason'] ?? self::REASON) : null,
            'needs_review' => $auto && empty($punch->auto_reviewed_at),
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
            'punch_in_inside_only' => filter_var($site['punch_in_inside_only'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'department_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($site['department_ids'] ?? []))))),
        ];
    }
}
