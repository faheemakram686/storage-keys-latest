<?php

namespace App\Http\Controllers\Tenant\Employee;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Attendance\AttendanceDetails;
use App\Support\AutoPunchOut;
use App\Support\EmployeeAppTime;
use App\Support\WorkLocation;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Employee app: work location and the automatic punch-out.
 *
 * GET  /attendance/work-location  the rule for the signed-in employee
 * POST /attendance/location-event a position reading, or a geofence exit or
 *                                 enter reported by the phone (the app may
 *                                 be closed)
 *
 * The server decides. An exit only starts the grace time; the punch is
 * closed when the grace time has passed with no way back inside, by the
 * next event or by the every-minute job (AutoPunchOut::run), at the time
 * the employee first left.
 */
class EmployeeAppWorkLocationController extends Controller
{
    /** Events older than this are ignored. */
    private const MAX_EVENT_AGE_HOURS = 48;

    public function show(): JsonResponse
    {
        $site = WorkLocation::forEmployee(auth()->user());

        return response()->json([
            'status' => true,
            'data' => $site ? [
                'enabled' => $site['enabled'],
                'name' => $site['name'],
                'latitude' => $site['latitude'],
                'longitude' => $site['longitude'],
                'radius_m' => $site['radius_m'],
                'grace_minutes' => $site['grace_minutes'],
                'max_accuracy_m' => WorkLocation::MAX_ACCURACY_M,
                // Punching in is allowed only inside the radius, unless the employee works from home.
                'punch_in_inside_only' => $site['punch_in_inside_only'],
                'work_from_home' => in_array((int) auth()->id(), WorkLocation::remoteUserIds(), true),
            ] : null,
        ]);
    }

