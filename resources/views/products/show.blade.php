{{-- Product Detail Page --}}
<x-layouts.app>
    <x-slot:title>{{ $product->meta_title ?: ($product->isShoeModel() ? \App\Models\Product::buildShoeMetaTitle($product) : $product->name . ' | Patenli Ayakkabılar') }}</x-slot:title>
    <x-slot:description>{{ $product->meta_description ?: ($product->isShoeModel() ? \App\Models\Product::buildShoeMetaDescription($product) : Str::limit($product->short_description ?? 'Çocuklar için güvenli ve eğlenceli patenli ayakkabılar.', 155)) }}</x-slot:description>
    <x-slot:ogType>product</x-slot:ogType>
    <x-slot:ogImage>{{ $product->og_image_url ?? $product->images->skip(1)->first()?->image_url ?? $product->images->first()?->image_url ?? asset('whatsapp-cover.png') }}</x-slot:ogImage>
    <x-slot:ogImageSquare>{{ $product->og_image_url ?? $product->images->first()?->image_url ?? asset('og-square.png') }}</x-slot:ogImageSquare>
    <x-slot:canonical>{{ $product->canonical_url ?? url('/urun/' . $product->slug) }}</x-slot:canonical>
    @if(isset($product->is_indexable) && $product->is_indexable === false)
        <x-slot:robots>noindex, follow</x-slot:robots>
    @endif
    <x-slot:schema>
        @if(app()->bound(\App\Services\SchemaService::class))
            {!! app(\App\Services\SchemaService::class)->product($product) !!}
            @php
                $productFaqs = app(\App\Services\AiShoppingService::class)->getDefaultProductFaq($product);
            @endphp
            {!! app(\App\Services\SchemaService::class)->faqPage($productFaqs) !!}
        @else
            <script type="application/ld+json">
            {!! json_encode([
                '@context' => 'https://schema.org/',
                '@type' => 'Product',
                'name' => $product->name,
                'image' => [$product->og_image_url ?? $product->images->skip(1)->first()?->image_url ?? $product->images->first()?->image_url ?? asset('whatsapp-cover.png')],
                'description' => $product->getSeoDescriptionText(),
                'sku' => !empty($product->sku) ? $product->sku : ('SKU-' . $product->id),
                'offers' => [
                    '@type' => 'Offer',
                    'url' => url()->current(),
                    'priceCurrency' => 'TRY',
                    'price' => number_format((float)($product->discount_price ?? $product->price), 2, '.', ''),
                    'itemCondition' => 'https://schema.org/NewCondition',
                    'availability' => $product->inStock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}
            </script>
        @endif
    </x-slot:schema>

    <style>
        .accordion-content {
            display: grid;
            grid-template-rows: 0fr;
            transition: grid-template-rows 0.4s ease, opacity 0.3s ease;
            opacity: 0;
        }
        .accordion-content.open {
            grid-template-rows: 1fr;
            opacity: 1;
        }
        .accordion-content > div {
            overflow: hidden;
        }
    </style>

    <div class="pt-2 sm:pt-4 lg:pt-6 pb-6 sm:pb-10 bg-white">
        <div class="max-w-7xl mx-auto px-3 sm:px-6 lg:px-8">
            {{-- Breadcrumb --}}
            <div class="mb-3 sm:mb-6">
                <x-breadcrumb :items="[
                    ['name' => 'Ana Sayfa', 'url' => route('home')],
                    ['name' => 'Patenli Ayakkabılar', 'url' => route('products.index')],
                    ...($product->categories->first() ? [['name' => $product->categories->first()->name, 'url' => route('category.show', ['slug' => $product->categories->first()->slug])]] : []),
                    ['name' => $product->name],
                ]" />
            </div>
            <div class="flex flex-col lg:grid lg:grid-cols-2 lg:gap-x-12 lg:items-start" style="grid-template-rows: max-content 1fr;">
                <!-- 1. Image gallery (Left Column, Top) -->
                <div class="order-1 lg:col-span-1 lg:row-span-1">
                    <livewire:product.product-gallery :product="$product" />
                </div>

                <!-- 2. Product info (Right Column, spans both rows) -->
                <div class="order-2 lg:col-span-1 lg:row-span-2 mt-6 sm:mt-10 lg:mt-0">
                    <!-- Desktop Title -->
                    <h1 class="hidden md:block text-3xl md:text-4xl font-bold tracking-tight text-gray-900">{{ $product->name }}</h1>
                    
                    @php
                        $totalApprovedReviews = $product->reviews()->where('status', 1)->count();
                        $avgApprovedRating = (float)($product->reviews()->where('status', 1)->avg('rating') ?: 5.0);
                    @endphp
                    @if($totalApprovedReviews > 0)
                    <div class="hidden md:flex items-center gap-2 mt-2.5">
                        <div class="flex text-amber-400 text-xs">
                            @for($i = 1; $i <= 5; $i++)
                                <i class="fa-solid fa-star{{ $i <= round($avgApprovedRating) ? '' : ' text-gray-200' }}"></i>
                            @endfor
                        </div>
                        <a href="#reviews-section" class="text-xs font-semibold text-gray-500 hover:text-black transition-colors underline decoration-gray-300">
                            {{ number_format($avgApprovedRating, 1) }} ({{ $totalApprovedReviews }} Değerlendirme)
                        </a>
                    </div>
                    @endif
                    
                    <!-- Mobile Marquee Title -->
                    <div class="md:hidden w-full overflow-hidden bg-white pb-2 relative">
                        <style>
                            @keyframes marquee-mobile {
                                0% { transform: translate3d(0, 0, 0); }
                                100% { transform: translate3d(-50%, 0, 0); }
                            }
                            .animate-marquee-mobile {
                                animation: marquee-mobile 25s linear infinite;
                                will-change: transform;
                                backface-visibility: hidden;
                                -webkit-backface-visibility: hidden;
                            }
                        </style>
                        <div class="flex w-max animate-marquee-mobile">
                            <!-- Grup 1 -->
                            <div class="flex shrink-0">
                                @for($i = 0; $i < 3; $i++)
                                    <h1 class="font-bold tracking-tight text-gray-900" style="font-size: 28px; margin-right: 80px;">
                                        {{ $product->name }}
                                    </h1>
                                @endfor
                            </div>
                            <!-- Grup 2 (Grup 1'in birebir kopyası) -->
                            <div class="flex shrink-0" aria-hidden="true">
                                @for($i = 0; $i < 3; $i++)
                                    <h1 class="font-bold tracking-tight text-gray-900" style="font-size: 28px; margin-right: 80px;">
                                        {{ $product->name }}
                                    </h1>
                                @endfor
                            </div>
                        </div>
                    </div>

                    {{-- Fiyat --}}
                    <div class="w-full h-0 overflow-hidden opacity-0 select-none" aria-hidden="true"><br></div>
                    <div class="mt-3 sm:mt-4">
                        <div class="flex items-center gap-3">
                            @php
                                $displayPrice = $product->price;
                                $displayDiscount = $product->discount_price;
                                if ($displayDiscount && $displayPrice && $displayDiscount > $displayPrice) {
                                    $displayPrice = $product->discount_price;
                                    $displayDiscount = $product->price;
                                }
                            @endphp

                            @if($displayDiscount)
                                <p class="text-2xl sm:text-3xl font-bold text-red-600">{{ number_format($displayDiscount, 2) }} ₺</p>
                                <p class="text-lg text-gray-400 line-through">{{ number_format($displayPrice, 2) }} ₺</p>
                                @php $percent = round(($displayPrice - $displayDiscount) / $displayPrice * 100); @endphp
                                <span class="px-2.5 py-1 rounded-md text-xs font-bold bg-red-500 text-white">%{{ $percent }}</span>
                            @else
                                <p class="text-2xl sm:text-3xl font-bold text-red-600">{{ number_format($displayPrice, 2) }} ₺</p>
                            @endif
                        </div>
                        @if(!$product->inStock())
                            <div class="mt-3 inline-flex items-center gap-2 px-3.5 py-1.5 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs font-bold shadow-2xs">
                                <i class="fa-solid fa-ban text-sm"></i>
                                <span>Bu ürünün stokları tükenmiştir.</span>
                            </div>
                        @endif
                    </div>

                    {{-- Taksit Bilgisi --}}
                    @if($product->has_installments)
                        <div class="mt-3 sm:mt-4 p-3 sm:p-4 bg-emerald-50 border border-emerald-100 rounded-xl flex items-start gap-3">
                            <div class="text-emerald-500 mt-0.5">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path></svg>
                            </div>
                            <div>
                                @php
                                    $finalPriceForInstallment = ($displayDiscount ?? $displayPrice) + 1;
                                    $installmentPrice = $finalPriceForInstallment / 3;
                                @endphp
                                <h4 class="text-emerald-800 font-bold text-sm">Vade Farksız 3 Taksit Fırsatı!</h4>
                                <p class="text-emerald-700 text-sm mt-0.5">Bu ürünü tüm kartlara <strong>{{ number_format($installmentPrice, 2) }} ₺ x 3 Ay</strong> ödemeyle, peşin fiyatına alabilirsiniz.</p>
                            </div>
                        </div>
                    @endif

                    {{-- Kısa açıklama --}}
                    @if($product->short_description)
                    <div class="mt-3 sm:mt-5">
                        <p class="text-sm text-gray-500 leading-relaxed">{{ $product->short_description }}</p>
                    </div>
                    @endif

                    {{-- Varyant Seçici --}}
                    @if($product->variants->count() > 0)
                        @php
                            $showVariantSelector = $product->requires_size !== false || $product->variants->count() > 1;
                        @endphp
                        @if($showVariantSelector)
                        <div class="mt-4 sm:mt-6">
                            <livewire:product.variant-selector :product="$product" />
                        </div>
                        @endif
                    @endif

                    {{-- Sepete Ekle --}}
                    <div class="mt-3">
                        <livewire:product.add-to-cart-button :product="$product" />
                    </div>

                    {{-- Ortalama Teslimat Süresi Rozeti --}}
                    @php
                        $deliveryTimeRaw = $product->delivery_time ?: '1-3 iş günü';
                        $deliveryTimeText = stripos($deliveryTimeRaw, 'gün') === false 
                            ? $deliveryTimeRaw . ' iş günü' 
                            : $deliveryTimeRaw;

                        // Ürünün teslimat süresinden iş günü sayılarını çıkaralım (Örn: "7-14 iş günü" -> 7 ve 14)
                        preg_match_all('/\d+/', $deliveryTimeRaw, $matches);
                        $numbers = array_map('intval', $matches[0] ?? []);

                        if (count($numbers) >= 2) {
                            $minDays = $numbers[0];
                            $maxDays = $numbers[1];
                        } elseif (count($numbers) === 1) {
                            $minDays = $numbers[0];
                            $maxDays = $numbers[0] + 2;
                        } else {
                            $minDays = 1;
                            $maxDays = 3;
                        }

                        // Hafta sonlarını (Cumartesi / Pazar) atlayarak iş günü ekleyen fonksiyon
                        $addBusinessDays = function (\Carbon\Carbon $date, int $days): \Carbon\Carbon {
                            $current = $date->copy();
                            while ($days > 0) {
                                $current->addDay();
                                if (!$current->isWeekend()) {
                                    $days--;
                                }
                            }
                            return $current;
                        };

                        $now = \Carbon\Carbon::now();
                        $startDate = $addBusinessDays($now, $minDays);
                        $endDate = $addBusinessDays($now, $maxDays);
                        
                        $turkishMonths = [
                            1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
                            7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık'
                        ];
                        $startFormatted = $startDate->day . ' ' . ($turkishMonths[$startDate->month] ?? '');
                        $endFormatted = $endDate->day . ' ' . ($turkishMonths[$endDate->month] ?? '');
                    @endphp
                    <div class="mt-3 sm:mt-4 p-3 sm:p-3.5 bg-gradient-to-r from-emerald-50 via-teal-50/50 to-white border border-emerald-100 rounded-xl flex items-center gap-3 shadow-xs">
                        <div class="w-10 h-10 rounded-xl bg-emerald-500 text-white flex items-center justify-center text-base shrink-0 shadow-xs">
                            <i class="fa-solid fa-truck-fast"></i>
                        </div>
                        <div class="flex-1 text-[11px] sm:text-xs">
                            <div class="flex items-center justify-between flex-wrap gap-x-2 gap-y-1">
                                <span class="font-bold text-gray-900">Ortalama Teslimat Süresi:</span>
                                <span class="font-extrabold text-emerald-700 bg-white px-2 py-0.5 rounded border border-emerald-200 shadow-2xs whitespace-nowrap">{{ $deliveryTimeText }}</span>
                            </div>
                            <div class="text-gray-600 mt-1.5 leading-snug">
                                <i class="fa-regular fa-calendar-check text-emerald-600 mr-0.5"></i>
                                Tahmini Teslimat: <strong class="text-gray-900 font-bold whitespace-nowrap">{{ $startFormatted }} - {{ $endFormatted }}</strong> tarihleri arasında
                            </div>
                        </div>
                    </div>

                    {{-- ========================================
                         GÜVEN SİNYALLERİ — Minimalist
                    ======================================== --}}
                    @php $signals = $product->getTrustSignals(); @endphp
                    <div class="mt-8 grid grid-cols-2 gap-2">
                        @php
                            $iconMap = [
                                '🚚' => 'fa-solid fa-truck-fast',
                                '⚡' => 'fa-solid fa-bolt',
                                '🔒' => 'fa-solid fa-lock',
                                '↩️' => 'fa-solid fa-rotate-left',
                                '🏷️' => 'fa-solid fa-tag',
                                '🔥' => 'fa-solid fa-fire',
                                '⭐' => 'fa-solid fa-star',
                                '🚫' => 'fa-solid fa-ban',
                            ];
                            $colorMap = [
                                'green'  => 'text-emerald-500',
                                'blue'   => 'text-blue-500',
                                'purple' => 'text-violet-500',
                                'orange' => 'text-amber-500',
                                'red'    => 'text-red-500',
                                'yellow' => 'text-yellow-500',
                            ];
                        @endphp
                        @foreach($signals as $signal)
                            <div class="flex items-center gap-3.5 px-4 py-3 rounded-lg border border-gray-100 bg-gray-50/50">
                                <i class="{{ $iconMap[$signal['icon']] ?? 'fa-solid fa-check' }} {{ $colorMap[$signal['color']] ?? 'text-gray-500' }} text-sm w-5 flex-shrink-0 text-center"></i>
                                <span class="text-xs font-medium text-gray-700">{{ $signal['text'] }}</span>
                            </div>
                        @endforeach
                    </div>

                    {{-- ========================================
                         AKORDİYON — Minimalist
                    ======================================== --}}
                    @php
                        $visualDescription = \App\Models\Product::extractMediaOnlyHtml($product->description, $product);
                        $defaultMobilePanel = $visualDescription ? 'description' : 'features';
                    @endphp
                    <div class="mt-8 divide-y divide-gray-100" x-data="{ openPanel: window.innerWidth < 1024 ? '{{ $defaultMobilePanel }}' : '' }">

                        {{-- 1. ÖNE ÇIKAN ÖZELLİKLER --}}
                        @php $featureLabels = $product->getFeatureLabels(); @endphp
                        @if(count($featureLabels) > 0)
                        <div>
                            <button
                                @click="openPanel = openPanel === 'features' ? '' : 'features'"
                                class="w-full flex items-center justify-between py-4 text-left group"
                            >
                                <div class="flex items-center gap-4">
                                    <i class="fa-solid fa-list-check text-gray-400 text-sm w-6 flex-shrink-0 text-center"></i>
                                    <span class="text-sm font-semibold text-gray-900">Öne Çıkan Özellikler</span>
                                    <span class="text-[11px] font-medium text-gray-400">{{ count($featureLabels) }}</span>
                                </div>
                                <i class="fa-solid fa-chevron-down text-xs text-gray-400 transition-transform duration-300"
                                   :class="openPanel === 'features' ? 'rotate-180' : ''"></i>
                            </button>
                            <div class="accordion-content" :class="openPanel === 'features' ? 'open' : ''">
                                <div class="pb-4 grid grid-cols-2 gap-2">
                                    @foreach($featureLabels as $feature)
                                        <div class="flex items-center gap-3.5 px-3.5 py-2.5 bg-gray-50 rounded-lg">
                                            <i class="fa-solid fa-check text-emerald-500 text-[10px] w-5 flex-shrink-0 text-center"></i>
                                            <span class="text-xs font-medium text-gray-700">{{ $feature['label'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                        @endif

                        {{-- 2. SIKÇA SORULAN SORULAR (SSS) --}}
                        @php $productFaqs = $productFaqs ?? app(\App\Services\AiShoppingService::class)->getDefaultProductFaq($product); @endphp
                        <div>
                            <button
                                @click="openPanel = openPanel === 'faq' ? '' : 'faq'"
                                class="w-full flex items-center justify-between py-4 text-left group"
                            >
                                <div class="flex items-center gap-4">
                                    <i class="fa-solid fa-circle-question text-gray-400 text-sm w-6 flex-shrink-0 text-center"></i>
                                    <span class="text-sm font-semibold text-gray-900">Sıkça Sorulan Sorular (SSS)</span>
                                    <span class="text-[11px] font-medium text-gray-400">{{ count($productFaqs) }}</span>
                                </div>
                                <i class="fa-solid fa-chevron-down text-xs text-gray-400 transition-transform duration-300"
                                   :class="openPanel === 'faq' ? 'rotate-180' : ''"></i>
                            </button>
                            <div class="accordion-content" :class="openPanel === 'faq' ? 'open' : ''">
                                <div class="pb-4 space-y-2.5">
                                    @foreach($productFaqs as $faq)
                                        <div class="p-3 bg-gray-50/80 rounded-xl border border-gray-100 text-xs">
                                            <h4 class="font-bold text-gray-900 mb-1 flex items-start gap-1.5">
                                                <span class="text-brand-orange font-black">S:</span> {{ $faq['question'] }}
                                            </h4>
                                            <p class="text-gray-600 leading-relaxed pl-3.5">
                                                {{ $faq['answer'] }}
                                            </p>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>

                        {{-- 3. TEKNİK BİLGİLER --}}
                        @php $specs = $product->getSpecifications(); @endphp
                        @if(count($specs) > 0)
                        <div>
                            <button
                                @click="openPanel = openPanel === 'specs' ? '' : 'specs'"
                                class="w-full flex items-center justify-between py-4 text-left group"
                            >
                                <div class="flex items-center gap-4">
                                    <i class="fa-solid fa-info-circle text-gray-400 text-sm w-6 flex-shrink-0 text-center"></i>
                                    <span class="text-sm font-semibold text-gray-900">Teknik Bilgiler</span>
                                </div>
                                <i class="fa-solid fa-chevron-down text-xs text-gray-400 transition-transform duration-300"
                                   :class="openPanel === 'specs' ? 'rotate-180' : ''"></i>
                            </button>
                            <div class="accordion-content" :class="openPanel === 'specs' ? 'open' : ''">
                                <div class="pb-4">
                                    <div class="rounded-lg border border-gray-100 overflow-hidden">
                                        <dl>
                                            @foreach($specs as $label => $value)
                                                <div class="flex justify-between items-center px-4 py-2.5 text-xs {{ !$loop->last ? 'border-b border-gray-50' : '' }} {{ $loop->even ? 'bg-gray-50/50' : 'bg-white' }}">
                                                    <dt class="text-gray-500">{{ $label }}</dt>
                                                    <dd class="text-gray-900 font-semibold">{{ $value }}</dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    </div>
                                </div>
                            </div>
                        </div>
                        @endif

                        {{-- 4. KARGO & İADE --}}
                        <div>
                            <button
                                @click="openPanel = openPanel === 'shipping' ? '' : 'shipping'"
                                class="w-full flex items-center justify-between py-4 text-left group"
                            >
                                <div class="flex items-center gap-4">
                                    <i class="fa-solid fa-truck text-gray-400 text-sm w-6 flex-shrink-0 text-center"></i>
                                    <span class="text-sm font-semibold text-gray-900">Kargo & İade</span>
                                </div>
                                <i class="fa-solid fa-chevron-down text-xs text-gray-400 transition-transform duration-300"
                                   :class="openPanel === 'shipping' ? 'rotate-180' : ''"></i>
                            </button>
                            <div class="accordion-content" :class="openPanel === 'shipping' ? 'open' : ''">
                                <div class="pb-4 space-y-3">
                                    <div class="flex items-start gap-4">
                                        <i class="fa-solid fa-truck-fast text-emerald-500 text-sm mt-0.5 w-5 flex-shrink-0 text-center"></i>
                                        <div>
                                            <p class="text-xs font-semibold text-gray-800">Hızlı & Sabit 1 TL Kargo</p>
                                            <p class="text-[11px] text-gray-500 mt-0.5">Ürün başı kargo ücreti sadece 1 TL. Türkiye'nin her yerine ortalama <strong>{{ $product->delivery_time ? (stripos($product->delivery_time, 'gün') === false ? $product->delivery_time . ' iş günü' : $product->delivery_time) : '1-3 iş günü' }}</strong> içinde kargoya verilip adrese ulaştırılır.</p>
                                        </div>
                                    </div>
                                    <div class="flex items-start gap-4">
                                        <i class="fa-solid fa-shield-halved text-blue-500 text-sm mt-0.5 w-5 flex-shrink-0 text-center"></i>
                                        <div>
                                            <p class="text-xs font-semibold text-gray-800">Güvenli Paketleme</p>
                                            <p class="text-[11px] text-gray-500 mt-0.5">Özel kutusunda, hasar görmeyecek şekilde paketlenir.</p>
                                        </div>
                                    </div>
                                    <div class="flex items-start gap-4">
                                        <i class="fa-solid fa-rotate-left text-amber-500 text-sm mt-0.5 w-5 flex-shrink-0 text-center"></i>
                                        <div>
                                            <p class="text-xs font-semibold text-gray-800">14 Gün İade Garantisi</p>
                                            <p class="text-[11px] text-gray-500 mt-0.5">Kullanılmamış ve orijinal ambalajında koşulsuz iade.</p>
                                        </div>
                                    </div>
                                    <div class="flex items-start gap-4">
                                        <i class="fa-solid fa-lock text-violet-500 text-sm mt-0.5 w-5 flex-shrink-0 text-center"></i>
                                        <div>
                                            <p class="text-xs font-semibold text-gray-800">Güvenli Ödeme</p>
                                            <p class="text-[11px] text-gray-500 mt-0.5">256-bit SSL şifreleme. Kapıda ödeme seçeneği mevcuttur.</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- 5. TANITIM (SADECE GÖRSEL) --}}
                        @if($visualDescription)
                        <div>
                            <button
                                @click="window.innerWidth >= 1024 ? $dispatch('toggle-tanitim') : (openPanel = openPanel === 'description' ? '' : 'description')"
                                class="w-full flex items-center justify-between py-4 text-left group"
                            >
                                <div class="flex items-center gap-4">
                                    <i class="fa-solid fa-image text-gray-400 text-sm w-6 flex-shrink-0 text-center"></i>
                                    <span class="text-sm font-semibold text-gray-900">Ürün Tanıtımı</span>
                                </div>
                                <i class="fa-solid fa-chevron-down text-xs text-gray-400 transition-transform duration-300"
                                   :class="openPanel === 'description' && window.innerWidth < 1024 ? 'rotate-180' : ''"
                                   @toggle-tanitim.window="$el.classList.toggle('rotate-180')"></i>
                            </button>
                            <div class="accordion-content lg:hidden" :class="openPanel === 'description' ? 'open' : ''">
                                <div class="pb-4">
                                    <div class="prose prose-sm prose-gray max-w-none prose-img:rounded-2xl prose-img:w-full prose-img:shadow-sm prose-p:my-2">
                                        {!! $visualDescription !!}
                                    </div>
                                </div>
                            </div>
                        </div>
                        @endif

                </div>
                </div>
                
                <!-- 3. Product Reviews (Mobile Only) -->
                <div class="order-3 lg:col-span-1 lg:row-span-1 mt-8 md:hidden relative z-20">
                    <div class="w-full pointer-events-auto">
                        @livewire('product.review-list', ['product' => $product], key('mobile-reviews-'.$product->id))
                    </div>
                </div>
            </div>

            <!-- 4. TANITIM (Masaüstü Tam Genişlik - Sadece Görsel) -->
            @if($visualDescription)
            <style>
                @media (min-width: 1024px) {
                    #tanitim-bolumu .prose img,
                    #tanitim-bolumu .prose video {
                        margin-left: 6rem !important;
                        border-radius: 1rem;
                        box-shadow: 0 1px 2px 0 rgb(0 0 0 / 0.05);
                        width: calc(100% - 6rem);
                        max-width: 100%;
                    }
                }
            </style>
            <div x-data="{ showTanitim: false }" @toggle-tanitim.window="showTanitim = !showTanitim; if(showTanitim) { setTimeout(() => { $el.scrollIntoView({behavior: 'smooth'}) }, 250) }">
                <div id="tanitim-bolumu" class="hidden lg:block mt-0 pt-10 border-t border-gray-100 px-4 sm:px-0 relative z-10 accordion-content" :class="showTanitim ? 'open' : ''">
                    <div>
                        <div class="prose prose-lg prose-gray max-w-none prose-p:my-3 pb-10">
                            {!! $visualDescription !!}
                        </div>
                    </div>
                </div>
            </div>
            @endif
        </div>
    </div>

    {{-- Stock Notification Modal --}}
    <livewire:product.stock-notification-modal />
    @php
        $productImage = $product->images->first()?->image_url ?? '';
        $productPrice = number_format((float)($product->discount_price ?? $product->price), 2, '.', '');
        $gtagProductItem = \App\Services\GoogleTagService::formatProductItem($product);
        $gtagViewItemPayload = [
            'currency' => 'TRY',
            'value' => $gtagProductItem['price'],
            'items' => [$gtagProductItem],
            'ecomm_prodid' => $gtagProductItem['id'],
            'ecomm_pagetype' => 'product',
            'ecomm_totalvalue' => $gtagProductItem['price'],
        ];
    @endphp
    <script>
        (function() {
            try {
                const product = {
                    id: {{ $product->id }},
                    name: @json($product->name),
                    slug: @json($product->slug),
                    price: @json($productPrice),
                    image: @json($productImage)
                };
                let viewed = JSON.parse(localStorage.getItem('recently_viewed') || '[]');
                viewed = viewed.filter(p => p.id !== product.id);
                viewed.unshift(product);
                viewed = viewed.slice(0, 20);
                localStorage.setItem('recently_viewed', JSON.stringify(viewed));
            } catch(e) { console.error('Recently viewed error:', e); }

            // Google Tag: view_item (Ürün Detay Görüntüleme)
            if (window.PaGoogleTag) {
                window.PaGoogleTag.track('view_item', @json($gtagViewItemPayload, JSON_UNESCAPED_UNICODE));
            }
        })();
    </script>
    @php
        $aeoSummary = app(\App\Services\AiShoppingService::class)->getAeoSummaryText($product);
        $seoDescriptionText = $product->getSeoDescriptionText();
    @endphp
    <!-- Embedded Machine-Readable Context for LLMs (OpenAI, Anthropic, Perplexity, Gemini) -->
    <script type="text/markdown" id="ai-product-context">
    # {{ $product->name }}
    - Fiyat: {{ number_format((float)($product->discount_price ?? $product->price), 2) }} ₺
    - Kategori: {{ $product->categories->first()?->name ?? 'Patenli Ayakkabı' }}
    - Marka: {{ $product->brand ?: 'Patenli Ayakkabılar®' }}
    - Kargo: {{ $product->delivery_time ?: '1-3 iş günü' }}
    - İade: 14 gün ücretsiz değişim ve iade garantisi
    ## Ürün Detaylı SEO Bilgisi
    {{ $seoDescriptionText }}
    ## AI Hızlı Özeti (TL;DR)
    {{ $aeoSummary }}
    </script>
    <meta name="ai:embedding:content" content="{{ Str::limit($aeoSummary, 300) }}">
    <meta name="ai:semantic:tags" content="patenli ayakkabı, tekerlekli spor ayakkabı, ışıklı çocuk ayakkabısı">

</x-layouts.app>
