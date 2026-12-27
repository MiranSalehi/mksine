<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use Filament\PanelRegistry;
use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Assets\Asset;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\ServiceProvider;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Miran\Mksine\Core\Appearance\AppearanceRenderer;
use Miran\Mksine\Core\Appearance\AppearanceRepository;
use Miran\Mksine\Core\Appearance\PrintColors;
use Miran\Mksine\Core\Hooks\SettingsTabManager;
use Miran\Mksine\Core\PageBuilder\Livewire\ComponentEditor;
use Miran\Mksine\Core\PageBuilder\Livewire\PageBuilder;
use Miran\Mksine\Filament\Support\AdminMenu\AdminMenuOverrides;
use Miran\Mksine\Filament\Support\FilamentPanelDashboard;
use Miran\Mksine\Livewire\Frontend\CategoryList;
use Miran\Mksine\Livewire\Frontend\CategoryShow;
use Miran\Mksine\Livewire\Frontend\EntryList;
use Miran\Mksine\Livewire\Frontend\EntryShow;
use Miran\Mksine\Livewire\Frontend\FrontendResolver;
use Miran\Mksine\Livewire\Frontend\Home;
use Miran\Mksine\Livewire\Frontend\PageShow;
use Miran\Mksine\Livewire\Frontend\PostComments;
use Miran\Mksine\Livewire\Frontend\PostList;
use Miran\Mksine\Livewire\Frontend\PostShow;
use Miran\Mksine\Livewire\Frontend\TagList;
use Miran\Mksine\Livewire\Frontend\TagShow;
use Miran\Mksine\Livewire\MediaPickerModal;
use Miran\Mksine\Livewire\MyAppearance;
use Miran\Mksine\Mksine;
use Miran\Mksine\MksinePlugin;
use Miran\Mksine\MksineServiceProvider;
use Miran\Mksine\Models\Menu;
use Miran\Mksine\Models\Page;
use Miran\Mksine\Testing\TestsMksine;
use Spatie\LaravelPackageTools\Package;

