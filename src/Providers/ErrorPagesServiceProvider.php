<?php

declare(strict_types=1);

namespace Miran\Mksine\Providers;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;
use Miran\Mksine\Http\StorefrontNotFoundResponder;
use Miran\Mksine\Mksine;
use Miran\Mksine\MksineServiceProvider;
use Miran\Mksine\Models\Page;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * MKSine 403 page and storefront 404 responses. Booted last so it is added after plugin exception renderers, as before.
 *
 * Run by {@see MksineServiceProvider} in a fixed order (not registered with the
 * application on its own), so the boot order stays what it was in the single provider.
 */
final class ErrorPagesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->registerHttpErrorViews();
    }

    /**
     * Check if exception is due to database bootstrapping (expected during migrations).
     */
    private function registerHttpErrorViews(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if (! method_exists($handler, 'renderable')) {
                return;
            }

            $handler->renderable(function (\Throwable $e, $request) {
                if (! $e instanceof HttpExceptionInterface) {
                    return null;
                }

                if ($e->getStatusCode() === 404) {
                    return StorefrontNotFoundResponder::response($request);
                }

                if ($e->getStatusCode() !== 403) {
                    return null;
                }

                if (is_file(resource_path('views/errors/403.blade.php'))) {
                    return null;
                }

                return response()->view('mksine::errors.403', [
                    'exception' => $e,
                    'message' => $e->getMessage(),
                    'currentUrl' => $request->fullUrl(),
                ], 403, $e->getHeaders());
            });
        });
    }
}
