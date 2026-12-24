<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The marketing pages and legal documents belong to the vendor of Clinic eCRF.
 * An installation run by a hospital, a CRO or a white-label client must never
 * serve them: its root address leads to the application instead.
 */
class EnsurePublicMarketingSite
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('clinic.public_marketing_only')) {
            return $next($request);
        }

        return $request->routeIs('landing') ? redirect()->route('dashboard') : abort(404);
    }
}