/**
 * Filament side: assets, icons, script data, the CKEditor bootstrap, Livewire components, the dashboard swap, the admin menu overrides and the admin appearance.
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class AdminPanelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->afterResolving(PanelRegistry::class, function (PanelRegistry $registry): void {
            foreach ($registry->all() as $panel) {
                FilamentPanelDashboard::replaceHostDefaultDashboard($panel);
            }
        });

        // Register SettingsTabManager for extensible Settings page tabs
        $this->app->singleton(SettingsTabManager::class, function () {
            return new SettingsTabManager;
        });

        // Admin menu overrides: the setting is read at most once per request.
        $this->app->scoped(AdminMenuOverrides::class);

        // Admin look (company + personal): read once per request.
        $this->app->scoped(AppearanceRepository::class);
        $this->app->scoped(AppearanceRenderer::class);
        $this->app->scoped(PrintColors::class);
    }

    public function boot(): void
    {
        // Asset Registration
        FilamentAsset::register(
            $this->getAssets(),
            $this->getAssetPackageName()
        );

        // Plugin assets (must run before filament:assets for CLI publish)
        MksinePlugin::registerPluginAssets();

        FilamentAsset::registerScriptData(
            $this->getScriptData(),
            $this->getAssetPackageName()
        );

        // Icon Registration
        FilamentIcon::register($this->getIcons());

        FilamentView::registerRenderHook(
            'panels::head.end',
            function (): string {
                return view('mksine::partials.ckeditor-bootstrap')->render();
            }
        );

        // Register Livewire Components (Livewire 3 aliases + Livewire 4 namespaces)
        $this->registerMksineLivewireComponents();

        // Livewire testing helpers are only needed under test.
        if ($this->app->runningUnitTests()) {
            Testable::mixin(new TestsMksine);
        }
    }

    protected function getAssetPackageName(): ?string
    {
        return 'miran/mksine';
    }

    /**
     * @return array<Asset>
     */
    protected function getAssets(): array
    {
        $assets = [];

        $cssPath = dirname(__DIR__) . '/../resources/dist/mksine.css';
        $jsPath = dirname(__DIR__) . '/../resources/dist/mksine.js';
        $ckeditorCssPath = dirname(__DIR__) . '/../resources/dist/mks-ckeditor-field.css';
        $ckeditorFilamentCssPath = dirname(__DIR__) . '/../resources/css/mks-ckeditor-filament-overrides.css';
        $ckeditorJsPath = dirname(__DIR__) . '/../resources/dist/mks-ckeditor-field.js';

        if (file_exists($ckeditorCssPath)) {
            // Loaded by the field itself (x-load-css), not on every admin page.
            $assets[] = Css::make('mks-ckeditor-field', $ckeditorCssPath)->loadedOnRequest();
        }

        if (file_exists($ckeditorFilamentCssPath)) {
            $assets[] = Css::make('mks-ckeditor-filament', $ckeditorFilamentCssPath)->loadedOnRequest();
        }

        if (file_exists($ckeditorJsPath)) {
            // 1.2 MB (337 KB gzip): loaded by the field itself (x-load-js), not on every admin page.
            $assets[] = Js::make('mks-ckeditor-field', $ckeditorJsPath)->loadedOnRequest();
        }

        if (file_exists($cssPath)) {
            // Loaded via PanelsRenderHook::STYLES_AFTER so panel theme.css cannot
            // override our Tailwind dark: utilities (bg-white wins when theme loads last).
            $assets[] = Css::make('mksine-styles', $cssPath)->loadedOnRequest();
        }

        if (file_exists($jsPath)) {
            $assets[] = Js::make('mksine-scripts', $jsPath);
        }

        $consoleTerminalJs = dirname(__DIR__) . '/../resources/js/admin-console-terminal.js';
        if (file_exists($consoleTerminalJs)) {
            $assets[] = Js::make('mksine-console-terminal', $consoleTerminalJs);
        }

        $jalaliDateTimePickerCss = dirname(__DIR__) . '/../resources/css/jalali-date-time-picker.css';
        if (file_exists($jalaliDateTimePickerCss)) {
            $assets[] = Css::make('mks-jalali-date-time-picker', $jalaliDateTimePickerCss);
        }

        $jalaliDateTimePickerJs = dirname(__DIR__) . '/../resources/dist/jalali-date-time-picker.js';
        if (file_exists($jalaliDateTimePickerJs)) {
            $assets[] = AlpineComponent::make('jalali-date-time-picker', $jalaliDateTimePickerJs);
        }

        return $assets;
    }

    /**
     * @return array<string>
     */
    /**
     * @return array<string, mixed>
     */
    protected function getScriptData(): array
    {
        return [];
    }

    /**
     * @return array<string>
     */
    protected function getIcons(): array
    {
        return [];
    }

    /**
     * Register MKSine Livewire components for Livewire 3 and 4.
     *
     * Livewire 4 resolves `package::name` only via {@see Livewire::addNamespace()};
     * explicit {@see Livewire::component()} aliases with `::` are ignored by the finder.
     * Livewire 3 has no addNamespace API and relies on Livewire::component().
     */
    protected function registerMksineLivewireComponents(): void
    {
        $pageBuilderComponents = [
            'mksine::page-builder' => PageBuilder::class,
            'mksine::component-editor' => ComponentEditor::class,
        ];

        $legacyAliases = [
            'mksine::media-picker-modal' => MediaPickerModal::class,
            'mksine::my-appearance' => MyAppearance::class,
            'mksine::frontend.home' => Home::class,
            'mksine::frontend.category-list' => CategoryList::class,
            'mksine::frontend.category-show' => CategoryShow::class,
            'mksine::frontend.tag-list' => TagList::class,
            'mksine::frontend.tag-show' => TagShow::class,
            'mksine::frontend.post-list' => PostList::class,
            'mksine::frontend.post-show' => PostShow::class,
            'mksine::frontend.post-comments' => PostComments::class,
            'mksine::frontend.page-show' => PageShow::class,
            'mksine::frontend.entry-list' => EntryList::class,
            'mksine::frontend.entry-show' => EntryShow::class,
            'mksine::frontend.frontend-resolver' => FrontendResolver::class,
            ...$pageBuilderComponents,
        ];

        if (method_exists(Livewire::getFacadeRoot(), 'addNamespace')) {
            Livewire::addNamespace(
                namespace: 'mksine',
                classNamespace: 'Miran\\Mksine\\Livewire',
                classPath: dirname(__DIR__) . '/Livewire',
                classViewPath: dirname(__DIR__) . '/../resources/views/livewire',
            );

            // Page builder lives under Core\PageBuilder\Livewire, not Livewire\.
            Livewire::resolveMissingComponent(
                fn (string $name): ?string => $pageBuilderComponents[$name] ?? null
            );

            return;
        }

        foreach ($legacyAliases as $name => $class) {
            Livewire::component($name, $class);
        }
    }
}
