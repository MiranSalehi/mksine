<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Miran\Mksine\Core\Install\InstallationState;
use Miran\Mksine\Core\Install\InstallProfile;
use Miran\Mksine\Http\Controllers\Installer\InstallerRoutes;
use Miran\Mksine\Http\Middleware\Installer\RedirectToInstaller;
use Miran\Mksine\Mksine;
use Miran\Mksine\MksineServiceProvider;
use Spatie\LaravelPackageTools\Package;

/**
 * Package route files beyond routes/web.php, the web installer and the shared-hosting queue worker.
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class RoutesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $consoleTerminalRoutes = dirname(__DIR__) . '/../routes/console-terminal.php';
        if (file_exists($consoleTerminalRoutes)) {
            // Skipped when `route:cache` already holds these routes.
            $this->loadRoutesFrom($consoleTerminalRoutes);
        }

        $geoRoutes = dirname(__DIR__) . '/../routes/geo.php';
        if (file_exists($geoRoutes)) {
            // Skipped when `route:cache` already holds these routes.
            $this->loadRoutesFrom($geoRoutes);
        }

        $this->registerWebInstaller();
        $this->registerSharedHostingQueueWorker();

        $pageDocumentRoutes = dirname(__DIR__) . '/../routes/page-document.php';
        if (file_exists($pageDocumentRoutes)) {
            // Skipped when `route:cache` already holds these routes.
            $this->loadRoutesFrom($pageDocumentRoutes);
        }
    }

    /**
     * Until MKSine is installed, send every web request to the browser installer.
     */
    protected function registerWebInstaller(): void
    {
        if (! config('mksine.installer.enabled', true) || $this->app->make(InstallationState::class)->isInstalled()) {
            return;
        }

        $this->app->make(HttpKernel::class)->prependMiddleware(RedirectToInstaller::class);
        InstallerRoutes::register();
    }

    /**
     * Shared hosting has no long-running queue worker, so the scheduler (one cron line)
     * drains the queue every minute. It runs in-process because proc_open may be disabled.
     */
    protected function registerSharedHostingQueueWorker(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $metadata = $this->app->make(InstallationState::class)->metadata();

            if (($metadata['profile'] ?? null) !== InstallProfile::Shared->value) {
                return;
            }

            $schedule->call(fn (): int => Artisan::call('queue:work', ['--stop-when-empty' => true, '--max-time' => 50, '--tries' => 3]))
                ->everyMinute()
                ->name('mksine:shared-hosting-queue-worker')
                ->withoutOverlapping(5);
        });
    }
}
