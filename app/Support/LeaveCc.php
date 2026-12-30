<?php

namespace App\Support;

use App\Models\Core\Auth\User;
use App\Models\Core\Setting\Setting;
use App\Models\Tenant\Employee\Department;
use App\Models\Tenant\Leave\Leave;

/**
 * People copied (CC) on leave requests, per department.
 *
 * When someone in a department applies for leave, or their leave is
 * approved, rejected or canceled, the department's CC people get the same
 * notification as the approver. The applicant is never copied on their own
 * leave, so one list can hold two colleagues who copy each other.
 *
 * Kept as one setting: context "leave", name "cc_departments",
 * value {"<department id>": [user ids]}.
 */
class LeaveCc
{
    private const NAME = 'cc_departments';
    private const CONTEXT = 'leave';

    /** @return array<int, int[]> department id => user ids */
    public static function all(): array
    {
        $value = Setting::query()
            ->where('context', self::CONTEXT)
            ->where('name', self::NAME)
            ->whereNull('settingable_type')
            ->value('value');

        $map = json_decode((string) $value, true);
        if (!is_array($map)) {
            return [];
        }

        $clean = [];
        foreach ($map as $departmentId => $userIds) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $userIds))));
            if ((int) $departmentId > 0 && $ids) {
                $clean[(int) $departmentId] = $ids;
            }
        }

        return $clean;
    }

    /** @param array<int, int[]> $map department id => user ids */
    public static function save(array $map): void
    {
        $clean = [];
        foreach ($map as $departmentId => $userIds) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $userIds))));
            if ((int) $departmentId > 0 && $ids) {
                $clean[(string) (int) $departmentId] = $ids;
            }
        }

        $setting = Setting::query()
            ->where('context', self::CONTEXT)
            ->where('name', self::NAME)
            ->whereNull('settingable_type')
            ->first() ?? new Setting(['name' => self::NAME, 'context' => self::CONTEXT]);

        $setting->value = json_encode((object) $clean);
        $setting->save();
    }

    /** User ids to copy on this employee's leave, without the employee. */
    public static function forEmployee($userId): array
    {
        $departmentId = \Illuminate\Support\Facades\DB::table('department_user')
            ->where('user_id', $userId)
            ->whereNull('end_date')
            ->value('department_id');

        $ids = self::all()[(int) $departmentId] ?? [];

        return array_values(array_filter($ids, fn ($id) => (int) $id !== (int) $userId));
    }

    /** Send the leave event's notification to the CC people of the leave's employee. */
    public static function notify(string $event, Leave $leave, $model): void
    {
        $ids = self::forEmployee($leave->user_id);
        if (!$ids) {
            return;
        }

        try {
            notify()
                ->on($event)
                ->with($leave, $model)
                ->audiences($ids)
                ->send(\App\Notifications\Tenant\LeaveNotification::class);
        } catch (\Throwable $e) {
            // A copy that fails must never stop the leave itself.
            report($e);
        }
    }

    /**
     * The person who approves this employee's own leave: their department's
     * manager, or the parent department's manager when they manage their own
     * department. Null when there is nobody else.
     */
    public static function approverFor(User $employee): ?int
    {
        $departmentId = \Illuminate\Support\Facades\DB::table('department_user')
            ->where('user_id', $employee->id)
            ->whereNull('end_date')
            ->value('department_id');
        $department = $departmentId ? Department::query()->with('parentDepartment')->find($departmentId) : null;
        if (!$department) {
            return null;
        }

        $managerId = (int) $department->manager_id;
        if ($managerId && $managerId !== (int) $employee->id) {
            return $managerId;
        }

        $parentManager = (int) optional($department->parentDepartment)->manager_id;

        return $parentManager && $parentManager !== (int) $employee->id ? $parentManager : null;
    }
}
