<?php

namespace App\Support;

use App\Models\Core\Auth\User;
use App\Models\Tenant\Utility\Comment;
use App\Models\Core\Setting\Setting;
use App\Models\Tenant\Attendance\AttendanceDetails;
use App\Repositories\Core\Status\StatusRepository;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Closes open punches automatically:
 *  - left_work_location: the employee left their work site and did not come
 *    back within the grace time. Closed at the time they first left.
 *  - max_open_hours: a safety net for phones that never report. Closed at
 *    punch in + the maximum hours. Off until an admin turns it on.
 *
 * Every automatic punch-out is marked in out_ip_data and waits in
 * Admin → Settings → Auto punch-outs until a manager reviews it.
 */
class AutoPunchOut
{
    public const REASON_LEFT = 'left_work_location';
    public const REASON_MAX_OPEN = 'max_open_hours';
    public const DEFAULT_MAX_OPEN_HOURS = 16;

    private const CONTEXT = 'attendance';
    private const MAX_OPEN_NAME = 'auto_punch_out_max_open';

    private static ?bool $ready = null;

    /** Whether the migration for the automatic punch-out has run. */
    public static function ready(): bool
    {
        return self::$ready ??= \Illuminate\Support\Facades\Schema::hasColumn('attendance_details', 'first_outside_at');
    }

    /** @return array{enabled: bool, hours: int} */
    public static function maxOpen(): array
    {
        $value = json_decode((string) Setting::query()
            ->where('context', self::CONTEXT)->where('name', self::MAX_OPEN_NAME)->whereNull('settingable_type')
            ->value('value'), true);

        return [
            'enabled' => (bool) ($value['enabled'] ?? false),
            'hours' => max(4, min(72, (int) ($value['hours'] ?? self::DEFAULT_MAX_OPEN_HOURS))),
        ];
    }

    public static function saveMaxOpen(bool $enabled, int $hours): void
    {
        $setting = Setting::query()
            ->where('context', self::CONTEXT)->where('name', self::MAX_OPEN_NAME)->whereNull('settingable_type')
            ->first() ?? new Setting(['name' => self::MAX_OPEN_NAME, 'context' => self::CONTEXT]);

        $setting->value = json_encode(['enabled' => $enabled, 'hours' => max(4, min(72, $hours))]);
        $setting->save();
    }

    /**
     * Close the punches that are due. Run every minute by the scheduler.
     *
     * @return array{left_work_location: int, max_open_hours: int}
     */
    public static function run(?Carbon $now = null): array
    {
        $now = ($now ?? Carbon::now('UTC'))->copy()->utc();
        $done = [self::REASON_LEFT => 0, self::REASON_MAX_OPEN => 0];
        if (!self::ready()) {
            return $done;
        }
        $approved = resolve(StatusRepository::class)->attendanceApprove();

        // Left the work site and did not come back within the grace time.
        $pending = AttendanceDetails::query()
            ->whereNull('out_time')
            ->whereNotNull('first_outside_at')
            ->where('status_id', $approved)
            ->with('attendance:id,user_id')
            ->get();

        foreach ($pending as $punch) {
            $user = User::query()->find(optional($punch->attendance)->user_id);
            $site = $user ? WorkLocation::forEmployee($user) : null;
            if (!$site || !$site['enabled']) {
                // The site was switched off or removed: forget the pending exit.
                $punch->update(['first_outside_at' => null]);
                continue;
            }

            $left = Carbon::parse($punch->first_outside_at, 'UTC');
            if ($left->copy()->addMinutes($site['grace_minutes'])->lte($now)) {
                $state = self::state($punch);
                self::close($punch, $left, self::REASON_LEFT, [
                    'work_location' => $site['name'],
                    'location' => 'Auto punched out: left ' . $site['name'],
                ] + array_intersect_key($state['last_outside'] ?? [], array_flip(['latitude', 'longitude', 'accuracy_m', 'distance_m'])));
                $done[self::REASON_LEFT]++;
            }
        }

        // Safety net: open for longer than the maximum hours.
        $max = self::maxOpen();
        if ($max['enabled']) {
            $old = AttendanceDetails::query()
                ->whereNull('out_time')
                ->where('status_id', $approved)
                ->where('in_time', '<=', $now->copy()->subHours($max['hours'])->format('Y-m-d H:i:s'))
                ->get();

            foreach ($old as $punch) {
                $out = Carbon::parse($punch->in_time, 'UTC')->addHours($max['hours']);
                self::close($punch, $out, self::REASON_MAX_OPEN, [
                    'location' => 'Auto punched out: open longer than ' . $max['hours'] . ' hours',
                ]);
                $done[self::REASON_MAX_OPEN]++;
            }
        }

        return $done;
    }

    /** Close one open punch at $outUtc and mark it as an automatic punch-out. */
    public static function close(AttendanceDetails $punch, Carbon $outUtc, string $reason, array $data = []): void
    {
        DB::transaction(function () use ($punch, $outUtc, $reason, $data) {
            $fresh = AttendanceDetails::query()->lockForUpdate()->find($punch->id);
            if (!$fresh || $fresh->out_time) {
                return; // closed meanwhile, by hand or by another run
            }

            $in = Carbon::parse($fresh->in_time, 'UTC');
            $out = $outUtc->copy()->utc();
            if ($out->lt($in)) {
                $out = $in->copy();
            }

            $fresh->update([
                'out_time' => $out->format('Y-m-d H:i:s'),
                'out_ip_data' => json_encode(['auto_punched_out' => true, 'reason' => $reason] + $data),
                'first_outside_at' => null,
            ]);

            $fresh->comments()->save(new Comment([
                'user_id' => optional($fresh->attendance)->user_id,
                'type' => 'out-note',
                'comment' => $reason === self::REASON_LEFT
                    ? 'Auto punched out: left work location' . (isset($data['work_location']) ? ' (' . $data['work_location'] . ')' : '')
                    : 'Auto punched out: open longer than ' . self::maxOpen()['hours'] . ' hours. Please check the time.',
            ]));
        });
    }

    /** The punch's saved location state. */
    public static function state(AttendanceDetails $punch): array
    {
        $state = json_decode((string) $punch->location_state, true);

        return is_array($state) ? $state : [];
    }
}
