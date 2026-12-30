<?php

namespace App\Http\Controllers\Tenant\Employee;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Tenant\Payroll\PayslipController;
use App\Models\Core\Auth\User;
use App\Models\Tenant\Attendance\Attendance;
use App\Models\Tenant\Attendance\AttendanceDetails;
use App\Models\Tenant\Holiday\Holiday;
use App\Models\Tenant\Leave\Leave;
use App\Models\Tenant\Payroll\Payslip;
use App\Repositories\Core\Status\StatusRepository;
use App\Repositories\Tenant\Employee\DepartmentRepository;
use App\Services\Tenant\Attendance\AttendanceSummaryService;
use App\Services\Tenant\Payroll\PayslipService;
use App\Support\EmployeeAppTime;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Employee app screens built on data the HR module already keeps:
 * the attendance calendar (day by day, with every swipe), who is in
 * today, the holiday calendar and the employee's payslips.
 *
 * Dates and times are in the employee's local time (EmployeeAppTime::zone).
 */
class EmployeeAppHrInfoController extends Controller
{
    /**
     * GET /attendance/calendar?month=2026-12
     * One row per day: present / absent / leave / holiday / weekly_off /
     * upcoming / not_in_yet / not_joined, with late, worked time and swipes.
     */
    public function calendar(Request $request): JsonResponse
    {
        $request->validate(['month' => 'nullable|date_format:Y-m']);

        $user = auth()->user();
        $zone = EmployeeAppTime::zone();
        $today = Carbon::now($zone)->startOfDay();
        $month = $request->get('month')
            ? Carbon::createFromFormat('Y-m-d', $request->get('month') . '-01', $zone)->startOfDay()
            : $today->copy()->startOfMonth();
        $first = $month->copy()->startOfMonth();
        $last = $month->copy()->endOfMonth()->startOfDay();

        $approved = resolve(StatusRepository::class)->attendanceApprove();

        // Every approved swipe whose punch-in falls in the month (local time).
        $swipes = AttendanceDetails::query()
            ->whereHas('attendance', fn ($q) => $q->where('user_id', $user->id))
            ->with('attendance:id,behavior')
            ->where('status_id', $approved)
            ->whereBetween('in_time', [$first->copy()->utc(), $last->copy()->endOfDay()->utc()])
            ->orderBy('in_time')
            ->get(['id', 'attendance_id', 'in_time', 'out_time', 'out_ip_data'])
            ->groupBy(fn (AttendanceDetails $d) => Carbon::parse($d->in_time, 'UTC')->timezone($zone)->toDateString());

        $leaves = $this->approvedLeaves($user, $first, $last, $zone);
        $holidays = $this->holidayDates($user, $first, $last);

        $summary = resolve(AttendanceSummaryService::class)
            ->setModel($user)
            ->setRanges([$first->toDateString(), $last->toDateString()]);
        $joined = optional($user->profile)->joining_date ? Carbon::parse($user->profile->joining_date, $zone)->startOfDay() : null;

        $days = [];
        $totals = ['present' => 0, 'absent' => 0, 'late' => 0, 'leave' => 0, 'holiday' => 0, 'weekly_off' => 0, 'worked_seconds' => 0];

        for ($day = $first->copy(); $day->lte($last); $day->addDay()) {
            $date = $day->toDateString();
            $shift = $this->shiftFor($summary, $day);
            $daySwipes = $swipes->get($date, collect());

            $worked = $daySwipes->sum(fn ($d) => $d->out_time
                ? Carbon::parse($d->out_time, 'UTC')->diffInSeconds(Carbon::parse($d->in_time, 'UTC'))
                : 0);
            $late = $daySwipes->contains(fn ($d) => optional($d->attendance)->behavior === 'late');
            $leave = $leaves->get($date);
            $holiday = $holidays->get($date);

            if ($daySwipes->isNotEmpty()) {
                $status = 'present';
            } elseif ($leave) {
                $status = 'leave';
            } elseif ($holiday) {
                $status = 'holiday';
            } elseif ($shift && $shift->is_weekend) {
                $status = 'weekly_off';
            } elseif ($joined && $day->lt($joined)) {
                $status = 'not_joined';
            } elseif ($day->gt($today)) {
                $status = 'upcoming';
            } elseif ($day->eq($today)) {
                $status = 'not_in_yet';
            } else {
                $status = 'absent';
            }

            if (isset($totals[$status])) {
                $totals[$status]++;
            }
            if ($late) {
                $totals['late']++;
            }
            $totals['worked_seconds'] += $worked;

            $first_in = $daySwipes->first();
            $last_out = $daySwipes->filter(fn ($d) => $d->out_time)->sortBy('out_time')->last();

            $days[] = [
                'date' => $date,
                'weekday' => strtolower($day->format('D')),
                'status' => $status,
                'late' => $late,
                'first_in' => $first_in ? EmployeeAppTime::stamp($first_in->in_time) : null,
                'last_out' => $last_out ? EmployeeAppTime::stamp($last_out->out_time) : null,
                'worked_seconds' => $worked,
                'worked' => $this->hm($worked),
                'shift' => $shift && !$shift->is_weekend && $shift->start_at
                    ? ['start' => $this->shiftTime($date, $shift->start_at, $zone), 'end' => $this->shiftTime($date, $shift->end_at, $zone)]
                    : null,
                'holiday' => $holiday,
                'leave' => $leave,
                'swipes' => $daySwipes->map(fn ($d) => [
                    'id' => $d->id,
                    'in' => EmployeeAppTime::stamp($d->in_time),
                    'out' => EmployeeAppTime::stamp($d->out_time),
                ] + \App\Support\WorkLocation::autoInfo($d))->values(),
            ];
        }

        $totals['worked'] = $this->hm($totals['worked_seconds']);

        return response()->json([
            'status' => true,
            'data' => [
                'month' => $first->format('Y-m'),
                'timezone' => $zone,
                'summary' => $totals,
                'days' => $days,
            ],
        ]);
    }

