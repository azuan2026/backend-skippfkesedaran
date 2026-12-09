<?php

namespace App\Providers;

use App\Services\BahanStorage;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BahanStorage::class);
    }

    public function boot(): void
    {
        // Tangkap kesilapan biasa Eloquent awal (lazy loading, atribut tidak wujud) semasa dev/ujian.
        Model::shouldBeStrict(! $this->app->isProduction());

        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        // Operasi berat (ZIP, eksport Excel): elak penggunaan CPU/memori berlebihan
        RateLimiter::for('berat', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
        RateLimiter::for('upload', fn (Request $request) => Limit::perMinute(60)->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
    }
}
