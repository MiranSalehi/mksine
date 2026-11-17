<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Miran\Mksine\Core\Plugins\PluginManager;
use Miran\Mksine\Core\Theme\ThemeActionManager;
use Miran\Mksine\Core\Theme\ThemeBladeDirectives;
use Miran\Mksine\Core\Theme\ThemeBootstrap;
use Miran\Mksine\Core\Theme\ThemeDependencyChecker;
use Miran\Mksine\Core\Theme\ThemeEnqueue;
use Miran\Mksine\Core\Theme\ThemeLivewireMissingComponentResolver;
use Miran\Mksine\Core\Theme\ThemeManager;
use Miran\Mksine\Core\Theme\ThemeRegistry;
use Miran\Mksine\MksineServiceProvider;

/**
 * Theme services, Blade directives, project theme views and theme Livewire resolution. The active theme's theme.php is bootstrapped by PluginServiceProvider, after plugins.
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class ThemeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Register ThemeManager as singleton
        $this->app->singleton(ThemeManager::class, function () {
            return new ThemeManager;
        });

        $this->app->singleton(ThemeDependencyChecker::class, function ($app) {
            return new ThemeDependencyChecker(
                $app->make(PluginManager::class)->getRegistry(),
                $app->make(PluginManager::class),
                $app->make(ThemeManager::class),
            );
        });

        // Register ThemeEnqueue as singleton (per-request queue for wp_enqueue_style/script-style API)
        $this->app->singleton(ThemeEnqueue::class, function () {
            return new ThemeEnqueue;
        });

        // Register ThemeRegistry for theme overrides and route callbacks (theme.php API)
        $this->app->singleton(ThemeRegistry::class, function () {
            return new ThemeRegistry;
        });

        // Register ThemeActionManager for template hooks (theme_add_action / theme_do_action)
        $this->app->singleton(ThemeActionManager::class, function () {
            return new ThemeActionManager;
        });
    }

    public function boot(): void
    {
        $this->registerThemeLivewireMissingComponentResolver();

        // Register Theme Blade Directives
        ThemeBladeDirectives::register();

        // Register project theme views
        app(ThemeManager::class)->registerProjectThemeViews();
    }

    /**
     * Theme Livewire classes use PSR-4 under e.g. Themes\{Theme}\Livewire\* (see ThemeBootstrap).
     * Livewire maps dotted names from the FQCN, but reverse resolution prepends
     * config('livewire.class_namespace') (App\Livewire), so updates after the first request fail.
     * Map names starting with "themes." back to the real class.
     */
    protected function registerThemeLivewireMissingComponentResolver(): void
    {
        Livewire::resolveMissingComponent(
            fn (string $name): ?string => ThemeLivewireMissingComponentResolver::resolve($name)
        );
    }
}
