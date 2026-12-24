<?php

namespace App\Providers;

use App\Support\Database\ClinicalSqliteConnector;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ClinicalExtensionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('db.connector.sqlite', ClinicalSqliteConnector::class);
    }

    public function boot(): void
    {
        Route::middleware('web')->group(base_path('routes/clinical-extensions.php'));
        Route::middleware('web')->group(base_path('routes/clinical-ai.php'));
        Route::middleware('web')->group(base_path('routes/monitoring.php'));
    }
}
