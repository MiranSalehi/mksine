<?php

namespace Miran\Mksine;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Miran\Mksine\Commands\ArtisanCommand;
use Miran\Mksine\Commands\MksineCommand;
use Miran\Mksine\Commands\MksineInstallCommand;
use Miran\Mksine\Console\Commands\ConsoleRunDetachedCommand;
use Miran\Mksine\Console\Commands\ContentScanCommand;
use Miran\Mksine\Console\Commands\CreateSuperAdminCommand;
use Miran\Mksine\Console\Commands\DiscoverHooksCommand;
use Miran\Mksine\Console\Commands\DoctorCommand;
use Miran\Mksine\Console\Commands\FreshSuperAdminCommand;
use Miran\Mksine\Console\Commands\GeoImportCommand;
use Miran\Mksine\Console\Commands\GeoMigrateLegacyIranCommand;
use Miran\Mksine\Console\Commands\GeoSyncCityNativeNamesCommand;
use Miran\Mksine\Console\Commands\MediaConversionsCommand;
use Miran\Mksine\Console\Commands\MigrateSmartCommand;
use Miran\Mksine\Console\Commands\PageCacheClearCommand;
use Miran\Mksine\Console\Commands\PluginActivateCommand;
use Miran\Mksine\Console\Commands\PluginDeactivateCommand;
use Miran\Mksine\Console\Commands\PluginDiscoverCommand;
use Miran\Mksine\Console\Commands\PluginInstallCommand;
use Miran\Mksine\Console\Commands\PluginListCommand;
use Miran\Mksine\Console\Commands\PluginMakeCommand;
use Miran\Mksine\Console\Commands\PluginMakeModelCommand;
use Miran\Mksine\Console\Commands\PluginMakePageCommand;
use Miran\Mksine\Console\Commands\PluginMakeResourceCommand;
use Miran\Mksine\Console\Commands\PluginMakeWidgetCommand;
use Miran\Mksine\Console\Commands\PluginMigrateCommand;
use Miran\Mksine\Console\Commands\PluginPublishCommand;
use Miran\Mksine\Console\Commands\PluginPublishLangCommand;
use Miran\Mksine\Console\Commands\PluginUninstallCommand;
use Miran\Mksine\Console\Commands\ReleaseArchiveCommand;
use Miran\Mksine\Console\Commands\ReleaseBuildCommand;
use Miran\Mksine\Console\Commands\RollbackPluginCommand;
use Miran\Mksine\Console\Commands\RollbackThemeCommand;
use Miran\Mksine\Console\Commands\ServerConfigCommand;
use Miran\Mksine\Console\Commands\SignMarketplaceReleaseCommand;
use Miran\Mksine\Console\Commands\ThemeMakeCommand;
use Miran\Mksine\Console\Commands\ThemePublishCommand;
use Miran\Mksine\Console\Commands\ThemePublishLangCommand;
use Miran\Mksine\Console\Commands\UpdateCoreCommand;
use Miran\Mksine\Console\Commands\UpdatePluginCommand;
use Miran\Mksine\Console\Commands\UpdateThemeCommand;
use Miran\Mksine\Models\Tag;
use Miran\Mksine\Providers\AdminPanelServiceProvider;
use Miran\Mksine\Providers\ContentServiceProvider;
use Miran\Mksine\Providers\CoreServiceProvider;
use Miran\Mksine\Providers\ErrorPagesServiceProvider;
use Miran\Mksine\Providers\HookServiceProvider;
use Miran\Mksine\Providers\LocalizationServiceProvider;
use Miran\Mksine\Providers\PluginServiceProvider;
use Miran\Mksine\Providers\RoutesServiceProvider;
use Miran\Mksine\Providers\ThemeServiceProvider;
use Miran\Mksine\Support\FilesystemPath;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * Package entry point (Spatie package tools: config, views, translations, `routes/web.php`,
 * commands, publish tags). The work itself lives in small providers under `Providers/`.
 *
 * They are created and driven from here, in a fixed order, instead of being registered with the
 * application one by one:
 * - providers registered from inside another provider's `register()` boot *before* it, which would
 *   run them ahead of this package's own views, translations and web routes;
 * - listing them in `composer.json` would break hosts whose cached package manifest predates them.
 *
 * Publish tags stay here, because `vendor:publish --provider=` and `pathsToPublish()` key them by
 * this class.
 */
