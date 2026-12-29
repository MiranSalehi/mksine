<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

/**
 * Views shown in the admin panel, keyed by their path under resources/views.
 *
 * Filament's DisableBladeIconComponents middleware turns off `<x-heroicon-*>` in the panel. They
 * only work there when something resolves the view factory at boot (Flux does, a clean install has
 * nothing that does), so these views must use `<x-filament::icon>`.
 *
 * @return array<string, string>
 */
function mksinePanelViews(): array
{
    $root = dirname(__DIR__, 2) . '/resources/views';
    $views = [];

    foreach (File::allFiles($root) as $file) {
        $name = str_replace('\\', '/', $file->getRelativePathname());

        if (str_ends_with($name, '.blade.php') && ! str_starts_with($name, 'themes/')) {
            $views[$name] = $file->getPathname();
        }
    }

    return $views;
}

test('panel views compile when blade icon components are not registered', function (): void {
    $compiler = Blade::getFacadeRoot();
    $aliases = new ReflectionProperty($compiler, 'classComponentAliases');
    $registered = $aliases->getValue($compiler);
    $aliases->setValue($compiler, array_filter(
        $registered,
        fn (string $alias): bool => ! str_starts_with($alias, 'heroicon-'),
        ARRAY_FILTER_USE_KEY,
    ));

    $failures = [];

    try {
        expect(fn () => $compiler->compileString('<x-heroicon-o-photo />'))->toThrow(InvalidArgumentException::class);

        foreach (mksinePanelViews() as $name => $path) {
            try {
                $compiler->compileString(File::get($path));
            } catch (InvalidArgumentException $exception) {
                $failures[$name] = $exception->getMessage();
            }
        }
    } finally {
        $aliases->setValue($compiler, $registered);
    }

    expect($failures)->toBe([]);
});

test('panel views do not render icons through dynamic components', function (): void {
    $offenders = array_keys(array_filter(
        mksinePanelViews(),
        fn (string $path): bool => preg_match('/<x-dynamic-component\s[^>]*:component="[^"]*icon/i', File::get($path)) === 1,
    ));

    expect($offenders)->toBe([]);
});
