<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class RegulatedWorkflowsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('web')->group(base_path('routes/regulated.php'));
        Route::middleware('web')->group(base_path('routes/device-regulatory.php'));
        Route::middleware('web')->group(base_path('routes/regulated-operations.php'));
        Route::middleware(['api', 'throttle:60,1'])
            ->prefix('api/regulated-adapter')
            ->name('regulated-adapter.')
            ->group(base_path('routes/regulated-adapter.php'));
    }
}
