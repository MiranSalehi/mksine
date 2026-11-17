<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use BezhanSalleh\LanguageSwitch\Http\Middleware\SwitchLanguageLocale;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\FileLoader;
use Livewire\Livewire;
use Miran\Mksine\Core\Plugins\PluginManager;
use Miran\Mksine\Core\Theme\ThemeManager;
use Miran\Mksine\Core\Translation\AdminTranslationManager;
use Miran\Mksine\Core\Translation\MksineFileLoader;
use Miran\Mksine\Core\Translation\TranslationFileManager;
use Miran\Mksine\Mksine;
use Miran\Mksine\MksineServiceProvider;
use Miran\Mksine\Models\Page;
use Miran\Mksine\Support\DatabaseTables;
use Miran\Mksine\Support\FilesystemPath;
use Spatie\LaravelPackageTools\Package;

/**
 * Translation loader (package lang merged with the app's), language switch, plugin and theme translations.
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class LocalizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->extend('translation.loader', function (FileLoader $loader, $app) {
            $merged = new MksineFileLoader($app['files'], $loader->paths());
            foreach ($loader->namespaces() as $namespace => $hint) {
                $merged->addNamespace($namespace, $hint);
            }
            foreach ($loader->jsonPaths() as $jsonPath) {
                $merged->addJsonPath($jsonPath);
            }

            // Register mksine on the loader immediately. Translator::fireResolvingCallbacks runs
            // global "resolving" listeners before "afterResolving" (where loadTranslationsFrom adds
            // namespaces). If those listeners call __() for mksine::*, hints were empty and
            // MksineFileLoader cached an empty group forever.
            $mksinePackageLang = realpath(dirname(__DIR__) . '/../resources/lang');
            if ($mksinePackageLang !== false) {
                $merged->addNamespace('mksine', $mksinePackageLang);
            }

            return $merged;
        });

        // Register TranslationFileManager for Languages admin page (edit lang files)
        $this->app->singleton(TranslationFileManager::class, function () {
            return new TranslationFileManager;
        });

        $this->app->singleton(AdminTranslationManager::class, function ($app) {
            return new AdminTranslationManager(
                $app->make(TranslationFileManager::class),
                $app->make(PluginManager::class),
                $app->make(ThemeManager::class),
            );
        });
    }

    public function boot(): void
    {
        $this->ensureDefaultLangInProject();

        // Configure Language Switch: locales from TranslationFileManager, render in panel header (topbar).
        // userPreferredLocale keeps APP_LOCALE ahead of the browser language, and the persistent
        // middleware applies the chosen locale to the panel's livewire/update requests too.
        if (class_exists(LanguageSwitch::class)) {
            LanguageSwitch::configureUsing(function ($switch) {
                $switch
                    ->locales(fn () => app(TranslationFileManager::class)->getAvailableLocales())
                    ->userPreferredLocale(fn (): ?string => $this->resolvePanelFallbackLocale($switch->getLocales()))
                    ->renderHook(PanelsRenderHook::USER_MENU_BEFORE);
            });

            Livewire::addPersistentMiddleware([
                SwitchLanguageLocale::class,
            ]);
        }

        $this->registerPluginTranslations();
        $this->registerThemeTranslations();
    }

    /**
     * Panel locale for when the language switch has no pick in the session: the user's saved
     * locale (HasLocalePreference), then the switcher's remembered cookie, then APP_LOCALE.
     * Without this the package asks the browser first, and Symfony answers with the first
     * available locale (en) for any language it does not know, so APP_LOCALE never applies.
     * Returns null only when none of them is available, so the browser language is used.
     *
     * @param  array<int, string>  $locales
     */
    protected function resolvePanelFallbackLocale(array $locales): ?string
    {
        $user = auth()->user();

        $candidates = [
            $user instanceof HasLocalePreference ? $user->preferredLocale() : null,
            request()->cookie('filament_language_switch_locale'),
            config('app.locale'),
        ];

        foreach ($candidates as $locale) {
            if (is_string($locale) && in_array($locale, $locales, true)) {
                return $locale;
            }
        }

        return null;
    }

    /**
     * Load translations for active plugins from lang/vendor/{plugin-id}/.
     */
    private function registerPluginTranslations(): void
    {
        if (! function_exists('lang_path')) {
            return;
        }

        try {
            if (! DatabaseTables::exists('mks_plugins')) {
                return;
            }

            $pluginManager = app(PluginManager::class);
            if (! $pluginManager->isInitialized()) {
                $pluginManager->initialize();
            }

            $registry = $pluginManager->getRegistry();

            foreach ($registry->getManifests() as $pluginId => $manifest) {
                if (! $registry->isActive($pluginId)) {
                    continue;
                }

                $publishedPath = lang_path('vendor/' . $pluginId);
                if (is_dir($publishedPath)) {
                    $this->loadTranslationsFrom($publishedPath, $pluginId);
                    $this->clearPoisonedNamespaceTranslationCache($pluginId);
                } elseif ($manifest->translationsPath()) {
                    $this->loadTranslationsFrom($manifest->translationsPath(), $pluginId);
                    $this->clearPoisonedNamespaceTranslationCache($pluginId);
                }
            }
        } catch (\Throwable $e) {
            // Ignore if DB not ready (e.g. during migrate)
        }
    }

    /**
     * Early boot can resolve {@see __()} for a plugin namespace before {@see loadTranslationsFrom()}
     * registers hints; Laravel's translator caches an empty group forever. Drop poisoned cache entries
     * after namespaces are registered so the next lookup reloads from disk.
     */
    private function clearPoisonedNamespaceTranslationCache(string $namespace): void
    {
        $translator = $this->app->make('translator');

        if (! method_exists($translator, 'setLoaded')) {
            return;
        }

        $reflection = new \ReflectionClass($translator);
        $property = $reflection->getProperty('loaded');
        $property->setAccessible(true);

        /** @var array<string, mixed> $loaded */
        $loaded = $property->getValue($translator);

        if (! array_key_exists($namespace, $loaded)) {
            return;
        }

        unset($loaded[$namespace]);

        $translator->setLoaded($loaded);
    }

    /**
     * Load translations for the active theme from lang/vendor/theme-{identifier}/.
     */
    private function registerThemeTranslations(): void
    {
        if (! function_exists('lang_path')) {
            return;
        }

        try {
            $themeManager = app(ThemeManager::class);
            $active = $themeManager->getActive();

            if (! $active) {
                return;
            }

            $publishedPath = lang_path('vendor/theme-' . $active->identifier);
            if (is_dir($publishedPath)) {
                $this->loadTranslationsFrom($publishedPath, 'theme-' . $active->identifier);
            } else {
                $src = $themeManager->getThemeTranslationsPath($active);
                if ($src) {
                    $this->loadTranslationsFrom($src, 'theme-' . $active->identifier);
                }
            }
        } catch (\Throwable $e) {
            // Ignore if theme system not ready
        }
    }

    /**
     * Copy default package translations to project lang path if missing (e.g. after install).
     * Only copies when the target file does not exist so user edits are not overwritten.
     */
    private function ensureDefaultLangInProject(): void
    {
        if (! function_exists('lang_path')) {
            return;
        }

        // Copy missing files once per package version instead of globbing ~80 files per request.
        $marker = storage_path('framework/mksine-lang-synced');
        $version = (string) config('mksine.version', '');
        if ($version !== '' && @file_get_contents($marker) === $version) {
            return;
        }

        $packageLang = realpath(dirname(__DIR__) . '/../resources/lang');
        if (! $packageLang || ! is_dir($packageLang)) {
            return;
        }

        $filesystem = app(Filesystem::class);
        $candidates = array_merge(
            glob($packageLang . '/*/*.php') ?: [],
            glob($packageLang . '/*.json') ?: []
        );
        foreach ($candidates as $absPath) {
            $relative = FilesystemPath::relativeTo($packageLang, $absPath);
            $target = lang_path($relative);
            if (! $filesystem->exists($target)) {
                $filesystem->ensureDirectoryExists(dirname($target));
                $filesystem->copy($absPath, $target);
            }
        }

        if ($version !== '') {
            @file_put_contents($marker, $version);
        }
    }
}
