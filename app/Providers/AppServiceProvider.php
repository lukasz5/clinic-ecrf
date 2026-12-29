<?php

namespace App\Providers;

use App\Services\Marketing\Blog;
use App\Services\Operations\OperationalHeartbeat;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Blog::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Queue::looping(function (): void {
            static $lastHeartbeatAt = 0;

            if (time() - $lastHeartbeatAt >= 15) {
                app(OperationalHeartbeat::class)->beat('worker');
                $lastHeartbeatAt = time();
            }
        });

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip()),
        ]);
        RateLimiter::for('hl7-gate', fn (Request $request) => [
            Limit::perMinute(60)->by('ip:'.$request->ip()),
            Limit::perMinute(120)->by('key:'.hash('sha256', (string) $request->header('X-Clinic-Key'))),
        ]);
        RateLimiter::for('privacy-ops', fn (Request $request) => [
            Limit::perMinute(60)->by('adapter:'.hash('sha256', (string) $request->header('X-Privacy-Adapter-Id'))),
            Limit::perMinute(120)->by('ip:'.$request->ip()),
        ]);
        RateLimiter::for('clinical-signature', fn (Request $request) => [
            Limit::perMinute(5)->by(($request->user()?->id ?? 'guest').'|'.$request->ip()),
        ]);
        RateLimiter::for('clinical-ai', fn (Request $request) => [
            Limit::perMinute(10)->by(($request->user()?->id ?? 'guest').'|'.$request->ip()),
            Limit::perHour(100)->by('tenant:'.($request->user()?->tenant_id ?? 'guest')),
        ]);
    }
}
