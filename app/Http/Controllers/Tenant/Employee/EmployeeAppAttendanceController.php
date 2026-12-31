<?php

namespace App\Http\Controllers\Tenant\Employee;

use App\Exceptions\GeneralException;
use App\Helpers\Traits\DepartmentAuthentications;
use App\Http\Controllers\Controller;
use App\Models\Core\Auth\User;
use App\Models\Tenant\Attendance\AttendanceDetails;
use App\Repositories\Core\Status\StatusRepository;
use App\Services\Tenant\Attendance\AttendanceService;
use App\Support\EmployeeAppTime;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Employee app: today's punches with their date, attendance for an earlier
 * date (an employee for themselves, or staff who may create attendance for
 * another employee), and the employee list for that picker.
 *
 * Times go in and out in the employee's local time (EmployeeAppTime::zone);
 * the database keeps UTC as the web panel does.
 */
class EmployeeAppAttendanceController extends Controller
{
    use DepartmentAuthentications;

    public function __construct(AttendanceService $service)
    {
        $this->service = $service;
    }

    /** GET /attendance/today: punched in or not, and today's punches with dates. */
    public function today(): JsonResponse
    {
        $user = auth()->user();
        $zone = EmployeeAppTime::zone();
        $today = Carbon::now($zone);
        $open = AttendanceDetails::getUnPunchedOut($user->id);

        $dayStartUtc = $today->copy()->startOfDay()->utc();
        $dayEndUtc = $today->copy()->endOfDay()->utc();
        $approved = resolve(StatusRepository::class)->attendanceApprove();

        $punches = AttendanceDetails::query()
            ->whereHas('attendance', fn ($q) => $q->where('user_id', $user->id))
            ->where('status_id', $approved)
            ->where(function ($q) use ($dayStartUtc, $dayEndUtc, $open) {
                $q->whereBetween('in_time', [$dayStartUtc, $dayEndUtc]);
                if ($open) {
                    $q->orWhere('id', $open->id);
                }
            })
            ->orderBy('in_time')
            ->get()
            ->map(fn ($d) => $this->punch($d))
            ->values();

        return response()->json([
            'status' => true,
            'data' => [
                'date' => $today->toDateString(),
                'timezone' => $zone,
                'punched_in' => (bool) $open,
                'punch_in' => $open ? EmployeeAppTime::stamp($open->in_time) : null,
                // Still punched in from an earlier day: the app can ask for the real punch-out time.
                'open_punch_from_earlier_day' => $open && Carbon::parse($open->in_time, 'UTC')->timezone($zone)->toDateString() < $today->toDateString()
                    ? ['id' => $open->id, 'punch_in' => EmployeeAppTime::stamp($open->in_time)]
                    : null,
                'punches' => $punches,
            ],
        ]);
    }