class MksineServiceProvider extends PackageServiceProvider
{
    public static string $name = 'mksine';

    public static string $viewNamespace = 'mksine';

    /**
     * Small providers in REGISTER order: plugins last, because registering their Filament panel
     * providers may resolve services the others bind.
     *
     * @var list<class-string<ServiceProvider>>
     */
    private const array REGISTER_ORDER = [
        CoreServiceProvider::class,
        LocalizationServiceProvider::class,
        AdminPanelServiceProvider::class,
        HookServiceProvider::class,
        ContentServiceProvider::class,
        ThemeServiceProvider::class,
        RoutesServiceProvider::class,
        ErrorPagesServiceProvider::class,
        PluginServiceProvider::class,
    ];

    /**
     * Small providers in BOOT order (the order the single provider used to run this code in):
     * plugins boot after content, theme views and Livewire components exist; hooks after plugins;
     * error pages last, after plugin exception renderers.
     *
     * @var list<class-string<ServiceProvider>>
     */
    private const array BOOT_ORDER = [
        CoreServiceProvider::class,
        LocalizationServiceProvider::class,
        RoutesServiceProvider::class,
        AdminPanelServiceProvider::class,
        ContentServiceProvider::class,
        ThemeServiceProvider::class,
        PluginServiceProvider::class,
        HookServiceProvider::class,
        ErrorPagesServiceProvider::class,
    ];

    /** @var array<class-string<ServiceProvider>, ServiceProvider> */
    private array $parts = [];

    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        $package->name(static::$name)
            ->hasCommands($this->getCommands())
            ->hasRoutes('web');

        $configFileName = $package->shortName();

        if (file_exists($package->basePath("/../config/{$configFileName}.php"))) {
            $package->hasConfigFile();
        }

        // Migrations are published directly in packageBooted() method
        // to support timestamped migration files instead of .stub files

        if (file_exists($package->basePath('/../resources/lang'))) {
            $package->hasTranslations();
        }