    public function event(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => 'nullable|in:exit,enter',
            'source' => 'nullable|string|max:30',
            'latitude' => 'nullable|required_without:event|required_with:longitude|numeric|between:-90,90',
            'longitude' => 'nullable|required_without:event|required_with:latitude|numeric|between:-180,180',
            'accuracy_m' => 'nullable|numeric|min:0',
            'captured_at' => 'nullable|date_format:Y-m-d H:i:s',
        ]);

        $user = auth()->user();
        $site = WorkLocation::forEmployee($user);
        if (!$site || !$site['enabled'] || !AutoPunchOut::ready()) {
            return $this->answer(['reason' => 'no_work_location']);
        }

        $now = Carbon::now('UTC');
        $captured = isset($data['captured_at'])
            ? Carbon::createFromFormat('Y-m-d H:i:s', $data['captured_at'], EmployeeAppTime::zone())->utc()
            : $now->copy();
        if ($captured->gt($now)) {
            $captured = $now->copy();
        }

        // The same event twice (a repeated callback or a retry) gets the same answer,
        // also after the first one closed the punch.
        $key = sha1(json_encode([$data['event'] ?? null, $captured->format('Y-m-d H:i:s'), $data['latitude'] ?? null, $data['longitude'] ?? null]));
        $latest = AttendanceDetails::query()
            ->whereHas('attendance', fn ($q) => $q->where('user_id', $user->id))
            ->whereNotNull('location_state')
            ->latest('in_time')
            ->first();
        $latestState = $latest ? AutoPunchOut::state($latest) : [];
        if (($latestState['last_key'] ?? null) === $key && isset($latestState['last_answer'])) {
            return $this->answer($latestState['last_answer']);
        }

        $open = AttendanceDetails::getUnPunchedOut($user->id);
        if (!$open) {
            return $this->answer(['reason' => 'not_punched_in']);
        }
        if ($captured->lt($now->copy()->subHours(self::MAX_EVENT_AGE_HOURS))) {
            return $this->answer(['reason' => 'too_old']);
        }
        if ($captured->lt(Carbon::parse($open->in_time, 'UTC'))) {
            return $this->answer(['reason' => 'before_punch_in']);
        }

        $answer = DB::transaction(function () use ($open, $site, $data, $captured, $now, $key) {
            /** @var AttendanceDetails $punch */
            $punch = AttendanceDetails::query()->lockForUpdate()->find($open->id);
            if (!$punch || $punch->out_time) {
                return ['reason' => 'not_punched_in'];
            }
            $state = AutoPunchOut::state($punch);
            $answer = $this->apply($punch, $state, $site, $data, $captured, $now);

            $answer = array_merge(['auto_punched_out' => false], $answer);
            $state['last_key'] = $key;
            $state['last_answer'] = $answer;
            $punch->update(['location_state' => json_encode($state)]);

            return $answer;
        });

        return $this->answer($answer);
    }

    /** Apply one reading or event to the open punch. Returns the answer for the app. */
    private function apply(AttendanceDetails $punch, array &$state, array $site, array $data, Carbon $captured, Carbon $now): array
    {
        $event = $data['event'] ?? null;
        $hasPosition = isset($data['latitude'], $data['longitude']);
        $accuracy = isset($data['accuracy_m']) ? (float) $data['accuracy_m'] : null;
        $distance = $hasPosition
            ? WorkLocation::distance((float) $data['latitude'], (float) $data['longitude'], $site['latitude'], $site['longitude'])
            : null;
        $extra = $distance !== null ? ['distance_m' => (int) round($distance)] : [];

        if ($event === 'enter') {
            $inside = true;
        } elseif ($event === 'exit') {
            // A good position that is clearly inside the radius means the exit was wrong.
            if ($distance !== null && ($accuracy === null || $accuracy <= WorkLocation::MAX_ACCURACY_M)
                && $distance + (float) $accuracy <= $site['radius_m']) {
                return ['reason' => 'exit_inside_radius'] + $extra;
            }
            $inside = false;
        } else {
            // A plain position reading: decide from the coordinates.
            if ($accuracy !== null && $accuracy > WorkLocation::MAX_ACCURACY_M) {
                return ['reason' => 'low_accuracy'] + $extra;
            }
            $inside = $distance <= $site['radius_m'];
        }

        $at = $captured->format('Y-m-d H:i:s');
        $first = $punch->first_outside_at ? Carbon::parse($punch->first_outside_at, 'UTC') : null;
        $lastInside = isset($state['last_inside_at']) ? Carbon::parse($state['last_inside_at'], 'UTC') : null;

        if ($inside) {
            if (!$lastInside || $captured->gt($lastInside)) {
                $state['last_inside_at'] = $at;
            }
            // Back inside after leaving: the exit is cancelled.
            if ($first && $captured->gt($first)) {
                $punch->update(['first_outside_at' => null]);
            }

            return ['reason' => 'inside'] + $extra;
        }

        // Outside. An old reading from before the employee came back changes nothing.
        if ($lastInside && $captured->lte($lastInside)) {
            return ['reason' => 'inside'] + $extra;
        }
        if (!$first || $captured->lt($first)) {
            $first = $captured->copy();
            $punch->update(['first_outside_at' => $at]);
        }
        $state['last_outside'] = array_filter([
            'latitude' => $hasPosition ? (float) $data['latitude'] : null,
            'longitude' => $hasPosition ? (float) $data['longitude'] : null,
            'accuracy_m' => $accuracy,
            'distance_m' => $distance !== null ? (int) round($distance) : null,
            'source' => $data['source'] ?? null,
        ], fn ($v) => $v !== null);

        $punchAt = $first->copy()->addMinutes($site['grace_minutes']);
        if ($punchAt->gt($now)) {
            return [
                'reason' => 'outside_waiting',
                'pending_exit' => true,
                'outside_since' => EmployeeAppTime::stamp($first),
                'punch_out_after' => EmployeeAppTime::stamp($punchAt),
            ] + $extra;
        }

        // The grace time has passed: close the punch at the time they first left.
        AutoPunchOut::close($punch, $first, AutoPunchOut::REASON_LEFT, [
            'work_location' => $site['name'],
            'location' => 'Auto punched out: left ' . $site['name'] . ($distance !== null ? ', ' . (int) round($distance) . ' m away' : ''),
        ] + $state['last_outside']);

        return [
            'auto_punched_out' => true,
            'reason' => AutoPunchOut::REASON_LEFT,
            'punch_in' => EmployeeAppTime::stamp($punch->in_time),
            'punch_out' => EmployeeAppTime::stamp($first),
        ];
    }

    private function answer(array $answer): JsonResponse
    {
        $answer = array_merge(['auto_punched_out' => false], $answer);

        return response()->json([
            'status' => true,
            'message' => $answer['auto_punched_out'] ? 'Auto punched out: left work location.' : null,
            'data' => $answer,
        ]);
    }
}
