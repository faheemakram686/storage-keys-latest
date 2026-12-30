<?php

namespace App\Http\Controllers\Tenant\Leave;

use App\Exceptions\GeneralException;
use App\Helpers\Traits\SettingHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Tenant\Employee\EmployeeLeaveAllowanceController;
use App\Models\Core\Auth\User;
use App\Models\Tenant\Leave\Leave;
use App\Repositories\Tenant\Employee\DepartmentRepository;
use App\Support\EmployeeAppTime;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Employee app leave, like the web panel (greytHR style):
 *  - balances per leave type (allowance, taken, pending, available),
 *  - apply for yourself, or for another employee with "assign_leaves"
 *    (Apply On Behalf),
 *  - your leave history, cancel a pending leave,
 *  - approvers: pending requests, approve / reject / cancel.
 * The web services do the real work, so the rules and approvals are the
 * same as in the panel.
 */
class EmployeeAppLeaveController extends Controller
{
    use SettingHelper;

    private const STATUS_NAMES = [
        'status_pending' => 'pending',
        'status_approved' => 'approved',
        'status_rejected' => 'rejected',
        'status_canceled' => 'canceled',
        'status_bypassed' => 'bypassed',
    ];

    /** GET /leave/balances?employee_id= : allowance, taken, pending and available per leave type. */
    public function balances(Request $request): JsonResponse
    {
        $employee = $this->employee($request, 'assign_leaves');
        if ($employee instanceof JsonResponse) {
            return $employee;
        }

        $allowances = resolve(EmployeeLeaveAllowanceController::class);
        $approvedOnly = collect($allowances->index($employee, true)['allowances'])->keyBy('id');
        $withPending = $allowances->index($employee, false);
        [$yearStart, $yearEnd] = $this->leaveYear();

        $canceled = $this->daysWithStatus($employee, [$yearStart, $yearEnd], 'status_canceled');
        $rejected = $this->daysWithStatus($employee, [$yearStart, $yearEnd], 'status_rejected');

        $types = collect($withPending['allowances'])->map(function ($userLeave) use ($approvedOnly, $canceled, $rejected) {
            $leaveType = $userLeave->leaveType;
            // As on the web: "allowance" is the leave type's yearly amount and
            // "earned" what the employee has so far (it grows each month when
            // monthly earning is on). Taken and pending come out of earned.
            $earned = round((float) $userLeave->amount, 2);
            $yearly = $leaveType ? round((float) $leaveType->amount, 2) : $earned;
            $taken = round((float) optional($approvedOnly->get($userLeave->id))->taken, 2);
            $takenOrPending = round((float) $userLeave->taken, 2);
            $pending = round(max(0, $takenOrPending - $taken), 2);
            $monthly = $leaveType && (int) $leaveType->is_earning_enabled;

            return [
                'leave_type_id' => (int) $userLeave->leave_type_id,
                'name' => optional($leaveType)->name,
                'type' => optional($leaveType)->type, // paid, unpaid or special
                'allowance' => $yearly,
                'earning_rate' => $monthly ? round($yearly / 12, 2) : null, // days per month
                'earned' => $earned,
                'taken' => $taken,
                'pending' => $pending,
                'canceled' => round((float) ($canceled[$userLeave->leave_type_id] ?? 0), 2),
                'rejected' => round((float) ($rejected[$userLeave->leave_type_id] ?? 0), 2),
                'available' => round($earned - $takenOrPending, 2),
                'start_date' => $this->date($userLeave->start_date),
                'end_date' => $this->date($userLeave->end_date),
            ];
        })->values();

        return response()->json([
            'status' => true,
            'data' => [
                'employee_id' => $employee->id,
                'leave_year' => ['start_date' => $this->date($yearStart), 'end_date' => $this->date($yearEnd)],
                'types' => $types,
            ],
        ]);
    }

