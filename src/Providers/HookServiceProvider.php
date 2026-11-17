<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Miran\Mksine\Core\Hooks\FormHookListenerInterface;
use Miran\Mksine\Core\Hooks\FormHookManager;
use Miran\Mksine\Core\Hooks\FormSlotHookListenerInterface;
use Miran\Mksine\Core\Hooks\HookAsyncDispatcherInterface;
use Miran\Mksine\Core\Hooks\HookFilterRegistry;
use Miran\Mksine\Core\Hooks\HookManager;
use Miran\Mksine\Core\Hooks\LaravelHookAsyncDispatcher;
use Miran\Mksine\Core\Hooks\PageHookManager;
use Miran\Mksine\Core\Hooks\ResourceHookManager;
use Miran\Mksine\Core\Hooks\TableHookListenerInterface;
use Miran\Mksine\Core\Hooks\TableHookManager;
use Miran\Mksine\MksineServiceProvider;
use Miran\Mksine\Support\DatabaseTables;
use Spatie\LaravelPackageTools\Package;

/**
 * Hook managers, default listeners, listeners stored in the database and the code-discovered form/table hooks fallback.
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class HookServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HookFilterRegistry::class, function () {
            return new HookFilterRegistry;
        });

        // Register async dispatcher only when queue is enabled (HookManager depends on interface, not Laravel)
        if (config('mksine.hooks.queue.enabled', true)) {
            $this->app->singleton(HookAsyncDispatcherInterface::class, LaravelHookAsyncDispatcher::class);
        }

        // Register HookManager as singleton (asyncDispatcher is null when queue disabled)
        $this->app->singleton(HookManager::class, function () {
            $asyncDispatcher = $this->app->bound(HookAsyncDispatcherInterface::class)
                ? $this->app->make(HookAsyncDispatcherInterface::class)
                : null;

            return new HookManager(null, null, null, $asyncDispatcher);
        });

        // Register FormHookManager as singleton
        $this->app->singleton(FormHookManager::class, function () {
            return new FormHookManager;
        });

        // Register TableHookManager as singleton
        $this->app->singleton(TableHookManager::class, function () {
            return new TableHookManager;
        });

        // Register ResourceHookManager as singleton
        $this->app->singleton(ResourceHookManager::class, function () {
            return new ResourceHookManager;
        });

        // Register PageHookManager as singleton
        $this->app->singleton(PageHookManager::class, function () {
            return new PageHookManager;
        });
    }

    public function boot(): void
    {
        // Register default listeners (always available, even without database)
        $this->registerDefaultListeners();

        // Load listeners and hooks from database and register them
        // This will override default listeners if they exist in database
        $this->loadListenersFromDatabase();

        // Fallback: If no form/table hooks in database, discover them from code
        // This ensures hooks work even if mks:discover hasn't been run yet
        $this->discoverFormAndTableHooksFallback();
    }

    /**
     * Register default listeners for the package.
     * These listeners are registered even if database is not ready.
     */
    protected function registerDefaultListeners(): void
    {
        // Default listeners can be registered here if needed
        // Form and table hooks are automatically discovered via discoverFormAndTableHooksFallback()
    }

    /**
     * Load listeners and hooks from database and register them.
     * Only registers items that exist in database, skipping default listeners
     * to prevent duplicate registration.
     */
    protected function loadListenersFromDatabase(): void
    {
        try {
            // Check if database connection is available and table exists
            if (! DatabaseTables::exists('mks_hooks')) {
                return;
            }

            $hookManager = app(HookManager::class);
            $formHookManager = app(FormHookManager::class);
            $tableHookManager = app(TableHookManager::class);

            // Get all registered listeners to check for duplicates
            $registeredListeners = $hookManager->getRegisteredListeners();

            $hooks = DB::table('mks_hooks')
                ->where('is_enabled', true)
                ->orderBy('priority')
                ->get();

            foreach ($hooks as $hook) {
                $listenerClass = $hook->listener_class;
                $hookType = $hook->hook_type ?? 'event'; // Default to 'event' for backward compatibility

                // Skip if listener class doesn't exist
                if (! class_exists($listenerClass)) {
                    continue;
                }

                switch ($hookType) {
                    case 'event':
                        $this->loadEventListener($hook, $hookManager, $registeredListeners);

                        break;
                    case 'form':
                        $this->loadFormHook($hook, $formHookManager);

                        break;
                    case 'form_slot':
                        $this->loadFormSlotHook($hook, $formHookManager);

                        break;
                    case 'table':
                        $this->loadTableHook($hook, $tableHookManager);

                        break;
                }
            }
        } catch (\Exception $e) {
            // Log warning instead of silent failure
            // This allows package to boot while providing visibility into issues
            if (app()->bound('log') && ! $this->isDatabaseBootstrapping($e)) {
                Log::warning('MKS CMS: Failed to load hooks from database', [
                    'error' => $e->getMessage(),
                    'context' => 'loadListenersFromDatabase',
                ]);
            }
        }
    }

    private function isDatabaseBootstrapping(\Exception $e): bool
    {
        $bootstrappingMessages = [
            'SQLSTATE[HY000]',
            'no such table',
            'Base table or view not found',
            'Unknown database',
            'Connection refused',
            'could not find driver',
        ];

        $message = $e->getMessage();
        foreach ($bootstrappingMessages as $bootstrapMessage) {
            if (str_contains($message, $bootstrapMessage)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Load event listener from database.
     *
     * @param  object  $hook
     */
    private function loadEventListener($hook, HookManager $hookManager, array $registeredListeners): void
    {
        $eventName = $hook->event_name;
        $listenerClass = $hook->listener_class;

        // Check if this listener is already registered for this event
        $alreadyRegistered = false;
        if (isset($registeredListeners[$eventName])) {
            foreach ($registeredListeners[$eventName] as $registered) {
                if ($registered['listener'] === $listenerClass) {
                    $alreadyRegistered = true;

                    break;
                }
            }
        }

        // Skip if already registered (e.g. from code). Priority and enabled state
        // still come from HookStateRepository + mks_hooks at dispatch time.
        if ($alreadyRegistered) {
            return;
        }

        $hookManager->register(
            $eventName,
            $listenerClass,
            $hook->priority
        );
    }

    /**
     * Load form hook from database.
     *
     * @param  object  $hook
     */
    private function loadFormHook($hook, FormHookManager $formHookManager): void
    {
        $formName = $hook->hook_name;
        $listenerClass = $hook->listener_class;

        if ($formName && class_exists($listenerClass)) {
            $formHookManager->extend($formName, [$listenerClass, 'extend']);
        }
    }

    /**
     * Load table hook from database.
     *
     * @param  object  $hook
     */
    private function loadTableHook($hook, TableHookManager $tableHookManager): void
    {
        $tableName = $hook->hook_name;
        $listenerClass = $hook->listener_class;

        if ($tableName && class_exists($listenerClass)) {
            $tableHookManager->extend($tableName, [$listenerClass, 'extend']);
        }
    }

    /**
     * Load form slot hook from database.
     *
     * @param  object  $hook
     */
    private function loadFormSlotHook($hook, FormHookManager $formHookManager): void
    {
        $listenerClass = $hook->listener_class;

        if (! class_exists($listenerClass) || ! is_subclass_of($listenerClass, FormSlotHookListenerInterface::class)) {
            return;
        }

        $formName = $listenerClass::getFormName();
        $position = $listenerClass::getPosition();
        $anchor = $listenerClass::getAnchor();
        $priority = (int) ($hook->priority ?? $listenerClass::getPriority());

        $formHookManager->extendSlot(
            $formName,
            $position,
            $anchor,
            [$listenerClass, 'handle'],
            $priority,
        );
    }

    /**
     * Fallback: Discover and register form/table hooks from code if not in database.
     * This ensures hooks work even if mks:discover hasn't been run yet.
     */
    protected function discoverFormAndTableHooksFallback(): void
    {
        try {
            // Check if database is available
            if (! DatabaseTables::exists('mks_hooks')) {
                // If no database, discover from code
                $this->discoverFormAndTableHooks();

                return;
            }

            $formHookManager = app(FormHookManager::class);
            $tableHookManager = app(TableHookManager::class);

            // If no form/table hooks are in the database, discover from code as fallback (one query).
            $hasStoredHooks = DB::table('mks_hooks')
                ->whereIn('hook_type', ['form', 'form_slot', 'table'])
                ->where('is_enabled', true)
                ->exists();

            if (! $hasStoredHooks) {
                $this->discoverFormAndTableHooks();
            }
        } catch (\Exception $e) {
            // Log warning for unexpected database errors
            if (app()->bound('log') && ! $this->isDatabaseBootstrapping($e)) {
                Log::warning('MKS CMS: Database error during hook discovery fallback', [
                    'error' => $e->getMessage(),
                    'context' => 'discoverFormAndTableHooksFallback',
                ]);
            }

            // If database error, discover from code as fallback
            $this->discoverFormAndTableHooks();
        }
    }

    /**
     * Discover and register form/table hooks automatically.
     * This method discovers classes implementing FormHookListenerInterface and TableHookListenerInterface.
     */
    protected function discoverFormAndTableHooks(): void
    {
        $listenersPath = dirname(__DIR__) . '/Core/Listeners';

        if (! is_dir($listenersPath)) {
            return;
        }

        $formHookManager = app(FormHookManager::class);
        $tableHookManager = app(TableHookManager::class);

        // Discover form hooks
        $formHooks = $this->discoverFormHooks($listenersPath);
        foreach ($formHooks as $formName => $listenerClass) {
            $formHookManager->extend($formName, [$listenerClass, 'extend']);
        }

        // Discover form slot hooks
        $formSlotHooks = $this->discoverFormSlotHooks($listenersPath);
        foreach ($formSlotHooks as $listenerClass) {
            if (! is_subclass_of($listenerClass, FormSlotHookListenerInterface::class)) {
                continue;
            }

            $formHookManager->extendSlot(
                $listenerClass::getFormName(),
                $listenerClass::getPosition(),
                $listenerClass::getAnchor(),
                [$listenerClass, 'handle'],
                $listenerClass::getPriority(),
            );
        }

        // Discover table hooks
        $tableHooks = $this->discoverTableHooks($listenersPath);
        foreach ($tableHooks as $tableName => $listenerClass) {
            $tableHookManager->extend($tableName, [$listenerClass, 'extend']);
        }
    }

    /**
     * Discover form hook listeners in the given directory.
     *
     * @return array<string, string> Array of [formName => listenerClass]
     */
    private function discoverFormHooks(string $path): array
    {
        $hooks = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path)
        );
        $phpFiles = new \RegexIterator($iterator, '/^.+\.php$/i', \RegexIterator::GET_MATCH);

        $fileCount = 0;
        foreach ($phpFiles as $file) {
            $fileCount++;
            $filePath = $file[0];
            $className = $this->getClassNameFromFile($filePath);
            if (! $className) {
                continue;
            }

            $fullClassName = $this->getFullClassName($filePath, $className);
            if (! $fullClassName || ! class_exists($fullClassName)) {
                continue;
            }

            $reflection = new \ReflectionClass($fullClassName);
            if ($reflection->implementsInterface(FormHookListenerInterface::class)) {
                try {
                    $formName = $fullClassName::getFormName();
                    $hooks[$formName] = $fullClassName;
                } catch (\Exception $e) {
                    // Skip if getFormName() fails
                }
            }
        }

        return $hooks;
    }

    /**
     * Discover form slot hook listeners in the given directory.
     *
     * @return list<class-string<FormSlotHookListenerInterface>>
     */
    private function discoverFormSlotHooks(string $path): array
    {
        $hooks = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path)
        );
        $phpFiles = new \RegexIterator($iterator, '/^.+\.php$/i', \RegexIterator::GET_MATCH);

        foreach ($phpFiles as $file) {
            $filePath = $file[0];
            $className = $this->getClassNameFromFile($filePath);
            if (! $className) {
                continue;
            }

            $fullClassName = $this->getFullClassName($filePath, $className);
            if (! $fullClassName || ! class_exists($fullClassName)) {
                continue;
            }

            $reflection = new \ReflectionClass($fullClassName);
            if ($reflection->implementsInterface(FormSlotHookListenerInterface::class)) {
                $hooks[] = $fullClassName;
            }
        }

        return $hooks;
    }

    /**
     * Discover table hook listeners in the given directory.
     *
     * @return array<string, string> Array of [tableName => listenerClass]
     */
    private function discoverTableHooks(string $path): array
    {
        $hooks = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path)
        );
        $phpFiles = new \RegexIterator($iterator, '/^.+\.php$/i', \RegexIterator::GET_MATCH);

        $fileCount = 0;
        foreach ($phpFiles as $file) {
            $fileCount++;
            $filePath = $file[0];
            $className = $this->getClassNameFromFile($filePath);
            if (! $className) {
                continue;
            }

            $fullClassName = $this->getFullClassName($filePath, $className);
            if (! $fullClassName || ! class_exists($fullClassName)) {
                continue;
            }

            $reflection = new \ReflectionClass($fullClassName);
            if ($reflection->implementsInterface(TableHookListenerInterface::class)) {
                try {
                    $tableName = $fullClassName::getTableName();
                    $hooks[$tableName] = $fullClassName;
                } catch (\Exception $e) {
                    // Skip if getTableName() fails
                }
            }
        }

        return $hooks;
    }

    /**
     * Get class name from PHP file.
     */
    private function getClassNameFromFile(string $filePath): ?string
    {
        $content = file_get_contents($filePath);

        // Match class declaration, but exclude comments and strings
        // Pattern: class ClassName (with optional extends/implements)
        // Must be on its own line or after namespace/use statements
        if (preg_match('/^\s*class\s+(\w+)(?:\s+extends|\s+implements|\s*\{|\s*$)/m', $content, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Get full class name from file path.
     */
    private function getFullClassName(string $filePath, string $className): ?string
    {
        $content = file_get_contents($filePath);

        // Try to match namespace (handle both with and without declare)
        if (preg_match('/namespace\s+([^;]+);/', $content, $matches)) {
            $fullClassName = $matches[1] . '\\' . $className;

            // Verify class exists
            if (class_exists($fullClassName)) {
                return $fullClassName;
            }

            // Try to autoload
            if (spl_autoload_functions()) {
                spl_autoload_call($fullClassName);
                if (class_exists($fullClassName)) {
                    return $fullClassName;
                }
            }
        }

        return null;
    }
}
