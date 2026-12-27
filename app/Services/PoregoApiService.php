<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PoregoApiService
{
    protected $apiKey;
    protected $apiSecret;
    protected $apiUrl;
    protected $dashboardApiUrl;
    protected $sessionCookie;

    public function __construct()
    {
        $this->apiKey = env('POREGO_API_KEY');
        $this->apiSecret = env('POREGO_API_SECRET');
        $this->apiUrl = env('POREGO_API_URL', 'https://back.porego.com/depokargo/api/v1/merchant-api/v1');
        // Porego Dashboard API (cookie-based session auth) - products güncelleme için
        $this->dashboardApiUrl = env('POREGO_DASHBOARD_API_URL', 'https://back.porego.com/depokargo/api/v1');
        $this->sessionCookie = env('POREGO_SESSION_COOKIE', '');
    }

    /**
     * Porego hata mesajından veya yanıt gövdesinden Porego iç sipariş numarasını (ör: API8402805072515) çıkarır.
     */
    public function extractPoregoOrderNumberFromError(string $errorMessage, ?array $responseJson = null): ?string
    {
        if (is_array($responseJson)) {
            $fromJson = $responseJson['orderNumber']
                ?? ($responseJson['existingOrderNumber']
                ?? ($responseJson['data']['orderNumber']
                ?? ($responseJson['order']['orderNumber'] ?? null)));

            if (!empty($fromJson) && is_string($fromJson)) {
                return trim($fromJson);
            }
        }

        if (preg_match('/orderNumber\s*[=:]\s*([A-Za-z0-9_-]+)/i', $errorMessage, $matches)) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * Porego yanıtının "sipariş zaten mevcut" (409 Conflict / duplicate) hatası olup olmadığını tespit eder.
     */
    protected function isOrderAlreadyExistsResponse(int $status, string $errorMessage): bool
    {
        if ($status === 409) {
            return true;
        }

        if (in_array($status, [400, 422], true)) {
            return (bool) preg_match('/already\s*exists|zaten\s*(mevcut|kay[ıi]tl[ıi])|duplicate|mükerrer|mukerrer|conflict/iu', $errorMessage);
        }

        return false;
    }

    /**
     * Sitenin sipariş numarası (TR...) ile Porego'nun iç sipariş numarası (API...) eşleşmesini önbelleğe alır.
     */
    protected function cachePoregoOrderReference(?string $platformOrderNumber, ?array $poregoOrderData = null, ?string $poregoOrderNumber = null): void
    {
        $cleanPlatformNo = trim((string) $platformOrderNumber);
        if ($cleanPlatformNo === '') {
            return;
        }

        $resolvedPoregoNo = trim((string) ($poregoOrderData['orderNumber'] ?? $poregoOrderNumber ?? ''));
        if ($resolvedPoregoNo === '' || $resolvedPoregoNo === $cleanPlatformNo) {
            return;
        }

        try {
            \Illuminate\Support\Facades\Cache::put("porego_order_no_{$cleanPlatformNo}", $resolvedPoregoNo, now()->addDays(30));
        } catch (\Throwable $e) {
            // Cache erişim hatası akışı kesmemeli
        }
    }

    /**
     * Önbellekte kayıtlı Porego iç sipariş numarasını (API...) döndürür.
     */
    public function getCachedPoregoOrderNumber(Order $order): ?string
    {
        $cleanPlatformNo = trim((string) $order->order_number);
        if ($cleanPlatformNo === '') {
            return null;
        }

        try {
            $cached = \Illuminate\Support\Facades\Cache::get("porego_order_no_{$cleanPlatformNo}");
            return is_string($cached) && trim($cached) !== '' ? trim($cached) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Porego'daki siparişin durumunu (CANCELLED, RETURNED vb.) günceller.
     * Porego kendi iç orderNumber (API...) değerini kullanıyorsa otomatik çözümler.
     */
    public function updateOrderStatusInPorego(Order $order, string $poregoStatus): bool
    {
        $apiKey = \App\Models\Setting::where('key', 'porego_api_key')->value('value') ?: $this->apiKey;
        $apiSecret = \App\Models\Setting::where('key', 'porego_api_secret')->value('value') ?: $this->apiSecret;
        $apiUrl = \App\Models\Setting::where('key', 'porego_api_url')->value('value') ?: $this->apiUrl;

        if (!$apiKey || !$apiSecret) {
            return false;
        }

        $headers = [
            'X-Api-Key' => $apiKey,
            'X-Api-Secret' => $apiSecret,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        $candidates = array_values(array_unique(array_filter([
            $this->getCachedPoregoOrderNumber($order),
            trim((string) $order->order_number),
        ])));

        foreach ($candidates as $identifier) {
            try {
                $resp = Http::withHeaders($headers)
                    ->timeout(10)
                    ->put("{$apiUrl}/orders/{$identifier}", ['status' => $poregoStatus]);

                if ($resp->successful()) {
                    Log::info("Porego sipariş durumu güncellendi ({$poregoStatus}): #{$order->order_number} ({$identifier})");
                    return true;
                }
            } catch (\Throwable $e) {
                Log::warning("Porego durum güncelleme denemesi başarısız ({$identifier}): " . $e->getMessage());
            }
        }

        // Doğrudan eşleşmediyse Porego'dan gerçek orderNumber (API...) değerini bulup tekrar dene
        try {
            $existing = $this->findPoregoOrderData($order, $apiKey, $apiSecret, $apiUrl);
            $discoveredNo = trim((string) ($existing['orderNumber'] ?? ''));
            if ($discoveredNo !== '' && !in_array($discoveredNo, $candidates, true)) {
                $resp = Http::withHeaders($headers)
                    ->timeout(10)
                    ->put("{$apiUrl}/orders/{$discoveredNo}", ['status' => $poregoStatus]);

                if ($resp->successful()) {
                    Log::info("Porego sipariş durumu keşfedilen numara ile güncellendi ({$poregoStatus}): #{$order->order_number} ({$discoveredNo})");
                    return true;
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Porego durum güncelleme fallback hatası (#{$order->order_number}): " . $e->getMessage());
        }

        return false;
    }

    /**
     * Siparişi Porego'ya gönderir (Kargo oluşturma işlemi)
     */
    public function sendOrder(Order $order, bool $skipBarcode = false)
    {
        $apiKey = \App\Models\Setting::where('key', 'porego_api_key')->value('value') ?: $this->apiKey;
        $apiSecret = \App\Models\Setting::where('key', 'porego_api_secret')->value('value') ?: $this->apiSecret;
        $apiUrl = \App\Models\Setting::where('key', 'porego_api_url')->value('value') ?: $this->apiUrl;

        if (!$apiKey || !$apiSecret) {
            $msg = "Porego API Key veya Secret tanımlı olmadığı için #{$order->order_number} numaralı sipariş aktarılamadı. Lütfen .env dosyasını kontrol edin.";
            Log::warning($msg);
            return ['success' => false, 'message' => $msg];
        }

        try {
            // Müşteri adını ve soyadını ayırmak için basit bir işlem (Varsayılan olarak son kelime soyadı kabul edilir)
            $nameParts = explode(' ', trim($order->customer_name));
            $surname = count($nameParts) > 1 ? array_pop($nameParts) : 'Bilinmiyor';
            $name = count($nameParts) > 0 ? implode(' ', $nameParts) : $order->customer_name;

            // İlişkileri taze bir şekilde yükleyelim (Load cache önlemek için)
            $order->unsetRelation('items');
            $order->load(['items.product.variants', 'items.variant']);

            // Eğer relation boş geldiyse veritabanından doğrudan tekrar sorgulayalım
            if ($order->items->isEmpty()) {
                $items = \App\Models\OrderItem::with(['product.variants', 'variant'])
                    ->where('order_id', $order->id)
                    ->get();
                $order->setRelation('items', $items);
            }

            // SKU ve Ürün listesi hazırlama (Strictly net SKU & Porego format)
            $productSummaryList = [];
            $mappedItems = $order->items->map(function ($item) use (&$productSummaryList) {
                $rawSku = trim((string) ($item->variant?->sku ?? ''));

                // Varyant ilişkisi boşsa ancak ürünün varyantları varsa beden üzerinden gerçek varyant SKU'sunu bul
                if ((empty($rawSku) || str_starts_with($rawSku, 'PATEN-')) && $item->product && $item->product->variants->isNotEmpty()) {
                    $targetSize = trim((string) ($item->variant?->size ?? ''));
                    if ($targetSize === '' && !empty($item->variant_info) && preg_match('/(?:Beden|Numara)\s*:\s*([0-9]{2})/iu', (string) $item->variant_info, $sm)) {
                        $targetSize = $sm[1];
                    }
                    if ($targetSize !== '') {
                        $matchedVariant = $item->product->variants->first(fn($v) => (string) $v->size === $targetSize && !empty($v->sku));
                        if ($matchedVariant) {
                            $rawSku = trim((string) $matchedVariant->sku);
                        }
                    }
                    if (empty($rawSku) || str_starts_with($rawSku, 'PATEN-')) {
                        $firstVarWithSku = $item->product->variants->first(fn($v) => !empty($v->sku) && !str_starts_with((string) $v->sku, 'PATEN-'));
                        if ($firstVarWithSku) {
                            $baseVarSku = preg_replace('/[-_\s]+' . preg_quote((string) $firstVarWithSku->size, '/') . '$/ui', '', trim((string) $firstVarWithSku->sku));
                            $rawSku = $targetSize !== '' ? ($baseVarSku . '-' . $targetSize) : trim((string) $firstVarWithSku->sku);
                        }
                    }
                }

                if (empty($rawSku)) {
                    $rawSku = trim((string) ($item->product?->sku ?? ''));
                }
                if (empty($rawSku) || $rawSku === '-' || $rawSku === 'SKU-') {
                    $rawSku = 'SKU-' . ($item->variant_id ?: $item->product_id);
                }

                // Ürün adını OrderItem üzerindeki product_name alanından al,
                // yoksa ilişkili product modelinin name alanından,
                // son çare olarak SKU kullan
                $productName = trim($item->product_name ?? '');
                if (empty($productName)) {
                    $productName = trim($item->product?->name ?? '');
                }
                if (empty($productName)) {
                    $productName = $rawSku;
                }

                // Varyant bilgisini (beden/renk) ekle
                $variantInfo = trim($item->variant_info ?? '');
                if (empty($variantInfo) && $item->variant) {
                    $sizePart = $item->variant->size ? "Beden: {$item->variant->size}" : '';
                    $colorPart = $item->variant->color ? (is_array($item->variant->color) ? implode(', ', $item->variant->color) : $item->variant->color) : '';
                    $variantInfo = implode(' / ', array_filter([$sizePart, $colorPart]));
                }

                $fullName = $variantInfo ? "{$productName} ({$variantInfo})" : $productName;
                // Porego Kargolar sekmesi, Detay modalı ve Kargo Etiketi yalnızca name/title alanını ekrana basar (sku alanını yok sayar).
                // Bu nedenle products JSON içerisindeki başlığa SKU kodunu da ekliyoruz.
                $labelNameWithSku = ($rawSku && !str_contains($fullName, $rawSku))
                    ? "{$fullName} — SKU: {$rawSku}"
                    : $fullName;

                $qty = max(1, (int)$item->quantity);
                $unitPrice = (float)($item->unit_price ?? 0);
                $totalPrice = (float)($unitPrice * $qty);

                $productSummaryList[] = "{$qty}x {$labelNameWithSku}";

                return [
                    'sku'               => $rawSku,
                    'name'              => $labelNameWithSku,
                    'cleanName'         => $fullName,
                    'quantity'          => $qty,
                    'price'             => $unitPrice,
                    'id'                => $item->variant_id ?: $item->product_id ?: $item->id,
                    'title'             => $labelNameWithSku,
                    'productTitle'      => $labelNameWithSku,
                    'productName'       => $labelNameWithSku,
                    'productSku'        => $rawSku,
                    'description'       => $variantInfo ?: $fullName,
                    'totalPrice'        => $totalPrice,
                    'unitPrice'         => $unitPrice,
                ];
            })->values()->toArray();

            $productSummaryText = implode(', ', $productSummaryList);
            $firstProductName = $order->items->first()?->product_name ?: $productSummaryText;

            // Porego Merchant API standart OrderItem formatı (OpenAPI spec: sku, name, quantity, price)
            // Yeni Siparişler sekmesinde Porego productTitle altına productSku'yu ayrı satır olarak yazar.
            $openApiItems = array_map(function ($it) {
                return [
                    'sku'      => (string)$it['sku'],
                    'name'     => (string)($it['cleanName'] ?? $it['name']),
                    'quantity' => (int)$it['quantity'],
                    'price'    => (float)$it['price'],
                ];
            }, $mappedItems);

            // Porego kargo etiket ve panel motorunun okuduğu products JSON string formatı
            $productsJsonString = json_encode($mappedItems, JSON_UNESCAPED_UNICODE);

            // Telefon numarasını standart formata getirelim
            $phone = preg_replace('/[^0-9]/', '', $order->customer_phone ?: '');
            if (strlen($phone) === 10 && str_starts_with($phone, '5')) {
                $phone = '0' . $phone;
            }
            if (empty($phone)) {
                $phone = '05555555555';
            }

            $rawAddress = trim($order->shipping_address) ?: 'Adres Belirtilmedi';

            // Extract or resolve neighborhood name cleanly from model attribute or address
            $neighborhoodName = trim($order->shipping_neighborhood ?? '');

            // Autocomplete modunda neighborhood boş olabilir — address'ten çıkarmayı dene
            if (empty($neighborhoodName)) {
                // Pattern 1: "Yeşilpınar Mah." veya "Yeşilpınar Mahallesi" formatı
                if (preg_match('/([a-zA-ZçğıöşüÇĞİÖŞÜ0-9\.\s]+?)\s*(?:mah\.|mahalle|mahallesi|mh\.)/iu', $rawAddress, $matches)) {
                    $neighborhoodName = trim($matches[1]);
                }
            }
            if (empty($neighborhoodName)) {
                // Pattern 2: Virgülle ayrılmış formatted address'te ilk segment genelde mahalle olur
                // Ör: "Yeşilpınar, Çiçeksuyu Cd. No:130, 34065 Eyüpsultan/İstanbul"
                $addressParts = explode(',', $rawAddress);
                if (count($addressParts) >= 3) {
                    $firstPart = trim($addressParts[0]);
                    // Sadece harf içeriyorsa (sokak numarası değilse) mahalle olarak kabul et
                    if (preg_match('/^[a-zA-ZçğıöşüÇĞİÖŞÜ\s]+$/u', $firstPart) && mb_strlen($firstPart) > 2) {
                        $neighborhoodName = $firstPart;
                    }
                }
            }
            if (empty($neighborhoodName)) {
                $neighborhoodName = trim($order->shipping_district) ?: 'Merkez';
            }

            $cleanMah = trim(preg_replace('/(mah|mahalle|mahallesi|mh\.)/iu', '', $neighborhoodName));

            $payload = [
                'orderNumber'           => $order->order_number,
                'customerName'          => $name,
                'customerSurname'       => $surname,
                'customerPhone'         => $phone,
                'customerEmail'         => $order->customer_email ?: 'siparis@patenliayakkabilar.com',
                'address'               => $rawAddress,
                'city'                  => trim($order->shipping_city) ?: 'İstanbul',
                'district'              => trim($order->shipping_district) ?: 'Merkez',
                'neighbourhood'         => $cleanMah,
                'postalCode'            => $order->shipping_postal_code ?: '',
                'paymentType'           => $order->payment_method === 'cash_on_delivery' ? 'COD' : 'PREPAID',
                'platformOrderId'       => (string)$order->id,
                'platformOrderNumber'   => $order->order_number,
                'items'                 => $openApiItems,
                // Products JSON string — Dashboard API güncellemesi başarısız olursa
                // en azından notes alanı etiketin "Sipariş Notu" bölümünde görünsün
                'products'              => $productsJsonString,
                'notes'                 => "📦 Ürünler: " . $productSummaryText . (!empty($order->customer_note) ? "\n📝 Müşteri Notu: " . $order->customer_note : ''),
                'totalAmount'           => (float)$order->grand_total,
                'totalWeight'           => max(1, count($mappedItems)),
                'totalDeci'             => max(1, count($mappedItems)),
                'currency'              => 'TRY',
            ];

            if ($order->payment_method === 'cash_on_delivery') {
                $payload['codAmount'] = (float)$order->grand_total;
            }

            $response = Http::withHeaders([
                'X-Api-Key' => $apiKey,
                'X-Api-Secret' => $apiSecret,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->post("{$apiUrl}/orders", $payload);

            if ($response->successful()) {
                $responseData = $response->json() ?? [];
                $orderPayload = is_array($responseData)
                    ? ($responseData['data'] ?? $responseData['order'] ?? $responseData)
                    : [];

                $this->cachePoregoOrderReference($order->order_number, is_array($orderPayload) ? $orderPayload : null);
                Log::info("Sipariş başarıyla Porego'ya iletildi. Sipariş No: {$order->order_number}", is_array($responseData) ? $responseData : []);

                // Porego response'undan kargo takip kodunu anında kaydet
                $this->saveTrackingFromResponse($order, is_array($responseData) ? $responseData : null);

                // Porego Dashboard API ile ürün bilgilerini güncelle
                // (Merchant API products alanını etiket motoruna aktarmıyor - Porego bug)
                $poregoOrderId = $orderPayload['id'] ?? ($responseData['id'] ?? null);
                if ($poregoOrderId) {
                    $this->updateOrderProductsViaDashboard((int) $poregoOrderId, $mappedItems, $order);
                }

                // Porego'da otomatik barkod/kargo kodu oluştur (skipBarcode=true ise atla)
                if (!$skipBarcode) {
                    try {
                        $barcodeResult = $this->createBarcode(
                            $order,
                            $apiKey,
                            $apiSecret,
                            $apiUrl,
                            is_array($orderPayload) ? $orderPayload : null
                        );
                        if ($barcodeResult['success']) {
                            Log::info("Kargo kodu otomatik oluşturuldu. Sipariş: #{$order->order_number}, Kod: {$order->cargo_tracking_code}");
                            return ['success' => true, 'message' => "Sipariş (#{$order->order_number}) Porego'ya aktarıldı ve kargo kodu oluşturuldu: {$order->cargo_tracking_code}"];
                        } else {
                            Log::warning("Kargo kodu otomatik oluşturulamadı. Sipariş: #{$order->order_number}, Hata: {$barcodeResult['message']}");
                        }
                    } catch (\Throwable $barcodeEx) {
                        Log::warning("Kargo kodu oluşturma istisnası. Sipariş: #{$order->order_number}, Hata: " . $barcodeEx->getMessage());
                    }
                }

                return ['success' => true, 'message' => "Sipariş (#{$order->order_number}) başarıyla Porego'ya aktarıldı." . ($skipBarcode ? ' Barkod oluşturma bekleniyor.' : '')];
            } else {
                $responseJson = is_array($response->json()) ? $response->json() : null;
                $err = $response->json('message') ?: ($response->json('error') ?: $response->body());
                if (empty($err)) {
                    $err = "HTTP " . $response->status();
                }

                $knownPoregoOrderNumber = $this->extractPoregoOrderNumberFromError((string) $err, $responseJson);
                if ($knownPoregoOrderNumber) {
                    $this->cachePoregoOrderReference($order->order_number, null, $knownPoregoOrderNumber);
                }

                $isDuplicate = $this->isOrderAlreadyExistsResponse($response->status(), (string) $err);
                $existingOrderData = null;

                if ($isDuplicate || $response->status() === 400) {
                    try {
                        $existingOrderData = $this->findPoregoOrderData(
                            $order,
                            $apiKey,
                            $apiSecret,
                            $apiUrl,
                            $knownPoregoOrderNumber
                        );
                    } catch (\Throwable $findEx) {
                        Log::warning("Porego mevcut sipariş bilgisi çekme hatası (#{$order->order_number}): " . $findEx->getMessage());
                    }
                }

                // 409 Conflict veya "already exists": Sipariş zaten Porego'da kayıtlı
                // (Örn: Ödeme onaylandığında OrderObserver skipBarcode=true ile otomatik aktarmış,
                //  ardından admin panelden "Kargo Kodu Oluştur" veya "Porego'ya Gönder" tetiklenmiş)
                if ($isDuplicate || !empty($existingOrderData)) {
                    $resolvedPoregoNo = trim((string) ($existingOrderData['orderNumber'] ?? $knownPoregoOrderNumber ?? ''));
                    if ($resolvedPoregoNo !== '') {
                        $this->cachePoregoOrderReference($order->order_number, $existingOrderData, $resolvedPoregoNo);
                    }

                    Log::info("Porego API ({$response->status()}): Sipariş zaten mevcut (#{$order->order_number}" . ($resolvedPoregoNo ? " -> {$resolvedPoregoNo}" : '') . "), mevcut kayıt senkronize ediliyor.");

                    if (!empty($existingOrderData)) {
                        $this->saveTrackingFromResponse($order, $existingOrderData);

                        try {
                            $this->fetchAndSaveOrderTracking($order, $existingOrderData);
                        } catch (\Throwable $syncEx) {
                            Log::warning("Porego mevcut sipariş takip senkronizasyon uyarısı: " . $syncEx->getMessage());
                        }

                        $existingPoregoId = $existingOrderData['id'] ?? null;
                        if ($existingPoregoId) {
                            $this->updateOrderProductsViaDashboard((int) $existingPoregoId, $mappedItems, $order);
                        }
                    }

                    // Merchant API PUT ile güncel sipariş/ürün bilgilerini best-effort senkronize et
                    $updateIdentifiers = array_values(array_unique(array_filter([
                        $resolvedPoregoNo ?: null,
                        $order->order_number,
                    ])));

                    foreach ($updateIdentifiers as $identifier) {
                        try {
                            $updateResponse = Http::withHeaders([
                                'X-Api-Key' => $apiKey,
                                'X-Api-Secret' => $apiSecret,
                                'Accept' => 'application/json',
                                'Content-Type' => 'application/json',
                            ])->timeout(10)->put("{$apiUrl}/orders/{$identifier}", $payload);

                            if ($updateResponse->successful()) {
                                $updatedJson = $updateResponse->json();
                                if (is_array($updatedJson)) {
                                    $this->saveTrackingFromResponse($order, $updatedJson);
                                    if (empty($existingOrderData)) {
                                        $existingOrderData = $updatedJson['data'] ?? $updatedJson['order'] ?? $updatedJson;
                                    }
                                }
                                Log::info("Mevcut Porego siparişi PUT ile güncellendi: #{$order->order_number} ({$identifier})");
                                break;
                            }
                        } catch (\Throwable $putEx) {
                            Log::info("Porego PUT güncelleme atlandı ({$identifier}): " . $putEx->getMessage());
                        }
                    }

                    // Barkod / kargo kodu isteniyorsa mevcut Porego kaydı üzerinden oluştur / çek
                    if (!$skipBarcode) {
                        $currentCode = trim((string) $order->cargo_tracking_code);
                        $hasRealTracking = !empty($currentCode)
                            && !str_starts_with($currentCode, '33')
                            && $currentCode !== trim((string) $order->order_number)
                            && $currentCode !== (string) $order->id;

                        if ($hasRealTracking) {
                            return [
                                'success' => true,
                                'already_exists' => true,
                                'porego_order_number' => $resolvedPoregoNo ?: null,
                                'message' => "Sipariş (#{$order->order_number}) Porego'da mevcut. Kargo kodu senkronize edildi: {$currentCode}",
                            ];
                        }

                        try {
                            $barcodeResult = $this->createBarcode(
                                $order,
                                $apiKey,
                                $apiSecret,
                                $apiUrl,
                                $existingOrderData,
                                $resolvedPoregoNo ?: null
                            );

                            if ($barcodeResult['success']) {
                                return [
                                    'success' => true,
                                    'already_exists' => true,
                                    'porego_order_number' => $resolvedPoregoNo ?: null,
                                    'message' => $barcodeResult['message'] ?? "Mevcut Porego siparişi (#{$order->order_number}) için kargo kodu oluşturuldu.",
                                ];
                            }
                        } catch (\Throwable $barcodeEx) {
                            Log::warning("Mevcut Porego siparişi barkod oluşturma uyarısı (#{$order->order_number}): " . $barcodeEx->getMessage());
                        }
                    }

                    $refInfo = $resolvedPoregoNo ? " (Porego No: {$resolvedPoregoNo})" : '';
                    return [
                        'success' => true,
                        'already_exists' => true,
                        'porego_order_number' => $resolvedPoregoNo ?: null,
                        'message' => "Sipariş (#{$order->order_number}) Porego sisteminde zaten kayıtlı{$refInfo}."
                            . ($skipBarcode ? '' : ' Kargo barkodu Porego\'da işlendiğinde otomatik senkronize edilecektir.'),
                    ];
                }

                Log::error("Porego API Sipariş Gönderim Hatası. Sipariş No: {$order->order_number}", [
                    'status' => $response->status(),
                    'response' => $responseJson,
                    'payload' => $payload,
                ]);
                return ['success' => false, 'message' => "Porego API Hatası ({$response->status()}): {$err}"];
            }
        } catch (\Throwable $e) {
            Log::error("Porego API Sipariş Gönderim İstisnası. Sipariş No: {$order->order_number}", [
                'error' => $e->getMessage()
            ]);
            return ['success' => false, 'message' => "İstisna: " . $e->getMessage()];
        }
    }
    /**
     * Porego'da sipariş için kargo barkodu/takip kodu oluşturur.
     * sendOrder() başarılı olduktan sonra otomatik çağrılır.
     *
     * Strateji:
     * 1. Porego createbarcode API endpoint'ini dene
     * 2. Başarısız olursa, Porego siparişi zaten trackingNumber atadığı için
     *    GET /orders ile sipariş bilgisini çekip tracking code'u kaydet
     */
    public function createBarcode(
        Order $order,
        ?string $apiKey = null,
        ?string $apiSecret = null,
        ?string $apiUrl = null,
        ?array $preloadedOrderData = null,
        ?string $knownPoregoOrderNumber = null
    ): array
    {
        $apiKey = $apiKey ?: (\App\Models\Setting::where('key', 'porego_api_key')->value('value') ?: $this->apiKey);
        $apiSecret = $apiSecret ?: (\App\Models\Setting::where('key', 'porego_api_secret')->value('value') ?: $this->apiSecret);
        $apiUrl = $apiUrl ?: (\App\Models\Setting::where('key', 'porego_api_url')->value('value') ?: $this->apiUrl);
        $dashboardUrl = \App\Models\Setting::where('key', 'porego_dashboard_api_url')->value('value') ?: $this->dashboardApiUrl;
        $sessionCookie = \App\Models\Setting::where('key', 'porego_session_cookie')->value('value') ?: $this->sessionCookie;

        if (!$apiKey || !$apiSecret) {
            return ['success' => false, 'message' => 'API kimlik bilgileri eksik.'];
        }

        // 1. Porego siparişinin verisini ve ID'sini bul
        $poregoOrderData = !empty($preloadedOrderData)
            ? $preloadedOrderData
            : $this->findPoregoOrderData($order, $apiKey, $apiSecret, $apiUrl, $knownPoregoOrderNumber);

        $poregoOrderId = $poregoOrderData['id'] ?? null;
        $poregoOrderNumber = trim((string) (
            $poregoOrderData['orderNumber']
            ?? $knownPoregoOrderNumber
            ?? $this->getCachedPoregoOrderNumber($order)
            ?? ''
        ));

        if ($poregoOrderNumber !== '') {
            $this->cachePoregoOrderReference($order->order_number, $poregoOrderData, $poregoOrderNumber);
        }

        if (empty($poregoOrderData) && $poregoOrderNumber === '') {
            Log::warning("Porego createBarcode: Sipariş Porego'da bulunamadı. Sipariş: #{$order->order_number}");
            return ['success' => false, 'message' => 'Sipariş Porego\'da bulunamadı. Önce siparişin Porego\'ya aktarıldığından emin olun.'];
        }

        // Mevcut tracking bilgisini kaydet
        if (!empty($poregoOrderData)) {
            $this->saveTrackingFromResponse($order, $poregoOrderData);
        }
        Log::info("Porego createBarcode: Porego ID: " . ($poregoOrderId ?: 'N/A') . ", Porego No: " . ($poregoOrderNumber ?: $order->order_number) . ", Sipariş: #{$order->order_number}");

        // JWT token
        $jwtToken = '';
        if (!empty($sessionCookie)) {
            $jwtToken = $sessionCookie;
            if (preg_match('/app_token=([^;]+)/', $sessionCookie, $m)) {
                $jwtToken = trim($m[1]);
            }
        }

        // 2. Dashboard API: POST /shipments/bulk-job ile kargo oluştur (numeric Porego ID gerektirir)
        if (!empty($jwtToken) && $poregoOrderId) {
            $dashHeaders = [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => "Bearer {$jwtToken}",
            ];

            try {
                // Fiyat teklifi al (carrierId bulmak için)
                $carrierId = null;
                try {
                    $quoteResp = Http::withHeaders($dashHeaders)
                        ->withOptions(['verify' => false])
                        ->timeout(15)
                        ->post("{$dashboardUrl}/pricing/quote-all", ['orderIds' => [$poregoOrderId]]);

                    if ($quoteResp->successful()) {
                        $quoteData = $quoteResp->json();
                        Log::info("Porego quote-all başarılı. Sipariş: #{$order->order_number}", ['response_keys' => array_keys($quoteData ?? [])]);
                        // İlk taşıyıcıyı seç
                        $quotes = $quoteData['quotes'] ?? $quoteData['carriers'] ?? $quoteData['data'] ?? $quoteData;
                        if (is_array($quotes)) {
                            foreach ($quotes as $q) {
                                $carrierId = $q['carrierId'] ?? $q['id'] ?? null;
                                if ($carrierId) break;
                            }
                        }
                    } else {
                        Log::info("Porego quote-all: Status {$quoteResp->status()}, Body: " . substr($quoteResp->body(), 0, 300));
                    }
                } catch (\Throwable $qe) {
                    Log::info("Porego quote-all hatası: " . $qe->getMessage());
                }

                // bulk-job payload
                $bulkPayload = ['orderIds' => [$poregoOrderId]];
                if ($carrierId) $bulkPayload['carrierId'] = $carrierId;

                $bulkResp = Http::withHeaders($dashHeaders)
                    ->withOptions(['verify' => false])
                    ->timeout(15)
                    ->post("{$dashboardUrl}/shipments/bulk-job", $bulkPayload);

                Log::info("Porego bulk-job: Status {$bulkResp->status()}, Sipariş: #{$order->order_number}, Body: " . substr($bulkResp->body(), 0, 500));

                if ($bulkResp->successful()) {
                    $bulkData = $bulkResp->json();
                    $jobId = $bulkData['jobId'] ?? $bulkData['id'] ?? null;

                    if ($jobId) {
                        // Polling: max 30sn
                        for ($i = 0; $i < 15; $i++) {
                            usleep(2000000);
                            try {
                                $jobResp = Http::withHeaders($dashHeaders)
                                    ->withOptions(['verify' => false])
                                    ->timeout(10)
                                    ->get("{$dashboardUrl}/shipments/bulk-job/{$jobId}");

                                if ($jobResp->successful()) {
                                    $jobData = $jobResp->json();
                                    $jobStatus = strtoupper($jobData['status'] ?? '');
                                    Log::info("Porego bulk-job polling: {$jobStatus} (#{$i}), Sipariş: #{$order->order_number}");

                                    if (in_array($jobStatus, ['COMPLETED', 'DONE', 'SUCCESS', 'FINISHED'])) {
                                        $this->fetchAndSaveOrderTracking($order);
                                        $order->refresh();
                                        return ['success' => true, 'message' => "Kargo kodu oluşturuldu: {$order->cargo_tracking_code}"];
                                    }
                                    if (in_array($jobStatus, ['HALTED', 'FAILED', 'ERROR'])) break;
                                }
                            } catch (\Throwable $pe) {
                                Log::info("Porego bulk-job polling hatası: " . $pe->getMessage());
                            }
                        }
                    }

                    // jobId yoksa response'dan tracking al
                    $this->saveTrackingFromResponse($order, $bulkData);
                    $order->refresh();
                    if (!empty($order->cargo_tracking_code)) {
                        return ['success' => true, 'message' => "Kargo kodu oluşturuldu: {$order->cargo_tracking_code}"];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("Porego Dashboard kargo oluşturma hatası: " . $e->getMessage());
            }

            // 2b. Fallback: PUT /orders/{id} ile durumu READY yaparak kargo oluşturmayı tetikle
            try {
                $putResp = Http::withHeaders($dashHeaders)
                    ->withOptions(['verify' => false])
                    ->timeout(10)
                    ->put("{$dashboardUrl}/orders/{$poregoOrderId}", [
                        'id' => $poregoOrderId,
                        'status' => 'READY',
                    ]);

                Log::info("Porego PUT READY: Status {$putResp->status()}, Sipariş: #{$order->order_number}, Body: " . substr($putResp->body(), 0, 300));

                if ($putResp->successful()) {
                    $putData = $putResp->json();
                    $this->saveTrackingFromResponse($order, $putData);
                    $order->refresh();
                    
                    // 2 saniye bekleyip tracking bilgisini senkronize et
                    usleep(2000000);
                    $this->fetchAndSaveOrderTracking($order);
                    $order->refresh();

                    if (!empty($order->cargo_tracking_code)) {
                        Log::info("Porego PUT READY ile kargo kodu oluştu: {$order->cargo_tracking_code}, Sipariş: #{$order->order_number}");
                        return ['success' => true, 'message' => "Kargo kodu oluşturuldu: {$order->cargo_tracking_code}"];
                    }

                    Log::info("Porego PUT READY başarılı ama kargo kodu henüz atanmadı. Sipariş: #{$order->order_number}");
                    return ['success' => true, 'message' => 'Sipariş Porego\'da HAZIR durumuna alındı. Kargo kodu kısa sürede oluşacaktır.'];
                }
            } catch (\Throwable $putEx) {
                Log::info("Porego PUT READY hatası: " . $putEx->getMessage());
            }
        }

        // 3. Merchant API: GET /orders/{orderNumber}/label ile etiket kontrolü (hem API... hem TR... numaralarını dene)
        $labelCandidates = array_values(array_unique(array_filter([
            $poregoOrderNumber ?: null,
            trim((string) $order->order_number),
            $poregoOrderId ? (string) $poregoOrderId : null,
        ])));

        foreach ($labelCandidates as $labelCandidate) {
            try {
                $labelResp = Http::withHeaders([
                    'X-Api-Key' => $apiKey, 'X-Api-Secret' => $apiSecret, 'Accept' => 'application/json',
                ])->timeout(10)->get("{$apiUrl}/orders/{$labelCandidate}/label");

                Log::info("Porego label ({$labelCandidate}): Status {$labelResp->status()}, Sipariş: #{$order->order_number}");

                if ($labelResp->successful()) {
                    $labelData = $labelResp->json();
                    $trackingNo = $labelData['trackingNo'] ?? $labelData['trackingNumber'] ?? $labelData['carrierTrackingNumber'] ?? null;
                    if ($trackingNo) {
                        $this->saveTrackingFromResponse($order, [
                            'trackingNumber' => $trackingNo,
                            'carrierName' => $labelData['carrier'] ?? $labelData['carrierName'] ?? $order->cargo_company,
                        ]);
                        return ['success' => true, 'message' => "Kargo kodu alındı: {$trackingNo}"];
                    }
                }
            } catch (\Throwable $e) {
                Log::info("Porego label hatası ({$labelCandidate}): " . $e->getMessage());
            }
        }

        // 4. Son çare: tracking senkronizasyonu (preloaded veri varsa gereksiz HTTP isteği atmadan kullanır)
        try {
            $trackingResult = $this->fetchAndSaveOrderTracking($order, !empty($poregoOrderData) ? $poregoOrderData : null);
            if ($trackingResult && !empty($order->cargo_tracking_code)) {
                return ['success' => true, 'message' => "Kargo kodu alındı: {$order->cargo_tracking_code}"];
            }
        } catch (\Throwable $e) {
            Log::warning("Porego kargo kodu senkronizasyon hatası: " . $e->getMessage());
        }

        return ['success' => false, 'message' => 'Kargo kodu henüz oluşturulmadı. Porego siparişi işlendikten sonra senkronizasyonla alınacak.'];
    }



    /**
     * Porego API response'undan kargo takip kodunu çıkarır ve siparişe anında kaydeder.
     * sendOrder(), PUT güncelleme ve DELETE+POST akışlarının tümünde kullanılır.
     */
    private function saveTrackingFromResponse(Order $order, ?array $responseData): void
    {
        if (empty($responseData)) {
            return;
        }

        // Porego response yapısı: doğrudan veya data/order anahtarı altında olabilir
        $orderData = $responseData['data'] ?? $responseData['order'] ?? $responseData;

        // Tracking number: birden fazla alan adı dene
        $trackingCode = $orderData['trackingNumber']
            ?? $orderData['carrierTrackingNumber']
            ?? $orderData['platformCargoTrackingNumber']
            ?? $orderData['tracking_number']
            ?? $orderData['barcode']
            ?? null;

        // Kargo firması
        $cargoCompany = $orderData['carrierName']
            ?? $orderData['carrierCode']
            ?? $orderData['platformCargoCompany']
            ?? $orderData['cargo_company']
            ?? null;

        // Tracking URL
        $trackingUrl = $orderData['carrierTrackingUrl']
            ?? $orderData['trackingUrl']
            ?? $orderData['tracking_url']
            ?? null;

        $cleanTrackingCode = trim((string)$trackingCode);
        $cleanOrderNumber = trim((string)$order->order_number);
        $cleanOrderId = trim((string)$order->id);

        $changed = false;

        // Geçerli bir tracking code varsa (sipariş numarasının kendisi değilse) kaydet
        if (
            !empty($cleanTrackingCode)
            && $cleanTrackingCode !== $cleanOrderNumber
            && $cleanTrackingCode !== $cleanOrderId
            && $cleanTrackingCode !== '#' . $cleanOrderNumber
        ) {
            $order->cargo_tracking_code = $cleanTrackingCode;
            $changed = true;
            Log::info("Kargo takip kodu anında kaydedildi. Sipariş: #{$order->order_number}, Kod: {$cleanTrackingCode}");
        }

        // Kargo firması kaydet
        if (!empty($cargoCompany)) {
            $order->cargo_company = $cargoCompany;
            $changed = true;
        } elseif (empty($order->cargo_company)) {
            $order->cargo_company = 'DHL eCommerce';
            $changed = true;
        }

        // Tracking URL varsa loga yaz (ileride DB alanı eklenebilir)
        if (!empty($trackingUrl)) {
            Log::info("Porego tracking URL: {$trackingUrl} (Sipariş: #{$order->order_number})");
        }

        if ($changed) {
            // KRİTİK: saveQuietly() kullanılmalı!
            // Çünkü sendOrder() doğrudan OrderObserver::updated() içinden çağrıldığında
            // Eloquent henüz syncOriginal() yapmamış oluyor; normal save() çağrılırsa
            // OrderObserver::updated() ikinci kez (recursive) tetiklenir ve stok 2 defa düşer!
            $order->saveQuietly();
            
            // Gerçek kargo kodu kaydedildiyse ve sipariş henüz shipped değilse, otomatik shipped yap
            $cleanCode = trim((string)$order->cargo_tracking_code);
            if (
                !empty($cleanCode) 
                && !str_starts_with($cleanCode, '33')
                && $cleanCode !== trim((string)$order->order_number)
                && $cleanCode !== trim((string)$order->id)
                && in_array($order->status, ['pending', 'processing'])
            ) {
                $oldStatus = $order->status;
                $order->status = 'shipped';
                $order->saveQuietly();
                \App\Models\OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'old_status' => $oldStatus,
                    'new_status' => 'shipped',
                    'changed_by' => null,
                    'note' => "Porego gerçek kargo kodu ({$cleanCode}) ile otomatik kargolandı.",
                ]);
                Log::info("Gerçek kargo kodu geldi, sipariş otomatik shipped yapıldı. Sipariş: #{$order->order_number}, Kod: {$cleanCode}");
            }
        }
    }

    /**
     * Sipariş için Porego QNB E-Fatura API'si üzerinden fatura oluşturur
     */
    public function createInvoice(Order $order)
    {
        if (!$this->apiKey || !$this->apiSecret) {
            Log::warning("Porego API Key veya Secret eksik olduğu için #{$order->order_number} numaralı siparişe fatura kesilemedi.");
            return ['success' => false, 'message' => 'API kimlik bilgileri eksik.'];
        }

        try {
            // TODO: QNB E-Fatura için gerçek API uç noktasını buraya yazın
            // Örnek: $invoiceApiUrl = 'https://back.porego.com/depokargo/api/v1/merchant-api/v1/orders/' . $order->order_number . '/invoice';
            $invoiceApiUrl = "{$this->apiUrl}/orders/{$order->order_number}/invoice"; // TAHMİNİ URL

            // TODO: QNB E-Fatura için gereken ek parametreleri ekleyin (TC/VKN vb.)
            $payload = [
                'orderNumber' => $order->order_number,
                // 'identityNumber' => '11111111111', // VKN veya TCKN
            ];

            $response = Http::withHeaders([
                'X-Api-Key' => $this->apiKey,
                'X-Api-Secret' => $this->apiSecret,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->post($invoiceApiUrl, $payload);

            if ($response->successful()) {
                // Fatura kesildiğinde veritabanını güncelle
                $order->is_invoiced = true;
                
                // Eğer Porego bize bir fatura PDF linki dönüyorsa onu da kaydedelim
                // $order->invoice_url = $response->json('invoiceUrl'); 
                
                $order->saveQuietly();

                Log::info("Sipariş (#{$order->order_number}) için başarıyla e-fatura kesildi.");
                return ['success' => true, 'message' => 'Fatura başarıyla oluşturuldu.'];
            } else {
                Log::error("Porego QNB E-Fatura Hatası. Sipariş No: {$order->order_number}", [
                    'status' => $response->status(),
                    'response' => $response->json()
                ]);
                return [
                    'success' => false, 
                    'message' => 'Fatura kesilirken hata oluştu: ' . ($response->json('message') ?? $response->status())
                ];
            }
        } catch (\Throwable $e) {
            Log::error("Porego QNB E-Fatura İstisnası. Sipariş No: {$order->order_number}", [
                'error' => $e->getMessage()
            ]);
            return ['success' => false, 'message' => 'Sistemsel bir hata oluştu: ' . $e->getMessage()];
        }
    }

    /**
     * Porego üzerinden SMS gönderir
     */
    public function sendSms($phone, $message)
    {
        if (!$this->apiKey || !$this->apiSecret) {
            Log::warning("Porego API Key veya Secret eksik olduğu için SMS gönderilemedi: {$phone}");
            return ['success' => false, 'message' => 'API kimlik bilgileri eksik.'];
        }

        try {
            // TAHMİNİ URL (Porego SMS servisi için)
            $smsApiUrl = "{$this->apiUrl}/sms/send"; 

            $payload = [
                'phone' => $phone,
                'message' => $message,
            ];

            $response = Http::withHeaders([
                'X-Api-Key' => $this->apiKey,
                'X-Api-Secret' => $this->apiSecret,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->post($smsApiUrl, $payload);

            if ($response->successful()) {
                Log::info("Porego SMS başarıyla gönderildi. Telefon: {$phone}");
                return ['success' => true, 'message' => 'SMS başarıyla gönderildi.'];
            } else {
                Log::error("Porego SMS Gönderim Hatası. Telefon: {$phone}", [
                    'status' => $response->status(),
                    'response' => $response->json()
                ]);
                return [
                    'success' => false, 
                    'message' => 'SMS gönderilirken hata oluştu: ' . ($response->json('message') ?? $response->status())
                ];
            }
        } catch (\Exception $e) {
            Log::error("Porego SMS Gönderim İstisnası. Telefon: {$phone}", [
                'error' => $e->getMessage()
            ]);
            return ['success' => false, 'message' => 'Sistemsel bir hata oluştu: ' . $e->getMessage()];
        }
    }

    /**
     * Tüm ürünleri veya seçilen ürünleri Porego / Paketfy stok yönetimi API'sine aktarır/senkronize eder.
     */
    public function syncProducts($productsQuery = null)
    {
        if (!$this->apiKey || !$this->apiSecret) {
            Log::warning("Porego API Key veya Secret eksik olduğu için ürün senkronizasyonu yapılamadı.");
            return ['success' => false, 'message' => 'Porego API Anahtarları (.env) tanımlı değil.', 'synced_count' => 0];
        }

        try {
            $products = $productsQuery ? $productsQuery->get() : \App\Models\Product::with(['variants', 'images'])->get();
            $itemsPayload = [];

            foreach ($products as $product) {
                $productImage = $product->images->first()?->image_url ?: url('/favicon.png');
                if (!empty($productImage) && !str_starts_with($productImage, 'http')) {
                    $productImage = asset($productImage);
                }

                if ($product->variants->isNotEmpty()) {
                    foreach ($product->variants as $variant) {
                        $sku = $variant->sku ?: ($product->sku ?: 'SKU-V' . $variant->id);
                        $variantName = $variant->size ? "Beden: {$variant->size}" : "";
                        $fullName = $product->name . ($variantName ? " ({$variantName})" : "");

                        $itemsPayload[] = [
                            'platformProductId' => (string)$product->id,
                            'platformVariantId' => (string)$variant->id,
                            'sku'               => $sku,
                            'productSku'        => $sku,
                            'barcode'           => $sku,
                            'code'              => $sku,
                            'name'              => $fullName,
                            'productName'       => $fullName,
                            'title'             => $fullName,
                            'price'             => (float)($variant->price ?: $product->price),
                            'discountPrice'     => (float)($variant->discount_price ?: $product->discount_price ?: 0),
                            'stock'             => (int)($variant->stock ?? 0),
                            'quantity'          => (int)($variant->stock ?? 0),
                            'size'              => $variant->size,
                            'color'             => is_array($variant->color) ? implode(', ', $variant->color) : $variant->color,
                            'imageUrl'          => $productImage,
                            'active'            => (bool)$product->status,
                        ];
                    }
                } else {
                    $sku = $product->sku ?: 'SKU-P' . $product->id;
                    $itemsPayload[] = [
                        'platformProductId' => (string)$product->id,
                        'platformVariantId' => null,
                        'sku'               => $sku,
                        'productSku'        => $sku,
                        'barcode'           => $sku,
                        'code'              => $sku,
                        'name'              => $product->name,
                        'productName'       => $product->name,
                        'title'             => $product->name,
                        'price'             => (float)$product->price,
                        'discountPrice'     => (float)($product->discount_price ?: 0),
                        'stock'             => (int)($product->stock ?? 0),
                        'quantity'          => (int)($product->stock ?? 0),
                        'imageUrl'          => $productImage,
                        'active'            => (bool)$product->status,
                    ];
                }
            }

            if (empty($itemsPayload)) {
                return ['success' => true, 'message' => 'Senkronize edilecek aktif ürün bulunamadı.', 'synced_count' => 0];
            }

            // Porego / Paketfy ürün ve stok senkronizasyon uç noktalarına gönderim
            $syncEndpoints = [
                "{$this->apiUrl}/products/sync",
                "{$this->apiUrl}/products/batch",
                "{$this->apiUrl}/products",
            ];

            $success = false;
            $responseMessage = '';

            foreach ($syncEndpoints as $endpoint) {
                try {
                    $response = Http::withHeaders([
                        'X-Api-Key' => $this->apiKey,
                        'X-Api-Secret' => $this->apiSecret,
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ])->post($endpoint, [
                        'products' => $itemsPayload,
                        'items' => $itemsPayload,
                    ]);

                    if ($response->successful()) {
                        $success = true;
                        Log::info("Porego Ürün Senkronizasyonu Başarılı ({$endpoint}): " . count($itemsPayload) . " ürün/varyant aktarıldı.");
                        break;
                    } else {
                        $msg = $response->json('message') ?: ($response->json('error') ?: $response->body());
                        if (empty($msg)) {
                            $msg = "HTTP " . $response->status() . " (Yanıt metni boş)";
                        }
                        if ($response->status() === 401) {
                            $msg = "API Kimlik Doğrulama Hatası (401 - Unauthorized). Lütfen .env dosyasındaki POREGO_API_KEY ve POREGO_API_SECRET anahtarlarını kontrol ediniz.";
                        } elseif ($response->status() === 403) {
                            $msg = "Porego API (403 Erişim Engellendi): Porego API anahtarınız doğrudan ürün eklemeye yetkili görünmüyor. Porego (Paketfy) panelindeki 'Stok Yönetimi > Mağazanızı Senkronize Edin' butonunu kullanabilirsiniz. Sitemizdeki ürün API beslemesi ('https://patenliayakkabilar.com/api/porego/products') hazır ve aktiftir.";
                        }
                        $responseMessage = $msg;
                    }
                } catch (\Throwable $e) {
                    $responseMessage = $e->getMessage();
                }
            }

            if ($success) {
                return [
                    'success' => true,
                    'message' => count($itemsPayload) . ' adet ürün/varyant Porego stok sistemine başarıyla aktarıldı.',
                    'synced_count' => count($itemsPayload),
                ];
            } else {
                Log::warning("Porego Ürün Senkronizasyon Hatası: " . $responseMessage);
                return [
                    'success' => false,
                    'message' => $responseMessage,
                    'synced_count' => 0,
                ];
            }
        } catch (\Throwable $e) {
            Log::error("Porego Ürün Senkronizasyon İstisnası: " . $e->getMessage());
            return ['success' => false, 'message' => 'İstisna: ' . $e->getMessage(), 'synced_count' => 0];
        }
    }

    /**
     * Tek bir ürün veya varyant stoğunu Porego'da günceller
     */
    public function syncProductStock($variantOrProduct)
    {
        if (!$this->apiKey || !$this->apiSecret) return false;

        try {
            $sku = $variantOrProduct->sku;
            $stock = (int)($variantOrProduct->stock ?? 0);

            if (!$sku) return false;

            $payload = [
                'sku' => $sku,
                'stock' => $stock,
                'quantity' => $stock,
            ];

            Http::withHeaders([
                'X-Api-Key' => $this->apiKey,
                'X-Api-Secret' => $this->apiSecret,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->post("{$this->apiUrl}/products/update-stock", $payload);

            return true;
        } catch (\Throwable $e) {
            Log::error("Porego tekli stok güncelleme hatası: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Sipariş için Porego'dan canlı kargo takip bilgilerini çeker ve veritabanına kaydeder.
     */
    public function fetchAndSaveOrderTracking(Order $order, ?array $preloadedPoregoOrder = null): ?array
    {
        // ═══════════════════════════════════════════════════════════════════
        // ÇELİK KORUMA: İade/İptal edilmiş siparişlerin statüsü DEĞİŞTİRİLEMEZ
        // Kullanıcı kuralı: "iade olarak statü değişti an değiştirilemez olsun"
        // ═══════════════════════════════════════════════════════════════════
        $protectedStatuses = ['returned', 'cancelled', 'return_started'];
        if (in_array($order->status, $protectedStatuses)) {
            Log::info("Porego fetchAndSave: Korumalı statü ({$order->status}), atlanıyor. Sipariş #{$order->order_number}");
            return null;
        }
        if ($order->payment_status === 'refunded') {
            Log::info("Porego fetchAndSave: Ödeme iade edilmiş, atlanıyor. Sipariş #{$order->order_number}");
            return null;
        }

        // Eğer sipariş geçmişinde yetkili/admin tarafından yapılmış bir iade veya iptal kaydı varsa DOKUNMA
        $hasAdminTerminalHistory = \App\Models\OrderStatusHistory::where('order_id', $order->id)
            ->whereNotNull('changed_by')
            ->whereIn('new_status', $protectedStatuses)
            ->exists();

        if ($hasAdminTerminalHistory) {
            Log::info("Porego fetchAndSave: Sipariş geçmişinde admin iade/iptal kararı var, statü kilitli. Sipariş #{$order->order_number}");
            return null;
        }

        $apiKey = \App\Models\Setting::where('key', 'porego_api_key')->value('value') ?: $this->apiKey;
        $apiSecret = \App\Models\Setting::where('key', 'porego_api_secret')->value('value') ?: $this->apiSecret;
        $apiUrl = \App\Models\Setting::where('key', 'porego_api_url')->value('value') ?: $this->apiUrl;

        if (!$apiKey || !$apiSecret) {
            Log::warning("Porego API anahtarları tanımlı değil, kargo takip çekilemiyor.");
            return null;
        }

        try {
            // Önceden toplu çekilmiş veri varsa doğrudan kullan, API'yi tekrar arama
            $poregoOrder = $preloadedPoregoOrder;

            $cachedPoregoNo = $this->getCachedPoregoOrderNumber($order);

            // ====================================================================
            // STRATEJİ: Porego'dan siparişi bul (Toplu haritada yoksa)
            // ====================================================================
            if (!$poregoOrder) {
                // === Strateji 1: Doğrudan Merchant API — GET /orders/{orderNumber} ===
                $directCandidates = array_values(array_unique(array_filter([
                    $cachedPoregoNo,
                    trim((string) $order->order_number),
                ])));

                foreach ($directCandidates as $directIdentifier) {
                    try {
                        $directResp = Http::withHeaders([
                            'X-Api-Key' => $apiKey,
                            'X-Api-Secret' => $apiSecret,
                            'Accept' => 'application/json',
                        ])->timeout(10)->get("{$apiUrl}/orders/{$directIdentifier}");

                        if ($directResp->successful()) {
                            $rawDirect = $directResp->json();
                            $directData = is_array($rawDirect) ? ($rawDirect['data'] ?? $rawDirect['order'] ?? $rawDirect) : null;
                            if (is_array($directData) && (!empty($directData['id']) || !empty($directData['status']) || !empty($directData['orderNumber']))) {
                                $poregoOrder = $directData;
                                $this->cachePoregoOrderReference($order->order_number, $directData);
                                Log::info("Porego sipariş bulundu (doğrudan endpoint: {$directIdentifier}): #{$order->order_number}, Status: " . ($directData['status'] ?? 'N/A'));
                                break;
                            }
                        } else {
                            Log::info("Porego doğrudan endpoint ({$directIdentifier}): Status {$directResp->status()} (Sipariş: #{$order->order_number})");
                        }
                    } catch (\Throwable $e) {
                        Log::info("Porego doğrudan endpoint hatası ({$directIdentifier}): " . $e->getMessage());
                    }
                }
            }

            // === Strateji 2: Dashboard API — JWT token ile arama ===
            if (!$poregoOrder) {
                $dashboardUrl = \App\Models\Setting::where('key', 'porego_dashboard_api_url')->value('value') ?: $this->dashboardApiUrl;
                $sessionCookie = \App\Models\Setting::where('key', 'porego_session_cookie')->value('value') ?: $this->sessionCookie;

                if (!empty($sessionCookie)) {
                    $jwtToken = $sessionCookie;
                    if (preg_match('/app_token=([^;]+)/', $sessionCookie, $m)) {
                        $jwtToken = trim($m[1]);
                    }

                    $dashHeaders = [
                        'Accept' => 'application/json',
                        'Authorization' => "Bearer {$jwtToken}",
                    ];

                    // 2a. Dashboard API: Doğrudan sipariş numarası ile arama
                    try {
                        // Porego platformOrderNumber ile arama — ?search= veya ?platformOrderNumber= dene
                        $searchUrls = [
                            "{$dashboardUrl}/orders?platformOrderNumber={$order->order_number}&size=5",
                            "{$dashboardUrl}/orders?search={$order->order_number}&size=10",
                        ];

                        foreach ($searchUrls as $searchUrl) {
                            $searchResp = Http::withHeaders($dashHeaders)
                                ->withOptions(['verify' => false])
                                ->timeout(10)
                                ->get($searchUrl);

                            if ($searchResp->successful()) {
                                $searchBody = $searchResp->json();
                                $searchList = $searchBody['content'] ?? ($searchBody['data'] ?? (is_array($searchBody) ? $searchBody : []));
                                foreach ($searchList as $item) {
                                    $pNo = (string)($item['platformOrderNumber'] ?? '');
                                    $pId = (string)($item['platformOrderId'] ?? '');
                                    $oNo = (string)($item['orderNumber'] ?? '');

                                    if (
                                        $pNo === (string)$order->order_number
                                        || $pId === (string)$order->id
                                        || $oNo === (string)$order->order_number
                                    ) {
                                        $poregoOrder = $item;
                                        Log::info("Porego sipariş bulundu (Dashboard API search): #{$order->order_number}, Status: " . ($item['status'] ?? 'N/A'));
                                        break 2;
                                    }
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::info("Porego Dashboard API arama hatası: " . $e->getMessage());
                    }

                    // 2b. Dashboard API: Paginated liste (tüm durumlar dahil)
                    if (!$poregoOrder) {
                        try {
                            // completed/delivered dahil tüm siparişleri getirmeyi dene
                            $statusFilters = ['', '&status=COMPLETED', '&status=DELIVERED'];
                            foreach ($statusFilters as $statusFilter) {
                                $dashPage = 0;
                                while ($dashPage < 10) {
                                    $dashResp = Http::withHeaders($dashHeaders)
                                        ->withOptions(['verify' => false])
                                        ->timeout(10)
                                        ->get("{$dashboardUrl}/orders?page={$dashPage}&size=50{$statusFilter}");

                                    if (!$dashResp->successful()) break;

                                    $dashBody = $dashResp->json();
                                    $dashList = $dashBody['content'] ?? ($dashBody['data'] ?? []);

                                    foreach ($dashList as $item) {
                                        $pNo = (string)($item['platformOrderNumber'] ?? '');
                                        $pId = (string)($item['platformOrderId'] ?? '');

                                        if ($pNo === (string)$order->order_number || $pId === (string)$order->id) {
                                            $poregoOrder = $item;
                                            Log::info("Porego sipariş bulundu (Dashboard API paginated): #{$order->order_number}, Status: " . ($item['status'] ?? 'N/A'));
                                            break 3; // Tüm döngülerden çık
                                        }
                                    }

                                    if ($dashBody['last'] ?? true) break;
                                    $dashPage++;
                                }
                            }
                        } catch (\Throwable $e) {
                            Log::info("Porego Dashboard API paginated hatası: " . $e->getMessage());
                        }
                    }
                }
            }

            // === Strateji 3: Merchant API paginated (orijinal yöntem — fallback) ===
            if (!$poregoOrder) {
                $page = 0;
                while ($page < 30) {
                    $response = Http::withHeaders([
                        'X-Api-Key' => $apiKey,
                        'X-Api-Secret' => $apiSecret,
                        'Accept' => 'application/json',
                    ])->timeout(10)->get("{$apiUrl}/orders", ['page' => $page, 'size' => 50]);

                    if (!$response->successful()) {
                        Log::warning("Porego sipariş listesi alınamadı. Status: " . $response->status());
                        break;
                    }

                    $body = $response->json();
                    $content = $body['content'] ?? [];

                    foreach ($content as $item) {
                        $pNo = trim((string) ($item['platformOrderNumber'] ?? ''));
                        $pId = trim((string) ($item['platformOrderId'] ?? ''));
                        $oNo = trim((string) ($item['orderNumber'] ?? ''));

                        if (
                            $pNo === (string) $order->order_number
                            || $pId === (string) $order->id
                            || $oNo === (string) $order->order_number
                            || ($cachedPoregoNo && $oNo === $cachedPoregoNo)
                        ) {
                            $poregoOrder = $item;
                            $this->cachePoregoOrderReference($order->order_number, $item);
                            Log::info("Porego sipariş bulundu (Merchant paginated): #{$order->order_number}, Status: " . ($item['status'] ?? 'N/A'));
                            break 2;
                        }
                    }

                    if ($body['last'] ?? true) break;
                    $page++;
                }
            } // end if (!$poregoOrder)

            if (!$poregoOrder) {
                Log::info("Porego'da sipariş bulunamadı: #{$order->order_number}");
                return null;
            }

            // ===== Porego OrderResponse alanları =====
            $platformTracking = $poregoOrder['carrierTrackingNumber'] ?? ($poregoOrder['platformCargoTrackingNumber'] ?? null);
            $platformCompany = $poregoOrder['carrierName'] ?? ($poregoOrder['carrierCode'] ?? ($poregoOrder['platformCargoCompany'] ?? null));
            
            $trackingNumber = $platformTracking ?? $poregoOrder['trackingNumber'] ?? null;
            $cargoCompany = $platformCompany; 
            
            // Eğer gerçek kargo takip linki varsa (carrierTrackingUrl), Porego'nun linkini ez
            $trackingUrl = $poregoOrder['carrierTrackingUrl'] ?? ($poregoOrder['trackingUrl'] ?? null);
            
            // Porego kargo durumunu shipmentStatus, status veya orderStatus alanında tutar (shipmentStatus öncelikli)
            $status = $poregoOrder['shipmentStatus'] 
                ?? ($poregoOrder['shipment_status'] 
                ?? ($poregoOrder['status'] 
                ?? ($poregoOrder['orderStatus'] ?? null)));
            
            // Porego'nun kargo mesajı alanı — bazen status hâlâ SHIPPED iken cargoMessage "Teslim Edildi" olabiliyor
            $cargoMessage = $poregoOrder['cargoMessage'] ?? ($poregoOrder['cargo_message'] ?? ($poregoOrder['statusMessage'] ?? ($poregoOrder['message'] ?? null)));
            // deliveryDate alanı — eğer teslim tarihi varsa sipariş teslim edilmiştir
            $deliveryDate = $poregoOrder['deliveryDate'] ?? ($poregoOrder['delivery_date'] ?? ($poregoOrder['deliveredAt'] ?? ($poregoOrder['delivered_at'] ?? null)));
            // delivered flag kontrolü
            $isDeliveredFlag = ($poregoOrder['delivered'] ?? ($poregoOrder['isDelivered'] ?? false));

            // === DEBUG LOG: Porego'dan gelen ham veriyi logla ===
            Log::info("Porego fetchAndSave HAM VERİ: Sipariş #{$order->order_number}", [
                'porego_status' => $status,
                'cargoMessage' => $cargoMessage,
                'deliveryDate' => $deliveryDate,
                'isDeliveredFlag' => $isDeliveredFlag,
                'current_db_status' => $order->status,
                'trackingNumber' => $trackingNumber,
                'carrierTrackingNumber' => $poregoOrder['carrierTrackingNumber'] ?? null,
                'all_keys' => array_keys($poregoOrder),
            ]);

            $cleanTrackingNumber = trim((string)$trackingNumber);
            $cleanOrderNumber = trim((string)$order->order_number);
            $cleanOrderId = trim((string)$order->id);

            $changed = false;
            $newStatus = null;

            // ===== Statü ilerleme sırası (düşükten yükseğe) =====
            // Admin tarafından yapılan statü değişikliklerinin Porego tarafından ezilmesini önlemek için
            // sadece İLERİ YÖNLÜ statü geçişlerine izin verilir.
            $statusOrder = [
                'pending'       => 1,
                'processing'    => 2,
                'shipped'       => 3,
                'delivered'     => 4,
                'return_started'=> 5,
                'returned'      => 6,
                'cancelled'     => 99, // İptal her zaman kabul edilir (özel durum)
            ];

            // Durum eşleştirmesi
            if ($status) {
                $upperStatus = strtoupper((string)$status);
                $newStatus = match ($upperStatus) {
                    'SHIPPED', 'IN_TRANSIT', 'ON_THE_WAY', 'CARGO', 'TRANSFER_STAGE', 'OUT_FOR_DELIVERY' => 'shipped',
                    'COMPLETED', 'DELIVERED', 'ARCHIVED', 'TESLİM EDİLDİ', 'TESLIM EDILDI', 'DELIVERED_TO_RECEIVER' => 'delivered',
                    'RETURNED', 'IN_TRANSIT_RETURN', 'REFUNDED', 'RETURN', 'İADE', 'IADE', 'İADE EDİLDİ', 'IADE EDILDI', 'RETURN_COMPLETED', 'RETURN_TO_SENDER' => 'returned',
                    'CANCELLED', 'CANCELED', 'CANCEL', 'VOID', 'REJECTED', 'FAILED_DELIVERY', 'DELETED', 'İPTAL', 'IPTAL', 'İPTAL EDİLDİ', 'IPTAL EDILDI', 'LOST' => 'cancelled',
                    'FAILED' => 'cancelled',
                    'READY', 'PENDING', 'CREATED' => 'processing',
                    default => null
                };
                
                // Yan kanal kontrolü (sadece kesin ve açık teslim durumlarında)
                if (($newStatus === null || $newStatus === 'shipped') && $this->isPoregoDelivered($poregoOrder, $cargoMessage, $deliveryDate, $isDeliveredFlag)) {
                    Log::info("Porego teslim tespiti (yan kanal): Sipariş #{$order->order_number}, status={$status}, cargoMessage={$cargoMessage}, deliveryDate={$deliveryDate}");
                    $newStatus = 'delivered';
                }
                
                // === DHL eCommerce Gerçek Kargo Durumu Kontrolü ===
                // Porego API siparişi SHIPPED döndürüyor ama DHL son adımında teslim veya iade etmiş olabilir.
                // DHL tracking stepper'ını analiz ederek son aktif adımı tespit et.
                if ($newStatus === 'shipped' && $order->status === 'shipped') {
                    $dhlTrackingNumber = $poregoOrder['carrierTrackingNumber'] ?? null;
                    if (!empty($dhlTrackingNumber)) {
                        $dhlStatus = $this->getDhlTrackingStatus($dhlTrackingNumber);
                        if ($dhlStatus) {
                            if ($dhlStatus['is_delivered']) {
                                Log::info("DHL teslim tespiti: Sipariş #{$order->order_number}, DHL Takip: {$dhlTrackingNumber} — Teslim Edildi ({$dhlStatus['title']})");
                                $newStatus = 'delivered';
                            } elseif ($dhlStatus['is_returned']) {
                                Log::info("DHL iade/başarısız tespiti: Sipariş #{$order->order_number}, DHL Takip: {$dhlTrackingNumber} — İade/Teslim Edilemedi ({$dhlStatus['title']})");
                                $newStatus = 'returned';
                            } else {
                                // Transfer Aşamasında, Teslim Biriminde, Gönderi Dağıtımda vb. -> KESİNLİKLE shipped kalır!
                                Log::info("DHL kargoda (Transfer/Yolda): Sipariş #{$order->order_number}, DHL Takip: {$dhlTrackingNumber} — {$dhlStatus['title']}");
                                $newStatus = 'shipped';
                            }
                        }
                    }
                }

                if ($newStatus && $order->status !== $newStatus) {
                    // Admin panelden porego_sync_locked=true yapılmışsa → Porego statü değişikliğini TAMAMEN ENGELLE
                    if ($order->porego_sync_locked) {
                        Log::info("Porego Senkronizasyonu: Admin kilidi aktif, statü korunuyor. Sipariş: #{$order->order_number}, " .
                            "Mevcut: {$order->status}, Porego: {$newStatus}");
                        $newStatus = null;
                    } else {
                        $currentLevel = $statusOrder[$order->status] ?? 0;
                        $newLevel = $statusOrder[$newStatus] ?? 0;

                        // Admin tarafından son 48 saatte değiştirilmiş mi kontrol et
                        $recentAdminChange = \App\Models\OrderStatusHistory::where('order_id', $order->id)
                            ->whereNotNull('changed_by')
                            ->where('created_at', '>=', now()->subHours(48))
                            ->latest('created_at')
                            ->first();

                        // SADECE ileri yönlü geçişlere izin ver (ör: shipped→delivered OK)
                        // GERİ yönlü geçişleri ENGELLE (ör: shipped→processing ENGELLE)
                        // İptal ve iade: admin değişikliği YOKSA kabul edilir
                        $isForwardTransition = ($newLevel > $currentLevel);

                        // Admin değişikliği varsa → TÜM Porego geçişlerini engelle (cancelled/returned dahil)
                        if ($recentAdminChange && !$isForwardTransition) {
                            Log::info("Porego Senkronizasyonu: Admin tarafından değiştirilmiş sipariş korunuyor. Sipariş: #{$order->order_number}, " .
                                "Mevcut: {$order->status}, Porego: {$newStatus}, Admin değişikliği: {$recentAdminChange->created_at}");
                            $newStatus = null; // Statü güncellenmeyecek
                        } elseif (!$isForwardTransition) {
                            // Admin değişikliği olmasa bile geri yönlü geçişlere izin verme
                            Log::info("Porego Senkronizasyonu: Geri yönlü statü geçişi engellendi. Sipariş: #{$order->order_number}, " .
                                "Mevcut: {$order->status} (seviye: {$currentLevel}), Porego: {$newStatus} (seviye: {$newLevel})");
                            $newStatus = null;
                        } else {
                            $order->status = $newStatus;
                            $changed = true;
                        }
                    }
                }
            }

            // Kapıda Ödeme siparişi teslim edildiğinde otomatik "Ödendi" yap
            $effectiveStatus = $newStatus ?: $order->status;
            if ($effectiveStatus === 'delivered' && $order->payment_method === 'cash_on_delivery' && $order->payment_status !== 'paid') {
                $order->payment_status = 'paid';
                $changed = true;
            }

            // Kargo takip kodu kaydet
            if (!empty($cleanTrackingNumber) && $cleanTrackingNumber !== $cleanOrderNumber && $cleanTrackingNumber !== $cleanOrderId && $cleanTrackingNumber !== '#' . $cleanOrderNumber) {
                // Eğer GERÇEK bir kargo numarası (carrierTrackingNumber) varsa KESİN GÜNCELLE
                // Yoksa, sadece DB'deki barkod BOŞSA güncelle (gerçek kodu ezmemek için)
                if ($platformTracking || empty($order->cargo_tracking_code)) {
                    if ($order->cargo_tracking_code !== $cleanTrackingNumber) {
                        $order->cargo_tracking_code = $cleanTrackingNumber;
                        $changed = true;
                    }
                }
                
                // Kargo firması için de aynısı
                if (!empty($cargoCompany) || empty($order->cargo_company)) {
                    $fallbackCompany = $cargoCompany ?: 'DHL eCommerce';
                    if ($order->cargo_company !== $fallbackCompany) {
                        $order->cargo_company = $fallbackCompany;
                        $changed = true;
                    }
                }
            }

            if ($changed) {
                $oldStatus = $order->getOriginal('status');
                $statusChanged = ($oldStatus !== $order->status);
                
                // saveQuietly() kullan — Observer'ın tetiklenmesini engelle
                // Observer çift tetiklenirse OrderStatusHistory mükerrer kayıt oluşur
                // ve potansiyel yan etkiler (çift fatura, çift SMS) oluşabilir
                $order->saveQuietly();
                
                Log::info("Porego Senkronizasyonu: Sipariş #{$order->order_number} güncellendi. Status: {$order->status}, Kargo: {$order->cargo_tracking_code}" .
                    ($statusChanged ? " (eski: {$oldStatus})" : ''));
                
                // Durum değiştiyse OrderStatusHistory kaydı oluştur (Observer devre dışı olduğu için manuel)
                if ($statusChanged) {
                    try {
                        \App\Models\OrderStatusHistory::create([
                            'order_id' => $order->id,
                            'old_status' => $oldStatus,
                            'new_status' => $order->status,
                            'changed_by' => null, // Cron/Porego senkronizasyonu
                            'note' => "Porego senkronizasyonu ile durum güncellendi: {$order->status}",
                            'created_at' => now(),
                        ]);
                    } catch (\Throwable $historyEx) {
                        Log::warning("OrderStatusHistory kayıt hatası: " . $historyEx->getMessage());
                    }
                    
                    // SADECE ve SADECE durum İLK KEZ delivered'a geçtiyse iş mantığını tetikle
                    if ($order->status === 'delivered' && $oldStatus !== 'delivered') {
                        try {
                            // GİB E-Arşiv fatura oluştur
                            app(\App\Services\GibEArsivService::class)->autoInvoiceAndSendMail($order);
                        } catch (\Throwable $gibEx) {
                            Log::error("Porego sync GİB E-Arşiv hatası: " . $gibEx->getMessage());
                        }

                        try {
                            // Muhasebe satış kaydı
                            $existingSale = \App\Models\AccountingEntry::where('order_id', $order->id)
                                ->where('type', \App\Models\AccountingEntry::TYPE_SALE)
                                ->first();
                            if (!$existingSale) {
                                \App\Models\AccountingEntry::recordSale($order);
                            }
                        } catch (\Throwable $accEx) {
                            Log::error("Porego sync muhasebe kaydı hatası: " . $accEx->getMessage());
                        }

                        try {
                            // Teslim edildi e-postası (Mükerrer gönderim korumalı)
                            $deliveredMailLock = "mail_sent_delivered_order_{$order->id}";
                            if (!empty($order->customer_email) && \Illuminate\Support\Facades\Cache::add($deliveredMailLock, now()->toIso8601String(), now()->addDays(7))) {
                                \Illuminate\Support\Facades\Mail::to($order->customer_email)
                                    ->send(new \App\Mail\ShippingUpdateMail($order));
                            }
                        } catch (\Throwable $mailEx) {
                            Log::error("Porego sync teslim maili hatası: " . $mailEx->getMessage());
                        }
                    }
                    
                    // Cache'leri temizle
                    \Illuminate\Support\Facades\Cache::forget('orders_tab_counts');
                    \Illuminate\Support\Facades\Cache::forget('orders_pending_count');
                }
            }

            // Frontend için canlı veri döndür
            return [
                'tracking_code'  => $cleanTrackingNumber ?: $order->cargo_tracking_code,
                'cargo_name'     => $cargoCompany ?: ($order->cargo_company ?: 'DHL eCommerce'),
                'tracking_url'   => $trackingUrl,
                'status'         => $order->status,
                'payment_status' => $order->payment_status,
                'raw_status'     => $status,
                'porego_order_number' => $poregoOrder['orderNumber'] ?? null,
            ];

        } catch (\Throwable $e) {
            Log::error("Porego kargo takip çekme hatası (#{$order->order_number}): " . $e->getMessage());
        }

        return null;
    }

    /**
     * DHL eCommerce tracking sayfasını POST ile sorgulayarak kargonun gerçek durumunu analiz eder.
     * 
     * DHL Stepper Yapısı:
     * 1. Gönderi Hazırlanıyor
     * 2. Transfer Aşamasında
     * 3. Teslim Biriminde
     * 4. Gönderi Dağıtımda
     * 5. Sonuç Adımı: Teslim Edildi (succes) | İade Edildi (returned) | Teslim Edilemedi (returned)
     * 
     * Son "active" olan adım kargonun GÜNCEL durumudur.
     */
    protected function getDhlTrackingStatus(string $trackingNumber): ?array
    {
        try {
            $response = Http::asForm()
                ->timeout(10)
                ->post('https://kargotakip.dhlecommerce.com.tr/gonderi-takip-detay', [
                    'takipNo' => $trackingNumber,
                ]);

            if (!$response->successful()) {
                Log::info("DHL tracking kontrol başarısız: Status {$response->status()}, Takip: {$trackingNumber}");
                return null;
            }

            $html = $response->body();

            if (preg_match('/<div class="wherePostBox">\s*<ul>(.*?)<\/ul>/s', $html, $ulMatch)) {
                $ulContent = $ulMatch[1];
                if (preg_match_all('/<li\s+class="([^"]*)"[^>]*>.*?<div\s+class="title"[^>]*>([^<]+)<\/div>/s', $ulContent, $liMatches, PREG_SET_ORDER)) {
                    $lastActiveTitle = null;
                    $lastActiveClass = null;

                    foreach ($liMatches as $li) {
                        $class = $li[1];
                        $title = html_entity_decode(trim($li[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        if (preg_match('/\bactive\b/', $class)) {
                            $lastActiveTitle = $title;
                            $lastActiveClass = $class;
                        }
                    }

                    if ($lastActiveTitle !== null) {
                        $upperTitle = mb_strtoupper($lastActiveTitle, 'UTF-8');

                        $isDelivered = str_contains($lastActiveClass, 'succes')
                            || (str_contains($upperTitle, 'TESLİM EDİLDİ') && !str_contains($upperTitle, 'EDİLEMEDİ') && !str_contains($upperTitle, 'EDILMEDI'));

                        $isReturned = str_contains($lastActiveClass, 'returned')
                            || str_contains($upperTitle, 'İADE')
                            || str_contains($upperTitle, 'IADE')
                            || str_contains($upperTitle, 'TESLİM EDİLEMEDİ')
                            || str_contains($upperTitle, 'TESLIM EDILEMEDI');

                        $isInTransit = str_contains($upperTitle, 'TRANSFER')
                            || str_contains($upperTitle, 'YOLDA')
                            || str_contains($upperTitle, 'BİRİMİNDE')
                            || str_contains($upperTitle, 'BIRIMINDE')
                            || str_contains($upperTitle, 'DAĞITIMDA')
                            || str_contains($upperTitle, 'DAGITIMDA')
                            || str_contains($upperTitle, 'HAZIRLANIYOR');

                        return [
                            'title' => $lastActiveTitle,
                            'class' => $lastActiveClass,
                            'is_delivered' => $isDelivered && !$isReturned,
                            'is_returned' => $isReturned,
                            'is_in_transit' => $isInTransit && !$isDelivered && !$isReturned,
                        ];
                    }
                }
            }

            return null;

        } catch (\Throwable $e) {
            Log::info("DHL tracking parse hatası ({$trackingNumber}): " . $e->getMessage());
            return null;
        }
    }

    /**
     * Porego API yanıtındaki yan kanal verilerini kullanarak siparişin teslim edilip edilmediğini tespit eder.
     * Negatif durumlar (İade, Transfer, Dağıtımda, Teslim Edilemedi) KESİNLİKLE teslim kabul edilmez.
     */
    protected function isPoregoDelivered(?array $poregoOrder, ?string $cargoMessage, ?string $deliveryDate, mixed $isDeliveredFlag): bool
    {
        // 1. Delivered flag kontrolü (kesin boolean true veya 1)
        if ($isDeliveredFlag === true || $isDeliveredFlag === 1 || $isDeliveredFlag === '1') {
            return true;
        }

        // 2. Cargo message kontrolü — SADECE kesin teslim ifadeleri (EDİLEMEDİ, İADE, TRANSFER içermeyen)
        if (!empty($cargoMessage)) {
            $upperMsg = mb_strtoupper(trim((string)$cargoMessage), 'UTF-8');

            $negativeWords = ['EDİLEMEDİ', 'EDILMEDI', 'İADE', 'IADE', 'TRANSFER', 'AŞAMASINDA', 'ASAMASINDA', 'YOLDA', 'BİRİMİNDE', 'BIRIMINDE', 'DAĞITIMDA', 'DAGITIMDA', 'BAŞARISIZ', 'BASARISIZ'];
            foreach ($negativeWords as $neg) {
                if (str_contains($upperMsg, $neg)) {
                    return false;
                }
            }

            $exactDeliveryPhrases = [
                'TESLİM EDİLDİ', 'TESLIM EDILDI', 'TESLİM EDİLMİŞTİR', 'TESLIM EDILMISTIR',
                'DELIVERED_TO_RECEIVER', 'DELIVERED', 'COMPLETED',
                'ALICIYA TESLİM EDİLDİ', 'ALICISINA TESLİM EDİLDİ',
            ];
            foreach ($exactDeliveryPhrases as $phrase) {
                if (str_contains($upperMsg, $phrase)) {
                    return true;
                }
            }
        }

        // 3. Status text kontrolü (EDİLEMEDİ, İADE, TRANSFER içermeyen)
        if ($poregoOrder) {
            $statusText = mb_strtoupper(trim((string)($poregoOrder['statusText'] ?? ($poregoOrder['statusLabel'] ?? ($poregoOrder['statusDescription'] ?? '')))), 'UTF-8');
            if (!empty($statusText)) {
                $negativeWords = ['EDİLEMEDİ', 'EDILMEDI', 'İADE', 'IADE', 'TRANSFER', 'AŞAMASINDA', 'YOLDA', 'BİRİMİNDE', 'DAĞITIMDA', 'BAŞARISIZ'];
                foreach ($negativeWords as $neg) {
                    if (str_contains($statusText, $neg)) {
                        return false;
                    }
                }

                $exactDeliveryPhrases = ['TESLİM EDİLDİ', 'TESLIM EDILDI', 'DELIVERED', 'COMPLETED'];
                foreach ($exactDeliveryPhrases as $tw) {
                    if (str_contains($statusText, $tw)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Yanlışlıkla 'delivered' (Teslim Edildi) olarak işaretlenen siparişleri tespit edip
     * gerçek durumlarına (Kargoda / İade Edildi) geri döndürür.
     */
    public function autoRepairErroneousDeliveries(): int
    {
        $repairedCount = 0;

        try {
            // 1. Durumu 'delivered' olan AMA geçmişinde admin tarafından 'returned', 'cancelled', 'return_started' yapılmış veya payment_status='refunded' olan siparişler
            $falselyDeliveredReturns = Order::where('status', 'delivered')
                ->where(function($q) {
                    $q->where('payment_status', 'refunded')
                      ->orWhereHas('statusHistory', function($sub) {
                          $sub->whereIn('new_status', ['returned', 'cancelled', 'return_started'])
                              ->whereNotNull('changed_by');
                      });
                })
                ->get();

            foreach ($falselyDeliveredReturns as $order) {
                // Admin'in son kararına göre iade veya iptal statüsünü geri yükle
                $lastAdminChange = \App\Models\OrderStatusHistory::where('order_id', $order->id)
                    ->whereNotNull('changed_by')
                    ->whereIn('new_status', ['returned', 'cancelled', 'return_started'])
                    ->latest('created_at')
                    ->first();

                $targetStatus = $lastAdminChange ? $lastAdminChange->new_status : 'returned';

                $oldStatus = $order->status;
                $order->status = $targetStatus;
                $order->saveQuietly();

                \App\Models\OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'old_status' => $oldStatus,
                    'new_status' => $targetStatus,
                    'changed_by' => null,
                    'note' => "Otomatik onarım: Yanlışlıkla Teslim Edildi olan iade/iptal siparişi admin kararına ({$targetStatus}) geri döndürüldü.",
                    'created_at' => now(),
                ]);

                Log::info("Otomatik onarım: #{$order->order_number} {$oldStatus} → {$targetStatus} yapıldı (İade/İptal koruması).");
                $repairedCount++;
            }

            // 2. Durumu 'delivered' olan ve son 48 saatte Porego/sistem tarafından 'delivered' yapılmış siparişler
            // Eğer DHL kargo takibinde kargo 'Transfer Aşamasında' / 'Yolda' ise -> 'shipped' (Kargoda) olarak düzelt
            $recentDelivered = Order::where('status', 'delivered')
                ->whereHas('statusHistory', function($q) {
                    $q->where('new_status', 'delivered')
                      ->whereNull('changed_by')
                      ->where('created_at', '>=', now()->subHours(48));
                })
                ->whereNotNull('cargo_tracking_code')
                ->get();

            foreach ($recentDelivered as $order) {
                $dhlCode = $order->cargo_tracking_code;

                // Eğer Porego takip kodu (330 ile başlayan) ise, carrierTrackingNumber'ı bulmaya çalış
                if (str_starts_with($dhlCode, '330') || str_starts_with($dhlCode, '331')) {
                    $poregoData = $this->findPoregoOrderData($order);
                    if (!empty($poregoData['carrierTrackingNumber'])) {
                        $dhlCode = $poregoData['carrierTrackingNumber'];
                    }
                }

                if (!empty($dhlCode) && !str_starts_with($dhlCode, '330') && !str_starts_with($dhlCode, '331')) {
                    $dhlStatus = $this->getDhlTrackingStatus($dhlCode);
                    if ($dhlStatus) {
                        if ($dhlStatus['is_in_transit']) {
                            // Kargo henüz yolda / transfer aşamasında! Teslim edilmedi!
                            $oldStatus = $order->status;
                            $order->status = 'shipped';

                            // Kapıda ödeme ise ödeme durumunu 'pending'e geri al
                            if ($order->payment_method === 'cash_on_delivery' && $order->payment_status === 'paid') {
                                $order->payment_status = 'pending';
                            }

                            $order->saveQuietly();

                            \App\Models\OrderStatusHistory::create([
                                'order_id' => $order->id,
                                'old_status' => $oldStatus,
                                'new_status' => 'shipped',
                                'changed_by' => null,
                                'note' => "Otomatik onarım: DHL takibinde son adım '{$dhlStatus['title']}' olduğu için durum 'Kargoda' (shipped) olarak düzeltildi.",
                                'created_at' => now(),
                            ]);

                            Log::info("Otomatik onarım: #{$order->order_number} delivered → shipped yapıldı (DHL: {$dhlStatus['title']}).");
                            $repairedCount++;
                        } elseif ($dhlStatus['is_returned']) {
                            // Kargo iade edilmiş veya teslim edilememiş!
                            $oldStatus = $order->status;
                            $order->status = 'returned';
                            if ($order->payment_status === 'paid') {
                                $order->payment_status = 'refunded';
                            }
                            $order->saveQuietly();

                            \App\Models\OrderStatusHistory::create([
                                'order_id' => $order->id,
                                'old_status' => $oldStatus,
                                'new_status' => 'returned',
                                'changed_by' => null,
                                'note' => "Otomatik onarım: DHL takibinde son adım '{$dhlStatus['title']}' olduğu için durum 'İade Edildi' olarak düzeltildi.",
                                'created_at' => now(),
                            ]);

                            Log::info("Otomatik onarım: #{$order->order_number} delivered → returned yapıldı (DHL: {$dhlStatus['title']}).");
                            $repairedCount++;
                        }
                    }
                }
            }

            if ($repairedCount > 0) {
                \Illuminate\Support\Facades\Cache::forget('orders_tab_counts');
                \Illuminate\Support\Facades\Cache::forget('orders_pending_count');
            }

        } catch (\Throwable $e) {
            Log::error("autoRepairErroneousDeliveries hatası: " . $e->getMessage());
        }

        return $repairedCount;
    }

    /**
     * Porego'dan son sipariş ve kargo kayıtlarını topluca çeker ve RAM'de aranabilir bir harita oluşturur.
     * Bu sayede 50-100 sipariş için tek tek HTTP isteği atmak yerine 1-2 istekte tüm durumlar senkronize edilir.
     */
    public function fetchRecentPoregoOrdersMap(): array
    {
        $apiKey = \App\Models\Setting::where('key', 'porego_api_key')->value('value') ?: $this->apiKey;
        $apiSecret = \App\Models\Setting::where('key', 'porego_api_secret')->value('value') ?: $this->apiSecret;
        $apiUrl = \App\Models\Setting::where('key', 'porego_api_url')->value('value') ?: $this->apiUrl;

        if (!$apiKey || !$apiSecret) {
            return [];
        }

        $map = [];

        // Son 2 sayfayı çek (toplam 200 sipariş / kargo)
        for ($page = 0; $page < 2; $page++) {
            try {
                $resp = Http::withHeaders([
                    'X-Api-Key' => $apiKey,
                    'X-Api-Secret' => $apiSecret,
                    'Accept' => 'application/json',
                ])->timeout(10)->get("{$apiUrl}/orders", ['page' => $page, 'size' => 100]);

                if (!$resp->successful()) {
                    break;
                }

                $body = $resp->json();
                $content = $body['content'] ?? ($body['data'] ?? (is_array($body) ? $body : []));

                if (empty($content) || !is_array($content)) {
                    break;
                }

                foreach ($content as $item) {
                    $pNo = trim((string)($item['platformOrderNumber'] ?? ''));
                    $pId = trim((string)($item['platformOrderId'] ?? ''));
                    $oNo = trim((string)($item['orderNumber'] ?? ''));

                    if ($pNo !== '' && $oNo !== '' && $pNo !== $oNo) {
                        $this->cachePoregoOrderReference($pNo, $item, $oNo);
                    }

                    if ($pNo !== '') $map[$pNo] = $item;
                    if ($pId !== '') $map[$pId] = $item;
                    if ($oNo !== '') $map[$oNo] = $item;
                }

                if ($body['last'] ?? true) {
                    break;
                }
            } catch (\Throwable $e) {
                Log::warning("Porego fetchRecentPoregoOrdersMap hatası (page {$page}): " . $e->getMessage());
                break;
            }
        }

        return $map;
    }

    /**
     * Porego'dan aktif/kargodaki ve ödemesi bekleyen Kapıda Ödeme siparişlerinin güncel durumlarını çeker.
     */
    public function syncOrderStatuses()
    {
        $apiKey = \App\Models\Setting::where('key', 'porego_api_key')->value('value') ?: $this->apiKey;
        $apiSecret = \App\Models\Setting::where('key', 'porego_api_secret')->value('value') ?: $this->apiSecret;

        if (!$apiKey || !$apiSecret) {
            return ['success' => false, 'message' => 'Porego API Anahtarları tanımlı değil.', 'updated_count' => 0];
        }

        try {
            // ─── 0. Otomatik Onarım: Yanlışlıkla delivered yapılmış transfer aşamasındaki ve iade siparişlerini düzelt ───
            $repairedCount = $this->autoRepairErroneousDeliveries();
            if ($repairedCount > 0) {
                Log::info("Porego sync: {$repairedCount} adet yanlış statüdeki sipariş otomatik onarıldı.");
            }

            // ─── 1. Aktif Siparişleri Çek ───
            // cancelled, returned, return_started ve delivered siparişler kesinlikle taranmaz
            $activeOrders = Order::whereNotIn('status', ['cancelled', 'returned', 'return_started', 'delivered'])
                // Ödeme iade edilmiş siparişleri kesinlikle hariç tut
                // Bu siparişler iade/iptal edilmiş ama status alanı güncellenmemiş olabilir
                ->where('payment_status', '!=', 'refunded')
                // Admin tarafından porego_sync_locked=true yapılmış siparişleri hariç tut
                ->where(function($q) {
                    $q->whereNull('porego_sync_locked')
                      ->orWhere('porego_sync_locked', false);
                })
                ->get();

            if ($activeOrders->isEmpty()) {
                return [
                    'success' => true,
                    'message' => 'Senkronize edilecek aktif sipariş bulunamadı.',
                    'updated_count' => 0
                ];
            }
            
            Log::info("Porego syncOrderStatuses: {$activeOrders->count()} adet sipariş senkronize edilecek.", [
                'order_numbers' => $activeOrders->pluck('order_number')->toArray(),
                'statuses' => $activeOrders->pluck('status', 'order_number')->toArray(),
            ]);
            
            // Porego'dan son 200 siparişi 1-2 toplu HTTP isteğiyle RAM'e al (yüksek performans & timeout koruması)
            $poregoMap = $this->fetchRecentPoregoOrdersMap();

            $updatedCount = 0;

            foreach ($activeOrders as $order) {
                $cleanNo = trim((string)$order->order_number);
                $cleanId = trim((string)$order->id);
                $preloaded = $poregoMap[$cleanNo] ?? ($poregoMap[$cleanId] ?? null);

                $result = $this->fetchAndSaveOrderTracking($order, $preloaded);
                if ($result) {
                    $updatedCount++;
                }
            }

            $msg = "{$updatedCount} adet sipariş güncellendi.";
            if ($repairedCount > 0) {
                $msg .= " ({$repairedCount} adet hatalı sipariş otomatik düzeltildi)";
            }

            return [
                'success' => true,
                'message' => $msg,
                'updated_count' => $updatedCount
            ];
        } catch (\Throwable $e) {
            Log::error("Porego Sipariş Durumu Senkronizasyon İstisnası: " . $e->getMessage());
            return ['success' => false, 'message' => 'Hata: ' . $e->getMessage(), 'updated_count' => 0];
        }
    }

    /**
     * Porego Dashboard API üzerinden siparişin ürün bilgilerini günceller.
     *
     * Porego'nun Merchant API'si (POST /orders) items alanını kabul eder ama
     * backend veritabanındaki "products" JSON sütununa aktarmaz. Etiket motoru
     * bu sütundan ürün bilgisi okuduğu için kargo etiketlerinde "Ürün bilgisi yok"
     * hatası oluşur.
     *
     * Bu method Porego Dashboard API'sine (PUT /orders/{id}) erişerek
     * products alanını doğrudan günceller — tıpkı Porego panelinde
     * "İşlem Düzenle > Kaydet" akışının yaptığı gibi.
     *
     * Auth Yöntemleri (öncelik sırasıyla):
     * 1. POREGO_SESSION_COOKIE — Porego dashboard session cookie (withCredentials)
     * 2. X-Api-Key / X-Api-Secret — Merchant API key (fallback, genellikle 403 döner)
     */
    protected function updateOrderProductsViaDashboard(int $poregoOrderId, array $mappedItems, Order $order): bool
    {
        $dashboardUrl = \App\Models\Setting::where('key', 'porego_dashboard_api_url')->value('value')
            ?: $this->dashboardApiUrl;
        $sessionCookie = \App\Models\Setting::where('key', 'porego_session_cookie')->value('value')
            ?: $this->sessionCookie;

        // Products JSON string — Porego frontend'inin okuduğu format
        $productsJson = json_encode($mappedItems, JSON_UNESCAPED_UNICODE);

        $updatePayload = [
            'products' => $productsJson,
            'id' => $poregoOrderId,
            'orderNumber' => $order->order_number,
        ];

        if (empty($sessionCookie)) {
            Log::info("Porego Dashboard API: Session cookie tanımlı değil, ürün güncelleme atlanıyor. Sipariş: #{$order->order_number}");
            return false;
        }

        // app_token JWT'yi cookie string'inden çıkar
        $jwtToken = $sessionCookie;
        if (preg_match('/app_token=([^;]+)/', $sessionCookie, $m)) {
            $jwtToken = trim($m[1]);
        }

        // Yöntem 1: Authorization: Bearer JWT ile Dashboard API
        try {
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => "Bearer {$jwtToken}",
            ])->withOptions([
                'verify' => false,
            ])->timeout(10)->put("{$dashboardUrl}/orders/{$poregoOrderId}", $updatePayload);

            if ($response->successful()) {
                Log::info("Porego Dashboard API (Bearer): Ürün bilgileri güncellendi. Sipariş: #{$order->order_number}, Porego ID: {$poregoOrderId}");
                return true;
            }

            Log::info("Porego Dashboard API (Bearer): Status {$response->status()}, Sipariş: #{$order->order_number}");
        } catch (\Throwable $e) {
            Log::warning("Porego Dashboard API (Bearer) istisnası: " . $e->getMessage());
        }

        // Yöntem 2: Cookie header ile Dashboard API
        try {
            $cookieHeader = str_contains($sessionCookie, '=') ? $sessionCookie : "app_token={$sessionCookie}";

            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Cookie' => $cookieHeader,
            ])->withOptions([
                'verify' => false,
            ])->timeout(10)->put("{$dashboardUrl}/orders/{$poregoOrderId}", $updatePayload);

            if ($response->successful()) {
                Log::info("Porego Dashboard API (Cookie): Ürün bilgileri güncellendi. Sipariş: #{$order->order_number}, Porego ID: {$poregoOrderId}");
                return true;
            }

            Log::warning("Porego Dashboard API (Cookie): Status {$response->status()}, Sipariş: #{$order->order_number}, Body: " . substr($response->body(), 0, 200));
        } catch (\Throwable $e) {
            Log::warning("Porego Dashboard API (Cookie) istisnası: " . $e->getMessage());
        }

        Log::warning(
            "Porego ürün bilgisi etiket üzerine aktarılamadı. Sipariş: #{$order->order_number}. " .
            "Çözüm: Porego panelinde siparişi açın, 'İşlem Düzenle' > 'Kaydet' yaparak ürün bilgisini etikete aktarın."
        );
        return false;
    }

    /**
     * Porego'da daha önce oluşturulmuş siparişin detaylarını ve Porego ID'sini bulur.
     */
    public function findPoregoOrderData(
        Order $order,
        ?string $apiKey = null,
        ?string $apiSecret = null,
        ?string $apiUrl = null,
        ?string $knownPoregoOrderNumber = null
    ): ?array
    {
        $apiKey = $apiKey ?: (\App\Models\Setting::where('key', 'porego_api_key')->value('value') ?: $this->apiKey);
        $apiSecret = $apiSecret ?: (\App\Models\Setting::where('key', 'porego_api_secret')->value('value') ?: $this->apiSecret);
        $apiUrl = $apiUrl ?: (\App\Models\Setting::where('key', 'porego_api_url')->value('value') ?: $this->apiUrl);
        $dashboardUrl = \App\Models\Setting::where('key', 'porego_dashboard_api_url')->value('value') ?: $this->dashboardApiUrl;
        $sessionCookie = \App\Models\Setting::where('key', 'porego_session_cookie')->value('value') ?: $this->sessionCookie;

        $knownPoregoOrderNumber = trim((string) ($knownPoregoOrderNumber ?: $this->getCachedPoregoOrderNumber($order) ?: ''));

        // 1. Merchant API GET /orders/{identifier} (Önce Porego API... numarası, sonra TR... sipariş numarası)
        if ($apiKey && $apiSecret) {
            $directCandidates = array_values(array_unique(array_filter([
                $knownPoregoOrderNumber ?: null,
                trim((string) $order->order_number),
            ])));

            foreach ($directCandidates as $identifier) {
                try {
                    $resp = Http::withHeaders([
                        'X-Api-Key' => $apiKey,
                        'X-Api-Secret' => $apiSecret,
                        'Accept' => 'application/json',
                    ])->timeout(8)->get("{$apiUrl}/orders/{$identifier}");

                    if ($resp->successful()) {
                        $raw = $resp->json();
                        $data = is_array($raw) ? ($raw['data'] ?? $raw['order'] ?? $raw) : null;
                        if (is_array($data) && (!empty($data['id']) || !empty($data['orderNumber']) || !empty($data['platformOrderNumber']) || !empty($data['status']))) {
                            $this->cachePoregoOrderReference($order->order_number, $data, $knownPoregoOrderNumber ?: null);
                            return $data;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::info("findPoregoOrderData Merchant API get ({$identifier}): " . $e->getMessage());
                }
            }

            // 2. Merchant API GET /orders sayfalı listesinden platformOrderNumber / orderNumber ile ara (Session cookie gerektirmez)
            for ($page = 0; $page < 3; $page++) {
                try {
                    $listResp = Http::withHeaders([
                        'X-Api-Key' => $apiKey,
                        'X-Api-Secret' => $apiSecret,
                        'Accept' => 'application/json',
                    ])->timeout(8)->get("{$apiUrl}/orders", ['page' => $page, 'size' => 100]);

                    if (!$listResp->successful()) {
                        break;
                    }

                    $body = $listResp->json();
                    $list = $body['content'] ?? ($body['data'] ?? (is_array($body) ? $body : []));
                    if (empty($list) || !is_array($list)) {
                        break;
                    }

                    foreach ($list as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $pNo = trim((string) ($item['platformOrderNumber'] ?? ''));
                        $pId = trim((string) ($item['platformOrderId'] ?? ''));
                        $oNo = trim((string) ($item['orderNumber'] ?? ''));

                        if ($pNo !== '' && $oNo !== '' && $pNo !== $oNo) {
                            $this->cachePoregoOrderReference($pNo, $item, $oNo);
                        }

                        if (
                            $pNo === (string) $order->order_number
                            || $pId === (string) $order->id
                            || $oNo === (string) $order->order_number
                            || ($knownPoregoOrderNumber !== '' && $oNo === $knownPoregoOrderNumber)
                        ) {
                            $this->cachePoregoOrderReference($order->order_number, $item, $knownPoregoOrderNumber ?: null);
                            return $item;
                        }
                    }

                    if ($body['last'] ?? true) {
                        break;
                    }
                } catch (\Throwable $e) {
                    Log::info("findPoregoOrderData Merchant API list (page {$page}): " . $e->getMessage());
                    break;
                }
            }
        }

        // 3. Dashboard API GET /orders listesinden platformOrderNumber veya orderNumber ile ara
        if (!empty($sessionCookie)) {
            $jwtToken = $sessionCookie;
            if (preg_match('/app_token=([^;]+)/', $sessionCookie, $m)) {
                $jwtToken = trim($m[1]);
            }

            $dashUrls = array_values(array_unique(array_filter([
                "{$dashboardUrl}/orders?platformOrderNumber={$order->order_number}&size=10",
                "{$dashboardUrl}/orders?search={$order->order_number}&size=10",
                $knownPoregoOrderNumber !== '' ? "{$dashboardUrl}/orders?search={$knownPoregoOrderNumber}&size=10" : null,
                "{$dashboardUrl}/orders?size=50",
            ])));

            foreach ($dashUrls as $dashUrl) {
                try {
                    $resp = Http::withHeaders([
                        'Accept' => 'application/json',
                        'Authorization' => "Bearer {$jwtToken}",
                    ])->withOptions(['verify' => false])->timeout(8)->get($dashUrl);

                    if ($resp->successful()) {
                        $body = $resp->json();
                        $list = $body['content'] ?? ($body['data'] ?? (is_array($body) ? $body : []));
                        foreach ($list as $item) {
                            if (!is_array($item)) {
                                continue;
                            }
                            $pNo = trim((string) ($item['platformOrderNumber'] ?? ''));
                            $pId = trim((string) ($item['platformOrderId'] ?? ''));
                            $oNo = trim((string) ($item['orderNumber'] ?? ''));

                            if (
                                $pNo === (string) $order->order_number
                                || $pId === (string) $order->id
                                || $oNo === (string) $order->order_number
                                || ($knownPoregoOrderNumber !== '' && $oNo === $knownPoregoOrderNumber)
                            ) {
                                $this->cachePoregoOrderReference($order->order_number, $item, $knownPoregoOrderNumber ?: null);
                                return $item;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    Log::info("findPoregoOrderData Dashboard API get: " . $e->getMessage());
                }
            }
        }

        return null;
    }
}

