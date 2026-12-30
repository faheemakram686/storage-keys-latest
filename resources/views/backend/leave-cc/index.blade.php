@extends('backend.layouts.app')
@section('title', '| Leave CC')
@section('content')
@php
    $name = fn ($u) => $u ? trim($u->first_name . ' ' . $u->last_name) : null;
@endphp
<div class="components-preview wide-md mx-auto">
    <div class="nk-block nk-block-lg">
        <div class="nk-block-head">
            <h3 class="nk-block-title page-title">Leave CC</h3>
            <div class="nk-block-des text-soft">
                <p>Choose who is copied on each department’s leave. They get the same notification as the approver when an employee applies, and when the leave is approved, rejected or canceled. Nobody is copied on their own leave, so two colleagues can be on the same list.</p>
                <p class="mb-0">The approver is the department’s manager (HR → Departments). A manager’s own leave goes to the manager of the department above.</p>
            </div>
        </div>

        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if($errors->any())
            <div class="alert alert-danger">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('leave-cc.store') }}">
            @csrf
            <div class="card card-preview mb-4">
                <div class="card-inner">
                    <table class="table table-middle mb-0">
                        <thead>
                        <tr>
                            <th style="width:30%">Department</th>
                            <th style="width:25%">Approves leave</th>
                            <th>CC</th>
                        </tr>
                        </thead>
                        <tbody>
                        @forelse($departments as $department)
                            <tr>
                                <td>
                                    <div class="fw-bold">{{ $department->name }}</div>
                                    @if($department->parentDepartment)
                                        <div class="text-soft small">Under {{ $department->parentDepartment->name }}</div>
                                    @endif
                                </td>
                                <td>
                                    {{ $name($department->manager) ?? 'No manager set' }}
                                    @if($department->manager && $department->parentDepartment && $department->parentDepartment->manager)
                                        <div class="text-soft small">{{ $name($department->manager) }}’s own leave: {{ $name($department->parentDepartment->manager) }}</div>
                                    @endif
                                </td>
                                <td>
                                    <select name="cc[{{ $department->id }}][]" class="form-control form-select js-select2" multiple data-search="on" data-placeholder="Nobody">
                                        @foreach($employees as $employee)
                                            <option value="{{ $employee->id }}" @selected(in_array((int) $employee->id, $cc[(int) $department->id] ?? [], true))>{{ $name($employee) }} ({{ $employee->email }})</option>
                                        @endforeach
                                    </select>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-soft">No departments yet. Add them in HR → Departments.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Save</button>
        </form>
    </div>
</div>
@endsection
