<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        if ($request->user() || $request->is('api/integrations/*')) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Pragma', 'no-cache');
        }

        if (app()->environment('production')) {
            $analyticsEnabled = $request->routeIs('landing')
                && strtolower($request->getHost()) === strtolower((string) config('marketing.google_analytics.host'))
                && preg_match('/^G-[A-Z0-9]+$/', (string) config('marketing.google_analytics.measurement_id')) === 1;
            $scriptSources = $analyticsEnabled ? "'self' https://www.googletagmanager.com" : "'self'";
            $connectSources = $analyticsEnabled
                ? "'self' https://www.google-analytics.com https://region1.google-analytics.com"
                : "'self'";

            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
            $response->headers->set(
                'Content-Security-Policy',
                "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; img-src 'self' data:; font-src 'self'; script-src {$scriptSources}; style-src 'self' 'unsafe-inline'; connect-src {$connectSources}",
            );
        }

        return $response;
    }
}
