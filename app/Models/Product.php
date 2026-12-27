<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => 'boolean',
            'featured' => 'boolean',
            'best_seller' => 'boolean',
            'is_cod_active' => 'boolean',
            'has_installments' => 'boolean',
            'requires_size' => 'boolean',
            'is_indexable' => 'boolean',
            'cost_price' => 'decimal:2',
            'aio_target_keywords' => 'array',
            'faq_schema' => 'array',
        ];
    }

    /**
     * Boot: SEO alanlarını otomatik doldur
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function (Product $product) {
            $product->name = static::stripSporFromTitle($product->name);
            if (!empty($product->slug)) {
                $product->slug = static::stripSporFromSlug($product->slug);
            }

            // Fiyat/stok artık varyantlardan geliyor, varsayılan değerler
            $product->price = $product->price ?: 0;
            $product->stock = $product->stock ?: 0;

            // Yeni ürün en başa geçsin
            static::where('homepage_sort', '>', 0)->increment('homepage_sort');
            $product->homepage_sort = 1;

            static::autoFillContent($product);
            static::autoFillSeo($product);
        });

        static::updating(function (Product $product) {
            $oldSlug = $product->getOriginal('slug');
            $product->name = static::stripSporFromTitle($product->name);
            if (!empty($product->slug)) {
                $product->slug = static::stripSporFromSlug($product->slug);
            }
            if (!empty($oldSlug) && !empty($product->slug) && $oldSlug !== $product->slug && $product->id) {
                static::recordSlugRedirect($oldSlug, (int) $product->id);
            }

            if (empty($product->short_description) || $product->isDirty('name')) {
                static::autoFillContent($product);
            }
            if (empty($product->meta_title) || $product->isDirty('name')) {
                static::autoFillSeo($product);
            }
        });

        static::saving(function (Product $product) {
            $product->name = static::stripSporFromTitle($product->name);
            $product->slug = static::stripSporFromSlug($product->slug ?: Str::slug($product->name));
            if (!empty($product->meta_title)) {
                $product->meta_title = static::stripSporFromTitle($product->meta_title);
            }

            // Tanıtım (description) alanında yalnızca görsel/medya öğeleri tutulur, metinler temizlenir
            $product->description = static::extractMediaOnlyHtml($product->description, $product);

            if (empty($product->sku)) {
                $cleanSlug = strtoupper(preg_replace('/[^a-zA-Z0-9]/', '', Str::slug(\App\Services\SchemaService::turkishToAscii($product->name ?: 'PRODUCT'))));
                if (strlen($cleanSlug) > 15) {
                    $cleanSlug = substr($cleanSlug, 0, 15);
                }
                $product->sku = 'PATEN-' . ($product->id ?: strtoupper(Str::random(4))) . ($cleanSlug ? '-' . $cleanSlug : '');
            } else {
                $product->sku = \App\Services\SchemaService::sanitizeSku($product->sku, 'PATEN-' . ($product->id ?: '0'));
            }

            if ($product->discount_price && $product->price && $product->discount_price > $product->price) {
                $temp = $product->price;
                $product->price = $product->discount_price;
                $product->discount_price = $temp;
            }
        });
        static::created(function (Product $product) {
            static::clearProductCaches();
            \App\Jobs\SyncProductToGoogleMerchant::dispatch($product);
        });

        static::updated(function (Product $product) {
            static::clearProductCaches();
            \App\Jobs\SyncProductToGoogleMerchant::dispatch($product);
        });

        static::deleted(function (Product $product) {
            static::clearProductCaches();
            \App\Jobs\SyncProductToGoogleMerchant::dispatch($product);
        });
    }

    public static function clearProductCaches()
    {
        \Illuminate\Support\Facades\Cache::forget('home_product_grid');
        \Illuminate\Support\Facades\Cache::forget('home_product_grid_v2');
        \Illuminate\Support\Facades\Cache::forget('home_product_grid_v2_feat_0');
        \Illuminate\Support\Facades\Cache::forget('home_product_grid_v2_feat_1');
        \Illuminate\Support\Facades\Cache::forget('best_seller_carousel_products');
        \Illuminate\Support\Facades\Cache::forget('hero_random_products');
        \Illuminate\Support\Facades\Cache::forget('header_root_categories_v1');
        \Illuminate\Support\Facades\Cache::forget('mobile_catalog_categories_v3');
        \Illuminate\Support\Facades\Cache::forget('ai_vector_embeddings_dataset_v1');
        \Illuminate\Support\Facades\Cache::forget('llms_full_markdown_v2');
        
        $categories = \App\Models\Category::pluck('slug');
        foreach ($categories as $slug) {
            \Illuminate\Support\Facades\Cache::forget('home_product_grid_v2_cat_' . $slug . '_feat_0');
            \Illuminate\Support\Facades\Cache::forget('home_product_grid_v2_cat_' . $slug . '_feat_1');
        }
    }

    /**
     * Başlık ve metinlerden tekil "Spor" kelimesini temizler ("sportif" gibi türev kelimelere dokunmaz).
     */
    public static function stripSporFromTitle(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $cleaned = preg_replace('/(?<![\p{L}\p{N}])spor(?![\p{L}\p{N}])/iu', '', $text);
        $cleaned = preg_replace('/\s{2,}/u', ' ', (string) $cleaned);

        return trim((string) $cleaned);
    }

    /**
     * Slug (URL yolu) içindeki "spor" kelimesini temizler.
     */
    public static function stripSporFromSlug(?string $slug): string
    {
        if ($slug === null || $slug === '') {
            return '';
        }

        $cleaned = preg_replace('/(?<=-|^)spor(?=-|$)/i', '', $slug);
        $cleaned = preg_replace('/-+/', '-', (string) $cleaned);

        return trim((string) $cleaned, '-');
    }

    /**
     * Eski slug -> ürün ID eşleşmesini kalıcı olarak kaydeder (301 yönlendirmeleri için).
     */
    public static function recordSlugRedirect(string $oldSlug, int $productId): void
    {
        $oldSlug = trim($oldSlug);
        if ($oldSlug === '' || $productId <= 0) {
            return;
        }

        try {
            $existingJson = \App\Models\Setting::where('key', 'product_slug_redirects')->value('value');
            $map = $existingJson ? (json_decode($existingJson, true) ?: []) : [];
            $map[$oldSlug] = $productId;
            \App\Models\Setting::updateOrCreate(
                ['key' => 'product_slug_redirects'],
                ['value' => json_encode($map, JSON_UNESCAPED_UNICODE)]
            );
        } catch (\Throwable) {
        }
    }

    /**
     * Eski bir ürün slug'ından (örn. içinde "spor" geçen veya daha önce değiştirilmiş slug)
     * güncel ürünü bulur.
     */
    public static function resolveByOldSlug(string $rawSlug): ?self
    {
        $slug = trim(urldecode($rawSlug), '/ ');
        if ($slug === '') {
            return null;
        }

        // 1. Doğrudan eşleşme
        $direct = static::where('slug', $slug)->first();
        if ($direct) {
            return $direct;
        }

        // 2. Kayıtlı eski slug -> product_id haritasından kontrol et
        try {
            $mapJson = \App\Models\Setting::where('key', 'product_slug_redirects')->value('value');
            if ($mapJson) {
                $map = json_decode($mapJson, true) ?: [];
                $normalizedSlug = Str::slug(str_replace('_', '-', $slug));
                $targetId = $map[$slug] ?? $map[$normalizedSlug] ?? null;
                if ($targetId) {
                    $mappedProduct = static::find($targetId);
                    if ($mappedProduct) {
                        return $mappedProduct;
                    }
                }
            }
        } catch (\Throwable) {
        }

        // 3. "spor" kelimesi çıkarılmış slug ile kontrol et
        $cleanSporSlug = static::stripSporFromSlug(Str::slug(str_replace('_', '-', $slug)));
        if ($cleanSporSlug !== '') {
            $bySporRemoved = static::where('slug', $cleanSporSlug)->first();
            if ($bySporRemoved) {
                return $bySporRemoved;
            }
        }

        // 4. Ürün adlarının Str::slug karşılığı ile eşleştir (ör. sonek/tire farkı varsa)
        if ($cleanSporSlug !== '') {
            $allProducts = static::all(['id', 'name', 'slug']);
            foreach ($allProducts as $candidate) {
                $candidateNameSlug = static::stripSporFromSlug(Str::slug($candidate->name));
                if (
                    $candidateNameSlug !== '' &&
                    ($candidateNameSlug === $cleanSporSlug ||
                     str_starts_with($cleanSporSlug, $candidateNameSlug . '-') ||
                     str_starts_with($candidateNameSlug, $cleanSporSlug . '-'))
                ) {
                    return static::find($candidate->id);
                }
            }
        }

        return null;
    }

    /**
     * Tüm ürün başlıklarından ve sistemdeki tüm slug'lardan "Spor" kelimesini temizler,
     * ayakkabı modellerinin açıklama ve SEO alanlarını yeni başlığa göre günceller.
     */
    public static function cleanAllSlugsAndTitles(bool $refreshSeo = true): int
    {
        $updatedCount = 0;
        $redirectMap = [];
        try {
            $existingJson = \App\Models\Setting::where('key', 'product_slug_redirects')->value('value');
            if ($existingJson) {
                $redirectMap = json_decode($existingJson, true) ?: [];
            }
        } catch (\Throwable) {
        }

        $products = static::withTrashed()->with(['categories', 'features', 'variants'])->get();
        foreach ($products as $product) {
            $changed = false;
            $oldSlug = (string) $product->slug;

            $newName = static::stripSporFromTitle($product->name);
            if ($newName !== '' && $newName !== $product->name) {
                $product->name = $newName;
                $changed = true;
            }

            $rawSlug = $product->slug ?: Str::slug($product->name);
            $newSlug = static::stripSporFromSlug($rawSlug);
            if ($newSlug === '') {
                $newSlug = static::stripSporFromSlug(Str::slug($product->name)) ?: ('urun-' . $product->id);
            }

            if ($newSlug !== $product->slug) {
                $baseSlug = $newSlug;
                $counter = 2;
                while (static::withTrashed()->where('slug', $newSlug)->where('id', '!=', $product->id)->exists()) {
                    $newSlug = $baseSlug . '-' . $counter;
                    $counter++;
                }
                if ($oldSlug !== '') {
                    $redirectMap[$oldSlug] = (int) $product->id;
                }
                $product->slug = $newSlug;
                $changed = true;
            }

            // Eski "-patenli-spor-ayakkabi" varyasyonunu da her zaman yönlendirme haritasına kaydet
            if (str_contains($product->slug, 'patenli-ayakkabi')) {
                $legacySporSlug = str_replace('patenli-ayakkabi', 'patenli-spor-ayakkabi', $product->slug);
                $redirectMap[$legacySporSlug] = (int) $product->id;
            }

            if (!empty($product->canonical_url) && str_contains(mb_strtolower($product->canonical_url), 'spor')) {
                $product->canonical_url = url('/urun/' . $product->slug);
                $changed = true;
            }

            if (!empty($product->meta_title)) {
                $newMetaTitle = static::stripSporFromTitle($product->meta_title);
                if ($newMetaTitle !== $product->meta_title) {
                    $product->meta_title = $newMetaTitle;
                    $changed = true;
                }
            }

            if (is_array($product->aio_target_keywords) && !empty($product->aio_target_keywords)) {
                $cleanedKeywords = array_values(array_unique(array_filter(array_map(
                    fn ($kw) => static::stripSporFromTitle((string) $kw),
                    $product->aio_target_keywords
                ))));
                if ($cleanedKeywords !== $product->aio_target_keywords) {
                    $product->aio_target_keywords = $cleanedKeywords;
                    $changed = true;
                }
            }

            if ($refreshSeo && $product->isShoeModel()) {
                if ($product->applyShoeDescriptionAndSeo(true, true)) {
                    $changed = true;
                }
            }

            if ($changed) {
                $product->saveQuietly();
                $updatedCount++;
            }
        }

        try {
            if (!empty($redirectMap)) {
                \App\Models\Setting::updateOrCreate(
                    ['key' => 'product_slug_redirects'],
                    ['value' => json_encode($redirectMap, JSON_UNESCAPED_UNICODE)]
                );
            }
        } catch (\Throwable) {
        }

        // Kategori, Blog, Sayfa ve Müşteri Segmenti slug'larında "spor" varsa temizle
        $slugModels = [
            \App\Models\Category::class,
            \App\Models\BlogPost::class,
            \App\Models\Page::class,
            \App\Models\CustomerSegment::class,
        ];

        foreach ($slugModels as $modelClass) {
            try {
                if (!class_exists($modelClass)) {
                    continue;
                }
                $records = $modelClass::all();
                foreach ($records as $record) {
                    $recordChanged = false;
                    if (!empty($record->slug)) {
                        $cleanSlug = static::stripSporFromSlug($record->slug);
                        if ($cleanSlug !== '' && $cleanSlug !== $record->slug) {
                            $baseSlug = $cleanSlug;
                            $counter = 2;
                            while ($modelClass::where('slug', $cleanSlug)->where('id', '!=', $record->id)->exists()) {
                                $cleanSlug = $baseSlug . '-' . $counter;
                                $counter++;
                            }
                            $record->slug = $cleanSlug;
                            $recordChanged = true;
                        }
                    }
                    if ($modelClass === \App\Models\Category::class && !empty($record->name)) {
                        $cleanCatName = static::stripSporFromTitle($record->name);
                        if ($cleanCatName !== '' && $cleanCatName !== $record->name) {
                            $record->name = $cleanCatName;
                            $recordChanged = true;
                        }
                    }
                    if ($recordChanged) {
                        $record->saveQuietly();
                    }
                }
            } catch (\Throwable) {
            }
        }

        static::clearProductCaches();

        return $updatedCount;
    }

    /**
     * Ürünün bir ayakkabı modeli olup olmadığını (aksesuar/kask/dizlik hariç) belirler.
     */
    public function isShoeModel(): bool
    {
        $lowerName = mb_strtolower($this->name ?? '');

        if (str_contains($lowerName, 'ayakkabı') || str_contains($lowerName, 'ayakkabi') || str_contains($lowerName, 'sneaker')) {
            return true;
        }

        if ($this->requires_size === false) {
            return false;
        }

        $accessoryKeywords = [
            'kask', 'dizlik', 'dirseklik', 'bileklik', 'koruyucu set',
            'koruyucu ekipman', 'çanta', 'canta', 'yedek teker',
            'şarj kablosu', 'sarj kablosu', 'çorap', 'corap',
        ];

        foreach ($accessoryKeywords as $kw) {
            if (str_contains($lowerName, $kw)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ürün adını mükerrerlik oluşturmadan "Patenli Ayakkabı" anahtar kelimesiyle döndürür.
     */
    public function getModelTitleWithKeyword(): string
    {
        $name = static::stripSporFromTitle(trim($this->name ?? ''));
        if ($name === '') {
            return 'Patenli Ayakkabı';
        }

        $lower = mb_strtolower($name);
        if (str_contains($lower, 'patenli ayakkabı') || str_contains($lower, 'patenli ayakkabi')) {
            return $name;
        }

        if (preg_match('/paten\s+ayakkab[ıi](s[ıi])?$/iu', $name)) {
            return (string) preg_replace('/paten\s+ayakkab[ıi](s[ıi])?$/iu', 'Patenli Ayakkabı', $name);
        }

        if (preg_match('/\bayakkab[ıi](s[ıi])?$/iu', $name)) {
            return $name . ' - Patenli Ayakkabı';
        }

        return trim($name . ' Patenli Ayakkabı');
    }

    /**
     * Ayakkabı modelleri için "Patenli Ayakkabı" odaklı kısa açıklama üretir (max 500 karakter).
     */
    public static function buildShoeShortDescription(Product $product): string
    {
        $name = trim($product->name ?: 'Bu model');
        $brand = trim((string) $product->brand);
        $genderLabel = match ($product->gender) {
            'erkek'       => 'erkek',
            'kadin'       => 'kadın',
            'erkek_cocuk' => 'erkek çocuk',
            'kiz_cocuk'   => 'kız çocuk',
            'unisex'      => 'unisex',
            default       => 'çocuk ve genç',
        };

        $modelTitle = $product->getModelTitleWithKeyword();
        $brandPrefix = ($brand && !str_contains(mb_strtolower($modelTitle), mb_strtolower($brand))) ? "{$brand} " : '';

        $text = "{$brandPrefix}{$modelTitle} modeli ile ışıklı tasarım, sportif stil ve paten keyfi bir arada! "
              . "Gizlenebilir tekerlek mekanizmasına sahip bu {$genderLabel} patenli ayakkabı, tek tuşla günlük spor ayakkabıya dönüşür; "
              . "ergonomik ve kaymaz taban yapısıyla her adımı güvenli, konforlu ve eğlenceli hale getirir.";

        return mb_substr($text, 0, 500);
    }

    /**
     * Tanıtım (description) HTML içeriğinden tüm yazıları kaldırır, yalnızca görsel/video/iframe
     * medya etiketlerini korur ve görsellere SEO uyumlu alt/loading öznitelikleri ekler.
     */
    public static function extractMediaOnlyHtml(?string $html, ?Product $product = null): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        if (!preg_match_all('/<(video\b[^>]*>.*?<\/video>|iframe\b[^>]*>.*?<\/iframe>|img\b[^>]*>)/is', $html, $matches)) {
            return null;
        }

        $baseTitle = 'Patenli Ayakkabı';
        if ($product) {
            $baseTitle = $product->isShoeModel()
                ? $product->getModelTitleWithKeyword()
                : (static::stripSporFromTitle(trim((string) $product->name)) ?: 'Patenli Ayakkabı');
        }

        $mediaBlocks = [];
        $imgIndex = 0;

        foreach ($matches[0] as $rawTag) {
            if (preg_match('/^<img\b/i', $rawTag)) {
                // src veya data-id olmayan boş img etiketlerini atla
                if (!preg_match('/\b(src|data-id)\s*=\s*["\'][^"\']+["\']/i', $rawTag)) {
                    continue;
                }

                $imgIndex++;
                $seoAlt = $imgIndex === 1
                    ? "{$baseTitle} - Ürün Tanıtım Görseli"
                    : "{$baseTitle} - Ürün Tanıtım Görseli {$imgIndex}";

                $imgTag = $rawTag;

                // Mevcut alt özniteliğini kontrol et (yoksa, boşsa veya dosya adıysa SEO alt ekle)
                if (preg_match('/\balt\s*=\s*(["\'])(.*?)\1/is', $imgTag, $altMatch)) {
                    $existingAlt = trim(html_entity_decode($altMatch[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                    if ($existingAlt === '' || preg_match('/\.(jpe?g|png|webp|gif|avif|svg)$/i', $existingAlt)) {
                        $escapedAlt = htmlspecialchars($seoAlt, ENT_QUOTES, 'UTF-8');
                        $imgTag = (string) preg_replace('/\balt\s*=\s*(["\']).*?\1/is', 'alt="' . $escapedAlt . '"', $imgTag, 1);
                    }
                } else {
                    $escapedAlt = htmlspecialchars($seoAlt, ENT_QUOTES, 'UTF-8');
                    $imgTag = (string) preg_replace('/^<img\b/i', '<img alt="' . $escapedAlt . '"', $imgTag, 1);
                }

                // Lazy loading ekle (yoksa)
                if (!preg_match('/\bloading\s*=/i', $imgTag)) {
                    $imgTag = (string) preg_replace('/^<img\b/i', '<img loading="lazy"', $imgTag, 1);
                }

                $mediaBlocks[] = '<p>' . $imgTag . '</p>';
            } else {
                $mediaBlocks[] = $rawTag;
            }
        }

        if (empty($mediaBlocks)) {
            return null;
        }

        return implode("\n", $mediaBlocks);
    }

    /**
     * Tüm ürünlerin Tanıtım (description) alanındaki yazıları kaldırıp yalnızca görselleri bırakır.
     */
    public static function stripTextFromAllDescriptions(): int
    {
        $updatedCount = 0;

        $products = static::withTrashed()->get();
        foreach ($products as $product) {
            $cleanedMedia = static::extractMediaOnlyHtml($product->description, $product);
            if ($cleanedMedia !== $product->description) {
                $product->description = $cleanedMedia;
                $product->saveQuietly();
                $updatedCount++;
            }
        }

        static::clearProductCaches();

        return $updatedCount;
    }

    /**
     * Arama motorları (JSON-LD Product Schema, Google Merchant Feed) ve AI sistemleri için
     * ürün sayfasında görsel tanıtımı bozmadan arka planda kullanılan zengin SEO metnini üretir.
     */
    public function getSeoDescriptionText(): string
    {
        return static::buildSeoText($this);
    }

    /**
     * Ürün için zengin düz metin SEO açıklaması üretir (Tanıtım alanında yazı göstermeden SEO gücünü korur).
     */
    public static function buildSeoText(Product $product): string
    {
        $deliveryTime = $product->delivery_time ?: '1-3 iş günü';

        if (!$product->isShoeModel()) {
            $short = trim(strip_tags((string) $product->short_description));
            $name = static::stripSporFromTitle(trim((string) ($product->name ?: 'Patenli Ayakkabı Aksesuarı')));
            $base = $short !== '' ? $short : "{$name}, güvenli ve konforlu kullanım için tasarlanmış orijinal üründür.";
            return trim("{$base} Siparişleriniz ortalama {$deliveryTime} içinde hızlı kargoya verilir ve 14 gün değişim/iade güvencesiyle sunulur.");
        }

        $modelTitle = $product->getModelTitleWithKeyword();
        $category = $product->relationLoaded('categories')
            ? $product->categories->first()?->name
            : ($product->exists ? $product->categories()->first()?->name : null);
        $brand = trim((string) $product->brand);

        $genderLabel = match ($product->gender) {
            'erkek'       => 'Erkek',
            'kadin'       => 'Kadın',
            'erkek_cocuk' => 'Erkek Çocuk',
            'kiz_cocuk'   => 'Kız Çocuk',
            'unisex'      => 'Unisex',
            default       => null,
        };

        $ageLabel = match ($product->age_group) {
            'cocuk'    => 'Çocuk',
            'genc'     => 'Genç',
            'yetiskin' => 'Yetişkin',
            default    => null,
        };

        $hedefKitle = collect([$genderLabel, $ageLabel])->filter()->unique()->implode(' ') ?: 'çocuk ve genç';
        $brandPart = $brand !== '' ? " {$brand} marka" : '';
        $categoryPart = $category ? " {$category} koleksiyonunda yer alan bu patenli ayakkabı," : ' Bu özel tasarım patenli ayakkabı modeli,';

        $featureKeys = $product->relationLoaded('features')
            ? $product->features->pluck('feature_key')->toArray()
            : ($product->exists ? $product->features()->pluck('feature_key')->toArray() : []);
        if (empty($featureKeys)) {
            $featureKeys = static::guessFeatures($product);
        }

        $featureNames = [];
        foreach ($featureKeys as $key) {
            $label = ProductFeature::getLabel($key);
            if ($label) {
                $featureNames[] = $label;
            }
        }
        $featureSentence = !empty($featureNames)
            ? ' Öne çıkan özellikleri: ' . implode(', ', array_unique($featureNames)) . '.'
            : '';

        return trim(
            "{$modelTitle}, {$hedefKitle} kullanıcılar için özel olarak tasarlanmış{$brandPart} yeni nesil 2'si 1 arada Patenli Ayakkabı modelidir."
            . "{$categoryPart} topuk kısmındaki emniyet kilitli gizlenebilir tekerlek mekanizması sayesinde tek tuşla hem eğlenceli bir patene hem de günlük yürüyüşe uygun konforlu bir sneaker ayakkabıya dönüşür."
            . $featureSentence
            . " İç tabandaki gizli tekerlek mekanizması ve kalın çorapla rahat kullanım için günlük ayakkabı numarasından 1 numara büyük tercih edilmesi önerilir."
            . " Hızlı ve güvenli kargo ile ortalama {$deliveryTime} içinde sevk edilir; 14 gün ücretsiz numara değişimi ve kolay iade güvencesiyle sunulur."
        );
    }

    /**
     * Geriye dönük uyumluluk: Tanıtım (description) alanı artık yalnızca görsel/medya içerir.
     */
    public static function buildShoeDescriptionHtml(Product $product, ?string $existingHtml = null): string
    {
        return static::extractMediaOnlyHtml($existingHtml, $product) ?? '';
    }

    /**
     * Ayakkabı modelleri için "Patenli Ayakkabı" içeren SEO Meta Başlığı üretir (max 70 karakter).
     */
    public static function buildShoeMetaTitle(Product $product): string
    {
        $name = trim($product->name ?: 'Patenli Ayakkabı');
        $genderLabel = match ($product->gender) {
            'erkek'       => 'Erkek',
            'kadin'       => 'Kadın',
            'erkek_cocuk' => 'Erkek Çocuk',
            'kiz_cocuk'   => 'Kız Çocuk',
            'unisex'      => 'Unisex',
            default       => null,
        };

        $lowerName = mb_strtolower($name);
        $hasKeyword = str_contains($lowerName, 'patenli ayakkabı') || str_contains($lowerName, 'patenli ayakkabi');
        $baseTitle = $product->getModelTitleWithKeyword();

        $candidates = [];
        if ($genderLabel && !str_contains(mb_strtolower($baseTitle), mb_strtolower($genderLabel))) {
            $candidates[] = "{$baseTitle} | {$genderLabel} - Patenli Ayakkabılar";
        }
        $candidates[] = "{$baseTitle} | Patenli Ayakkabılar";
        if ($genderLabel && !str_contains(mb_strtolower($baseTitle), mb_strtolower($genderLabel))) {
            $candidates[] = "{$baseTitle} | {$genderLabel}";
        }
        $candidates[] = $baseTitle;

        foreach ($candidates as $candidate) {
            if (mb_strlen($candidate) <= 70) {
                return $candidate;
            }
        }

        if (!$hasKeyword) {
            $suffix = ' - Patenli Ayakkabı';
            $maxLen = 70 - mb_strlen($suffix);
            return trim(mb_substr($name, 0, $maxLen)) . $suffix;
        }

        return mb_substr($baseTitle, 0, 70);
    }

    /**
     * Ayakkabı modelleri için "Patenli Ayakkabı" içeren SEO Meta Açıklaması üretir (max 160 karakter).
     */
    public static function buildShoeMetaDescription(Product $product): string
    {
        $brand = trim((string) $product->brand);
        $price = $product->discount_price ?: $product->price;

        $genderLabel = match ($product->gender) {
            'erkek'       => 'Erkek',
            'kadin'       => 'Kadın',
            'erkek_cocuk' => 'Erkek Çocuk',
            'kiz_cocuk'   => 'Kız Çocuk',
            'unisex'      => 'Unisex',
            default       => null,
        };

        $baseTitle = $product->getModelTitleWithKeyword();
        $intro = $baseTitle;
        if ($genderLabel && !str_contains(mb_strtolower($intro), mb_strtolower($genderLabel))) {
            $intro .= " ({$genderLabel})";
        }
        if ($brand && !str_contains(mb_strtolower($intro), mb_strtolower($brand))) {
            $intro .= " {$brand}";
        }
        $intro .= ' modeli.';

        $parts = [$intro];

        if ($price && $price > 0) {
            if ($product->discount_price && $product->price > $product->discount_price) {
                $parts[] = 'İndirimli: ' . number_format((float) $price, 0, ',', '.') . ' ₺.';
            } else {
                $parts[] = 'Fiyat: ' . number_format((float) $price, 0, ',', '.') . ' ₺.';
            }
        }

        $parts[] = 'Gizli tekerlekli, ışıklı patenli ayakkabı.';
        $parts[] = '✅ Hızlı kargo ve 14 gün değişim!';

        $description = '';
        foreach ($parts as $part) {
            $candidate = $description ? $description . ' ' . $part : $part;
            if (mb_strlen($candidate) <= 160) {
                $description = $candidate;
            }
        }

        if (empty($description) || mb_strlen($description) > 160) {
            $fallback = "{$baseTitle} en uygun fiyat, hızlı kargo ve 14 gün değişim güvencesiyle Patenli Ayakkabılar'da!";
            $description = mb_substr($fallback, 0, 160);
        }

        return $description;
    }

    /**
     * Ayakkabı modelleri için AIO / GEO özetini ve anahtar kelimelerini "Patenli Ayakkabı" ile günceller.
     */
    public function applyShoeDescriptionAndSeo(bool $forceDescriptions = true, bool $forceSeo = true): bool
    {
        if (!$this->isShoeModel()) {
            return false;
        }

        $modelTitle = $this->getModelTitleWithKeyword();
        $brand = trim((string) ($this->brand ?: 'Patenli Ayakkabılar'));
        $genderLabel = match ($this->gender) {
            'erkek'       => 'Erkek',
            'kadin'       => 'Kadın',
            'erkek_cocuk' => 'Erkek Çocuk',
            'kiz_cocuk'   => 'Kız Çocuk',
            'unisex'      => 'Unisex',
            default       => 'Çocuk ve Genç',
        };

        if ($forceDescriptions || empty($this->short_description) || !str_contains(mb_strtolower($this->short_description), 'patenli ayakkabı')) {
            $this->short_description = static::buildShoeShortDescription($this);
        }

        // Tanıtım (description) alanında yalnızca görseller tutulur, metinler temizlenir
        $this->description = static::extractMediaOnlyHtml($this->description, $this);

        if ($forceSeo || empty($this->meta_title) || !str_contains(mb_strtolower($this->meta_title), 'patenli ayakkabı')) {
            $this->meta_title = static::buildShoeMetaTitle($this);
        }

        if ($forceSeo || empty($this->meta_description) || !str_contains(mb_strtolower($this->meta_description), 'patenli ayakkabı')) {
            $this->meta_description = static::buildShoeMetaDescription($this);
        }

        // AIO Summary güncellemesi
        if ($forceSeo || empty($this->aio_summary) || !str_contains(mb_strtolower((string) $this->aio_summary), 'patenli ayakkabı')) {
            $this->aio_summary = "{$modelTitle}, {$genderLabel} kullanıcılar için özel olarak tasarlanmış, bas-çek gizlenebilir tekerlek mekanizmasına sahip şık ve güvenli bir Patenli Ayakkabı modelidir. {$brand} kalitesiyle hem günlük spor ayakkabı konforunu hem de paten eğlencesini bir arada sunar.";
        }

        // AIO Target Keywords güncellemesi
        $existingKeywords = is_array($this->aio_target_keywords)
            ? array_map(fn ($kw) => static::stripSporFromTitle((string) $kw), $this->aio_target_keywords)
            : [];
        $shoeKeywords = [
            'patenli ayakkabı',
            mb_strtolower($modelTitle),
            mb_strtolower($genderLabel . ' patenli ayakkabı'),
            'ışıklı patenli ayakkabı modelleri',
            'gizlenebilir tekerlekli patenli ayakkabı',
        ];
        $mergedKeywords = array_values(array_unique(array_filter(array_merge($shoeKeywords, $existingKeywords))));
        $this->aio_target_keywords = array_slice($mergedKeywords, 0, 10);

        return true;
    }

    /**
     * Kısa açıklamayı otomatik üret (Tanıtım alanı yalnızca görseller için ayrılmıştır)
     */
    protected static function autoFillContent(Product $product): void
    {
        $product->description = static::extractMediaOnlyHtml($product->description, $product);

        if ($product->isShoeModel()) {
            if (empty($product->short_description)) {
                $product->short_description = static::buildShoeShortDescription($product);
            }
            return;
        }

        $name = $product->name;

        // ========================================
        // KISA AÇIKLAMA (max 500 karakter)
        // ========================================
        if (empty($product->short_description)) {
            $product->short_description = "Işıklı tasarım, sportif stil ve paten keyfi bir arada! {$name}, çocukların her adımını daha eğlenceli hale getirirken konforlu yapısıyla günlük kullanıma da uyum sağlar.";
        }
    }

    /**
     * Akıllı SEO meta verilerini otomatik üret
     */
    protected static function autoFillSeo(Product $product): void
    {
        if ($product->isShoeModel()) {
            if (empty($product->meta_title)) {
                $product->meta_title = static::buildShoeMetaTitle($product);
            }
            if (empty($product->meta_description)) {
                $product->meta_description = static::buildShoeMetaDescription($product);
            }
            return;
        }

        $name = $product->name;
        $category = $product->categories()->first()?->name;
        $brand = $product->brand;
        $gender = $product->gender;
        $ageGroup = $product->age_group;
        $price = $product->discount_price ?? $product->price;

        // Cinsiyet etiketi
        $genderLabel = match ($gender) {
            'erkek'       => 'Erkek',
            'kadin'       => 'Kadın',
            'erkek_cocuk' => 'Erkek Çocuk',
            'kiz_cocuk'   => 'Kız Çocuk',
            'unisex'      => 'Unisex',
            default       => null,
        };

        // Yaş grubu etiketi
        $ageLabel = match ($ageGroup) {
            'cocuk'    => 'Çocuk',
            'genc'     => 'Genç',
            'yetiskin' => 'Yetişkin',
            default    => null,
        };

        // ========================================
        // META TITLE (max 70 karakter)
        // Format: {Ürün Adı} | {Kategori/Hedef} - Patenli Ayakkabılar
        // ========================================
        if (empty($product->meta_title)) {
            $suffix = '- Patenli Ayakkabılar';
            $middle = '';

            // Kategori veya hedef kitle ekle
            if ($category) {
                $middle = '| ' . $category . ' ';
            } elseif ($genderLabel) {
                $middle = '| ' . $genderLabel . ' Patenli Ayakkabı ';
            }

            $title = trim($name . ' ' . $middle . $suffix);

            // 70 karakteri aşarsa kısalt
            if (mb_strlen($title) > 70) {
                $title = trim($name . ' ' . $suffix);
            }
            if (mb_strlen($title) > 70) {
                $title = mb_substr($name, 0, 45) . ' - Patenli Ayakkabılar';
            }

            $product->meta_title = $title;
        }

        // ========================================
        // META DESCRIPTION (max 160 karakter)
        // Anahtar kelime yoğunluğu yüksek, CTA içeren açıklama
        // ========================================
        if (empty($product->meta_description)) {
            $parts = [];

            // Ürün adı + hedef kitle
            $intro = $name;
            if ($genderLabel && $ageLabel && $genderLabel !== $ageLabel) {
                $intro .= ' ' . $ageLabel . ' ' . $genderLabel;
            } elseif ($genderLabel) {
                $intro .= ' ' . $genderLabel;
            } elseif ($ageLabel) {
                $intro .= ' ' . $ageLabel;
            }

            // Marka varsa ekle
            if ($brand) {
                $intro .= ' ' . $brand;
            }

            $intro .= ' patenli ayakkabı.';
            $parts[] = $intro;

            // Fiyat bilgisi (indirim varsa vurgula)
            if ($price && $price > 0) {
                if ($product->discount_price && $product->price > $product->discount_price) {
                    $parts[] = 'İndirimli fiyat: ' . number_format($price, 0) . ' ₺.';
                } else {
                    $parts[] = 'Fiyat: ' . number_format($price, 0) . ' ₺.';
                }
            }

            // Kısa açıklamadan ilk cümle
            if ($product->short_description) {
                $firstSentence = Str::before($product->short_description, '.');
                if (mb_strlen($firstSentence) > 10 && mb_strlen($firstSentence) < 80) {
                    $parts[] = trim($firstSentence) . '.';
                }
            }

            // CTA
            $parts[] = '✅ Ücretsiz kargo, hızlı teslimat.';

            // 160 karaktere sığdır
            $description = '';
            foreach ($parts as $part) {
                $candidate = $description ? $description . ' ' . $part : $part;
                if (mb_strlen($candidate) <= 160) {
                    $description = $candidate;
                } else {
                    break;
                }
            }

            // Hâlâ boşsa basit versiyon
            if (empty($description)) {
                $description = mb_substr($name . ' patenli ayakkabı en uygun fiyatlarla Patenli Ayakkabılar\'da. Ücretsiz kargo, güvenli ödeme.', 0, 160);
            }

            $product->meta_description = $description;
        }
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class)->orderByRaw('CAST(size AS UNSIGNED) ASC');
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function features()
    {
        return $this->hasMany(ProductFeature::class)->orderBy('sort_order');
    }

    /**
     * Özellik etiketlerini label olarak döndür
     */
    public function getFeatureLabels(): array
    {
        return $this->features
            ->map(fn ($f) => [
                'key'   => $f->feature_key,
                'label' => ProductFeature::getLabel($f->feature_key),
                'icon'  => ProductFeature::FEATURE_OPTIONS[$f->feature_key]['icon'] ?? 'check',
                'desc'  => ProductFeature::getDescription($f->feature_key),
            ])
            ->toArray();
    }

    /**
     * Ürün bilgilerinden akıllı özellik tahmini
     */
    public static function guessFeatures(Product $product): array
    {
        $features = [];
        $name = mb_strtolower($product->name ?? '');
        $catName = $product->relationLoaded('categories')
            ? $product->categories->first()?->name
            : ($product->exists ? $product->categories()->first()?->name : '');
        $category = mb_strtolower($catName ?? '');

        // LED anahtar kelimeleri
        if (str_contains($name, 'led') || str_contains($name, 'ışık') || str_contains($category, 'led')) {
            $features[] = 'led_light';
            $features[] = 'color_led';
        }

        // USB / Şarj
        if (str_contains($name, 'usb') || str_contains($name, 'şarj')) {
            $features[] = 'usb_charge';
        }

        // Tekerlek tipi
        $variants = $product->relationLoaded('variants')
            ? $product->variants
            : ($product->exists ? $product->variants : collect());
        $wheelTypes = $variants?->pluck('wheel_type')->filter()->unique()->toArray() ?? [];
        if (in_array('double', $wheelTypes)) {
            $features[] = 'double_wheel';
        } elseif (in_array('single', $wheelTypes)) {
            $features[] = 'single_wheel';
        }
        if (in_array('led', $wheelTypes)) {
            if (!in_array('led_light', $features)) {
                $features[] = 'led_light';
            }
        }

        // Her patenli ayakkabıda varsayılan özellikler
        $features[] = 'hidden_wheel';
        $features[] = 'anti_slip';
        $features[] = 'lightweight';
        $features[] = 'breathable';

        // Su geçirmez
        if (str_contains($name, 'waterproof') || str_contains($name, 'su geçirmez')) {
            $features[] = 'waterproof';
        }

        // Ortopedik
        if (str_contains($name, 'ortopedik') || str_contains($category, 'ortopedik')) {
            $features[] = 'orthopedic';
        }

        return array_unique($features);
    }

    /**
     * Ürün oluşturulduktan sonra özellikleri otomatik doldur
     */
    public function autoFillFeatures(): void
    {
        if ($this->features()->count() > 0) {
            return;
        }

        $guessed = static::guessFeatures($this);
        $order = 0;

        foreach ($guessed as $key) {
            $this->features()->create([
                'feature_key' => $key,
                'sort_order'  => $order++,
            ]);
        }
    }

    /**
     * Sosyal medya paylaşım görseli URL'si (OG Image)
     */
    public function getOgImageUrlAttribute(): ?string
    {
        if (!empty($this->og_image)) {
            if (str_starts_with($this->og_image, 'http://') || str_starts_with($this->og_image, 'https://')) {
                return $this->og_image;
            }
            return asset('storage/' . ltrim($this->og_image, '/'));
        }

        $firstImage = $this->relationLoaded('images') ? $this->images->first() : $this->images()->first();
        if ($firstImage && $firstImage->image_path) {
            return asset('storage/' . ltrim($firstImage->image_path, '/'));
        }

        return null;
    }

    /**
     * Güven sinyallerini hesapla (frontend için)
     */
    public function getTrustSignals(): array
    {
        $deliveryText = '1-3 İş Günü Teslimat';
        if ($this->delivery_time) {
            $deliveryText = stripos($this->delivery_time, 'gün') === false 
                ? $this->delivery_time . ' İş Günü Teslimat' 
                : $this->delivery_time . ' Teslimat';
        }
        
        $signals = [
            ['icon' => '🚚', 'text' => 'Ücretsiz Kargo', 'color' => 'green'],
            ['icon' => '⚡', 'text' => $deliveryText, 'color' => 'blue'],
            ['icon' => '🔒', 'text' => 'Güvenli Ödeme', 'color' => 'purple'],
            ['icon' => '↩️', 'text' => '14 Gün İade', 'color' => 'orange'],
        ];

        // İndirim rozeti
        if ($this->discount_price && $this->price > $this->discount_price) {
            $percent = round(($this->price - $this->discount_price) / $this->price * 100);
            $signals[] = ['icon' => '🏷️', 'text' => '%' . $percent . ' İndirim', 'color' => 'red'];
        }

        // Stok durumu uyarısı
        if (!$this->status || $this->stock <= 0) {
            $signals[] = ['icon' => '🚫', 'text' => 'Stokları Tükendi', 'color' => 'red'];
        } elseif ($this->stock > 0 && $this->stock <= 5) {
            $signals[] = ['icon' => '🔥', 'text' => 'Son ' . $this->stock . ' Adet!', 'color' => 'red'];
        }

        // Çok satan
        if ($this->best_seller) {
            $signals[] = ['icon' => '⭐', 'text' => 'Çok Satan Ürün', 'color' => 'yellow'];
        }

        // Tamamlayıcı güven sinyalleri havuzu (En az 6 buton ve her zaman ÇİFT SAYI 6 veya 8 yapmak için)
        $extraPool = [
            ['icon' => '🛡️', 'text' => 'Orijinal Ürün', 'color' => 'emerald'],
            ['icon' => '⭐', 'text' => 'Müşteri Favorisi', 'color' => 'amber'],
            ['icon' => '💬', 'text' => '7/24 Destek', 'color' => 'teal'],
        ];

        // 1. Buton sayısını en az 6'ya tamamla
        foreach ($extraPool as $extra) {
            if (count($signals) >= 6) {
                break;
            }
            $exists = false;
            foreach ($signals as $s) {
                if ($s['text'] === $extra['text']) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $signals[] = $extra;
            }
        }

        // 2. Eğer buton sayısı tek ise (örneğin 7), 8'e tamamla
        if (count($signals) % 2 !== 0) {
            foreach ($extraPool as $extra) {
                $exists = false;
                foreach ($signals as $s) {
                    if ($s['text'] === $extra['text']) {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    $signals[] = $extra;
                    break;
                }
            }
        }

        // 3. Her ihtimale karşı tek sayı kalırsa son elemanı çıkararak her zaman ÇİFT SAYI (6 veya 8) tut
        if (count($signals) % 2 !== 0) {
            array_pop($signals);
        }

        return $signals;
    }

    /**
     * Spesifikasyon tablosu verilerini hesapla (frontend için)
     */
    public function getSpecifications(): array
    {
        $specs = [];

        if ($this->brand) {
            $specs['Marka'] = $this->brand;
        }


        $genderLabel = match ($this->gender) {
            'erkek'       => 'Erkek',
            'kadin'       => 'Kadın',
            'erkek_cocuk' => 'Erkek Çocuk',
            'kiz_cocuk'   => 'Kız Çocuk',
            'unisex'      => 'Unisex',
            default       => null,
        };
        if ($genderLabel) {
            $specs['Cinsiyet'] = $genderLabel;
        }

        $ageLabel = match ($this->age_group) {
            'cocuk'    => 'Çocuk',
            'genc'     => 'Genç',
            'yetiskin' => 'Yetişkin',
            default    => null,
        };
        if ($ageLabel) {
            $specs['Yaş Grubu'] = $ageLabel;
        }

        // Varyantlardan numara aralığı (sadece beden gerektiren ürünlerde)
        if ($this->requires_size !== false) {
            $sizes = $this->variants->pluck('size')->filter()->sort()->values();
            if ($sizes->isNotEmpty()) {
                $specs['Numara Aralığı'] = $sizes->first() . ' - ' . $sizes->last();
            }
        }

        // Renkler (her varyantın color alanı artık array)
        $colors = $this->variants->pluck('color')->filter()
            ->flatMap(fn ($c) => is_array($c) ? $c : [$c])
            ->unique()->values();
        if ($colors->isNotEmpty()) {
            $specs['Renkler'] = $colors->implode(', ');
        }

        // Teker tipleri
        $wheelLabels = [
            'single' => 'Tek Teker',
            'double' => 'Çift Teker',
            'quad'   => 'Dört Teker',
            'led'    => 'LED Tekerlekli',
        ];
        $wheels = $this->variants->pluck('wheel_type')->filter()->unique()
            ->map(fn ($w) => $wheelLabels[$w] ?? $w)->values();
        if ($wheels->isNotEmpty()) {
            $specs['Teker Tipi'] = $wheels->implode(', ');
        }

        return $specs;
    }

    /**
     * Varyantlardan ürün fiyat/stok senkronizasyonu
     */
    public function syncFromVariants(): void
    {
        $variants = $this->variants()->get();

        if ($variants->isEmpty()) {
            return;
        }

        // En düşük fiyat
        $minPrice = $variants->where('price', '>', 0)->min('price');
        if ($minPrice) {
            $this->price = $minPrice;
        }

        // En düşük indirimli fiyat
        $minDiscount = $variants->whereNotNull('discount_price')->where('discount_price', '>', 0)->min('discount_price');
        $this->discount_price = $minDiscount;

        // En düşük alış maliyeti (COGS)
        $minCost = $variants->whereNotNull('cost_price')->where('cost_price', '>', 0)->min('cost_price');
        if ($minCost && \Illuminate\Support\Facades\Schema::hasColumn('products', 'cost_price')) {
            $this->cost_price = $minCost;
        }

        // Toplam stok
        $oldStock = (int) $this->stock;
        $this->stock = $variants->sum('stock');

        $this->saveQuietly();

        // Stok 0'a düştü ve ürün aktifse → otomatik pasife al
        if ($this->stock <= 0 && $this->status && $oldStock > 0) {
            $this->updateQuietly(['status' => false]);

            \Filament\Notifications\Notification::make()
                ->title('Ürün Pasife Alındı')
                ->body("{$this->name} isimli ürünün stoku tükendiği için otomatik olarak pasife alındı.")
                ->icon('heroicon-o-eye-slash')
                ->color('warning')
                ->sendToDatabase(\App\Models\User::where('role', 'admin')->get());

            \Illuminate\Support\Facades\Log::info("Ürün otomatik pasife alındı (syncFromVariants): {$this->name} (ID: {$this->id})");

            // Ürün cache temizle
            \Illuminate\Support\Facades\Cache::forget('home_product_grid');
            \Illuminate\Support\Facades\Cache::forget('best_seller_carousel_products');
        }

        // Stok yenilendiyse bekleyen bildirimleri gönder ve gerekiyorsa ürünü tekrar aktifleştir
        if ($this->stock > 0 && $oldStock <= 0) {
            if (!$this->status) {
                $this->updateQuietly(['status' => true]);
                \Illuminate\Support\Facades\Cache::forget('home_product_grid');
                \Illuminate\Support\Facades\Cache::forget('best_seller_carousel_products');
            }
            \App\Services\StockNotificationService::processNotifications($this);
        }
    }

    public function stockNotifications()
    {
        return $this->hasMany(StockNotification::class);
    }

    /**
     * Ürünün stokta ve satışa açık olup olmadığını kontrol et.
     * Pasife alınan ürünlerin (status = false) stoku sıfır / tükenmiş sayılır.
     */
    public function inStock(): bool
    {
        if (!$this->status) {
            return false;
        }

        return $this->stock > 0;
    }

    /**
     * is_active erişimcisi (status alanı ile geriye dönük uyumluluk için)
     */
    public function getIsActiveAttribute(): bool
    {
        return (bool) $this->status;
    }

    /**
     * Ürünün efektif stok miktarını döndürür. Pasif ürünler için 0 döner.
     */
    public function getEffectiveStockAttribute(): int
    {
        return $this->status ? (int) $this->stock : 0;
    }

    /**
     * Güvenli atomik stok düşürme.
     * WHERE stock >= qty koşuluyla race condition engellenir.
     * Negatif stok oluşması imkansızdır.
     *
     * @return bool Başarılı mı (yeterli stok var mıydı)
     */
    public function safeDecrement(int $qty, ?string $reference = null, ?string $note = null): bool
    {
        if ($qty <= 0) return false;

        $oldStock = (int) $this->stock;
        $affected = static::where('id', $this->id)
            ->where('stock', '>=', $qty)
            ->update(['stock' => \Illuminate\Support\Facades\DB::raw("stock - {$qty}")]);

        if ($affected > 0) {
            $this->refresh();
            StockMovement::record(
                productId: $this->id,
                variantId: null,
                type: StockMovement::TYPE_SALE,
                quantity: $qty,
                oldStock: $oldStock,
                newStock: (int) $this->stock,
                reference: $reference,
                note: $note,
            );
            return true;
        }

        return false;
    }

    /**
     * Güvenli stok artırma (iptal, iade, yenileme).
     */
    public function safeIncrement(int $qty, string $type = 'restock', ?string $reference = null, ?string $note = null): void
    {
        if ($qty <= 0) return;

        $oldStock = (int) $this->stock;
        $this->increment('stock', $qty);
        $this->refresh();

        StockMovement::record(
            productId: $this->id,
            variantId: null,
            type: $type,
            quantity: $qty,
            oldStock: $oldStock,
            newStock: (int) $this->stock,
            reference: $reference,
            note: $note,
        );
    }

    /**
     * Stok düşük mü? (Varsayılan eşik: 5 adet)
     */
    public function isLowStock(int $threshold = 5): bool
    {
        return $this->status && $this->stock > 0 && $this->stock <= $threshold;
    }

    /**
     * Stok tamamen tükenmiş mi?
     */
    public function isOutOfStock(): bool
    {
        return !$this->status || $this->stock <= 0;
    }

    /**
     * Stok durumu label'ı (admin/frontend için)
     */
    public function getStockStatusAttribute(): string
    {
        if (!$this->status) return 'Pasif';
        if ($this->stock <= 0) return 'Tükendi';
        if ($this->stock <= 3) return 'Kritik';
        if ($this->stock <= 5) return 'Düşük';
        return 'Yeterli';
    }

    /**
     * Stok durumu rengi (Filament badge)
     */
    public function getStockColorAttribute(): string
    {
        if (!$this->status) return 'gray';
        if ($this->stock <= 0) return 'danger';
        if ($this->stock <= 3) return 'danger';
        if ($this->stock <= 5) return 'warning';
        return 'success';
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * Ürünü ve alt ilişkilerini (varyantlar, resimler, özellikler, kategoriler) çoğaltır.
     */
    public function duplicate(): self
    {
        $except = [
            'slug',
            'sku',
            'homepage_sort',
            'description',
            'short_description',
            'variants_count',
            'reviews_count',
            'orders_count',
        ];

        // Filament query veya dynamic withCount ile gelen tüm *_count alanlarını dışla
        $dynamicCountAttributes = array_keys(array_filter(
            $this->getAttributes(),
            fn ($key) => str_ends_with($key, '_count'),
            ARRAY_FILTER_USE_KEY
        ));

        $replica = $this->replicate(array_unique(array_merge($except, $dynamicCountAttributes)));
        $replica->name = $this->name . ' (Kopya)';
        $replica->slug = Str::slug($replica->name) . '-' . time() . '-' . Str::random(4);
        $replica->status = false;
        $replica->description = null;
        $replica->short_description = null;
        $replica->save();

        // Özellikleri kopyala
        foreach ($this->features as $feature) {
            $newFeature = $feature->replicate(['product_id']);
            $replica->features()->save($newFeature);
        }

        // Kategorileri senkronize et
        if ($this->categories()->exists()) {
            $replica->categories()->sync($this->categories->pluck('id')->toArray());
        }

        // Varyantları kopyala
        foreach ($this->variants as $variant) {
            $newVariant = $variant->replicate(['product_id', 'sku']);
            $newVariant->sku = null;
            $replica->variants()->save($newVariant);
        }

        // Görselleri kopyala
        foreach ($this->images as $image) {
            $newImage = $image->replicate(['product_id']);
            $replica->images()->save($newImage);
        }

        return $replica;
    }
}