    /**
     * POST /attendance/manual: attendance for a past (or today's) date.
     * Body: date (Y-m-d), in_time and out_time (HH:mm, local), note,
     * employee_id (optional; another employee needs "create_attendances").
     */
    public function manual(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => 'nullable|integer|exists:users,id',
            'date' => 'required|date_format:Y-m-d',
            'in_time' => 'required|date_format:H:i',
            'out_time' => 'required|date_format:H:i',
            'note' => 'required|string|max:500',
        ]);

        $me = auth()->user();
        $employeeId = (int) ($data['employee_id'] ?? $me->id);
        $forOther = $employeeId !== (int) $me->id;

        if ($forOther && !$me->can('create_attendances')) {
            return $this->fail(403, 'You can only add attendance for yourself.');
        }
        // Any employee may send their own (it waits for approval unless the
        // attendance settings auto-approve it).

        $zone = EmployeeAppTime::zone();
        $in = Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['in_time'], $zone);
        $out = Carbon::createFromFormat('Y-m-d H:i', $data['date'] . ' ' . $data['out_time'], $zone);
        if ($out->lessThanOrEqualTo($in)) {
            $out->addDay(); // a night shift that ends after midnight
        }

        try {
            if ($forOther) {
                // Same department rule as the web panel.
                $this->departmentAuthentications($employeeId, true);
            }

            $employee = User::findOrFail($employeeId);

            $this->service
                ->setAttributes([
                    'employee_id' => $employeeId,
                    'in_date' => $in->toDateString(),
                    'in_time' => $in->copy()->utc()->format('Y-m-d H:i:s'),
                    'out_time' => $out->copy()->utc()->format('Y-m-d H:i:s'),
                    'note' => $data['note'],
                    'review_by' => $me->id,
                ])
                ->validateManual()
                ->validateIfNotFuture();

            $this->service->setModel($employee);

            $statusName = $this->service->autoApproval() ? 'approve' : 'pending';
            $status = resolve(StatusRepository::class)->{'attendance' . ucfirst($statusName)}();

            DB::transaction(function () use ($statusName, $status, $me) {
                $this->service
                    ->setAttr('status_id', $status)
                    ->setAttr('note_type', $statusName === 'approve' ? 'manual' : 'request')
                    ->when($statusName === 'approve', fn (AttendanceService $s) => $s->setAttr('review_by', $me->id))
                    ->setAttr('added_by', $me->id)
                    ->manualAddPunch()
                    ->when($statusName === 'approve', function (AttendanceService $s) use ($status) {
                        $attributes = ['status_id' => $status];
                        if (!$s->isNotFirstAttendance()) {
                            $attributes = ['behavior' => $s->getUpdateBehavior()] + $attributes;
                        }
                        $s->updateAttendance($attributes);
                    });
            });

            return response()->json([
                'status' => true,
                'message' => $statusName === 'approve'
                    ? 'Attendance added for ' . $employee->full_name . '.'
                    : 'Attendance request sent for approval.',
                'data' => [
                    'employee_id' => $employee->id,
                    'approval' => $statusName === 'approve' ? 'approved' : 'pending',
                    'punch_in' => EmployeeAppTime::stamp($in->copy()->utc()),
                    'punch_out' => EmployeeAppTime::stamp($out->copy()->utc()),
                ],
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (GeneralException $e) {
            return $this->fail(422, $e->getMessage());
        }
    }

    /** GET /attendance/employees: who staff may add attendance for (needs "create_attendances"). */
    public function employees(Request $request): JsonResponse
    {
        $me = auth()->user();
        if (!$me->can('create_attendances')) {
            return $this->fail(403, 'You are not allowed to add attendance for other employees.');
        }

        $query = User::query()
            ->select(['id', 'first_name', 'last_name', 'email'])
            ->where('status_id', 1)
            ->where('is_in_employee', 1)
            ->with(['profile', 'department'])
            ->orderBy('first_name');

        if ($request->get('access_behavior') === 'own_departments' && !$me->isAppAdmin()) {
            $ids = resolve(\App\Repositories\Tenant\Employee\DepartmentRepository::class)->getDepartmentUsers($me->id);
            $query->whereIn('id', array_merge($ids, [$me->id]));
        }
        if ($search = trim((string) $request->get('search'))) {
            $query->where(fn ($q) => $q->where('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"));
        }

        return response()->json([
            'status' => true,
            'data' => $query->limit(500)->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => trim($u->first_name . ' ' . $u->last_name),
                'email' => $u->email,
                'employee_id' => optional($u->profile)->employee_id,
                'department' => optional($u->department)->name,
            ])->values(),
        ]);
    }

    private function punch(AttendanceDetails $d): array
    {
        return [
            'id' => $d->id,
            'punch_in' => EmployeeAppTime::stamp($d->in_time),
            'punch_out' => EmployeeAppTime::stamp($d->out_time),
        ] + \App\Support\WorkLocation::autoInfo($d);
    }

    private function fail(int $code, string $message): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $code);
    }
}
