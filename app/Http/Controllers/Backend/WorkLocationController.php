<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Core\Auth\User;
use App\Models\Tenant\Employee\Department;
use App\Support\WorkLocation;
use Illuminate\Http\Request;

/**
 * Admin → Settings → Work locations: the sites used by the employee app's
 * automatic punch-out when an employee leaves the work location.
 */
class WorkLocationController extends Controller
{
    public function index()
    {
        return view('backend.work-locations.index', [
            'sites' => WorkLocation::all(),
            'maxOpen' => \App\Support\AutoPunchOut::maxOpen(),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'employees' => User::query()->where('status_id', 1)->where('is_in_employee', 1)
                ->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name']),
            'remoteUserIds' => WorkLocation::remoteUserIds(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'sites' => 'nullable|array|max:50',
            'sites.*.name' => 'nullable|string|max:100',
            'sites.*.latitude' => 'nullable|required_with:sites.*.name|numeric|between:-90,90',
            'sites.*.longitude' => 'nullable|required_with:sites.*.name|numeric|between:-180,180',
            'sites.*.radius_m' => 'nullable|integer|min:50|max:5000',
            'sites.*.grace_minutes' => 'nullable|integer|min:0|max:120',
            'sites.*.department_ids' => 'nullable|array',
            'sites.*.department_ids.*' => 'integer|exists:departments,id',
            'max_open_hours' => 'nullable|integer|min:4|max:72',
            'work_from_home_user_ids' => 'nullable|array',
            'work_from_home_user_ids.*' => 'integer|exists:users,id',
        ]);

        WorkLocation::saveRemoteUserIds($request->input('work_from_home_user_ids', []));

        \App\Support\AutoPunchOut::saveMaxOpen(
            $request->boolean('max_open_enabled'),
            (int) $request->input('max_open_hours', \App\Support\AutoPunchOut::DEFAULT_MAX_OPEN_HOURS)
        );

        $sites = collect($request->input('sites', []))
            ->reject(fn ($site) => !empty($site['remove']) || trim((string) ($site['name'] ?? '')) === '')
            ->map(fn ($site) => $site + ['enabled' => false, 'punch_in_inside_only' => false])
            ->values()
            ->all();

        WorkLocation::save($sites);

        return redirect()->route('work-locations.index')->with('success', 'Work locations saved.');
    }
}
