<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\AppImage;
use App\Models\StorageUnitLevel;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Facades\Image;

/**
 * Admin → App Images: the photos the customer app shows on the sign-in,
 * home and booking screens, and one photo per warehouse and per floor.
 */
class AppImageController extends Controller
{
    /** Longest side of a saved photo, in pixels. */
    private const MAX_SIDE = 1600;

    public function index()
    {
        $warehouses = Warehouse::query()->where('is_deleted', 0)->orderBy('name')->get();
        $floors = StorageUnitLevel::query()->where('is_deleted', 0)->orderBy('id')->get();

        $slots = array_keys(AppImage::SCREENS);
        foreach ($warehouses as $warehouse) {
            $slots[] = AppImage::warehouseSlot((int) $warehouse->id);
        }
        foreach ($floors as $floor) {
            $slots[] = AppImage::floorSlot((int) $floor->id);
        }

        $uploaded = AppImage::query()->whereIn('slot', $slots)->pluck('slot')->all();
        $urls = AppImage::urls($slots);

        return view('backend.app-images.index', compact('warehouses', 'floors', 'urls', 'uploaded'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'slot' => ['required', 'string', 'max:64'],
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ]);

        $slot = (string) $request->input('slot');
        if (!AppImage::isValidSlot($slot)) {
            return back()->with('error', 'Unknown image place.');
        }

        $file = $request->file('image');
        $keepPng = strtolower((string) $file->getClientOriginalExtension()) === 'png';
        $format = $keepPng ? 'png' : 'jpg';

        $image = Image::make($file->getRealPath());
        // Turning phone photos upright reads their Exif data, which needs PHP's
        // exif extension. The live server has none, so skip it there.
        if (function_exists('exif_read_data')) {
            $image->orientate();
        }
        $image->resize(self::MAX_SIDE, self::MAX_SIDE, function ($constraint) {
            $constraint->aspectRatio();
            $constraint->upsize();
        });

        $path = 'uploads/app-images/' . str_replace(':', '-', $slot) . '-' . Str::random(8) . '.' . $format;
        Storage::disk('local')->put(AppImage::diskPath($path), (string) $image->encode($format, 82));

        $existing = AppImage::query()->where('slot', $slot)->first();
        $old = $existing ? $existing->path : null;
        AppImage::query()->updateOrCreate(['slot' => $slot], ['path' => $path]);
        if ($old && $old !== $path) {
            Storage::disk('local')->delete(AppImage::diskPath($old));
        }

        Log::info('App image uploaded', ['slot' => $slot, 'user_id' => optional($request->user())->id]);

        return back()->with('success', 'Photo saved. The app shows it from now on.');
    }

    public function destroy(Request $request)
    {
        $request->validate(['slot' => ['required', 'string', 'max:64']]);

        $image = AppImage::query()->where('slot', (string) $request->input('slot'))->first();
        if ($image) {
            Storage::disk('local')->delete(AppImage::diskPath($image->path));
            $image->delete();
            Log::info('App image removed', ['slot' => $image->slot, 'user_id' => optional($request->user())->id]);
        }

        return back()->with('success', 'Photo removed.');
    }
}
