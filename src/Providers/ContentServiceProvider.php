<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use Illuminate\Support\ServiceProvider;
use Miran\Mksine\Core\Content\ContentTypeRegistry;
use Miran\Mksine\Core\Content\ContentTypeRoutes;
use Miran\Mksine\Core\Hooks\MenuItemSourceManager;
use Miran\Mksine\Core\Hooks\MenuLocationManager;
use Miran\Mksine\Core\MenuItemSources\CategoryMenuItemSource;
use Miran\Mksine\Core\MenuItemSources\CustomLinkMenuItemSource;
use Miran\Mksine\Core\MenuItemSources\PageMenuItemSource;
use Miran\Mksine\Core\MenuItemSources\PostMenuItemSource;
use Miran\Mksine\Core\MenuItemSources\TagMenuItemSource;
use Miran\Mksine\Core\PageBuilder\BuilderMediaIndex;
use Miran\Mksine\Core\PageBuilder\ComponentRegistry;
use Miran\Mksine\Core\PageBuilder\Components\AccordionComponent;
use Miran\Mksine\Core\PageBuilder\Components\AudioComponent;
use Miran\Mksine\Core\PageBuilder\Components\ButtonComponent;
use Miran\Mksine\Core\PageBuilder\Components\CallToActionComponent;
use Miran\Mksine\Core\PageBuilder\Components\CardComponent;
use Miran\Mksine\Core\PageBuilder\Components\ColumnsComponent;
use Miran\Mksine\Core\PageBuilder\Components\ContainerInsetComponent;
use Miran\Mksine\Core\PageBuilder\Components\DividerComponent;
use Miran\Mksine\Core\PageBuilder\Components\FeatureListComponent;
use Miran\Mksine\Core\PageBuilder\Components\GridLayoutComponent;
use Miran\Mksine\Core\PageBuilder\Components\HeadingComponent;
use Miran\Mksine\Core\PageBuilder\Components\HeroComponent;
use Miran\Mksine\Core\PageBuilder\Components\ImageComponent;
use Miran\Mksine\Core\PageBuilder\Components\SectionRefComponent;
use Miran\Mksine\Core\PageBuilder\Components\SliderComponent;
use Miran\Mksine\Core\PageBuilder\Components\SpacerComponent;
use Miran\Mksine\Core\PageBuilder\Components\TabsComponent;
use Miran\Mksine\Core\PageBuilder\Components\TextComponent;
use Miran\Mksine\Core\PageBuilder\Components\VideoComponent;
use Miran\Mksine\Core\PageBuilder\Livewire\PageBuilder;
use Miran\Mksine\Core\PageBuilder\TemplateRegistry;
use Miran\Mksine\Core\PageBuilder\Templates\AboutPageTemplate;
use Miran\Mksine\Core\PageBuilder\Templates\BlankTemplate;
use Miran\Mksine\Core\PageBuilder\Templates\ContactPageTemplate;
use Miran\Mksine\Core\PageBuilder\Templates\LandingPageTemplate;
use Miran\Mksine\Core\PageBuilder\Templates\ServicesPageTemplate;
use Miran\Mksine\Core\Shortcodes\ContentRenderer;
use Miran\Mksine\Core\Shortcodes\RegisterCoreShortcodes;
use Miran\Mksine\Core\Shortcodes\ShortcodeProcessor;
use Miran\Mksine\Core\Shortcodes\ShortcodeRegistry;
use Miran\Mksine\MksineServiceProvider;
use Miran\Mksine\Models\Media;
use Miran\Mksine\Models\Menu;
use Miran\Mksine\Models\Page;
use Miran\Mksine\Services\MenuService;
use Miran\Mksine\Support\Frontend\FrontendAdminBar;
use Miran\Mksine\Support\Frontend\FrontendAdminBarContextResolver;
use Miran\Mksine\Support\Frontend\RegisterFrontendAdminBarCoreItems;

