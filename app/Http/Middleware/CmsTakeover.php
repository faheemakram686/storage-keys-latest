<?php

namespace App\Http\Middleware;

use App\Services\Mcp\CodedPageSnapshot;
use App\Support\CodedPages;
use Closure;
use Illuminate\Http\Request;

/**
 * Shows a published takeover page (App\Support\CodedPages) in place of the coded page on the same URL.
 * Draft, deleted or failing, the coded page is shown.
 */
class CmsTakeover
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->isMethod('GET') && !$request->isMethod('HEAD')) {
            return $next($request);
        }

        $slug = CodedPages::normalize($request->path());
        // "/home" is not the homepage's address.
        if (!CodedPages::has($slug) || ($slug === CodedPages::HOME && trim($request->path(), '/') !== '')) {
            return $next($request);
        }

        try {
            $page = CodedPages::livePage($slug);
            if (!$page) {
                return $next($request);
            }

            return response()->view('ui.pages.cms-page', [
                'page' => $page,
                'coded' => CodedPageSnapshot::parts($slug),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return $next($request);
        }
    }
}
