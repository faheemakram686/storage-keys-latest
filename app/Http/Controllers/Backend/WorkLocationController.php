<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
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
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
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
        ]);

        $sites = collect($request->input('sites', []))
            ->reject(fn ($site) => !empty($site['remove']) || trim((string) ($site['name'] ?? '')) === '')
            ->map(fn ($site) => $site + ['enabled' => false])
            ->values()
            ->all();

        WorkLocation::save($sites);

        return redirect()->route('work-locations.index')->with('success', 'Work locations saved.');
    }
}