    /**
     * POST /leave/apply (multipart when there are attachments).
     *   leave_type_id, note, leave_duration (single_day | first_half | last_half | multi_day | hours),
     *   date (one day), or start_date + end_date (multi_day), start_time + end_time (hours, HH:mm local),
     *   attachments[] (optional), employee_id (optional: another employee needs "assign_leaves").
     */
    public function apply(Request $request): JsonResponse
    {
        $request->validate([
            'employee_id' => 'nullable|integer|exists:users,id',
            'leave_type_id' => 'required|integer|exists:leave_types,id',
            'leave_duration' => 'required|in:' . implode(',', Leave::$duration_types),
            'note' => 'required|string|max:1000',
            'date' => 'required_unless:leave_duration,multi_day|nullable|date_format:Y-m-d',
            'start_date' => 'required_if:leave_duration,multi_day|nullable|date_format:Y-m-d',
            'end_date' => 'required_if:leave_duration,multi_day|nullable|date_format:Y-m-d|after:start_date',
            'start_time' => 'required_if:leave_duration,hours|nullable|date_format:H:i',
            'end_time' => 'required_if:leave_duration,hours|nullable|date_format:H:i',
        ]);

        $me = auth()->user();
        $employeeId = (int) ($request->input('employee_id') ?: $me->id);
        if ($employeeId !== (int) $me->id && !$me->can('assign_leaves')) {
            return $this->fail(403, 'You can only apply leave for yourself.');
        }

        // The web form sends hours as UTC date-times.
        $extra = ['employee_id' => $employeeId];
        if ($request->input('leave_duration') === 'hours') {
            $zone = EmployeeAppTime::zone();
            foreach (['start_time', 'end_time'] as $field) {
                $extra[$field] = Carbon::createFromFormat('Y-m-d H:i', $request->input('date') . ' ' . $request->input($field), $zone)
                    ->utc()->format('Y-m-d H:i:s');
            }
        }
        $request->merge($extra);

        return $this->run(function () use ($employeeId) {
            resolve(LeaveAssignController::class)->store();

            $leave = Leave::query()->where('user_id', $employeeId)->with(['status', 'type', 'attachments'])->latest('id')->first();

            return response()->json([
                'status' => true,
                'message' => optional(optional($leave)->status)->name === 'status_approved'
                    ? 'Leave applied and approved.'
                    : 'Leave applied. It is waiting for approval.',
                'data' => $leave ? $this->leave($leave) : null,
            ], 201);
        });
    }