    /**
     * GET /attendance/who-is-in
     * Today's team: who is in, who has left, who is on leave, who is not in yet.
     * Admins and "view all attendance" see everyone; managers their departments;
     * other employees their own department.
     */
    public function whoIsIn(): JsonResponse
    {
        $me = auth()->user();
        $zone = EmployeeAppTime::zone();
        $today = Carbon::now($zone)->startOfDay();
        $ids = $this->teamIds($me);

        $users = User::query()
            ->select(['id', 'first_name', 'last_name'])
            ->where('status_id', 1)
            ->where('is_in_employee', 1)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->with(['department:id,name', 'profilePicture'])
            ->orderBy('first_name')
            ->limit(1000)
            ->get();

        $approved = resolve(StatusRepository::class)->attendanceApprove();
        $swipes = AttendanceDetails::query()
            ->join('attendances', 'attendances.id', '=', 'attendance_details.attendance_id')
            ->whereIn('attendances.user_id', $users->pluck('id'))
            ->where('attendance_details.status_id', $approved)
            ->where(function ($q) use ($today) {
                $q->whereBetween('attendance_details.in_time', [$today->copy()->utc(), $today->copy()->endOfDay()->utc()])
                    ->orWhereNull('attendance_details.out_time');
            })
            ->orderBy('attendance_details.in_time')
            ->get(['attendances.user_id', 'attendance_details.in_time', 'attendance_details.out_time'])
            ->groupBy('user_id');

        $onLeave = $this->approvedLeaveUsers($users->pluck('id'), $today, $zone);

        $groups = ['in' => [], 'left' => [], 'on_leave' => [], 'not_in' => []];
        foreach ($users as $u) {
            $row = [
                'id' => $u->id,
                'name' => trim($u->first_name . ' ' . $u->last_name),
                'department' => optional($u->department)->name,
                'photo' => optional($u->profilePicture)->full_url,
                'punch_in' => null,
                'punch_out' => null,
            ];
            $mine = $swipes->get($u->id, collect());
            if ($mine->isNotEmpty()) {
                $row['punch_in'] = EmployeeAppTime::stamp($mine->first()->in_time);
                $open = $mine->first(fn ($d) => !$d->out_time);
                if ($open) {
                    $groups['in'][] = $row;
                } else {
                    $row['punch_out'] = EmployeeAppTime::stamp($mine->sortBy('out_time')->last()->out_time);
                    $groups['left'][] = $row;
                }
            } elseif ($onLeave->has($u->id)) {
                $groups['on_leave'][] = $row + ['leave' => $onLeave->get($u->id)];
            } else {
                $groups['not_in'][] = $row;
            }
        }

        return response()->json([
            'status' => true,
            'data' => [
                'date' => $today->toDateString(),
                'counts' => array_map('count', $groups),
                'total' => $users->count(),
            ] + $groups,
        ]);
    }

