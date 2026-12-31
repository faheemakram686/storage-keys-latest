<?php

namespace App\Http\Controllers\Tenant\Employee;

use App\Http\Controllers\Controller;
use App\Models\Core\Auth\User;
use App\Repositories\Core\Status\StatusRepository;
use App\Models\Tenant\Attendance\AttendanceDetails;
use App\Services\Tenant\Attendance\AttendanceService;
use App\Support\EmployeeAppTime;
use App\Support\WorkLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceController extends Controller
{
    public function __construct(AttendanceService $service)
    {
        activity()->disableLogging();

        $this->service = $service;
    }

    public function punchIn(Request $request)
    {

        /** @var User $user */
        $user = auth()->user();
         $status = resolve(StatusRepository::class)->attendanceApprove();

        if ($refusal = WorkLocation::punchInRefusal($user, ...WorkLocation::readingFrom($request))) {
            return response()->json(['status' => false, 'message' => $refusal], 422);
        }

        DB::transaction(function() use($user, $request, $status) {
            $this->service
                ->setModel($user)
                ->setAttributes(array_merge($request->only('note', 'today', 'ip_data'),['status_id' => $status, 'punch_in' => true]))
                ->validatePunchInDate($request->get('today'))
                ->punchIn();
        });

        return response()->json([
            'status' => true,
            'message' => __t('punched_in_successfully')
        ]);
    }

    public function punchInApi(Request $request)
    {
        try {
            $user = auth()->user();
            $status = resolve(StatusRepository::class)->attendanceApprove();

            // A site with "punch in only inside" on: the app sends latitude, longitude and accuracy_m.
            if ($refusal = WorkLocation::punchInRefusal($user, ...WorkLocation::readingFrom($request))) {
                return response()->json(['status' => false, 'message' => $refusal, 'reason' => 'outside_work_location'], 422);
            }

            DB::transaction(function() use($user, $request, $status) {
                $this->service
                    ->setModel($user)
                    ->setAttributes(array_merge($request->only('note', 'today', 'ip_data'),['status_id' => $status, 'punch_in' => true]))
                    ->validatePunchInDate($request->get('today'))
                    ->punchIn();
            });

            $open = AttendanceDetails::getUnPunchedOut($user->id);

            return response()->json([
                'status' => true,
                'message' => __t('punched_in_successfully'),
                // The punch with its date and local time (v2 of the employee API).
                'data' => ['punch_in' => EmployeeAppTime::stamp(optional($open)->in_time ?? nowFromApp())],
            ]);

        } catch (\Throwable $th) {
            return response()->json([
                'status' => false,
                'message' => $th->getMessage()
            ], 500);
        }
    }

    public function punchOutApi(Request $request)
    {
        try {

        /** @var User $user */
        $user = auth()->user();

        $status = resolve(StatusRepository::class)->attendanceApprove();

        DB::transaction(
            function() use($user, $request, $status) {
                $this->service
                    ->setModel($user)
                    ->setAttributes(array_merge($request->only('note', 'ip_data'),['status_id' => $status, 'punch_in' => false]))
                    ->punchOut();
            }
        );

        $last = AttendanceDetails::query()
            ->whereHas('attendance', fn ($q) => $q->where('user_id', $user->id))
            ->whereNotNull('out_time')
            ->latest('out_time')
            ->first();

        return response()->json([
            'status' => true,
            'message' => __t('punched_out_successfully'),
            'data' => [
                'punch_in' => EmployeeAppTime::stamp(optional($last)->in_time),
                'punch_out' => EmployeeAppTime::stamp(optional($last)->out_time ?? nowFromApp()),
            ],
        ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => false,
                'message' => $th->getMessage()
            ], 500);
        }
    }

    public function punchOut(Request $request)
    {
        /** @var User $user */
        $user = auth()->user();

        $status = resolve(StatusRepository::class)->attendanceApprove();

        DB::transaction(
            function() use($user, $request, $status) {
                $this->service
                    ->setModel($user)
                    ->setAttributes(array_merge($request->only('note', 'ip_data'),['status_id' => $status, 'punch_in' => false]))
                    ->punchOut();
            }
        );

        return response()->json([
            'status' => true,
            'message' => __t('punched_out_successfully')
        ]);
    }

}