    /** GET /leave/history?status=pending|approved|rejected|canceled&year=2026&per_page=20 */
    public function history(Request $request): JsonResponse
    {
        $employee = $this->employee($request, 'view_all_leaves');
        if ($employee instanceof JsonResponse) {
            return $employee;
        }

        $query = Leave::query()
            ->where('user_id', $employee->id)
            ->with(['status', 'type', 'attachments', 'assignedBy:id,first_name,last_name'])
            ->latest('start_at');

        $this->filterStatus($query, $request->get('status'));
        if ($year = (int) $request->get('year')) {
            $query->whereYear('start_at', $year);
        }

        $page = $query->paginate(min(50, max(1, (int) $request->get('per_page', 20))));

        return response()->json([
            'status' => true,
            'data' => collect($page->items())->map(fn (Leave $l) => $this->leave($l))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** POST /leave/{id}/cancel : the employee cancels their own pending leave. */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $leave = Leave::query()->where('user_id', auth()->id())->find($id);
        if (!$leave) {
            return $this->fail(404, 'Leave not found.');
        }

        return $this->changeStatus($request, $leave, 'canceled');
    }

    /** GET /leave/requests : pending leaves of other employees, for approvers. */
    public function requests(Request $request): JsonResponse
    {
        $me = auth()->user();
        if (!$me->can('manage_approve_leave') && !$me->can('manage_reject_leave') && !$me->isAppAdmin()) {
            return $this->fail(403, 'You are not allowed to review leave requests.');
        }

        $query = Leave::query()
            ->where('user_id', '!=', $me->id)
            ->with(['status', 'type', 'attachments', 'user:id,first_name,last_name', 'assignedBy:id,first_name,last_name'])
            ->oldest('start_at');
        $this->filterStatus($query, $request->get('status', 'pending'));

        if ($request->get('access_behavior') === 'own_departments' && !$me->isAppAdmin()) {
            $query->whereIn('user_id', resolve(DepartmentRepository::class)->getDepartmentUsers($me->id));
        }

        $page = $query->paginate(min(50, max(1, (int) $request->get('per_page', 20))));

        return response()->json([
            'status' => true,
            'data' => collect($page->items())->map(fn (Leave $l) => $this->leave($l) + [
                'employee' => ['id' => $l->user_id, 'name' => trim(optional($l->user)->first_name . ' ' . optional($l->user)->last_name)],
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** POST /leave/{id}/status : approvers approve, reject or cancel. Body: status (approved|rejected|canceled), note. */
    public function review(Request $request, int $id): JsonResponse
    {
        $request->validate(['status' => 'required|in:approved,rejected,canceled', 'note' => 'nullable|string|max:1000']);

        $leave = Leave::query()->find($id);
        if (!$leave) {
            return $this->fail(404, 'Leave not found.');
        }
        $me = auth()->user();
        $permission = $request->input('status') === 'rejected' ? 'manage_reject_leave' : 'manage_approve_leave';
        if ((int) $leave->user_id !== (int) $me->id && !$me->can($permission) && !$me->isAppAdmin()) {
            return $this->fail(403, 'You are not allowed to change this leave.');
        }

        return $this->changeStatus($request, $leave, $request->input('status'));
    }

    private function changeStatus(Request $request, Leave $leave, string $status): JsonResponse
    {
        $request->merge(['status_name' => $status]);

        return $this->run(function () use ($leave) {
            resolve(LeaveStatusController::class)->update($leave);

            return response()->json([
                'status' => true,
                'message' => 'Leave ' . self::STATUS_NAMES['status_' . request('status_name')] . '.',
                'data' => $this->leave($leave->fresh(['status', 'type', 'attachments'])),
            ]);
        });
    }

    /** The signed-in employee, or employee_id when the user has $permission. */
    private function employee(Request $request, string $permission)
    {
        $me = auth()->user();
        $id = (int) ($request->get('employee_id') ?: $me->id);
        if ($id === (int) $me->id) {
            return $me;
        }
        if (!$me->can($permission) && !$me->isAppAdmin()) {
            return $this->fail(403, 'You can only see your own leave.');
        }

        return User::query()->find($id) ?? $this->fail(404, 'Employee not found.');
    }

    /** leave_type_id => days of leave with this status (canceled, rejected) in the leave year */
    private function daysWithStatus(User $employee, array $ranges, string $status): array
    {
        $canceledId = \App\Models\Core\Status::query()->where('type', 'leave')->where('name', $status)->value('id');
        $leaves = Leave::query()
            ->where('user_id', $employee->id)
            ->where('status_id', $canceledId)
            ->whereBetween(\Illuminate\Support\Facades\DB::raw('DATE(start_at)'), $ranges)
            ->with(['user:id', 'user.departments:id', 'user.departments.holidays'])
            ->get(['id', 'user_id', 'leave_type_id', 'status_id', 'start_at', 'end_at', 'duration_type']);

        $service = resolve(\App\Services\Tenant\Leave\LeaveService::class);

        return $leaves->groupBy('leave_type_id')
            ->map(fn ($group) => $service->getTakenLeaveAmount($group, $ranges))
            ->all();
    }

    private function filterStatus($query, ?string $status): void
    {
        $name = array_search($status, self::STATUS_NAMES, true);
        if ($name) {
            $query->whereHas('status', fn ($q) => $q->where('name', $name));
        }
    }

    private function leave(Leave $leave): array
    {
        $statusName = optional($leave->status)->name;
        $hours = $leave->duration_type === 'hours';

        return [
            'id' => $leave->id,
            'leave_type' => ['id' => (int) $leave->leave_type_id, 'name' => optional($leave->type)->name],
            'duration' => $leave->duration_type,
            'start_date' => $this->date($leave->start_at),
            'end_date' => $this->date($leave->end_at),
            'start_time' => $hours ? optional(EmployeeAppTime::stamp($leave->start_at))['time'] : null,
            'end_time' => $hours ? optional(EmployeeAppTime::stamp($leave->end_at))['time'] : null,
            'status' => self::STATUS_NAMES[$statusName] ?? $statusName,
            'applied_on' => optional($leave->created_at)->toIso8601String(),
            'applied_by' => $leave->assigned_by
                ? trim(optional($leave->assignedBy)->first_name . ' ' . optional($leave->assignedBy)->last_name)
                : null,
            'attachments' => $leave->relationLoaded('attachments')
                ? $leave->attachments->map(fn ($f) => ['id' => $f->id, 'url' => $f->full_url ?? $f->path ?? null])->values()
                : [],
        ];
    }

    private function date($value): ?string
    {
        return $value ? Carbon::parse($value)->toDateString() : null;
    }

    private function run(callable $work): JsonResponse
    {
        try {
            return $work();
        } catch (ValidationException $e) {
            return response()->json(['status' => false, 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (GeneralException $e) {
            return $this->fail(422, $e->getMessage());
        }
    }

    private function fail(int $code, string $message): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $code);
    }
}
