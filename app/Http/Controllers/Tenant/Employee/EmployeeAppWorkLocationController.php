<?php

namespace App\Http\Controllers\Tenant\Employee;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Attendance\AttendanceDetails;
use App\Repositories\Core\Status\StatusRepository;
use App\Services\Tenant\Attendance\AttendanceService;
use App\Support\EmployeeAppTime;
use App\Support\WorkLocation;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Employee app: work location and the automatic punch-out.
 *
 * GET  /attendance/work-location  the rule for the signed-in employee
 * POST /attendance/location-event the phone's position while punched in
 */
class EmployeeAppWorkLocationController extends Controller
{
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
            ] : null,
        ]);
    }

    public function event(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy_m' => 'nullable|numeric|min:0',
            'captured_at' => 'nullable|date_format:Y-m-d H:i:s',
        ]);

        $user = auth()->user();
        $zone = EmployeeAppTime::zone();
        $site = WorkLocation::forEmployee($user);

        if (!$site || !$site['enabled']) {
            return $this->nothing('no_work_location');
        }

        $open = AttendanceDetails::getUnPunchedOut($user->id);
        if (!$open) {
            return $this->nothing('not_punched_in');
        }

        if (isset($data['accuracy_m']) && (float) $data['accuracy_m'] > WorkLocation::MAX_ACCURACY_M) {
            return $this->nothing('low_accuracy');
        }

        $now = Carbon::now('UTC');
        $captured = isset($data['captured_at'])
            ? Carbon::createFromFormat('Y-m-d H:i:s', $data['captured_at'], $zone)->utc()
            : $now->copy();
        if ($captured->gt($now)) {
            $captured = $now->copy();
        }
        $inTime = Carbon::parse($open->in_time, 'UTC');
        if ($captured->lt($inTime)) {
            return $this->nothing('before_punch_in');
        }

        $distance = WorkLocation::distance((float) $data['latitude'], (float) $data['longitude'], $site['latitude'], $site['longitude']);
        $key = WorkLocation::outsideKey($open);

        if ($distance <= $site['radius_m']) {
            Cache::forget($key);

            return $this->nothing('inside', ['distance_m' => (int) round($distance)]);
        }

        // Outside: remember the first reading outside, and wait for the grace time.
        $first = Cache::get($key);
        $first = $first ? Carbon::parse($first, 'UTC') : null;
        if (!$first || $captured->lt($first)) {
            $first = $captured->copy();
            Cache::put($key, $first->format('Y-m-d H:i:s'), now()->addDay());
        }

        $punchAt = $first->copy()->addMinutes($site['grace_minutes']);
        if ($captured->lt($punchAt)) {
            return $this->nothing('outside_waiting', [
                'distance_m' => (int) round($distance),
                'outside_since' => EmployeeAppTime::stamp($first),
                'punch_out_after' => EmployeeAppTime::stamp($punchAt),
            ]);
        }

        // Out for the whole grace time: close the punch at the first reading outside.
        $outTime = $first->lt($inTime) ? $inTime->copy() : $first;
        DB::transaction(function () use ($user, $site, $data, $distance, $outTime) {
            resolve(AttendanceService::class)
                ->setModel($user)
                ->setAttributes([
                    'status_id' => resolve(StatusRepository::class)->attendanceApprove(),
                    'punch_in' => false,
                    'now' => $outTime->format('Y-m-d H:i:s'),
                    'note' => 'Auto punched out: left work location (' . $site['name'] . ')',
                    'note_user_id' => $user->id,
                    'ip_data' => [
                        'auto_punched_out' => true,
                        'reason' => WorkLocation::REASON,
                        'work_location' => $site['name'],
                        // Read by the web panel's punch-out location column.
                        'location' => 'Auto punched out: left ' . $site['name'] . ', ' . (int) round($distance) . ' m away',
                        'latitude' => (float) $data['latitude'],
                        'longitude' => (float) $data['longitude'],
                        'accuracy_m' => isset($data['accuracy_m']) ? (float) $data['accuracy_m'] : null,
                        'distance_m' => (int) round($distance),
                    ],
                ])
                ->punchOut();
        });
        Cache::forget($key);

        return response()->json([
            'status' => true,
            'message' => 'Auto punched out: left work location.',
            'data' => [
                'auto_punched_out' => true,
                'reason' => WorkLocation::REASON,
                'punch_in' => EmployeeAppTime::stamp($open->in_time),
                'punch_out' => EmployeeAppTime::stamp($outTime),
            ],
        ]);
    }

    private function nothing(string $why, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => true,
            'data' => array_merge(['auto_punched_out' => false, 'reason' => $why], $extra),
        ]);
    }
}
