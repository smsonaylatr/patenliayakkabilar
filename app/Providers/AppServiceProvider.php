<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Database\Eloquent\Model;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\SchemaService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::unguard();

        // Mlevent\Fatura kütüphanesi için yedek autoloader
        if (!class_exists(\Mlevent\Fatura\Models\InvoiceModel::class)) {
            spl_autoload_register(function ($class) {
                if (str_starts_with($class, 'Mlevent\\Fatura\\')) {
                    $relative = str_replace('Mlevent\\Fatura\\', '', $class);
                    $file = base_path('vendor/mlevent/fatura/src/' . str_replace('\\', '/', $relative) . '.php');
                    if (file_exists($file)) {
                        require_once $file;
                    }
                }
            });

            $helpersFile = base_path('vendor/mlevent/fatura/src/Utils/Helpers.php');
            if (file_exists($helpersFile)) {
                require_once $helpersFile;
            }
        }

        \App\Models\Product::observe(\App\Observers\ProductObserver::class);
        \App\Models\ContactMessage::observe(\App\Observers\ContactMessageObserver::class);

        // Mail event subscriber — gönderilen tüm e-postaları loglar
        \Illuminate\Support\Facades\Event::subscribe(\App\Listeners\MailEventSubscriber::class);

        // Livewire global payload güvenlik filtresi (Bot/Scanner TypeError ve Locked property manipülasyon koruması)
        $this->registerLivewirePayloadSanitizer();

        // Ürün başlıklarından ve slug'lardan "Spor" kelimesini temizle + Search Console / Sitemap / SEO senkronize et
        if (!$this->app->runningInConsole()) {
            try {
                if (!\Illuminate\Support\Facades\Cache::get('shoe_remove_spor_and_gsc_v4_applied')) {
                    $applied = \App\Models\Setting::where('key', 'shoe_remove_spor_and_gsc_v4_applied')->value('value');
                    if ($applied !== '1') {
                        app(\App\Services\GoogleSearchConsoleService::class)->syncAll(false);
                        \App\Models\Setting::updateOrCreate(
                            ['key' => 'shoe_remove_spor_and_gsc_v4_applied'],
                            ['value' => '1']
                        );
                    }
                    \Illuminate\Support\Facades\Cache::forever('shoe_remove_spor_and_gsc_v4_applied', true);
                }

                // Ürün tanıtım (description) alanındaki yazıları kaldırıp yalnızca tanıtım görsellerini bırak
                if (!\Illuminate\Support\Facades\Cache::get('shoe_visual_only_description_v1_applied')) {
                    $visualApplied = \App\Models\Setting::where('key', 'shoe_visual_only_description_v1_applied')->value('value');
                    if ($visualApplied !== '1') {
                        \App\Models\Product::stripTextFromAllDescriptions();
                        \App\Models\Setting::updateOrCreate(
                            ['key' => 'shoe_visual_only_description_v1_applied'],
                            ['value' => '1']
                        );
                    }
                    \Illuminate\Support\Facades\Cache::forever('shoe_visual_only_description_v1_applied', true);
                }
            } catch (\Throwable) {
                // Veritabanı henüz hazır değilse sessizce geç
            }
        }
    }

    /**
     * Livewire update isteklerinde botların veya güvenlik tarayıcılarının
     * skaler/dizi alanlara geçersiz tip göndererek TypeError fırlatmasını,
     * #[Locked]/#[Reactive] alanları manipüle etmesini veya
     * WithFileUploads olmayan componentlere _startUpload / lifecycle hook
     * çağrısı göndermesini hydration öncesinde engeller ve temizler.
     */
    protected function registerLivewirePayloadSanitizer(): void
    {
        if (!function_exists('\\Livewire\\on')) {
            return;
        }

        \Livewire\on('request', function ($payload) {
            return function ($payload) {
                if (!is_array($payload)) {
                    return $payload;
                }

                foreach ($payload as $idx => $componentPayload) {
                    if (!is_array($componentPayload)) {
                        continue;
                    }

                    $snapshotJson = $componentPayload['snapshot'] ?? null;
                    if (!is_string($snapshotJson)) {
                        continue;
                    }

                    $snapshot = json_decode($snapshotJson, true);
                    if (!is_array($snapshot)) {
                        continue;
                    }

                    // Bilinen tehlikeli/exploit gadget sınıflarını (SecurityPolicy denylist)
                    // hydration öncesinde tespit edip 403 ile reddet (500 Exception oluşmasını önler)
                    if (
                        $this->containsDeniedLivewireClass($componentPayload['updates'] ?? null) ||
                        $this->containsDeniedLivewireClass($componentPayload['calls'] ?? null) ||
                        $this->containsDeniedLivewireClass($snapshot['data'] ?? null)
                    ) {
                        abort(403);
                    }

                    $isUnloadedLazy = array_key_exists('lazyLoaded', $snapshot['memo'] ?? [])
                        && $snapshot['memo']['lazyLoaded'] === false;

                    $hasUpdates = !empty($componentPayload['updates']) && is_array($componentPayload['updates']);
                    $hasCalls = !empty($componentPayload['calls']) && is_array($componentPayload['calls']);

                    if (!$hasUpdates && !$hasCalls && !$isUnloadedLazy) {
                        continue;
                    }

                    $componentName = $snapshot['memo']['name'] ?? null;
                    if (!is_string($componentName)) {
                        continue;
                    }

                    try {
                        $componentClass = app('livewire.finder')->resolveClassComponentClassName($componentName);
                        if (!$componentClass || !class_exists($componentClass)) {
                            continue;
                        }
                        $reflection = new \ReflectionClass($componentClass);
                    } catch (\Throwable) {
                        continue;
                    }

                    if ($hasUpdates) {
                        $payload[$idx]['updates'] = $this->sanitizeLivewireUpdates($componentPayload['updates'], $reflection);
                    }

                    if ($hasCalls) {
                        $payload[$idx]['calls'] = $this->sanitizeLivewireCalls($componentPayload['calls'], $reflection, $isUnloadedLazy);
                    }

                    // Henüz mount edilmemiş lazy component'e geçerli bir __lazyLoad çağrısı olmadan
                    // istek gelirse (bot/scanner manipülasyonu), uninitialized property 500 hatasını önle
                    if ($isUnloadedLazy) {
                        $hasValidLazyLoad = false;
                        foreach ($payload[$idx]['calls'] ?? [] as $call) {
                            if (
                                is_array($call) &&
                                ($call['method'] ?? null) === '__lazyLoad' &&
                                !empty($call['params'][0]) &&
                                is_string($call['params'][0])
                            ) {
                                $hasValidLazyLoad = true;
                                break;
                            }
                        }

                        if (!$hasValidLazyLoad) {
                            abort(419);
                        }
                    }
                }

                return $payload;
            };
        });
    }

    /**
     * Livewire payload içinde (updates, calls, snapshot data) SecurityPolicy
     * denylist'teki tehlikeli bir sınıfın sentetik tuple olarak gönderilip
     * gönderilmediğini özyinelemeli olarak kontrol eder.
     */
    protected function containsDeniedLivewireClass(mixed $node, int $depth = 0): bool
    {
        if (!is_array($node) || $depth > 25) {
            return false;
        }

        if (
            count($node) === 2 &&
            array_key_exists(0, $node) &&
            array_key_exists(1, $node) &&
            is_array($node[1]) &&
            isset($node[1]['s'], $node[1]['class']) &&
            is_string($node[1]['class'])
        ) {
            $class = $node[1]['class'];
            foreach (\Livewire\Mechanisms\HandleComponents\SecurityPolicy::getDeniedClasses() as $denied) {
                if (is_a($class, $denied, true)) {
                    return true;
                }
            }
        }

        foreach ($node as $value) {
            if (is_array($value) && $this->containsDeniedLivewireClass($value, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Livewire component property güncellemelerini doğrular ve temizler.
     */
    protected function sanitizeLivewireUpdates(array $updates, \ReflectionClass $reflection): array
    {
        $cleanUpdates = [];

        foreach ($updates as $path => $value) {
            if (!is_string($path)) {
                continue;
            }

            $segments = explode('.', $path);
            $rootProp = $segments[0];

            if (!$reflection->hasProperty($rootProp)) {
                $cleanUpdates[$path] = $value;
                continue;
            }

            $prop = $reflection->getProperty($rootProp);
            if (!$prop->isPublic() || $prop->isStatic()) {
                continue;
            }

            // #[Locked] ve #[Reactive] attribute kontrolü — istemciden gelen güncellemeyi sessizce düşür
            $isProtected = false;
            foreach ($prop->getAttributes() as $attr) {
                $attrName = $attr->getName();
                if (
                    is_a($attrName, \Livewire\Features\SupportLockedProperties\BaseLocked::class, true) ||
                    is_a($attrName, \Livewire\Features\SupportReactiveProps\BaseReactive::class, true)
                ) {
                    $isProtected = true;
                    break;
                }
            }
            if ($isProtected) {
                continue;
            }

            $type = $prop->getType();
            if ($type instanceof \ReflectionNamedType) {
                $typeName = $type->getName();
                $scalarTypes = ['int', 'float', 'string', 'bool'];

                if (in_array($typeName, $scalarTypes, true)) {
                    // Skaler bir alana nokta notasyonuyla (örn: cartCount.foo) erişilmeye çalışılıyorsa engelle
                    if (count($segments) > 1) {
                        continue;
                    }

                    // Skaler bir alana array veya object gönderilmişse uygun skaler tipe dönüştür veya düşür
                    if (is_array($value) || is_object($value)) {
                        $first = is_array($value) ? reset($value) : null;
                        $value = match ($typeName) {
                            'string' => (is_string($first) || is_numeric($first)) ? trim((string) $first) : '',
                            'int' => is_numeric($first) ? (int) $first : 0,
                            'float' => is_numeric($first) ? (float) $first : 0.0,
                            'bool' => (bool) $first,
                        };
                    } elseif ($value !== null && $value !== '') {
                        $value = match ($typeName) {
                            'int' => is_numeric($value) ? (int) $value : 0,
                            'float' => is_numeric($value) ? (float) $value : 0.0,
                            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                            'string' => (string) $value,
                        };
                    }
                } elseif ($typeName === 'array' && count($segments) === 1 && !is_array($value)) {
                    // Array alana skaler veya null (nullable değilse) gönderilmişse düşür
                    if ($value !== null || !$type->allowsNull()) {
                        continue;
                    }
                }
            }

            $cleanUpdates[$path] = $value;
        }

        return $cleanUpdates;
    }

    /**
     * Livewire component method çağrılarını doğrular ve bot/scanner
     * manipülasyonlarını (_startUpload, lifecycle hook'ları, var olmayan/gizli metodlar) düşürür.
     */
    protected function sanitizeLivewireCalls(array $calls, \ReflectionClass $reflection, bool $isUnloadedLazy = false): array
    {
        $cleanCalls = [];
        $lifecycleExact = ['boot', 'booted', 'mount', 'hydrate', 'dehydrate', 'updating', 'updated', 'rendering', 'rendered', 'exception', 'render', 'scriptSrc'];

        $traitLifecycleHooks = [];
        foreach (class_uses_recursive($reflection->getName()) as $trait) {
            $traitBase = class_basename($trait);
            $traitLifecycleHooks["mount{$traitBase}"] = true;
            $traitLifecycleHooks["boot{$traitBase}"] = true;
            $traitLifecycleHooks["booted{$traitBase}"] = true;
            $traitLifecycleHooks["initialize{$traitBase}"] = true;
        }

        foreach ($calls as $call) {
            if (!is_array($call) || empty($call['method']) || !is_string($call['method'])) {
                continue;
            }

            if (isset($call['params']) && !is_array($call['params'])) {
                continue;
            }

            $method = $call['method'];

            // Livewire dahili sihirli çağrıları ($refresh, $set, $toggle, $dispatch, __dispatch, __lazyLoad, __lazyLoadIsland vb.)
            if (
                str_starts_with($method, '$') ||
                in_array($method, ['__dispatch', '__lazyLoad', '__lazyLoadIsland'], true)
            ) {
                if ($method === '__lazyLoad') {
                    if (!$isUnloadedLazy || empty($call['params'][0]) || !is_string($call['params'][0])) {
                        continue;
                    }
                } elseif ($method === '__dispatch') {
                    if (!isset($call['params'][0]) || !is_string($call['params'][0]) || (isset($call['params'][1]) && !is_array($call['params'][1]))) {
                        continue;
                    }
                } elseif ($method === '__lazyLoadIsland') {
                    if (!isset($call['metadata']['island']) || !is_array($call['metadata']['island'])) {
                        continue;
                    }
                }

                $cleanCalls[] = $call;
                continue;
            }

            // Lifecycle hook ve render çağrılarını (trait hook'ları dahil: mountInteractsWithTable vb.) engelle;
            // Filament'in mountAction / mountTableAction / mountTableBulkAction çağrılarına ise izin ver.
            if (
                in_array($method, $lifecycleExact, true) ||
                isset($traitLifecycleHooks[$method]) ||
                preg_match('/^(hydrate|dehydrate|updating|updated)[A-Z_]/', $method) === 1
            ) {
                continue;
            }

            // PHP magic metodlarını engelle
            if (str_starts_with($method, '__')) {
                continue;
            }

            // Componentte tanımlı olmayan metodları (örn. WithFileUploads olmadan _startUpload) engelle
            if (!$reflection->hasMethod($method)) {
                continue;
            }

            $refMethod = $reflection->getMethod($method);
            if (!$refMethod->isPublic() || $refMethod->isStatic()) {
                continue;
            }

            // Livewire base Component sınıfına ait dahili public metodların doğrudan çağrılmasını engelle
            if (in_array($refMethod->getDeclaringClass()->getName(), [\Livewire\Component::class, 'Livewire\\Volt\\Component'], true)) {
                continue;
            }

            // #[Computed] metodlarının doğrudan çağrılmasını engelle
            $isComputed = false;
            foreach ($refMethod->getAttributes() as $attr) {
                if (is_a($attr->getName(), \Livewire\Features\SupportComputed\BaseComputed::class, true)) {
                    $isComputed = true;
                    break;
                }
            }
            if ($isComputed) {
                continue;
            }

            $cleanCalls[] = $call;
        }

        return $cleanCalls;
    }
}