    /** GET /holidays?year=2026 : company holidays plus the employee's department holidays. */
    public function holidays(Request $request): JsonResponse
    {
        $request->validate(['year' => 'nullable|integer|min:2000|max:2100']);
        $zone = EmployeeAppTime::zone();
        $year = (int) ($request->get('year') ?: Carbon::now($zone)->year);
        $today = Carbon::now($zone)->toDateString();

        $list = $this->holidayModels(auth()->user(), "{$year}-01-01", "{$year}-12-31")
            ->sortBy('start_date')
            ->map(function (Holiday $h) use ($today) {
                $start = Carbon::parse($h->start_date)->toDateString();
                $end = Carbon::parse($h->end_date ?: $h->start_date)->toDateString();

                return [
                    'id' => $h->id,
                    'name' => $h->name,
                    'description' => $h->description,
                    'start_date' => $start,
                    'end_date' => $end,
                    'days' => Carbon::parse($start)->diffInDays(Carbon::parse($end)) + 1,
                    'weekday' => strtolower(Carbon::parse($start)->format('D')),
                    'past' => $end < $today,
                ];
            })->values();

        return response()->json([
            'status' => true,
            'data' => [
                'year' => $year,
                'next' => $list->first(fn ($h) => !$h['past']),
                'holidays' => $list,
            ],
        ]);
    }

    /** GET /payslips?year=2026 : the employee's generated and sent payslips, newest first. */
    public function payslips(Request $request): JsonResponse
    {
        $request->validate(['year' => 'nullable|integer|min:2000|max:2100']);

        $statusIds = \App\Models\Core\Status::query()
            ->where('type', 'payslip')
            ->whereIn('name', ['status_generated', 'status_sent'])
            ->pluck('id');

        $service = resolve(PayslipService::class);
        $payslips = Payslip::query()
            ->where('user_id', auth()->id())
            ->whereIn('status_id', $statusIds)
            ->when($request->get('year'), fn ($q, $y) => $q->whereYear('end_date', $y))
            ->with(['status', 'beneficiaries.beneficiary', 'payrun.beneficiaries.beneficiary'])
            ->latest('end_date')
            ->limit(120)
            ->get();

        $rows = $payslips->map(function (Payslip $p) use ($service) {
            $beneficiaries = count($p->beneficiaries) ? $p->beneficiaries
                : ($p->without_beneficiary ? collect() : optional($p->payrun)->beneficiaries ?? collect());
            $basic = (float) $p->basic_salary;
            $allowance = (float) $service->getTotalBeneficiary($beneficiaries, $basic, 'allowance');
            $deduction = (float) $service->getTotalBeneficiary($beneficiaries, $basic, 'deduction');

            return [
                'id' => $p->id,
                'period' => $p->period,
                'start_date' => Carbon::parse($p->start_date)->toDateString(),
                'end_date' => Carbon::parse($p->end_date)->toDateString(),
                'month' => Carbon::parse($p->end_date)->format('Y-m'),
                'basic_salary' => round($basic, 2),
                'allowances' => round($allowance, 2),
                'deductions' => round($deduction, 2),
                'net_salary' => round((float) $p->net_salary, 2),
                'status' => str_replace('status_', '', (string) optional($p->status)->name),
                'items' => collect($beneficiaries)->map(fn ($b) => [
                    'name' => optional($b->beneficiary)->name,
                    'type' => optional($b->beneficiary)->type,
                    'amount' => round($b->is_percentage ? $basic / 100 * $b->amount : (float) $b->amount, 2),
                ])->values(),
                'pdf_url' => url("/api/payslips/{$p->id}/pdf"),
            ];
        });

        $byYear = $rows->groupBy(fn ($r) => substr($r['end_date'], 0, 4))->map(fn ($g, $y) => [
            'year' => (int) $y,
            'payslips' => $g->count(),
            'net_salary' => round($g->sum('net_salary'), 2),
            'allowances' => round($g->sum('allowances'), 2),
            'deductions' => round($g->sum('deductions'), 2),
        ])->values();

        return response()->json([
            'status' => true,
            'data' => [
                'payslips' => $rows->values(),
                'year_to_date' => $byYear,
            ],
        ]);
    }