        if (file_exists($package->basePath('/../resources/views'))) {
            $package->hasViews(static::$viewNamespace);
        }
    }

    public function packageRegistered(): void
    {
        foreach (self::REGISTER_ORDER as $class) {
            $this->parts[$class] = new $class($this->app);
            $this->parts[$class]->register();
        }
    }

    public function packageBooted(): void
    {
        // Publish tags are only read by `vendor:publish`; walking the lang, font, stub and
        // migration folders on every web request was wasted file-system work.
        if ($this->app->runningInConsole()) {
            $this->registerPublishableLang();
            $this->registerPublishableFonts();
            $this->registerPublishableInstallerConfigs();
            $this->registerPublishableStubsAndMigrations();
        }

        foreach (self::BOOT_ORDER as $class) {
            $this->app->call([$this->parts[$class], 'boot']);
        }
    }

    /**
     * @return array<class-string<ServiceProvider>, ServiceProvider>
     */
    public function parts(): array
    {
        return $this->parts;
    }

    private function registerPublishableStubsAndMigrations(): void
    {
        foreach (app(Filesystem::class)->files(__DIR__ . '/../stubs/') as $file) {
            $this->publishes([
                $file->getRealPath() => base_path("stubs/mksine/{$file->getFilename()}"),
            ], 'mksine-stubs');
        }

        $migrationsPath = __DIR__ . '/../database/migrations';
        if (! file_exists($migrationsPath)) {
            return;
        }

        $publishArray = [];
        foreach (app(Filesystem::class)->files($migrationsPath) as $file) {
            $publishArray[$file->getRealPath()] = database_path('migrations/' . $file->getFilename());
        }

        if (! empty($publishArray)) {
            $this->publishes($publishArray, 'mksine-migrations');
        }
    }

    /**
     * @return array<class-string>
     */
    protected function getCommands(): array
    {
        return [
            MksineCommand::class,
            ArtisanCommand::class,
            MksineInstallCommand::class,
            DoctorCommand::class,
            ServerConfigCommand::class,
            ReleaseBuildCommand::class,
            DiscoverHooksCommand::class,
            GeoImportCommand::class,
            GeoMigrateLegacyIranCommand::class,
            GeoSyncCityNativeNamesCommand::class,
            // Plugin commands
            PluginListCommand::class,
            PluginInstallCommand::class,
            PluginMigrateCommand::class,
            PluginActivateCommand::class,
            PluginDeactivateCommand::class,
            PluginUninstallCommand::class,
            PluginDiscoverCommand::class,
            PluginPublishCommand::class,
            PluginPublishLangCommand::class,
            PluginMakeCommand::class,
            PluginMakeModelCommand::class,
            PluginMakeResourceCommand::class,
            PluginMakePageCommand::class,
            PluginMakeWidgetCommand::class,
            // Theme commands
            ThemeMakeCommand::class,
            ThemePublishCommand::class,
            ThemePublishLangCommand::class,
            // Updater: ZIP plugin/theme; Composer for core
            UpdatePluginCommand::class,
            UpdateThemeCommand::class,
            UpdateCoreCommand::class,
            RollbackPluginCommand::class,
            RollbackThemeCommand::class,
            ReleaseArchiveCommand::class,
            SignMarketplaceReleaseCommand::class,
            ConsoleRunDetachedCommand::class,
            CreateSuperAdminCommand::class,
            ContentScanCommand::class,
            PageCacheClearCommand::class,
            MediaConversionsCommand::class,
            FreshSuperAdminCommand::class,
            MigrateSmartCommand::class,
        ];
    }

    /**
     * @return array<string>
     */
    protected function getMigrations(): array
    {
        return [
            'create_media_table',
            'create_media_attachments_table',
            'create_mks_hooks_table',
            'create_posts_table',
            'create_categories_table',
            'create_category_post_table',
            'create_tags_table',
            'create_taggables_table',
        ];
    }

    /**
     * Register publishable font files: package fonts → public/fonts.
     * Run: php artisan vendor:publish --tag=mksine-fonts
     */
    private function registerPublishableFonts(): void
    {
        $fontsPath = realpath(__DIR__ . '/../resources/fonts/iranyekan');
        if (! $fontsPath || ! is_dir($fontsPath)) {
            return;
        }

        $publishArray = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($fontsPath, \RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $relative = FilesystemPath::relativeTo($fontsPath, $file->getPathname());
                $publishArray[$file->getPathname()] = public_path('fonts/iranyekan/' . $relative);
            }
        }

        if ($publishArray !== []) {
            $this->publishes($publishArray, 'mksine-fonts');
        }
    }

    /**
     * Register publishable installer configs (livewire + filament stubs).
     */
    private function registerPublishableInstallerConfigs(): void
    {
        $livewireConfig = __DIR__ . '/../config/livewire.php';
        if (file_exists($livewireConfig)) {
            $this->publishes([
                $livewireConfig => config_path('livewire.php'),
            ], 'mksine-livewire-config');
        }

        $filamentConfig = __DIR__ . '/../config/filament.php';
        if (file_exists($filamentConfig)) {
            $this->publishes([
                $filamentConfig => config_path('filament.php'),
            ], 'mksine-filament-config');
        }
    }

    /**
     * Register publishable translation files: package lang → project lang path.
     * Run: php artisan vendor:publish --tag=mksine-lang
     */
    private function registerPublishableLang(): void
    {
        if (! function_exists('lang_path')) {
            return;
        }

        $packageLang = realpath(__DIR__ . '/../resources/lang');
        if (! $packageLang || ! is_dir($packageLang)) {
            return;
        }

        $publishArray = [];
        foreach (
            array_merge(
                glob($packageLang . '/*/*.php') ?: [],
                glob($packageLang . '/*.json') ?: []
            ) as $absPath
        ) {
            $relative = FilesystemPath::relativeTo($packageLang, $absPath);
            $publishArray[$absPath] = lang_path($relative);
        }

        if ($publishArray !== []) {
            $this->publishes($publishArray, 'mksine-lang');
        }
    }
}
