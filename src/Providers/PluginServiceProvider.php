<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use Filament\PanelRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Miran\Mksine\Core\Plugins\PluginLogger;
use Miran\Mksine\Core\Plugins\PluginManager;
use Miran\Mksine\Core\Plugins\PluginManifestTranslator;
use Miran\Mksine\Core\Theme\ThemeBootstrap;
use Miran\Mksine\MksineServiceProvider;
use Miran\Mksine\Models\Menu;
use Miran\Mksine\Models\Page;
use Spatie\LaravelPackageTools\Package;

/**
 * Plugin manager, plugin autoload and panel providers (registered before Filament resolves its panels), plugin boot, then the active theme's theme.php (it may use plugin APIs).
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class PluginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Register PluginLogger as singleton (per-plugin log files)
        $this->app->singleton(PluginLogger::class, function () {
            return new PluginLogger;
        });

        // Register PluginManager as singleton
        $this->app->singleton(PluginManager::class, function () {
            return new PluginManager;
        });

        $this->app->singleton(PluginManifestTranslator::class, function ($app) {
            return new PluginManifestTranslator($app->make('translation.loader'));
        });

        // Register plugin PSR-4 autoload before any service provider boot() so application code
        // can reference plugin namespaces. Full initialize() runs later; it also touches the
        // database and must run after the DB layer is ready.
        $plugins = $this->app->make(PluginManager::class);
        $plugins->registerPluginAutoload();

        // Filament builds panel routes when it resolves PanelRegistry in its own boot.
        // Plugin boot (packageBooted / bootPlugins) runs too late for a new panel: the
        // route is already missing and the panel 404s. Register declared providers here,
        // for every discovered plugin, before that resolve. Do not consult isActive();
        // the database is not ready, and hiding a panel for an inactive plugin is not
        // this layer's job.
        $plugins->registerDiscoveredFilamentPanelProviders($this->app);
    }

    public function boot(): void
    {
        // Initialize and boot plugins
        $this->initializePluginSystem();

        // Active theme's theme.php (page-builder blocks, menu locations, route callbacks) normally loads
        // from package routes during bootPackageRoutes(). When routes are cached, that file may not run,
        // so components like voltech.special_offers never register and the front shows "unknown component".
        app(ThemeBootstrap::class)->boot();
    }

    /**
     * Initialize and boot the plugin system.
     */
    protected function initializePluginSystem(): void
    {
        try {
            $pluginManager = app(PluginManager::class);

            // Check for plugins that crashed during previous boot
            $pluginManager->checkBootFailures();

            // Initialize plugin system (discovery, autoloading)
            $pluginManager->initialize();

            // Boot all active plugins
            $pluginManager->bootPlugins();
        } catch (\Exception $e) {
            // Plugin system failure should not crash the entire application
            // Log the error and continue
            if (app()->bound('log')) {
                Log::error('Plugin system initialization failed', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }
    }
}
