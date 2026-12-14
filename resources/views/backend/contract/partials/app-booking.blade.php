{{-- Shown on contracts made by a booking in the customer app. --}}
@php
    /** @var \App\Models\Booking $booking */
    $statusLabels = [
        'draft' => ['Units chosen', 'badge-light'],
        'documents_pending' => ['Documents needed', 'badge-warning'],
        'awaiting_signature' => ['Waiting for signature', 'badge-info'],
        'awaiting_payment' => ['Waiting for payment', 'badge-warning'],
        'active' => ['Active (paid)', 'badge-success'],
        'cancelled' => ['Cancelled', 'badge-danger'],
        'expired' => ['Expired', 'badge-light'],
    ];
    [$statusText, $statusClass] = $statusLabels[$booking->status] ?? [ucfirst(str_replace('_', ' ', (string) $booking->status)), 'badge-light'];
    $methods = ['card' => 'Card', 'apple_pay' => 'Apple Pay', 'google_pay' => 'Google Pay', 'samsung_pay' => 'Samsung Pay'];
    $method = $methods[$booking->payment_method] ?? null;
    $invoice = $booking->invoice;
    $invoicePaid = $invoice && $invoice->resolvePaymentStatusValue() === \App\Models\Invoice::PAYMENT_PAID;
    $uploaded = $booking->documents->keyBy('type');
    $docTypes = collect(config('booking.documents', []))->map(fn ($d) => ['type' => $d['type'], 'label' => $d['label'], 'required' => (bool) $d['required']]);
    foreach ($uploaded as $type => $doc) {
        if (!$docTypes->contains('type', $type)) {
            $docTypes->push(['type' => $type, 'label' => ucfirst(str_replace('_', ' ', $type)), 'required' => false]);
        }
    }
    $units = $booking->units->whereNull('released_at');
    $fmtSize = fn ($bytes) => $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, round($bytes / 1024)) . ' KB';
@endphp
<div class="nk-block mb-3" id="app-booking">
    <div class="card card-bordered" style="border-color:#ff7a1f;">
        <div class="card-inner">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="overline-title mb-0">App booking &middot; made by the customer in the mobile app</h6>
                <span class="badge {{ $statusClass }}">{{ $statusText }}</span>
            </div>
            <div class="row g-4">
                <div class="col-lg-6">
                    <div class="nk-data data-list">
                        <div class="data-item"><div class="data-col"><span class="data-label">Reference</span><span class="data-value">{{ $booking->reference }}</span></div></div>
                        <div class="data-item"><div class="data-col"><span class="data-label">Units</span><span class="data-value">
                            {{ optional($booking->warehouse)->name }}@if($units->isNotEmpty()) &middot; @endif
                            {{ $units->map(fn ($u) => optional($u->storageUnit)->storage_unit_name . ($u->size_sqft ? ' (' . rtrim(rtrim(number_format((float) $u->size_sqft, 2), '0'), '.') . ' sqft)' : ''))->implode(', ') }}
                            @if($booking->type === 'locker') <small class="text-soft">locker</small>@endif
                        </span></div></div>
                        <div class="data-item"><div class="data-col"><span class="data-label">Term</span><span class="data-value">
                            {{ $booking->start_date ? \Carbon\Carbon::parse($booking->start_date)->format('d M Y') : '' }} &middot; {{ $booking->billing_months }} {{ $booking->billing_months == 1 ? 'month' : 'months' }}, billed at once
                        </span></div></div>
                        <div class="data-item"><div class="data-col"><span class="data-label">Invoice</span><span class="data-value">
                            @if($invoice)
                                <a href="{{ route('detail-invoice', $invoice->id) }}">{{ $invoice->invoice_no }}</a>
                                &middot; AED {{ number_format((float) ($booking->quote['total'] ?? $invoice->grand_total ?? 0), 2) }}
                                <span class="badge {{ $invoicePaid ? 'badge-success' : 'badge-danger' }}">{{ $invoicePaid ? 'Paid' : 'Unpaid' }}</span>
                            @else
                                &mdash;
                            @endif
                        </span></div></div>
                        <div class="data-item"><div class="data-col"><span class="data-label">Payment</span><span class="data-value">
                            @if($booking->paid_at)
                                {{ $method ?? 'Card' }} &middot; paid {{ $booking->paid_at->format('d M Y, H:i') }}
                            @elseif($booking->payment_started_at)
                                {{ $method ?? 'Card' }} started {{ $booking->payment_started_at->format('d M, H:i') }} &middot; not paid yet
                            @else
                                Not started
                            @endif
                        </span></div></div>
                        @if($booking->isHolding() && $booking->hold_expires_at)
                            <div class="data-item"><div class="data-col"><span class="data-label">Units held until</span><span class="data-value text-warning">{{ $booking->hold_expires_at->format('d M Y, H:i') }}</span></div></div>
                        @endif
                    </div>
                </div>
                <div class="col-lg-6">
                    <h6 class="title mb-2">Customer documents</h6>
                    @foreach($docTypes as $type)
                        @php $doc = $uploaded->get($type['type']); @endphp
                        <div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid #edf0f3;">
                            <div>
                                <span class="fw-bold">{{ $type['label'] }}</span>
                                <small class="text-soft">{{ $type['required'] ? 'required' : 'optional' }}</small><br>
                                <small class="text-soft">
                                    @if($doc)
                                        {{ $doc->file_name }} &middot; {{ $fmtSize((int) $doc->size_bytes) }} &middot; {{ optional($doc->created_at)->format('d M Y, H:i') }}
                                    @else
                                        not uploaded
                                    @endif
                                </small>
                            </div>
                            @if($doc)
                                <div class="text-nowrap">
                                    <a href="{{ route('booking-document.show', $doc->id) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-light">View</a>
                                    <a href="{{ route('booking-document.show', ['id' => $doc->id, 'download' => 1]) }}" class="btn btn-sm btn-outline-light">Download</a>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>
