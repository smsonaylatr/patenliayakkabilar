<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Setting;
use App\Services\PoregoApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PoregoDuplicateOrderSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::create(['key' => 'porego_api_key', 'value' => 'test-key']);
        Setting::create(['key' => 'porego_api_secret', 'value' => 'test-secret']);
        Setting::create(['key' => 'porego_api_url', 'value' => 'https://back.porego.com/depokargo/api/v1/merchant-api/v1']);
    }

    public function test_409_conflict_extracts_porego_order_number_and_syncs_without_error(): void
    {
        $order = Order::withoutEvents(fn () => Order::create([
            'order_number' => 'TR137822',
            'customer_name' => 'Osman SAR',
            'customer_email' => 'oosmansar@gmail.com',
            'customer_phone' => '05551112233',
            'shipping_city' => 'Adıyaman',
            'shipping_district' => 'Merkez',
            'shipping_address' => 'Atatürk Bulvarı No:1',
            'status' => 'pending',
            'payment_status' => 'paid',
            'payment_method' => 'credit_card',
            'subtotal' => 2200,
            'grand_total' => 2200,
        ]));

        Http::fake([
            '*/merchant-api/v1/orders' => Http::response([
                'message' => 'Order with platformOrderNumber TR137822 already exists: orderNumber=API8402805072515',
            ], 409),
            '*/merchant-api/v1/orders/API8402805072515' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'id' => 987654,
                        'orderNumber' => 'API8402805072515',
                        'platformOrderNumber' => 'TR137822',
                        'status' => 'READY',
                        'trackingNumber' => '3300012345',
                        'carrierName' => 'DHL eCommerce',
                    ], 200);
                }

                return Http::response(['status' => 'updated'], 200);
            },
            '*/merchant-api/v1/orders/*/label' => Http::response([], 404),
        ]);

        $service = app(PoregoApiService::class);
        $result = $service->sendOrder($order, skipBarcode: false);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['already_exists'] ?? false);
        $this->assertSame('API8402805072515', $result['porego_order_number'] ?? null);
        $this->assertSame('API8402805072515', Cache::get('porego_order_no_TR137822'));

        $order->refresh();
        $this->assertSame('processing', $order->status);
        $this->assertSame('3300012345', $order->cargo_tracking_code);
    }

    public function test_409_conflict_syncs_real_carrier_tracking_and_marks_order_shipped(): void
    {
        $order = Order::withoutEvents(fn () => Order::create([
            'order_number' => 'TR137823',
            'customer_name' => 'Test Müşteri',
            'customer_email' => 'test@example.com',
            'customer_phone' => '05552223344',
            'shipping_city' => 'İstanbul',
            'shipping_district' => 'Kadıköy',
            'shipping_address' => 'Moda Cad. No:10',
            'status' => 'pending',
            'payment_status' => 'paid',
            'payment_method' => 'credit_card',
            'subtotal' => 3000,
            'grand_total' => 3000,
        ]));

        Http::fake([
            '*/merchant-api/v1/orders/API999888777' => Http::response([], 404),
            '*/merchant-api/v1/orders/TR137823' => Http::response([], 404),
            '*/merchant-api/v1/orders*' => function ($request) {
                if ($request->method() === 'POST') {
                    return Http::response([
                        'message' => 'Order with platformOrderNumber TR137823 already exists: orderNumber=API999888777',
                    ], 409);
                }

                return Http::response([
                    'content' => [
                        [
                            'id' => 445566,
                            'orderNumber' => 'API999888777',
                            'platformOrderNumber' => 'TR137823',
                            'status' => 'SHIPPED',
                            'carrierTrackingNumber' => '274819203948',
                            'carrierName' => 'DHL eCommerce',
                        ],
                    ],
                    'last' => true,
                ], 200);
            },
        ]);

        $service = app(PoregoApiService::class);
        $result = $service->sendOrder($order, skipBarcode: false);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['already_exists'] ?? false);

        $order->refresh();
        $this->assertSame('274819203948', $order->cargo_tracking_code);
        $this->assertSame('shipped', $order->status);
    }

    public function test_genuine_400_validation_error_still_returns_failure_when_order_not_in_porego(): void
    {
        $order = Order::withoutEvents(fn () => Order::create([
            'order_number' => 'TR137824',
            'customer_name' => 'Geçersiz Kayıt',
            'customer_email' => 'invalid@example.com',
            'customer_phone' => '05553334455',
            'shipping_city' => 'Ankara',
            'shipping_district' => 'Çankaya',
            'shipping_address' => 'Test Sokak No:5',
            'status' => 'pending',
            'payment_status' => 'paid',
            'payment_method' => 'credit_card',
            'subtotal' => 1500,
            'grand_total' => 1500,
        ]));

        Http::fake([
            '*/merchant-api/v1/orders/TR137824' => Http::response([], 404),
            '*/merchant-api/v1/orders*' => function ($request) {
                if ($request->method() === 'POST') {
                    return Http::response([
                        'message' => 'Invalid city or district parameter',
                    ], 400);
                }

                return Http::response(['content' => [], 'last' => true], 200);
            },
        ]);

        $service = app(PoregoApiService::class);
        $result = $service->sendOrder($order, skipBarcode: false);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Invalid city or district parameter', $result['message']);
    }

    public function test_update_order_status_in_porego_resolves_api_order_number(): void
    {
        $order = Order::withoutEvents(fn () => Order::create([
            'order_number' => 'TR137825',
            'customer_name' => 'İptal Testi',
            'customer_email' => 'cancel@example.com',
            'customer_phone' => '05554445566',
            'status' => 'cancelled',
            'payment_status' => 'refunded',
            'payment_method' => 'credit_card',
            'subtotal' => 2000,
            'grand_total' => 2000,
        ]));

        $cancelEndpointHit = false;

        Http::fake([
            '*/merchant-api/v1/orders/TR137825/cancel' => Http::response([], 404),
            '*/merchant-api/v1/orders/TR137825' => Http::response([], 404),
            '*/merchant-api/v1/orders/API11223344/cancel' => function ($request) use (&$cancelEndpointHit) {
                if ($request->method() === 'PUT') {
                    $cancelEndpointHit = true;
                    return Http::response(['status' => 'CANCELLED'], 200);
                }

                return Http::response([], 404);
            },
            '*/merchant-api/v1/orders*' => Http::response([
                'content' => [
                    [
                        'id' => 778899,
                        'orderNumber' => 'API11223344',
                        'platformOrderNumber' => 'TR137825',
                        'status' => 'NEW',
                    ],
                ],
                'last' => true,
            ], 200),
        ]);

        $updated = app(PoregoApiService::class)->updateOrderStatusInPorego($order, 'CANCELLED');

        $this->assertTrue($updated);
        $this->assertTrue($cancelEndpointHit);
    }
}
