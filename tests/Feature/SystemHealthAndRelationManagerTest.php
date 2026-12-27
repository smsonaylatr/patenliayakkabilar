<?php

namespace Tests\Feature;

use App\Filament\Pages\PaymentSettings;
use App\Filament\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Resources\ContactMessages\Pages\EditContactMessage;
use App\Filament\Resources\GiveawayEntries\Pages\EditGiveawayEntry;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\ImagesRelationManager;
use App\Livewire\Frontend\Checkout;
use App\Models\ContactMessage;
use App\Models\GiveawayEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\TestCase;

class SystemHealthAndRelationManagerTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::create([
            'name' => 'Admin User',
            'email' => 'admin@patenliayakkabilar.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
        ]);
    }

    public function test_product_edit_page_and_lazy_relation_manager_load_via_livewire_update_without_uninitialized_table_error(): void
    {
        $admin = $this->createAdmin();

        $product = Product::create([
            'name' => 'Panter Labubu Işıklı Patenli Ayakkabı',
            'slug' => 'panter-labubu-isikli-patenli-ayakkabi',
            'price' => 1999.00,
            'stock' => 10,
            'status' => true,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/panter-labubu.webp',
            'sort_order' => 0,
        ]);

        // 1. Render actual GET /admin/products/{id}/edit page (mounts lazy placeholder for ImagesRelationManager)
        $response = $this->actingAs($admin, 'admin')
            ->get("/admin/products/{$product->id}/edit");

        $response->assertStatus(200);
        $html = $response->getContent();

        // Extract the lazy placeholder wire:snapshot and __lazyLoad encoded parameter from HTML
        preg_match_all('/<[^>]+__lazyLoad[^>]+>/s', $html, $tagMatches);
        $this->assertNotEmpty($tagMatches[0]);

        $rmTag = null;
        foreach ($tagMatches[0] as $candidateTag) {
            $decoded = html_entity_decode($candidateTag, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (str_contains($decoded, 'ImagesRelationManager') || str_contains($decoded, 'images-relation-manager')) {
                $rmTag = $candidateTag;
                break;
            }
        }
        $this->assertNotNull($rmTag);

        preg_match('/wire:snapshot="([^"]+)"/', $rmTag, $snapMatch);
        $snapshotJson = html_entity_decode($snapMatch[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $decodedRmTag = html_entity_decode($rmTag, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        preg_match('/\$wire\.__lazyLoad\(\'([^\']+)\'\)/', $decodedRmTag, $lazyMatch);
        $encodedLazyParams = $lazyMatch[1];

        // 2. Simulate the browser's exact POST to Livewire update endpoint with __lazyLoad
        $updateUri = app(HandleRequests::class)->getUpdateUri();

        $lazyResponse = $this->actingAs($admin, 'admin')
            ->withHeaders(['X-Livewire' => 'true'])
            ->postJson($updateUri, [
                'components' => [
                    [
                        'snapshot' => $snapshotJson,
                        'updates' => [],
                        'calls' => [
                            [
                                'path' => '',
                                'method' => '__lazyLoad',
                                'params' => [$encodedLazyParams],
                            ],
                        ],
                    ],
                ],
            ]);

        $lazyResponse->assertStatus(200);
        $lazyHtml = $lazyResponse->json('components.0.effects.html');
        $this->assertNotEmpty($lazyHtml);
        $this->assertStringContainsString('Ürün Görselleri', $lazyHtml);

        // 3. Tampered request to unloaded lazy snapshot WITHOUT __lazyLoad is rejected with 419 (not 500)
        $tamperedResponse = $this->actingAs($admin, 'admin')
            ->withHeaders(['X-Livewire' => 'true'])
            ->postJson($updateUri, [
                'components' => [
                    [
                        'snapshot' => $snapshotJson,
                        'updates' => [],
                        'calls' => [
                            [
                                'path' => '',
                                'method' => 'nonExistentBotMethod',
                                'params' => [],
                            ],
                        ],
                    ],
                ],
            ]);

        $tamperedResponse->assertStatus(419);
    }

    public function test_images_relation_manager_component_renders_directly(): void
    {
        $admin = $this->createAdmin();
        $product = Product::create([
            'name' => 'Test Patenli Ayakkabı',
            'slug' => 'test-patenli-ayakkabi',
            'price' => 1500,
            'stock' => 5,
            'status' => true,
        ]);

        Livewire::actingAs($admin, 'admin')
            ->withoutLazyLoading()
            ->test(ImagesRelationManager::class, [
                'ownerRecord' => $product,
                'pageClass' => EditProduct::class,
            ])
            ->assertSuccessful()
            ->assertSee('Ürün Görselleri');
    }

    public function test_payment_settings_loads_and_saves_state_correctly(): void
    {
        $admin = $this->createAdmin();

        Setting::updateOrCreate(['key' => 'cod_enabled'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'cod_extra_fee'], ['value' => '250']);
        Setting::updateOrCreate(['key' => 'credit_card_enabled'], ['value' => '1']);
        Setting::updateOrCreate(['key' => 'wire_transfer_enabled'], ['value' => '0']);

        Livewire::actingAs($admin, 'admin')
            ->test(PaymentSettings::class)
            ->assertSet('data.cod_enabled', true)
            ->assertSet('data.cod_extra_fee', '250')
            ->assertSet('data.credit_card_enabled', true)
            ->assertSet('data.wire_transfer_enabled', false)
            ->set('data.cod_extra_fee', '175')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertEquals('175', Setting::get('cod_extra_fee'));
    }

    public function test_fixed_filament_resource_forms_render_without_missing_class_errors(): void
    {
        $admin = $this->createAdmin();

        Livewire::actingAs($admin, 'admin')
            ->test(CreateCampaign::class)
            ->assertSuccessful();

        $contact = ContactMessage::create([
            'name' => 'Test Müşteri',
            'email' => 'musteri@test.com',
            'subject' => 'Beden Sorusu',
            'message' => '36 numara stokta var mı?',
            'is_read' => false,
        ]);

        Livewire::actingAs($admin, 'admin')
            ->test(EditContactMessage::class, ['record' => $contact->id])
            ->assertSuccessful();

        $giveaway = GiveawayEntry::create([
            'ticket_code' => 'PA-2026-0001',
            'name' => 'Ayşe Yılmaz',
            'instagram_username' => '@ayseyilmaz',
            'phone' => '05551112233',
            'email' => 'ayse@test.com',
            'shoe_size' => '35',
            'city' => 'İstanbul',
            'district' => 'Kadıköy',
            'address' => 'Test Sokak No:1',
            'kvkk_consent' => true,
            'sms_consent' => true,
        ]);

        Livewire::actingAs($admin, 'admin')
            ->test(EditGiveawayEntry::class, ['record' => $giveaway->id])
            ->assertSuccessful();
    }

    public function test_checkout_decrement_stock_for_variantless_product_resolves_product_model(): void
    {
        $product = Product::create([
            'name' => 'Koruyucu Kask ve Dizlik Seti',
            'slug' => 'koruyucu-kask-ve-dizlik-seti',
            'requires_size' => false,
            'price' => 499.00,
            'stock' => 8,
            'status' => true,
        ]);

        $order = Order::create([
            'order_number' => 'TR999888',
            'customer_name' => 'Mehmet Demir',
            'customer_email' => 'mehmet@test.com',
            'customer_phone' => '05551234567',
            'status' => 'pending',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 499.00,
            'grand_total' => 499.00,
        ]);

        OrderItem::withoutEvents(function () use ($order, $product) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'product_variant_id' => null,
                'product_name' => $product->name,
                'quantity' => 2,
                'unit_price' => 499.00,
                'total_price' => 998.00,
            ]);
        });

        Checkout::decrementStockForOrder($order);

        $this->assertEquals(6, $product->fresh()->stock);
    }
}
