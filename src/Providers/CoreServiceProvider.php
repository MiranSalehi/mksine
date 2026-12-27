<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Miran\Mksine\Core\Install\InstallationState;
use Miran\Mksine\Core\Install\InstallPipeline;
use Miran\Mksine\Core\Install\InstallProgress;
use Miran\Mksine\Core\Install\PreInstallBootstrap;
use Miran\Mksine\Core\PageCache\PageCache;
use Miran\Mksine\Core\PageCache\PageCacheInvalidator;
use Miran\Mksine\Core\Updater\SuperAdminGate;
use Miran\Mksine\Filament\Support\MksFilamentDateMacros;
use Miran\Mksine\Http\Middleware\CacheStorefrontPage;
use Miran\Mksine\Mksine;
use Miran\Mksine\MksineServiceProvider;
use Miran\Mksine\Models\Page;
use Miran\Mksine\Policies\PolicyRegistrar;
use Miran\Mksine\Services\Geo\GeoResolver;
use Miran\Mksine\Services\Geo\StoreGeoSettings;
use Miran\Mksine\Support\Console\AdminConsoleProcessManager;
use Miran\Mksine\Support\Console\Health\QueueWorkerMonitor;
use Miran\Mksine\Support\Console\Health\SchedulerMonitor;
use Miran\Mksine\Support\DatabaseTables;
use Miran\Mksine\Support\LivewireUploadConfiguration;
use Miran\Mksine\Support\PublicPathConfigurator;
use Miran\Mksine\Support\SettingStore;
use Spatie\LaravelPackageTools\Package;

/**
 * Installation state, the admin console, settings, page cache, policies and user-model wiring.
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        PublicPathConfigurator::apply($this->app, config('mksine.public_path'));

        LivewireUploadConfiguration::apply();

        $this->app->singleton(InstallationState::class);
        $this->app->singleton(InstallProgress::class);
        $this->app->bind(InstallPipeline::class, fn ($app): InstallPipeline => InstallPipeline::makeDefault($app));

        PreInstallBootstrap::apply($this->app, $this->app->make(InstallationState::class));

        $this->app->singleton(AdminConsoleProcessManager::class, function (): AdminConsoleProcessManager {
            return new AdminConsoleProcessManager(base_path());
        });

        $this->app->singleton(QueueWorkerMonitor::class);

        require_once dirname(__DIR__) . '/Helpers/functions.php';

        $this->app->singleton(Mksine::class, function () {
            return new Mksine;
        });

        $this->app->singleton(StoreGeoSettings::class);
        $this->app->singleton(GeoResolver::class);

        $this->app->scoped(SettingStore::class);
        $this->app->scoped(DatabaseTables::class);
        $this->app->scoped(PageCache::class);

        // Migrations and seeders may write `settings` without model events.
        Event::listen(MigrationsEnded::class, static fn () => app(SettingStore::class)->flush());
    }

    public function boot(): void
    {
        MksFilamentDateMacros::register();

        $this->registerConsoleHealthMonitoring();

        $this->syncAuthUserModelWithMksineConfig();

        $this->registerModelPolicies();

        // Guest full-page cache: alias for plugin storefront routes, and flush on content changes.
        app('router')->aliasMiddleware('mksine.page-cache', CacheStorefrontPage::class);
        PageCacheInvalidator::registerCoreModels();
    }

    /**
     * Laravel only auto-discovers policies for App\Models\*; package models need explicit binding.
     * App policies (`App\Policies\{Model}Policy`, e.g. from Filament Shield) win; otherwise the
     * package's Shield-permission defaults apply, so a host without `app/Policies` does not leave
     * the admin resources open.
     */
    protected function registerModelPolicies(): void
    {
        PolicyRegistrar::register();
        SuperAdminGate::registerGateFallback();
    }

    /**
     * Feeds the admin console health panel: scheduler heartbeat + per-task results, and queue worker heartbeats.
     */
    protected function registerConsoleHealthMonitoring(): void
    {
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'schedule:run') {
                SchedulerMonitor::recordHeartbeat();
            }
        });

        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            SchedulerMonitor::recordTaskRun($event->task, in_array($event->task->exitCode, [null, 0], true), $event->runtime);
        });

        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            SchedulerMonitor::recordTaskRun($event->task, false);
        });

        Event::listen(WorkerStarting::class, fn (WorkerStarting $event) => app(QueueWorkerMonitor::class)->workerStarting((string) $event->connectionName, (string) $event->queue));
        Event::listen(Looping::class, fn (Looping $event) => app(QueueWorkerMonitor::class)->looping((string) $event->connectionName, (string) $event->queue));
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => app(QueueWorkerMonitor::class)->jobProcessing($event->job->resolveName()));
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn () => app(QueueWorkerMonitor::class)->jobFinished());
        Event::listen(WorkerStopping::class, fn () => app(QueueWorkerMonitor::class)->workerStopping());
    }

    /**
     * Align Laravel's auth provider and Filament Shield with mksine.user_model so
     * consuming apps do not have to repeat the same FQCN in config/auth.php and .env.
     * Runs before plugin boot; plugins may override (e.g. mks-booking user subclass).
     */
    protected function syncAuthUserModelWithMksineConfig(): void
    {
        if (! (bool) config('mksine.sync_auth_user_model', true)) {
            return;
        }

        $model = config('mksine.user_model');

        if (! is_string($model) || $model === '' || ! class_exists($model)) {
            return;
        }

        config([
            'auth.providers.users.model' => $model,
            'filament-shield.auth_provider_model' => $model,
        ]);
    }
}
