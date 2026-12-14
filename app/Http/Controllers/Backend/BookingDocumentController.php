<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\BookingDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lets signed-in staff open the documents a customer uploaded while booking
 * in the app (Emirates ID, passport, trade licence). The files are stored
 * outside the public folder, so this is the only way to reach them.
 */
class BookingDocumentController extends Controller
{
    /** Types a browser may show inline; anything else is always downloaded. */
    private const INLINE_MIMES = ['application/pdf', 'image/jpeg', 'image/png'];

    public function show(Request $request, $id)
    {
        $document = BookingDocument::query()->find((int) $id);
        $disk = Storage::disk('local');
        if (!$document || !$document->path || !$disk->exists($document->path)) {
            abort(404);
        }

        Log::info('Staff opened a booking document', [
            'user_id' => optional($request->user())->id,
            'document_id' => $document->id,
            'booking_id' => $document->booking_id,
        ]);

        $mime = (string) ($document->mime ?: 'application/octet-stream');
        $name = Str::ascii((string) ($document->file_name ?: basename($document->path)));
        $name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) ?: 'document';
        $inline = !$request->boolean('download') && in_array($mime, self::INLINE_MIMES, true);

        return response()->file($disk->path($document->path), [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
