<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Throwable;
use Carbon\Carbon;

class ExceptionTelegramReporter
{
    protected $telegramAlertService;

    public function __construct(TelegramAlertService $telegramAlertService)
    {
        $this->telegramAlertService = $telegramAlertService;
    }

    public function report(Throwable $e, ?Request $request = null): void
    {
        $ignoredExceptions = [
            ValidationException::class,
            AuthenticationException::class,
            ModelNotFoundException::class,
            NotFoundHttpException::class,
            TokenMismatchException::class,
            ThrottleRequestsException::class,
            CannotUpdateLockedPropertyException::class,
            \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException::class,
            \Livewire\Exceptions\PublicPropertyNotFoundException::class,
            \Livewire\Exceptions\PropertyNotFoundException::class,
            \Livewire\Exceptions\MethodNotFoundException::class,
            \Livewire\Exceptions\EventHandlerDoesNotExist::class,
            \Livewire\Exceptions\MissingRulesException::class,
            \Livewire\Exceptions\PayloadTooLargeException::class,
            \Livewire\Exceptions\TooManyComponentsException::class,
            \Livewire\Exceptions\TooManyCallsException::class,
            \Livewire\Exceptions\MaxNestingDepthExceededException::class,
            \Livewire\Exceptions\LivewireReleaseTokenMismatchException::class,
            \Livewire\Exceptions\ComponentNotFoundException::class,
            \Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException::class,
            \Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException::class,
            \Livewire\Features\SupportFileUploads\FileNotPreviewableException::class,
            \Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException::class,
            \Livewire\Features\SupportComputed\CannotCallComputedDirectlyException::class,
            \Livewire\Features\SupportReactiveProps\CannotMutateReactivePropException::class,
        ];

        foreach ($ignoredExceptions as $ignoredClass) {
            if ($e instanceof $ignoredClass) {
                return;
            }
        }

        // Ignore all 4xx client HTTP exceptions (400, 401, 403, 404, 405, 419, 422, 429, etc.)
        if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $e->getStatusCode() < 500) {
            return;
        }

        // Ignore bot/scanner payload tampering TypeErrors/ValueErrors inside Livewire core
        if (
            ($e instanceof \TypeError || $e instanceof \ValueError) &&
            (
                str_contains($e->getFile(), 'HandleComponents.php') ||
                str_contains($e->getFile(), 'vendor/livewire/livewire') ||
                str_contains($e->getFile(), 'vendor\\livewire\\livewire')
            )
        ) {
            return;
        }

        // Ignore blocked exploit-gadget class attempts caught by Livewire SecurityPolicy
        if (
            (
                str_contains($e->getFile(), 'SecurityPolicy.php') &&
                (
                    str_contains($e->getFile(), 'vendor/livewire/livewire') ||
                    str_contains($e->getFile(), 'vendor\\livewire\\livewire')
                )
            ) ||
            (
                str_starts_with($e->getMessage(), 'Livewire: Class [') &&
                str_ends_with($e->getMessage(), '] is not allowed to be instantiated.')
            )
        ) {
            return;
        }

        // Check if error was reported in the last 15 minutes (Atomic lock with Cache::add)
        $errorHash = md5($e->getMessage() . $e->getFile() . $e->getLine());
        $cacheKey = 'telegram_error_report_' . $errorHash;

        // Cache::add atomically returns false if the key already exists
        if (!Cache::add($cacheKey, true, now()->addMinutes(15))) {
            return;
        }

        $errorMessage = htmlspecialchars(mb_substr($e->getMessage(), 0, 500), ENT_QUOTES, 'UTF-8');
        $exceptionClass = htmlspecialchars(get_class($e), ENT_QUOTES, 'UTF-8');
        $file = htmlspecialchars($e->getFile(), ENT_QUOTES, 'UTF-8');
        $line = $e->getLine();
        
        $url = $request ? htmlspecialchars($request->fullUrl(), ENT_QUOTES, 'UTF-8') : 'N/A';
        $method = $request ? $request->method() : 'N/A';
        $ip = $request ? $request->ip() : 'N/A';
        $userAgent = $request ? htmlspecialchars(mb_substr($request->userAgent() ?? '', 0, 100), ENT_QUOTES, 'UTF-8') : 'N/A';
        
        $timestamp = Carbon::now('Europe/Istanbul')->format('d.m.Y H:i:s');

        $message = "🚨 <b>HATA BİLDİRİMİ</b>\n\n";
        $message .= "<b>Sınıf:</b> <code>{$exceptionClass}</code>\n";
        $message .= "<b>Mesaj:</b> <code>{$errorMessage}</code>\n";
        $message .= "<b>Dosya:</b> <code>{$file}:{$line}</code>\n\n";
        $message .= "<b>URL:</b> {$url}\n";
        $message .= "<b>Metot:</b> {$method}\n";
        $message .= "<b>IP:</b> {$ip}\n";
        $message .= "<b>User Agent:</b> {$userAgent}\n";
        $message .= "<b>Tarih:</b> {$timestamp}";

        $this->telegramAlertService->sendAlert($message);
    }
}