    /** GET /payslips/{id}/pdf : the payslip PDF, the same one as on the web. Add ?download=1 to download. */
    public function payslipPdf(int $id)
    {
        $payslip = Payslip::query()->where('user_id', auth()->id())->find($id);
        if (!$payslip) {
            return response()->json(['status' => false, 'message' => 'Payslip not found.'], 404);
        }

        return resolve(PayslipController::class)->showPdf($payslip);
    }

    // ---------------------------------------------------------------------

    /** @return int[]|null null means everyone */
    private function teamIds(User $me): ?array
    {
        if ($me->isAppAdmin() || $me->can('view_all_attendance')) {
            return null;
        }

        $ids = [$me->id];
        try {
            $ids = array_merge($ids, resolve(DepartmentRepository::class)->getDepartmentUsers($me->id));
        } catch (\Throwable $e) {
            // not a manager
        }

        $departmentId = $me->departments()->wherePivotNull('end_date')->value('departments.id');
        if ($departmentId) {
            $ids = array_merge($ids, \Illuminate\Support\Facades\DB::table('department_user')
                ->where('department_id', $departmentId)
                ->whereNull('end_date')
                ->pluck('user_id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function shiftFor(AttendanceSummaryService $summary, Carbon $day)
    {
        try {
            return $summary->getWorkingShiftFromDate(\Illuminate\Support\Carbon::parse($day->toDateString()));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Shift times are kept in UTC like the punches. */
    private function shiftTime(string $date, $time, string $zone): ?string
    {
        if (!$time) {
            return null;
        }

        return Carbon::parse($date . ' ' . Carbon::parse($time)->format('H:i:s'), 'UTC')->timezone($zone)->format('H:i');
    }

    private function holidayModels(User $user, string $from, string $to): Collection
    {
        $departmentIds = $user->departments()->pluck('departments.id')->all();

        return Holiday::query()
            ->where(function ($q) use ($from, $to) {
                $q->whereDate('start_date', '<=', $to)
                    ->where(fn ($e) => $e->whereDate('end_date', '>=', $from)
                        ->orWhere(fn ($n) => $n->whereNull('end_date')->whereDate('start_date', '>=', $from)));
            })
            ->where(function ($q) use ($departmentIds) {
                $q->whereDoesntHave('departments');
                if ($departmentIds) {
                    $q->orWhereHas('departments', fn ($d) => $d->whereIn('departments.id', $departmentIds));
                }
            })
            ->get();
    }

    /** date => holiday name */
    private function holidayDates(User $user, Carbon $first, Carbon $last): Collection
    {
        $dates = collect();
        foreach ($this->holidayModels($user, $first->toDateString(), $last->toDateString()) as $h) {
            $end = Carbon::parse($h->end_date ?: $h->start_date)->startOfDay();
            for ($d = Carbon::parse($h->start_date)->startOfDay(); $d->lte($end); $d->addDay()) {
                $dates[$d->toDateString()] = $h->name;
            }
        }

        return $dates;
    }

    /** date => {type, duration} for the user's approved leaves in the range */
    private function approvedLeaves(User $user, Carbon $first, Carbon $last, string $zone): Collection
    {
        $out = collect();
        $this->leaveQuery([$user->id], $first, $last)->get()->each(function (Leave $l) use ($out, $zone, $first, $last) {
            $start = Carbon::parse($l->start_at, 'UTC')->timezone($zone)->startOfDay()->max($first);
            $end = Carbon::parse($l->end_at, 'UTC')->timezone($zone)->startOfDay()->min($last);
            for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
                $out[$d->toDateString()] = ['type' => optional($l->type)->name, 'duration' => $l->duration_type];
            }
        });

        return $out;
    }

    /** user_id => {type, duration} for approved leave today */
    private function approvedLeaveUsers($userIds, Carbon $today, string $zone): Collection
    {
        return $this->leaveQuery($userIds, $today, $today)->get()
            ->mapWithKeys(fn (Leave $l) => [$l->user_id => ['type' => optional($l->type)->name, 'duration' => $l->duration_type]]);
    }

    private function leaveQuery($userIds, Carbon $first, Carbon $last)
    {
        return Leave::query()
            ->whereIn('user_id', $userIds)
            ->where('status_id', resolve(StatusRepository::class)->leaveApproved())
            ->where('start_at', '<=', $last->copy()->endOfDay()->utc())
            ->where('end_at', '>=', $first->copy()->utc())
            ->with('type:id,name');
    }

    private function hm(int $seconds): string
    {
        return sprintf('%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }
}
