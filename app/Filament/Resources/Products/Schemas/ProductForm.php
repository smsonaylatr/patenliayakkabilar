<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Models\Category;
use App\Models\ProductVariant;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('Ürün Bilgileri')
                    ->tabs([
                        Tab::make('Genel Bilgiler')
                            ->icon('heroicon-o-information-circle')
                            ->schema([
                                Select::make('categories')->native(false)
                                    ->label('Kategoriler')
                                    ->relationship('categories', 'name')
                                    ->searchable()
                                    ->preload()
                                    ->multiple()
                                    ->placeholder('Kategori seçiniz'),

                                TextInput::make('name')
                                    ->label('Ürün Adı')
                                    ->required()
                                    ->maxLength(255)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (?string $state, Set $set) {
                                        $cleanName = \App\Models\Product::stripSporFromTitle($state);
                                        if ($cleanName !== (string) $state) {
                                            $set('name', $cleanName);
                                        }
                                        $set('slug', \App\Models\Product::stripSporFromSlug(Str::slug($cleanName)));
                                    }),

                                TextInput::make('slug')
                                    ->label('URL Yolu')
                                    ->required()
                                    ->maxLength(255)
                                    ->unique(ignoreRecord: true)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function (?string $state, Set $set) {
                                        $cleanSlug = \App\Models\Product::stripSporFromSlug(Str::slug((string) $state));
                                        if ($cleanSlug !== (string) $state) {
                                            $set('slug', $cleanSlug);
                                        }
                                    })
                                    ->dehydrated(),

                                \Filament\Schemas\Components\Actions::make([
                                    \Filament\Actions\Action::make('generate_descriptions')
                                        ->label('✨ Kısa Açıklama & SEO Üret (Tanıtımı Görsel Tut)')
                                        ->icon('heroicon-o-sparkles')
                                        ->color('success')
                                        ->size('sm')
                                        ->action(function (\Filament\Schemas\Components\Utilities\Set $set, \Filament\Schemas\Components\Utilities\Get $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                                            $name = trim((string) $get('name'));
                                            if (empty($name)) {
                                                \Filament\Notifications\Notification::make()
                                                    ->title('Önce ürün adını giriniz')
                                                    ->warning()
                                                    ->send();
                                                return;
                                            }

                                            $tempProduct = $record instanceof \App\Models\Product ? clone $record : new \App\Models\Product();
                                            $tempProduct->name = $name;
                                            $tempProduct->brand = $get('brand');
                                            $tempProduct->gender = $get('gender');
                                            $tempProduct->age_group = $get('age_group');
                                            $tempProduct->delivery_time = $get('delivery_time');
                                            $tempProduct->requires_size = (bool) ($get('requires_size') ?? true);

                                            $set('short_description', \App\Models\Product::buildShoeShortDescription($tempProduct));
                                            $set('description', \App\Models\Product::extractMediaOnlyHtml((string) $get('description'), $tempProduct));

                                            \Filament\Notifications\Notification::make()
                                                ->title('Kısa Açıklama Güncellendi & Tanıtım Yazıları Temizlendi')
                                                ->body('Kısa açıklama üretildi, Tanıtım alanında ise yalnızca görseller bırakıldı. SEO metni arka planda (Schema & Merchant) otomatik sunulur.')
                                                ->success()
                                                ->send();
                                        }),
                                ])->columnSpanFull(),

                                Textarea::make('short_description')
                                    ->label('Kısa Açıklama')
                                    ->rows(3)
                                    ->maxLength(500)
                                    ->default(null)
                                    ->columnSpanFull(),

                                RichEditor::make('description')
                                    ->label('Tanıtım (Sadece Görsel)')
                                    ->toolbarButtons([
                                        ['attachFiles'],
                                        ['undo', 'redo'],
                                    ])
                                    ->helperText('Bu alanda yalnızca ürün tanıtım görselleri gösterilir (yazılar otomatik kaldırılır). Detaylı SEO metni arka planda JSON-LD Schema, Google Merchant ve görsel alt etiketleri üzerinden arama motorlarına otomatik iletilir.')
                                    ->fileAttachmentsDisk('public')
                                    ->fileAttachmentsDirectory('product-descriptions')
                                    ->fileAttachmentsVisibility('public')
                                    ->default(null)
                                    ->columnSpanFull(),
                            ])
                            ->columns(2),


                        Tab::make('Özellikler')
                            ->icon('heroicon-o-adjustments-horizontal')
                            ->schema([
                                TextInput::make('brand')
                                    ->label('Marka')
                                    ->maxLength(255)
                                    ->default(null),

                                Select::make('gender')->native(false)
                                    ->label('Cinsiyet')
                                    ->options([
                                        'erkek'       => 'Erkek',
                                        'kadin'       => 'Kadın',
                                        'erkek_cocuk' => 'Erkek Çocuk',
                                        'kiz_cocuk'   => 'Kız Çocuk',
                                        'unisex'      => 'Unisex',
                                    ])
                                    ->placeholder('Cinsiyet seçiniz')
                                    ->default(null),

                                Select::make('age_group')->native(false)
                                    ->label('Yaş Grubu')
                                    ->options([
                                        'yetiskin' => 'Yetişkin',
                                        'cocuk'    => 'Çocuk',
                                        'genc'     => 'Genç',
                                    ])
                                    ->placeholder('Yaş grubu seçiniz')
                                    ->default(null),
                                    
                                TextInput::make('delivery_time')
                                    ->label('Teslimat Süresi')
                                    ->placeholder('Örn: 10-26 gün arası')
                                    ->helperText('Boş bırakırsanız varsayılan olarak "1-3 iş günü" gösterilir.')
                                    ->maxLength(255)
                                    ->default(null),

                                TextInput::make('cost_price')
                                    ->label('Alış Maliyeti / COGS (₺)')
                                    ->numeric()
                                    ->prefix('₺')
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->helperText('Google Ads brüt kâr (Gross Profit) raporlaması ve kârlılık takibi için kullanılır.')
                                    ->placeholder('Örn: 450.00')
                                    ->default(null),

                                Toggle::make('status')
                                    ->label('Aktif')
                                    ->default(true)
                                    ->inline(false),

                                Toggle::make('featured')
                                    ->label('Öne Çıkan')
                                    ->default(false)
                                    ->inline(false),

                                Toggle::make('best_seller')
                                    ->label('Çok Satan')
                                    ->default(false)
                                    ->inline(false),

                                Toggle::make('is_cod_active')
                                    ->label('Kapıda Ödeme')
                                    ->helperText('Bu ürün sepetindeyse kapıda ödeme seçeneği aktif/pasif olur.')
                                    ->default(true)
                                    ->inline(false),

                                Toggle::make('has_installments')
                                    ->label('3 Taksit Fırsatı')
                                    ->helperText('Üründe vade farksız 3 taksit olduğunu vurgular.')
                                    ->default(false)
                                    ->inline(false),

                                Toggle::make('requires_size')
                                    ->label('Beden/Numara Gerektirir')
                                    ->helperText('Kapatırsanız (kask, dizlik vb.) varyantlarda numara alanı gizlenir, müşteriye beden sorulmaz.')
                                    ->default(true)
                                    ->inline(false)
                                    ->live(),


                                \Filament\Schemas\Components\Section::make('Ürün Özellikleri')
                                    ->icon('heroicon-o-sparkles')
                                    ->description('Ürünün sahip olduğu özellikleri seçin. Boş bırakırsanız kayıt sırasında ürün adına göre otomatik tahmin edilir.')
                                    ->schema([
                                        \Filament\Schemas\Components\Actions::make([
                                            \Filament\Actions\Action::make('auto_fill_features')
                                                ->label('✅ Otomatik Doldur')
                                                ->icon('heroicon-o-check-circle')
                                                ->color('success')
                                                ->size('sm')
                                                ->action(function (Set $set) {
                                                    $set('feature_keys', [
                                                        'led_light',
                                                        'anti_slip',
                                                        'breathable',
                                                        'orthopedic',
                                                        'hidden_wheel',
                                                        'double_wheel',
                                                        'easy_remove',
                                                        'lightweight',
                                                        'rubber_sole',
                                                    ]);
                                                }),
                                        ])->columnSpanFull(),

                                        \Filament\Forms\Components\CheckboxList::make('feature_keys')
                                            ->label('')
                                            ->options(\App\Models\ProductFeature::getOptionsForSelect())
                                            ->columns(3)
                                            ->gridDirection('row')
                                            ->columnSpanFull(),
                                    ])
                                    ->columnSpanFull()
                                    ->collapsible(),
                            ])
                            ->columns(2),

                        Tab::make('SEO')
                            ->icon('heroicon-o-globe-alt')
                            ->schema([
                                \Filament\Schemas\Components\Actions::make([
                                    \Filament\Actions\Action::make('generate_seo')
                                        ->label('🤖 SEO Otomatik Üret')
                                        ->icon('heroicon-o-sparkles')
                                        ->color('success')
                                        ->size('sm')
                                        ->requiresConfirmation()
                                        ->modalHeading('SEO Verileri Üretilsin mi?')
                                        ->modalDescription('Ürün bilgilerine göre meta başlık ve açıklama otomatik oluşturulacak. Mevcut değerler değiştirilecek.')
                                        ->action(function (\Filament\Schemas\Components\Utilities\Set $set, \Filament\Schemas\Components\Utilities\Get $get, ?\Illuminate\Database\Eloquent\Model $record = null) {
                                            $name = $get('name');
                                            
                                            if ($record && empty($get('og_image'))) {
                                                $firstImage = $record->images()->orderBy('sort_order')->first();
                                                if ($firstImage && $firstImage->image_path) {
                                                    $set('og_image', $firstImage->image_path);
                                                }
                                            }

                                            $tempProduct = $record instanceof \App\Models\Product ? clone $record : new \App\Models\Product();
                                            $tempProduct->name = (string) $name;
                                            $tempProduct->brand = $get('brand');
                                            $tempProduct->gender = $get('gender');
                                            $tempProduct->age_group = $get('age_group');
                                            $tempProduct->price = $get('price');
                                            $tempProduct->discount_price = $get('discount_price');
                                            $tempProduct->requires_size = (bool) ($get('requires_size') ?? true);

                                            if ($tempProduct->isShoeModel()) {
                                                $set('meta_title', \App\Models\Product::buildShoeMetaTitle($tempProduct));
                                                $set('meta_description', \App\Models\Product::buildShoeMetaDescription($tempProduct));
                                                return;
                                            }

                                            $categoryIds = (array) $get('categories');
                                            $brand = $get('brand');
                                            $gender = $get('gender');
                                            $ageGroup = $get('age_group');
                                            $price = $get('discount_price') ?: $get('price');
                                            $shortDesc = $get('short_description');

                                            $category = !empty($categoryIds) ? \App\Models\Category::find($categoryIds[0])?->name : null;

                                            $genderLabel = match ($gender) {
                                                'erkek'       => 'Erkek',
                                                'kadin'       => 'Kadın',
                                                'erkek_cocuk' => 'Erkek Çocuk',
                                                'kiz_cocuk'   => 'Kız Çocuk',
                                                'unisex'      => 'Unisex',
                                                default       => null,
                                            };

                                            $ageLabel = match ($ageGroup) {
                                                'cocuk'    => 'Çocuk',
                                                'genc'     => 'Genç',
                                                'yetiskin' => 'Yetişkin',
                                                default    => null,
                                            };

                                            // Meta Title
                                            $suffix = '- Patenli Ayakkabılar';
                                            $middle = '';
                                            if ($category) {
                                                $middle = '| ' . $category . ' ';
                                            } elseif ($genderLabel) {
                                                $middle = '| ' . $genderLabel . ' Patenli Ayakkabı ';
                                            }
                                            $title = trim($name . ' ' . $middle . $suffix);
                                            if (mb_strlen($title) > 70) {
                                                $title = trim($name . ' ' . $suffix);
                                            }
                                            $set('meta_title', mb_substr($title, 0, 70));

                                            // Meta Description
                                            $parts = [];
                                            $intro = $brand ? $brand . ' markalı' : 'En trend';
                                            $intro .= " {$name} patenli ayakkabı modeli.";
                                            if ($genderLabel && $genderLabel !== 'Belirtilmemiş') {
                                                $intro .= " {$genderLabel} kullanımı için ideal.";
                                            }
                                            $parts[] = $intro;

                                            if ($shortDesc) {
                                                $firstSentence = \Illuminate\Support\Str::before(strip_tags($shortDesc), '.');
                                                if (mb_strlen($firstSentence) > 10 && mb_strlen($firstSentence) < 80) {
                                                    $parts[] = trim($firstSentence) . '.';
                                                }
                                            }

                                            $parts[] = '✅ Ücretsiz kargo, güvenli ödeme ve taksit seçenekleriyle hemen sipariş verin!';

                                            $desc = '';
                                            foreach ($parts as $part) {
                                                $candidate = $desc ? $desc . ' ' . $part : $part;
                                                if (mb_strlen($candidate) <= 160) {
                                                    $desc = $candidate;
                                                } else {
                                                    break;
                                                }
                                            }
                                            $set('meta_description', $desc);
                                        }),
                                ])->columnSpanFull(),



                                TextInput::make('meta_title')
                                    ->label('Meta Başlık')
                                    ->maxLength(70)
                                    ->hint(fn (?string $state): string => ($state ? mb_strlen($state) : 0) . '/70 karakter')
                                    ->hintColor(fn (?string $state): string => ($state && mb_strlen($state) > 60) ? 'warning' : 'gray')
                                    ->live(onBlur: true)
                                    ->placeholder('Boş bırakırsan kayıt sırasında otomatik üretilir')
                                    ->helperText('İdeal: 50-60 karakter. Anahtar kelime başta olmalı.')
                                    ->default(null)
                                    ->columnSpanFull(),

                                Textarea::make('meta_description')
                                    ->label('Meta Açıklama')
                                    ->maxLength(160)
                                    ->rows(3)
                                    ->hint(fn (?string $state): string => ($state ? mb_strlen($state) : 0) . '/160 karakter')
                                    ->hintColor(fn (?string $state): string => ($state && mb_strlen($state) > 150) ? 'warning' : 'gray')
                                    ->live(onBlur: true)
                                    ->placeholder('Boş bırakırsan kayıt sırasında otomatik üretilir')
                                    ->helperText('İdeal: 120-155 karakter. Özellik ve CTA (Tıklama çağrısı) içermeli.')
                                    ->default(null)
                                    ->columnSpanFull(),

                                TextInput::make('canonical_url')
                                    ->label('Canonical URL')
                                    ->placeholder('Varsayılan: /urun/{slug}')
                                    ->helperText('Farklı bir URL\'de canonical göstermek istiyorsanız doldurun.')
                                    ->url()
                                    ->columnSpanFull(),

                                FileUpload::make('og_image')
                                    ->label('Paylaşım Görseli (OG Image)')
                                    ->image()
                                    ->disk('public')
                                    ->directory('products')
                                    ->visibility('public')
                                    ->maxSize(20480)
                                    ->acceptedFileTypes([
                                        'image/jpeg',
                                        'image/pjpeg',
                                        'image/png',
                                        'image/webp',
                                        'image/gif',
                                        'image/avif',
                                    ])
                                    ->saveUploadedFileUsing(function (TemporaryUploadedFile $file): string {
                                        $extension = $file->getClientOriginalExtension() ?: 'jpg';
                                        $filename = (string) Str::ulid() . '.' . $extension;
                                        $targetPath = 'products/' . $filename;

                                        // Dosya içeriğini oku ve doğrudan storage'a yaz
                                        $contents = $file->get();
                                        Storage::disk('public')->put($targetPath, $contents, 'public');

                                        // Temp dosyayı temizle
                                        try {
                                            $file->delete();
                                        } catch (\Throwable) {}

                                        return $targetPath;
                                    })
                                    ->helperText('Sosyal medya paylaşımında (WhatsApp vb.) kullanılır. Boşsa ilk ürün görseli kullanılır.')
                                    ->columnSpanFull(),

                                Toggle::make('is_indexable')
                                    ->label('Arama motorlarında indekslensin')
                                    ->default(true)
                                    ->helperText('Kapatırsanız bu ürün Google\'da görünmez.'),
                            ])
                            ->columns(2),

                        Tab::make('Yapay Zeka (AIO)')
                            ->icon('heroicon-o-cpu-chip')
                            ->schema([
                                \Filament\Schemas\Components\Actions::make([
                                    \Filament\Actions\Action::make('generate_ai_aio')
                                        ->label('✨ Yapay Zeka ile Otomatik Doldur')
                                        ->color('primary')
                                        ->size('lg')
                                        ->action(function (\Filament\Schemas\Components\Utilities\Set $set, \Filament\Schemas\Components\Utilities\Get $get) {
                                            $name = $get('name');
                                            if (empty($name)) {
                                                \Filament\Notifications\Notification::make()
                                                    ->title('Ürün adı gerekli')
                                                    ->warning()
                                                    ->send();
                                                return;
                                            }

                                            $result = app(\App\Services\AiContentService::class)->generateProductAio([
                                                'name'              => $name,
                                                'brand'             => $get('brand'),
                                                'gender'            => $get('gender'),
                                                'age_group'         => $get('age_group'),
                                                'short_description' => $get('short_description'),
                                                'description'       => $get('description'),
                                                'price'             => $get('price'),
                                            ]);

                                            if ($result['success']) {
                                                $set('aio_summary', $result['aio_summary']);
                                                $set('aio_target_keywords', $result['aio_target_keywords'] ?? []);
                                                $set('faq_schema', $result['faq_schema'] ?? []);

                                                \Filament\Notifications\Notification::make()
                                                    ->title("AIO Alanları Dolduruldu ({$result['provider']})")
                                                    ->body($result['notice'] ?? 'Yapay zeka ve e-ticaret motoru ile alanlar başarıyla üretildi.')
                                                    ->success()
                                                    ->send();
                                            } else {
                                                \Filament\Notifications\Notification::make()
                                                    ->title('Hata oluştu')
                                                    ->body('AIO alanları oluşturulurken bir sorun meydana geldi.')
                                                    ->danger()
                                                    ->send();
                                            }
                                        }),
                                ])->columnSpanFull(),
                                Textarea::make('aio_summary')
                                    ->label('AI Özeti (TL;DR)')
                                    ->rows(3)
                                    ->helperText('Yapay zeka botlarının (Google SGE vb.) bu ürünü doğrudan özetleyebilmesi için hap bilgi.')
                                    ->columnSpanFull(),
                                \Filament\Forms\Components\TagsInput::make('aio_target_keywords')
                                    ->label('Hedef AI Soruları / Promptları')
                                    ->placeholder('Örn: işıklı erkek çocuk paten')
                                    ->helperText('Yapay zekanın bu sayfayı hangi sorgularda referans göstermesini istiyorsanız yazın.')
                                    ->columnSpanFull(),
                                Repeater::make('faq_schema')
                                    ->label('Sık Sorulan Sorular (FAQ Schema)')
                                    ->schema([
                                        TextInput::make('question')
                                            ->label('Soru')
                                            ->required(),
                                        Textarea::make('answer')
                                            ->label('Cevap')
                                            ->required()
                                            ->rows(3),
                                    ])
                                    ->columns(1)
                                    ->collapsible()
                                    ->defaultItems(0)
                                    ->addActionLabel('Soru Ekle')
                                    ->helperText('Google arama sonuçlarında (FAQ snippet) ve AI motorlarında çıkması için ürüne özel soru-cevap ekleyin.')
                                    ->columnSpanFull(),
                            ]),

                        Tab::make('Varyantlar')
                            ->icon('heroicon-o-squares-2x2')
                            ->schema([
                                \Filament\Schemas\Components\Actions::make([
                                    \Filament\Actions\Action::make('generate_series')
                                        ->label('📦 Seri Oluştur')
                                        ->icon('heroicon-o-squares-plus')
                                        ->color('success')
                                        ->size('lg')
                                        ->form(function (\Filament\Schemas\Components\Utilities\Get $get) {
                                            $requiresSize = (bool) $get('requires_size');
                                            $fields = [
                                                Select::make('series_color')->native(false)
                                                    ->label('Renk')
                                                    ->options(ProductVariant::COLOR_OPTIONS)
                                                    ->multiple()
                                                    ->searchable()
                                                    ->native(false)
                                                    ->required()
                                                    ->helperText('Birden fazla renk seçebilirsiniz'),
                                            ];

                                            if ($requiresSize) {
                                                $fields[] = Select::make('series_start')->native(false)
                                                    ->label('Başlangıç Numara')
                                                    ->options(
                                                        collect(range(26, 44))->mapWithKeys(fn ($s) => [(string) $s => (string) $s])->toArray()
                                                    )
                                                    ->default('26')
                                                    ->required();
                                                $fields[] = Select::make('series_end')->native(false)
                                                    ->label('Bitiş Numara')
                                                    ->options(
                                                        collect(range(26, 44))->mapWithKeys(fn ($s) => [(string) $s => (string) $s])->toArray()
                                                    )
                                                    ->default('34')
                                                    ->required();
                                            }

                                            $fields[] = Select::make('series_wheel')->native(false)
                                                ->label('Teker Tipi')
                                                ->options([
                                                    'single' => 'Tek Teker',
                                                    'double' => 'Çift Teker',
                                                    'quad' => 'Dört Teker',
                                                    'led' => 'LED Tekerlekli',
                                                ]);
                                            $fields[] = TextInput::make('series_price')
                                                ->label('Fiyat (₺)')
                                                ->numeric()
                                                ->required()
                                                ->prefix('₺')
                                                ->default(0);
                                            $fields[] = TextInput::make('series_discount')
                                                ->label('İndirimli Fiyat (₺)')
                                                ->numeric()
                                                ->prefix('₺')
                                                ->default(null);
                                            $fields[] = TextInput::make('series_cost')
                                                ->label('Maliyet / COGS (₺)')
                                                ->numeric()
                                                ->prefix('₺')
                                                ->default(null);
                                            $fields[] = TextInput::make('series_koli')
                                                ->label($requiresSize ? 'Koli Adedi' : 'Stok Adedi')
                                                ->numeric()
                                                ->default(1)
                                                ->required()
                                                ->helperText($requiresSize ? 'Her numara için stok = koli adedi. Örn: 2 koli = her numaradan 2 adet.' : 'Bu varyant için stok adedi.')
                                                ->minValue(1);
                                            $fields[] = TextInput::make('series_sku')
                                                ->label('Ana SKU (Opsiyonel)')
                                                ->helperText($requiresSize ? 'Girerseniz varyantlar "SKU-Numara" şeklinde üretilir.' : 'Girerseniz bu SKU kullanılır.');

                                            return $fields;
                                        })
                                        ->modalHeading('📦 Varyant Serisi Oluştur')
                                        ->modalDescription(fn (\Filament\Schemas\Components\Utilities\Get $get) => $get('requires_size')
                                            ? 'Seçtiğiniz numara aralığında tüm varyantları otomatik oluşturur. SKU otomatik üretilir.'
                                            : 'Seçtiğiniz renk ve özelliklerde varyant oluşturur (beden/numara olmadan).')
                                        ->modalSubmitActionLabel('Seriyi Oluştur')
                                        ->action(function (array $data, Set $set, \Filament\Schemas\Components\Utilities\Get $get) {
                                            $existing = $get('variants') ?? [];
                                            $requiresSize = (bool) $get('requires_size');
                                            $slug = \Illuminate\Support\Str::slug(\App\Services\SchemaService::turkishToAscii($get('name') ?: 'URUN'));

                                            // Çoklu renk desteği
                                            $colors = $data['series_color'] ?? [];
                                            if (is_string($colors)) {
                                                $colors = [$colors];
                                            }
                                            $colorCode = collect($colors)
                                                ->map(fn ($c) => mb_strtoupper(mb_substr($c, 0, 2)))
                                                ->implode('-') ?: 'XX';

                                            $newVariants = [];

                                            if ($requiresSize) {
                                                // Beden gerektiren ürünler: numara serisi oluştur
                                                $start = (int) $data['series_start'];
                                                $end = (int) $data['series_end'];

                                                if ($start > $end) {
                                                    [$start, $end] = [$end, $start];
                                                }

                                                for ($size = $start; $size <= $end; $size++) {
                                                    if (!empty($data['series_sku'])) {
                                                        $sku = $data['series_sku'] . '-' . $size;
                                                    } else {
                                                        $sku = strtoupper($slug) . '-' . $colorCode . '-' . $size;
                                                    }

                                                    $newVariants[] = [
                                                        'color'          => $colors,
                                                        'size'           => (string) $size,
                                                        'wheel_type'     => $data['series_wheel'] ?? null,
                                                        'price'          => $data['series_price'],
                                                        'discount_price' => $data['series_discount'] ?: null,
                                                        'cost_price'     => !empty($data['series_cost']) ? (float) $data['series_cost'] : null,
                                                        'stock'          => (int) ($data['series_koli'] ?? 1),
                                                        'sku'            => $sku,
                                                    ];
                                                }
                                            } else {
                                                // Bedensiz ürünler: tek varyant oluştur (size = null)
                                                $sku = !empty($data['series_sku'])
                                                    ? $data['series_sku']
                                                    : strtoupper($slug) . '-' . $colorCode;

                                                $newVariants[] = [
                                                    'color'          => $colors,
                                                    'size'           => null,
                                                    'wheel_type'     => $data['series_wheel'] ?? null,
                                                    'price'          => $data['series_price'],
                                                    'discount_price' => $data['series_discount'] ?: null,
                                                    'cost_price'     => !empty($data['series_cost']) ? (float) $data['series_cost'] : null,
                                                    'stock'          => (int) ($data['series_koli'] ?? 1),
                                                    'sku'            => $sku,
                                                ];
                                            }

                                            $set('variants', array_merge($existing, $newVariants));
                                        }),
                                    \Filament\Actions\Action::make('add_koli')
                                        ->label('📦 +Koli Ekle')
                                        ->icon('heroicon-o-plus-circle')
                                        ->color('info')
                                        ->size('lg')
                                        ->form([
                                            TextInput::make('koli_amount')
                                                ->label('Eklenecek Koli (Adet)')
                                                ->numeric()
                                                ->default(1)
                                                ->minValue(1)
                                                ->required()
                                                ->helperText('Her varyantın stokuna bu kadar adet eklenecek.'),
                                        ])
                                        ->modalHeading('📦 Mevcut Varyantlara Stok Ekle')
                                        ->modalDescription('Tüm mevcut varyantların stokuna girdiğiniz adet kadar stok eklenir.')
                                        ->modalSubmitActionLabel('Stok Ekle')
                                        ->action(function (array $data, Set $set, \Filament\Schemas\Components\Utilities\Get $get) {
                                            $variants = $get('variants') ?? [];
                                            $amount = (int) ($data['koli_amount'] ?? 1);

                                            foreach ($variants as $key => $variant) {
                                                $variants[$key]['stock'] = ((int) ($variant['stock'] ?? 0)) + $amount;
                                            }

                                            $set('variants', $variants);

                                            \Filament\Notifications\Notification::make()
                                                ->title('Stok güncellendi')
                                                ->body(count($variants) . ' varyanta +' . $amount . ' adet eklendi. Kaydetmeyi unutmayın!')
                                                ->success()
                                                ->send();
                                        }),
                                    \Filament\Actions\Action::make('clear_all_variants')
                                        ->label('🗑️ Tüm Varyantları Sil')
                                        ->color('danger')
                                        ->size('lg')
                                        ->requiresConfirmation()
                                        ->modalHeading('Tüm Varyantları Sil')
                                        ->modalDescription('Eklenmiş olan tüm varyantlar silinecektir. Onaylıyor musunuz?')
                                        ->modalSubmitActionLabel('Evet, Tümünü Sil')
                                        ->action(function (Set $set) {
                                            $set('variants', []);
                                        }),
                                ])->columnSpanFull(),

                                Repeater::make('variants')
                                    ->relationship()
                                    ->label('')
                                    ->schema(function (\Filament\Schemas\Components\Utilities\Get $get) {
                                        $requiresSize = (bool) ($get('requires_size') ?? true);
                                        $fields = [
                                            Select::make('color')->native(false)
                                                ->label('Renk')
                                                ->options(ProductVariant::COLOR_OPTIONS)
                                                ->multiple()
                                                ->searchable()
                                                ->native(false)
                                                ->required()
                                                ->helperText('Birden fazla renk seçebilirsiniz'),
                                        ];

                                        if ($requiresSize) {
                                            $fields[] = Select::make('size')->native(false)
                                                ->label('Numara')
                                                ->options(
                                                    collect(range(26, 44))->mapWithKeys(fn ($size) => [(string) $size => (string) $size])->toArray()
                                                )
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->afterStateUpdated(function (\Filament\Schemas\Components\Utilities\Set $set, \Filament\Schemas\Components\Utilities\Get $get, $state) {
                                                    $sku = $get('sku');
                                                    if ($sku && $state) {
                                                        if (preg_match('/-(\d+)$/', $sku)) {
                                                            $set('sku', preg_replace('/-\d+$/', '-' . $state, $sku));
                                                        } else {
                                                            $set('sku', $sku . '-' . $state);
                                                        }
                                                    }
                                                });
                                        }

                                        $fields[] = Select::make('wheel_type')->native(false)
                                            ->label('Teker Tipi')
                                            ->options([
                                                'single' => 'Tek Teker',
                                                'double' => 'Çift Teker',
                                                'quad' => 'Dört Teker',
                                                'led' => 'LED Tekerlekli',
                                            ])
                                            ->searchable();
                                        $fields[] = TextInput::make('price')
                                            ->label('Fiyat')
                                            ->numeric()
                                            ->required()
                                            ->prefix('₺')
                                            ->minValue(0)
                                            ->step(0.01);
                                        $fields[] = TextInput::make('discount_price')
                                            ->label('İndirimli Fiyat')
                                            ->numeric()
                                            ->prefix('₺')
                                            ->minValue(0)
                                            ->step(0.01)
                                            ->default(null);
                                        $fields[] = TextInput::make('cost_price')
                                            ->label('Maliyet (COGS)')
                                            ->numeric()
                                            ->prefix('₺')
                                            ->minValue(0)
                                            ->step(0.01)
                                            ->default(null);
                                        $fields[] = TextInput::make('stock')
                                            ->label('Stok')
                                            ->numeric()
                                            ->required()
                                            ->default(0)
                                            ->minValue(0);
                                        $fields[] = TextInput::make('sku')
                                            ->label('SKU')
                                            ->live(onBlur: true)
                                            ->afterStateUpdated(function (\Filament\Schemas\Components\Utilities\Set $set, \Filament\Schemas\Components\Utilities\Get $get, ?string $state) {
                                                $size = $get('size');
                                                if ($state && $size) {
                                                    if (!preg_match('/-(\d+)$/', $state)) {
                                                        $set('sku', $state . '-' . $size);
                                                    }
                                                }
                                            })
                                            ->helperText('Manuel girebilirsiniz.');

                                        return $fields;
                                    })
                                    ->columns(4)
                                    ->defaultItems(0)
                                    ->addActionLabel('Tek Varyant Ekle')
                                    ->cloneable()
                                    ->reorderable(false)
                                    ->collapsible()
                                    ->itemLabel(fn (array $state): ?string => 
                                        (is_array($state['color'] ?? null) ? implode(' / ', $state['color']) : ($state['color'] ?? '')) . 
                                        (($state['size'] ?? null) ? ' - ' . $state['size'] : '') . 
                                        ' | ' . number_format((float) ($state['price'] ?? 0), 0) . ' ₺' .
                                        ' (Stok: ' . ($state['stock'] ?? 0) . ')' .
                                        (($state['sku'] ?? null) ? ' [' . $state['sku'] . ']' : '')
                                    )
                                    ->columnSpanFull(),
                            ]),


                    ])
                    ->columnSpanFull()
                    ->persistTabInQueryString(),
            ]);
    }
}


