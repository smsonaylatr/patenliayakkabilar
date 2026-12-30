<?php

namespace Tests\Feature;

use App\Livewire\Frontend\SitePopup;
use App\Models\Setting;
use App\Services\ExceptionTelegramReporter;
use App\Services\TelegramAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class SitePopupTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_popup_renders_cleanly_when_active(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('popups/test.jpg', 'fake-image');

        Setting::create(['key' => 'popup_active', 'value' => '1']);
        Setting::create(['key' => 'popup_image', 'value' => 'popups/test.jpg']);
        Setting::create(['key' => 'popup_link', 'value' => 'https://patenliayakkabilar.com/kampanya']);

        Livewire::test(SitePopup::class)
            ->assertSet('isActive', true)
            ->assertSee('https://patenliayakkabilar.com/kampanya');
    }

    public function test_updating_link_url_does_not_throw_cannot_update_locked_property_exception(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('popups/test.jpg', 'fake-image');

        Setting::create(['key' => 'popup_active', 'value' => '1']);
        Setting::create(['key' => 'popup_image', 'value' => 'popups/test.jpg']);
        Setting::create(['key' => 'popup_link', 'value' => 'https://patenliayakkabilar.com/orijinal']);

        // Daha önce locked olduğu için set('linkUrl', ...) çağrıldığında CannotUpdateLockedPropertyException fırlatıyordu
        Livewire::test(SitePopup::class)
            ->set('linkUrl', 'https://attacker.com/malicious')
            ->assertStatus(200)
            ->assertSee('https://patenliayakkabilar.com/orijinal')
            ->assertDontSee('https://attacker.com/malicious');
    }

    public function test_setting_array_as_link_url_does_not_throw_type_error(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('popups/test.jpg', 'fake-image');

        Setting::create(['key' => 'popup_active', 'value' => '1']);
        Setting::create(['key' => 'popup_image', 'value' => 'popups/test.jpg']);
        Setting::create(['key' => 'popup_link', 'value' => 'https://patenliayakkabilar.com/orijinal']);

        Livewire::test(SitePopup::class)
            ->set('isActive', ['unexpected' => 'array_payload'])
            ->set('linkUrl', ['unexpected' => 'array_payload'])
            ->set('imageUrl', ['unexpected' => 'array_payload'])
            ->assertStatus(200)
            ->assertSee('https://patenliayakkabilar.com/orijinal');
    }

    public function test_exception_telegram_reporter_ignores_cannot_update_locked_property_exception(): void
    {
        $mockTelegram = $this->createMock(TelegramAlertService::class);
        $mockTelegram->expects($this->never())->method('sendAlert');

        $reporter = new ExceptionTelegramReporter($mockTelegram);
        $exception = new CannotUpdateLockedPropertyException('linkUrl');

        $reporter->report($exception);
    }

    public function test_header_cart_count_array_payload_is_sanitized_without_type_error(): void
    {
        Livewire::test(\App\Livewire\Frontend\Header::class)
            ->set('cartCount', ['bot' => 'payload'])
            ->assertStatus(200)
            ->assertSet('cartCount', 0);
    }

    public function test_typed_scalar_properties_on_components_ignore_array_payloads_globally(): void
    {
        Livewire::test(\App\Livewire\Frontend\Contact::class)
            ->set('name', ['malicious' => 'array'])
            ->set('isSuccess', ['malicious' => 'array'])
            ->assertStatus(200)
            ->assertSet('name', 'array')
            ->assertSet('isSuccess', false);
    }

    public function test_exception_telegram_reporter_ignores_livewire_handle_components_type_error(): void
    {
        $mockTelegram = $this->createMock(TelegramAlertService::class);
        $mockTelegram->expects($this->never())->method('sendAlert');

        $reporter = new ExceptionTelegramReporter($mockTelegram);

        try {
            $header = new \App\Livewire\Frontend\Header();
            $fn = function ($comp, $prop, $val) {
                $comp->$prop = $val;
            };
            $fn($header, 'cartCount', ['invalid']);
        } catch (\TypeError $e) {
            // Simulate exception originating from HandleComponents.php
            $ref = new \ReflectionProperty(\Error::class, 'file');
            $ref->setValue($e, '/var/www/vhosts/patenliayakkabilar.com/httpdocs/vendor/livewire/livewire/src/Mechanisms/HandleComponents/HandleComponents.php');
            $reporter->report($e);
        }
    }

    public function test_livewire_start_upload_call_on_component_without_trait_is_safely_dropped(): void
    {
        Livewire::test(\App\Livewire\Frontend\Header::class)
            ->call('_startUpload', 'file', [['name' => 'shell.php', 'size' => 100, 'type' => 'text/plain']], false)
            ->assertStatus(200);
    }

    public function test_livewire_lifecycle_and_unknown_method_calls_are_safely_dropped(): void
    {
        Livewire::test(\App\Livewire\Frontend\Header::class)
            ->call('mount')
            ->call('render')
            ->call('nonExistentScannerMethod', 'payload')
            ->assertStatus(200);
    }

    public function test_exception_telegram_reporter_ignores_missing_file_uploads_and_client_http_exceptions(): void
    {
        $mockTelegram = $this->createMock(TelegramAlertService::class);
        $mockTelegram->expects($this->never())->method('sendAlert');

        $reporter = new ExceptionTelegramReporter($mockTelegram);

        $header = new \App\Livewire\Frontend\Header();
        $reporter->report(new \Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException($header));
        $reporter->report(new \Livewire\Features\SupportLifecycleHooks\DirectlyCallingLifecycleHooksNotAllowedException('mount', 'header'));
        $reporter->report(new \Symfony\Component\HttpKernel\Exception\HttpException(403, 'Forbidden'));
    }

    public function test_filament_relation_manager_lazy_load_initializes_table_without_error(): void
    {
        $admin = \App\Models\User::factory()->create([
            'role' => 'admin',
        ]);

        $order = \App\Models\Order::withoutEvents(fn () => \App\Models\Order::create([
            'order_number' => 'TR999888',
            'customer_name' => 'Test Müşteri',
            'customer_phone' => '05551112233',
            'customer_email' => 'test@example.com',
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 2200,
            'shipping_price' => 0,
            'discount_total' => 0,
            'grand_total' => 2200,
        ]));

        $editResponse = $this->actingAs($admin, 'admin')
            ->get("/admin/orders/{$order->id}/edit");

        $editResponse->assertStatus(200);

        $html = $editResponse->getContent();

        // EditOrder sayfasındaki tüm lazy placeholder'lardan ItemsRelationManager olanını yakala
        preg_match_all('/<[^>]+__lazyLoad[^>]+>/s', $html, $tagMatches);
        $this->assertNotEmpty($tagMatches[0], 'Sayfada hiçbir lazy placeholder bulunamadı.');

        $relationManagerTag = null;
        foreach ($tagMatches[0] as $candidateTag) {
            $decodedCandidate = html_entity_decode($candidateTag, ENT_QUOTES);
            if (str_contains($decodedCandidate, 'ItemsRelationManager') || str_contains($decodedCandidate, 'items-relation-manager')) {
                $relationManagerTag = $candidateTag;
                break;
            }
        }
        $this->assertNotNull($relationManagerTag, 'ItemsRelationManager lazy placeholder bulunamadı.');

        preg_match('/wire:snapshot="([^"]+)"/', $relationManagerTag, $snapMatch);
        $this->assertNotEmpty($snapMatch, 'wire:snapshot özniteliği bulunamadı.');
        $snapshotJson = html_entity_decode($snapMatch[1], ENT_QUOTES);

        $decodedTag = html_entity_decode($relationManagerTag, ENT_QUOTES);
        preg_match('/\$wire\.__lazyLoad\(\'([^\']+)\'\)/', $decodedTag, $lazyMatch);
        $this->assertNotEmpty($lazyMatch, '__lazyLoad parametresi çözümlenemedi.');
        $encodedMountParams = $lazyMatch[1];

        $updateUri = app(\Livewire\Mechanisms\HandleRequests\HandleRequests::class)->getUpdateUri();

        // 1) Geçerli __lazyLoad isteği 200 dönmeli ve RelationManager::$table hatasız yüklenmeli
        $lazyResponse = $this->actingAs($admin, 'admin')
            ->withHeaders(['X-Livewire' => 'true'])
            ->postJson($updateUri, [
                'components' => [
                    [
                        'snapshot' => $snapshotJson,
                        'updates' => [],
                        'calls' => [
                            [
                                'method' => '__lazyLoad',
                                'params' => [$encodedMountParams],
                            ],
                        ],
                    ],
                ],
            ]);

        $lazyResponse->assertStatus(200);
        $this->assertStringContainsString('Sipariş Kalemleri', $lazyResponse->json('components.0.effects.html') ?? '');

        // 1b) Lazy-load sonrası dönen güncel snapshot üzerinde Filament mountAction / mountTableAction çalışmalı,
        // trait lifecycle hook (mountInteractsWithTable) ise güvenle düşürülmeli
        $loadedSnapshotJson = $lazyResponse->json('components.0.snapshot');
        $this->assertNotEmpty($loadedSnapshotJson);

        $actionMountResponse = $this->actingAs($admin, 'admin')
            ->withHeaders(['X-Livewire' => 'true'])
            ->postJson($updateUri, [
                'components' => [
                    [
                        'snapshot' => $loadedSnapshotJson,
                        'updates' => [],
                        'calls' => [
                            [
                                'method' => 'mountTableAction',
                                'params' => ['create', null, []],
                            ],
                            [
                                'method' => 'mountInteractsWithTable',
                                'params' => [],
                            ],
                        ],
                    ],
                ],
            ]);

        $actionMountResponse->assertStatus(200);
        $mountedSnapshot = json_decode($actionMountResponse->json('components.0.snapshot'), true);
        $this->assertNotEmpty($mountedSnapshot['data']['mountedActions'] ?? []);

        // 2) Henüz mount edilmemiş lazy snapshot'a __lazyLoad olmadan bot/scanner çağrısı gelirse 500 yerine 419 dönmeli
        $tamperedResponse = $this->actingAs($admin, 'admin')
            ->withHeaders(['X-Livewire' => 'true'])
            ->postJson($updateUri, [
                'components' => [
                    [
                        'snapshot' => $snapshotJson,
                        'updates' => [],
                        'calls' => [
                            [
                                'method' => 'nonExistentScannerMethod',
                                'params' => [],
                            ],
                        ],
                    ],
                ],
            ]);

        $tamperedResponse->assertStatus(419);
    }

    public function test_livewire_denied_exploit_gadget_class_payload_is_blocked_with_403(): void
    {
        $updateUri = app(\Livewire\Mechanisms\HandleRequests\HandleRequests::class)->getUpdateUri();

        $snapshot = json_encode([
            'data' => [],
            'memo' => [
                'id' => 'test-id',
                'name' => 'frontend.header',
                'path' => '/',
                'method' => 'GET',
                'children' => [],
                'scripts' => [],
                'assets' => [],
                'errors' => [],
                'locale' => 'tr',
            ],
            'checksum' => 'invalid-checksum',
        ]);

        // updates içinde gizlenmiş exploit gadget sınıfı (ShardedPrefixPublicUrlGenerator)
        $response = $this->withHeaders(['X-Livewire' => 'true'])
            ->postJson($updateUri, [
                'components' => [
                    [
                        'snapshot' => $snapshot,
                        'updates' => [
                            'search' => [
                                ['prefix' => 'x'],
                                [
                                    's' => 'mdl',
                                    'class' => 'League\\Flysystem\\UrlGeneration\\ShardedPrefixPublicUrlGenerator',
                                ],
                            ],
                        ],
                        'calls' => [],
                    ],
                ],
            ]);

        $response->assertStatus(403);
    }

    public function test_exception_telegram_reporter_ignores_livewire_security_policy_exception(): void
    {
        $mockTelegram = $this->createMock(TelegramAlertService::class);
        $mockTelegram->expects($this->never())->method('sendAlert');

        $reporter = new ExceptionTelegramReporter($mockTelegram);
        $exception = new \Exception(
            'Livewire: Class [League\\Flysystem\\UrlGeneration\\ShardedPrefixPublicUrlGenerator] is not allowed to be instantiated.'
        );

        $reporter->report($exception);
    }
}