/**
 * Content and storefront services: shortcodes, menus, content types, page builder registries and the frontend admin bar.
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class ContentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ShortcodeRegistry::class, function () {
            return new ShortcodeRegistry;
        });

        $this->app->singleton(ShortcodeProcessor::class, function ($app) {
            return new ShortcodeProcessor(
                $app->make(ShortcodeRegistry::class),
                $app,
            );
        });

        $this->app->singleton(ContentRenderer::class, function ($app) {
            return new ContentRenderer(
                $app->make(ShortcodeProcessor::class),
                $app->make(ShortcodeRegistry::class),
            );
        });

        // Register MenuItemSourceManager as singleton
        // Register MenuItemSourceManager as singleton
        $this->app->singleton(MenuItemSourceManager::class, function () {
            return new MenuItemSourceManager;
        });

        $this->app->singleton(ContentTypeRegistry::class);

        // Register MenuLocationManager as singleton
        $this->app->singleton(MenuLocationManager::class, function () {
            return new MenuLocationManager;
        });

        // Register MenuService as singleton
        $this->app->singleton(MenuService::class, function () {
            return new MenuService;
        });

        $this->app->singleton(FrontendAdminBarContextResolver::class);
        $this->app->singleton(FrontendAdminBar::class);

        $this->app->scoped(BuilderMediaIndex::class);

        // Register ComponentRegistry as singleton for PageBuilder
        $this->app->singleton(ComponentRegistry::class, function () {
            $registry = new ComponentRegistry;

            // Register default components
            $registry->registerMany([
                // Content (Simple)
                HeadingComponent::class,
                TextComponent::class,
                FeatureListComponent::class,

                // Media
                ImageComponent::class,
                VideoComponent::class,
                AudioComponent::class,
                SliderComponent::class,

                // Layout
                SpacerComponent::class,
                DividerComponent::class,
                ColumnsComponent::class,
                GridLayoutComponent::class,
                ContainerInsetComponent::class,
                CardComponent::class,
                SectionRefComponent::class,
                HeroComponent::class,
                TabsComponent::class,

                // Interactive
                ButtonComponent::class,
                CallToActionComponent::class,
                AccordionComponent::class,
            ]);

            return $registry;
        });

        // Register Page Builder Templates
        $this->app->singleton(TemplateRegistry::class, function () {
            $registry = new TemplateRegistry;

            $registry->register('landing-page', LandingPageTemplate::config());
            $registry->register('about-us', AboutPageTemplate::config());
            $registry->register('contact', ContactPageTemplate::config());
            $registry->register('services', ServicesPageTemplate::config());
            $registry->register('blank', BlankTemplate::config());

            return $registry;
        });
    }

    public function boot(): void
    {
        // Register default Menu Item Sources
        $this->registerDefaultMenuItemSources();

        $this->registerFrontendAdminBar();

        $this->registerShortcodes();

        $this->app->booted(function (): void {
            ContentTypeRoutes::register();
        });
    }

    /**
     * Register default menu item sources.
     */
    protected function registerDefaultMenuItemSources(): void
    {
        $sourceManager = app(MenuItemSourceManager::class);

        // Register core sources
        $sourceManager->register('custom_link', new CustomLinkMenuItemSource);
        $sourceManager->register('category', new CategoryMenuItemSource);
        $sourceManager->register('tag', new TagMenuItemSource);
        $sourceManager->register('page', new PageMenuItemSource);
        $sourceManager->register('post', new PostMenuItemSource);
    }

    protected function registerFrontendAdminBar(): void
    {
        app(RegisterFrontendAdminBarCoreItems::class)->register();

        theme_add_action('layout.body_start', function (): string {
            return app(FrontendAdminBar::class)->render();
        }, priority: 1);
    }

    protected function registerShortcodes(): void
    {
        app(RegisterCoreShortcodes::class)->register();
    }
}
