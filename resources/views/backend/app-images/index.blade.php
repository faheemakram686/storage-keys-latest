@extends('backend.layouts.app')
@section('title', '| App Images')
@section('content')
@php
    $rows = [];
    foreach (\App\Models\AppImage::SCREENS as $slot => $screen) {
        $rows['App screens'][] = ['slot' => $slot, 'name' => $screen['label'], 'note' => 'Shows the design image until you upload one.'];
    }
    foreach ($warehouses as $warehouse) {
        $rows['Warehouses (booking: choose a warehouse)'][] = [
            'slot' => \App\Models\AppImage::warehouseSlot((int) $warehouse->id),
            'name' => $warehouse->name,
            'note' => $warehouse->status === 'Active' ? '' : 'Inactive: not shown in the app.',
        ];
    }
    foreach ($floors as $floor) {
        $rows['Floors (booking: select a floor)'][] = [
            'slot' => \App\Models\AppImage::floorSlot((int) $floor->id),
            'name' => $floor->name,
            'note' => '',
        ];
    }
@endphp
<div class="components-preview wide-md mx-auto">
    <div class="nk-block nk-block-lg">
        <div class="nk-block-head">
            <h3 class="nk-block-title page-title">App Images</h3>
            <div class="nk-block-des text-soft">
                <p>Photos the customer app shows. JPG, PNG or WebP, up to 8 MB. Large photos are resized to 1600 px.</p>
            </div>
        </div>

        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif
        @if($errors->any())
            <div class="alert alert-danger">{{ $errors->first() }}</div>
        @endif

        @foreach($rows as $heading => $items)
            <div class="card card-preview mb-4">
                <div class="card-inner">
                    <h5 class="title mb-3">{{ $heading }}</h5>
                    <table class="table table-middle mb-0">
                        <tbody>
                        @foreach($items as $item)
                            <tr>
                                <td style="width:140px">
                                    @if(isset($urls[$item['slot']]))
                                        <a href="{{ $urls[$item['slot']] }}" target="_blank" rel="noopener">
                                            <img src="{{ $urls[$item['slot']] }}" alt="" style="width:120px;height:80px;object-fit:cover;border-radius:8px;">
                                        </a>
                                    @else
                                        <div style="width:120px;height:80px;border-radius:8px;background:#f1f2f5;display:flex;align-items:center;justify-content:center;" class="text-soft small">No photo</div>
                                    @endif
                                </td>
                                <td>
                                    <div class="fw-bold">{{ $item['name'] }}</div>
                                    @if($item['note'])<div class="text-soft small">{{ $item['note'] }}</div>@endif
                                </td>
                                <td class="text-right">
                                    <form method="POST" action="{{ route('app-images.store') }}" enctype="multipart/form-data" class="d-inline-flex align-items-center" style="gap:8px">
                                        @csrf
                                        <input type="hidden" name="slot" value="{{ $item['slot'] }}">
                                        <input type="file" name="image" accept=".jpg,.jpeg,.png,.webp" required class="form-control form-control-sm" style="max-width:220px">
                                        <button type="submit" class="btn btn-sm btn-primary">Upload</button>
                                    </form>
                                    @if(in_array($item['slot'], $uploaded, true))
                                        <form method="POST" action="{{ route('app-images.destroy') }}" class="d-inline" onsubmit="return confirm('Remove this photo?');">
                                            @csrf
                                            <input type="hidden" name="slot" value="{{ $item['slot'] }}">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    </div>
</div>
@endsection
