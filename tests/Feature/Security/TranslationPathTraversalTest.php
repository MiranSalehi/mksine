<?php

declare(strict_types=1);

use App\Models\User;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Miran\Mksine\Core\Plugins\PluginDiscovery;
use Miran\Mksine\Core\Plugins\PluginManager;
use Miran\Mksine\Core\Theme\ThemeData;
use Miran\Mksine\Core\Theme\ThemeManager;
use Miran\Mksine\Core\Translation\AdminTranslationManager;
use Miran\Mksine\Core\Translation\TranslationFileManager;
use Miran\Mksine\Core\Updater\SuperAdminGate;
use Miran\Mksine\Filament\Pages\Languages;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const TRANSLATION_TRAVERSAL_LOCALE = '../../../../secret';

/**
 * A throwaway app root with one plugin, one theme and a PHP file outside every lang directory.
 */
beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/mksine-translations-' . uniqid('', true);
    $this->secret = $this->root . '/app/secret/canary.php';
    $this->pluginLang = $this->root . '/app/plugins/demo-lang/resources/lang';
    $this->themeLang = $this->root . '/app/themes/demo-theme/resources/lang';

    foreach ([$this->pluginLang . '/en', $this->themeLang . '/en', $this->root . '/app/lang/en', dirname($this->secret)] as $directory) {
        File::ensureDirectoryExists($directory);
    }

    File::put($this->root . '/app/plugins/demo-lang/plugin.php', "<?php return ['id' => 'demo-lang', 'name' => 'Demo', 'version' => '1.0.0'];");
    File::put($this->pluginLang . '/en/messages.php', "<?php return ['hello' => 'world'];");
    File::put($this->themeLang . '/en/messages.php', "<?php return ['hello' => 'world'];");
    File::put($this->root . '/app/lang/en/app.php', "<?php return ['a' => 'b'];");
    File::put($this->secret, "<?php return ['key' => 'CANARY'];");

    app()->useLangPath($this->root . '/app/lang');
    app()->instance(PluginManager::class, new PluginManager(
        new PluginDiscovery([$this->root . '/app/plugins'], $this->root . '/discovery.php')
    ));

    $themes = Mockery::mock(ThemeManager::class)->makePartial();
    $themes->shouldReceive('discover')->andReturn(collect([
        'demo-theme' => ThemeData::fromJson(['name' => 'Demo'], 'demo-theme', $this->root . '/app/themes/demo-theme', 'project'),
    ]));
    app()->instance(ThemeManager::class, $themes);

    app()->forgetInstance(TranslationFileManager::class);
    app()->forgetInstance(AdminTranslationManager::class);

    $this->files = fn (): array => collect(File::allFiles($this->root))
        ->mapWithKeys(fn (SplFileInfo $file): array => [$file->getPathname() => File::get($file->getPathname())])
        ->sortKeys()
        ->all();
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

function translationEditor(): User
{
    $permission = (string) array_key_first(FilamentShield::getPages()[Languages::class]['permissions']);
    $role = Role::findOrCreate('ztest-translator', 'web');
    $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));

    return User::factory()->create()->assignRole($role);
}

dataset('extension sources', ['plugin' => 'plugin:demo-lang', 'theme' => 'theme:demo-theme']);

test('translation editors cannot read or overwrite php files outside the lang directories', function (string $source): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $user = translationEditor();
    $this->actingAs($user);
    expect(SuperAdminGate::check($user))->toBeFalse();

    app(PluginManager::class)->initialize();
    $before = ($this->files)();

    $page = Livewire::test(Languages::class)
        ->assertOk()
        ->set('data.locale', TRANSLATION_TRAVERSAL_LOCALE)
        ->set('data.source', $source)
        ->set('data.file', 'canary');

    expect(json_encode($page->get('data.translations')))->not->toContain('CANARY');

    $page->set('data.translations', ['key' => 'overwritten'])
        ->call('saveTranslations')
        ->assertNotified(__('mksine::languages.save_failed'));

    expect(($this->files)())->toBe($before);
})->with('extension sources');

test('invalid locales are rejected for every source', function (string $source, string $locale): void {
    $manager = app(AdminTranslationManager::class);
    app(PluginManager::class)->initialize();
    $before = ($this->files)();

    expect($manager->getTranslations($locale, $source, 'canary'))->toBe([])
        ->and(fn () => $manager->setTranslations($locale, $source, 'canary', ['key' => 'overwritten']))
        ->toThrow(InvalidArgumentException::class)
        ->and(($this->files)())->toBe($before);
})->with([
    'plugin' => 'plugin:demo-lang',
    'theme' => 'theme:demo-theme',
    'app' => 'app',
])->with([
    'traversal' => TRANSLATION_TRAVERSAL_LOCALE,
    'nested traversal' => 'en/' . TRANSLATION_TRAVERSAL_LOCALE,
    'current directory' => '.',
    'empty' => '',
    'trailing newline' => "en\n",
]);

test('a symlinked locale directory cannot lead out of the lang directory', function (string $source): void {
    $manager = app(AdminTranslationManager::class);
    $lang = str_starts_with($source, 'plugin:') ? $this->pluginLang : $this->themeLang;
    symlink(dirname($this->secret), $lang . '/fa');

    expect($manager->getTranslations('fa', $source, 'canary'))->toBe([])
        ->and(fn () => $manager->setTranslations('fa', $source, 'canary', ['key' => 'overwritten']))
        ->toThrow(InvalidArgumentException::class)
        ->and(File::get($this->secret))->toContain('CANARY');
})->with('extension sources');

test('nothing is written when the published copy would leave the lang directory', function (): void {
    File::ensureDirectoryExists($this->root . '/app/lang/vendor/demo-lang');
    symlink(dirname($this->secret), $this->root . '/app/lang/vendor/demo-lang/en');

    expect(fn () => app(AdminTranslationManager::class)->setTranslations('en', 'plugin:demo-lang', 'messages', ['hello' => 'changed']))
        ->toThrow(InvalidArgumentException::class)
        ->and(File::get($this->pluginLang . '/en/messages.php'))->toContain('world')
        ->and(File::exists(dirname($this->secret) . '/messages.php'))->toBeFalse();
});

test('valid locales are still saved to the source and the published copy', function (string $source, string $locale): void {
    $manager = app(AdminTranslationManager::class);

    $manager->setTranslations($locale, $source, 'messages', ['hello' => 'saved', 'nested.key' => 'value']);

    $published = $this->root . '/app/lang/vendor/' . str_replace(['plugin:', 'theme:'], ['', 'theme-'], $source);
    $lang = str_starts_with($source, 'plugin:') ? $this->pluginLang : $this->themeLang;

    expect($manager->getTranslations($locale, $source, 'messages'))->toBe(['hello' => 'saved', 'nested.key' => 'value'])
        ->and(File::get($published . "/{$locale}/messages.php"))->toBe(File::get($lang . "/{$locale}/messages.php"));
})->with('extension sources')->with(['existing locale' => 'en', 'new locale' => 'pt_BR']);
