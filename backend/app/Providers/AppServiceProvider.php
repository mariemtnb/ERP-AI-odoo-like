<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Replace with the client of the ministry's module once it is obtained (docs/CAISSE-NACEF.md).
        $this->app->bind(\App\Services\Pos\FiscalDataModule::class, \App\Services\Pos\NoFiscalDataModule::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        // Labels of printed documents: French, Arabic or both (see PrintLang).
        Blade::directive('t', fn (string $e) => "<?php echo \\App\\Support\\PrintLang::html({$e}); ?>");
        Blade::directive('tb', fn (string $e) => "<?php echo \\App\\Support\\PrintLang::block({$e}); ?>");
    }

    /**
     * Rate limits.
     *
     * Only login, register and agent chat were throttled; every other endpoint
     * was unbounded, so one authenticated account could hammer reports or
     * enumerate records at will. `api` is a blanket ceiling on every
     * authenticated route — deliberately generous, because it exists to stop
     * abuse rather than to shape normal ERP use, where opening a busy page can
     * fire a dozen requests at once.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            // Keyed per user when known, per IP otherwise, so one noisy tenant
            // cannot exhaust the budget of everyone behind the same NAT.
            return Limit::perMinute(300)->by(
                $request->user()?->id
                    ? 'user:' . $request->user()->id
                    : 'ip:' . $request->ip()
            );
        });
    }
}
