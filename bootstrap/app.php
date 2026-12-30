<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->web(append: [
            \App\Http\Middleware\TrackCustomerActivity::class,
            \App\Http\Middleware\CaptureGoogleClickId::class,
            \App\Http\Middleware\CaptureTrafficSource::class,
        ]);
        $middleware->validateCsrfTokens(except: [
            'payment/paytr/webhook',
            'api/n8n/blog-publish',
            'api/porego/*',
            'api/presence/*',
            'api/coupon/*',
            'api/telegram/webhook',
            'admin/logout',
            'logout',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([
            \Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException::class,
            \Livewire\Features\SupportFileUploads\FileNotPreviewableException::class,
            \Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException::class,
            \Livewire\Features\SupportComputed\CannotCallComputedDirectlyException::class,
            \Livewire\Features\SupportReactiveProps\CannotMutateReactivePropException::class,
            \Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class,
            \Livewire\Exceptions\PublicPropertyNotFoundException::class,
            \Livewire\Exceptions\PropertyNotFoundException::class,
            \Livewire\Exceptions\MethodNotFoundException::class,
            \Livewire\Exceptions\EventHandlerDoesNotExist::class,
            \Livewire\Exceptions\LivewireReleaseTokenMismatchException::class,
            \Livewire\Exceptions\PayloadTooLargeException::class,
            \Livewire\Exceptions\TooManyComponentsException::class,
            \Livewire\Exceptions\TooManyCallsException::class,
            \Livewire\Exceptions\MaxNestingDepthExceededException::class,
            \Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException::class,
        ]);

        $exceptions->dontReportWhen(function (Throwable $e) {
            return str_starts_with($e->getMessage(), 'Livewire: Class [')
                && str_ends_with($e->getMessage(), '] is not allowed to be instantiated.');
        });

        $exceptions->report(function (Throwable $e) {
            try {
                $request = request();
                app(\App\Services\ExceptionTelegramReporter::class)->report($e, $request);
            } catch (\Throwable $reportException) {
                // Telegram raporlama hatası ana hatayı engellememeli
                \Illuminate\Support\Facades\Log::error('Telegram error reporter failed: ' . $reportException->getMessage());
            }
        });
    })->create();
