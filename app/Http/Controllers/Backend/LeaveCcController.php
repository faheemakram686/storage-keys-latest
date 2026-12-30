<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Core\Auth\User;
use App\Models\Tenant\Employee\Department;
use App\Support\LeaveCc;
use Illuminate\Http\Request;

/**
 * Admin → Settings → Leave CC: for each department, the people copied on
 * its employees' leave requests and decisions. The approver is the
 * department's manager, set in HR → Departments.
 */
class LeaveCcController extends Controller
{
    public function index()
    {
        $departments = Department::query()
            ->with(['manager:id,first_name,last_name', 'parentDepartment:id,name,manager_id', 'parentDepartment.manager:id,first_name,last_name'])
            ->orderBy('name')
            ->get();

        $employees = User::query()
            ->select(['id', 'first_name', 'last_name', 'email'])
            ->where('status_id', 1)
            ->where('is_in_employee', 1)
            ->orderBy('first_name')
            ->get();

        return view('backend.leave-cc.index', [
            'departments' => $departments,
            'employees' => $employees,
            'cc' => LeaveCc::all(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'cc' => 'nullable|array',
            'cc.*' => 'nullable|array',
            'cc.*.*' => 'integer|exists:users,id',
        ]);

        $departmentIds = Department::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $map = [];
        foreach ($data['cc'] ?? [] as $departmentId => $userIds) {
            if (in_array((int) $departmentId, $departmentIds, true)) {
                $map[(int) $departmentId] = $userIds ?? [];
            }
        }

        LeaveCc::save($map);

        return redirect()->route('leave-cc.index')->with('success', 'Leave CC saved.');
    }
}
