@extends('backend.layouts.app')
@section('title', '| Work locations')
@section('content')
@php
    // One empty row to add a new site.
    $rows = array_merge($sites, [['id' => 0, 'name' => '', 'latitude' => '', 'longitude' => '', 'radius_m' => \App\Support\WorkLocation::DEFAULT_RADIUS_M, 'grace_minutes' => \App\Support\WorkLocation::DEFAULT_GRACE_MINUTES, 'enabled' => true, 'punch_in_inside_only' => false, 'department_ids' => []]]);
@endphp
<div class="components-preview wide-lg mx-auto">
    <div class="nk-block nk-block-lg">
        <div class="nk-block-head">
            <h3 class="nk-block-title page-title">Work locations</h3>
            <div class="nk-block-des text-soft">
                <p>While an employee is punched in, the employee app reports the phone’s position. When the employee has been outside their site’s radius for the grace time, they are punched out automatically, at the time of the first reading outside. The punch-out is marked “Auto punched out” in Attendance.</p>
                <p>With “Punch in only inside” on, the employees of that site can punch in only within its radius, in the app and on the web page. Employees on the work-from-home list below can punch in from anywhere.</p>
                <p class="mb-0">A site applies to the departments chosen for it. A site with no departments applies to everyone else. To find a site’s latitude and longitude, right-click the place in Google Maps and click the numbers.</p>
            </div>
        </div>

        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if($errors->any())
            <div class="alert alert-danger">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('work-locations.store') }}">
            @csrf
            @foreach($rows as $i => $site)
                <div class="card card-preview mb-3">
                    <div class="card-inner">
                        <h6 class="title mb-3">{{ $site['name'] !== '' ? $site['name'] : 'Add a site' }}</h6>
                        <input type="hidden" name="sites[{{ $i }}][id]" value="{{ $site['id'] }}">
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label">Name</label>
                                <input type="text" name="sites[{{ $i }}][name]" value="{{ old("sites.$i.name", $site['name']) }}" class="form-control" placeholder="Head Office" maxlength="100">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Latitude</label>
                                <input type="text" name="sites[{{ $i }}][latitude]" value="{{ old("sites.$i.latitude", $site['latitude']) }}" class="form-control" placeholder="25.2048">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Longitude</label>
                                <input type="text" name="sites[{{ $i }}][longitude]" value="{{ old("sites.$i.longitude", $site['longitude']) }}" class="form-control" placeholder="55.2708">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Radius (metres)</label>
                                <input type="number" min="50" max="5000" name="sites[{{ $i }}][radius_m]" value="{{ old("sites.$i.radius_m", $site['radius_m']) }}" class="form-control">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Grace (minutes)</label>
                                <input type="number" min="0" max="120" name="sites[{{ $i }}][grace_minutes]" value="{{ old("sites.$i.grace_minutes", $site['grace_minutes']) }}" class="form-control">
                            </div>
                            <div class="col-md-8">
                                <label class="form-label">Departments</label>
                                <select name="sites[{{ $i }}][department_ids][]" class="form-control form-select js-select2" multiple data-search="on" data-placeholder="Everyone else">
                                    @foreach($departments as $department)
                                        <option value="{{ $department->id }}" @selected(in_array((int) $department->id, $site['department_ids'], true))>{{ $department->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4 d-flex flex-wrap align-items-end" style="gap:8px 16px">
                                <div class="custom-control custom-switch">
                                    <input type="hidden" name="sites[{{ $i }}][enabled]" value="0">
                                    <input type="checkbox" class="custom-control-input" id="site-on-{{ $i }}" name="sites[{{ $i }}][enabled]" value="1" @checked($site['enabled'])>
                                    <label class="custom-control-label" for="site-on-{{ $i }}">Auto punch-out on</label>
                                </div>
                                <div class="custom-control custom-switch">
                                    <input type="hidden" name="sites[{{ $i }}][punch_in_inside_only]" value="0">
                                    <input type="checkbox" class="custom-control-input" id="site-inside-{{ $i }}" name="sites[{{ $i }}][punch_in_inside_only]" value="1" @checked($site['punch_in_inside_only'])>
                                    <label class="custom-control-label" for="site-inside-{{ $i }}">Punch in only inside</label>
                                </div>
                                @if($site['id'])
                                    <div class="custom-control custom-checkbox">
                                        <input type="checkbox" class="custom-control-input" id="site-remove-{{ $i }}" name="sites[{{ $i }}][remove]" value="1">
                                        <label class="custom-control-label" for="site-remove-{{ $i }}">Remove</label>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
            <div class="card card-preview mb-3">
                <div class="card-inner">
                    <h6 class="title mb-2">Work from home</h6>
                    <p class="text-soft small">These employees can punch in from anywhere, even when their site allows punching in only inside.</p>
                    <select name="work_from_home_user_ids[]" class="form-control form-select js-select2" multiple data-search="on" data-placeholder="No one">
                        @foreach($employees as $employee)
                            <option value="{{ $employee->id }}" @selected(in_array((int) $employee->id, $remoteUserIds, true))>{{ trim($employee->first_name . ' ' . $employee->last_name) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="card card-preview mb-3">
                <div class="card-inner">
                    <h6 class="title mb-2">Safety net: punches left open too long</h6>
                    <p class="text-soft small">Some phones never report (switched off, app force-stopped). When this is on, any punch still open after this many hours is closed at punch in + these hours, for everyone. There is no shift-end rule, so overtime is never cut short by a site. Every punch closed this way waits in <a href="{{ route('auto-punch-outs.index') }}">Auto punch-outs</a> for a manager to check the time.</p>
                    <div class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label">Maximum open hours</label>
                            <input type="number" min="4" max="72" name="max_open_hours" value="{{ old('max_open_hours', $maxOpen['hours']) }}" class="form-control">
                        </div>
                        <div class="col-md-9">
                            <div class="custom-control custom-switch">
                                <input type="checkbox" class="custom-control-input" id="max-open-on" name="max_open_enabled" value="1" @checked($maxOpen['enabled'])>
                                <label class="custom-control-label" for="max-open-on">Close punches open longer than this</label>
                            </div>
                            <div class="text-soft small mt-1">Turning this on also closes punches already open longer than this, at punch in + these hours. Check Auto punch-outs afterwards.</div>
                        </div>
                    </div>
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Save</button>
        </form>
    </div>
</div>
@endsection
