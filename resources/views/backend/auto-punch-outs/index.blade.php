@extends('backend.layouts.app')
@section('title', '| Auto punch-outs')
@section('content')
@php
    $local = fn ($utc) => $utc ? \Carbon\Carbon::parse($utc, 'UTC')->timezone($zone)->format('D d M Y, H:i') : '-';
    $person = fn ($punch) => trim(optional(optional($punch->attendance)->user)->first_name . ' ' . optional(optional($punch->attendance)->user)->last_name) ?: '-';
    $info = fn ($punch) => json_decode((string) $punch->out_ip_data, true) ?: [];
@endphp
<div class="components-preview wide-lg mx-auto">
    <div class="nk-block nk-block-lg">
        <div class="nk-block-head">
            <h3 class="nk-block-title page-title">Auto punch-outs</h3>
            <div class="nk-block-des text-soft">
                <p class="mb-0">Punches the system closed by itself. Check each time; to correct one, open Attendance → Daily log for that day and edit the punch, then mark it reviewed here. Times are in {{ $zone }}.</p>
            </div>
        </div>

        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif

        <div class="card card-preview mb-4">
            <div class="card-inner">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="title mb-0">{{ $showReviewed ? 'All auto punch-outs' : 'Waiting for review' }} ({{ $closed->count() }})</h5>
                    <a href="{{ route('auto-punch-outs.index', $showReviewed ? [] : ['reviewed' => 1]) }}" class="btn btn-sm btn-outline-light">{{ $showReviewed ? 'Show only waiting' : 'Show reviewed too' }}</a>
                </div>
                <table class="table table-middle mb-0">
                    <thead><tr><th>Employee</th><th>Punch in</th><th>Auto punch out</th><th>Why</th><th></th></tr></thead>
                    <tbody>
                    @forelse($closed as $punch)
                        @php $data = $info($punch); @endphp
                        <tr>
                            <td>{{ $person($punch) }}</td>
                            <td>{{ $local($punch->in_time) }}</td>
                            <td>{{ $local($punch->out_time) }}</td>
                            <td>
                                @if(($data['reason'] ?? '') === 'max_open_hours')
                                    Open too long <div class="text-soft small">Time is a guess: please check</div>
                                @else
                                    Left {{ $data['work_location'] ?? 'work location' }}
                                    @isset($data['distance_m'])<div class="text-soft small">{{ $data['distance_m'] }} m away</div>@endisset
                                @endif
                            </td>
                            <td class="text-right">
                                @if($punch->auto_reviewed_at)
                                    <span class="text-soft small">Reviewed</span>
                                @else
                                    <form method="POST" action="{{ route('auto-punch-outs.review', $punch->id) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-primary">Mark reviewed</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-soft">Nothing to review.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card card-preview">
            <div class="card-inner">
                <h5 class="title mb-1">Still punched in after {{ $warningHours }} hours ({{ $open->count() }})</h5>
                <p class="text-soft small">A warning only: these are not closed{{ $maxOpen['enabled'] ? ' until they are open ' . $maxOpen['hours'] . ' hours' : '' }}. The employee probably forgot to punch out.</p>
                <table class="table table-middle mb-0">
                    <thead><tr><th>Employee</th><th>Punched in</th><th>Open for</th></tr></thead>
                    <tbody>
                    @forelse($open as $punch)
                        <tr>
                            <td>{{ $person($punch) }}</td>
                            <td>{{ $local($punch->in_time) }}</td>
                            <td>{{ \Carbon\Carbon::parse($punch->in_time, 'UTC')->diffForHumans(null, true) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="text-soft">None.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
