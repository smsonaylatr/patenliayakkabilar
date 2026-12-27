<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductVisualDescriptionSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_tanitim_strips_text_keeps_only_images_with_seo_alt_and_preserves_json_ld_seo(): void
    {
        $mixedHtml = '<h2>Panter Labubu Işıklı Patenli Ayakkabı</h2>'
            . '<p><strong>Panter Labubu Işıklı Patenli Ayakkabı</strong>, Kız Çocuk kullanıcılar için özel olarak tasarlanmış modeldir.</p>'
            . '<h3>2\'si 1 Arada Tasarım: Hem Patenli Ayakkabı Hem Günlük Spor Ayakkabı</h3>'
            . '<ul><li>LED Işıklı Teker</li></ul>'
            . '<p><img src="/storage/product-descriptions/sevimli-stil.webp" data-id="product-descriptions/sevimli-stil.webp"></p>';

        $product = Product::create([
            'name' => 'Panter Labubu Işıklı Patenli Ayakkabı',
            'slug' => 'panter-labubu-isikli-patenli-ayakkabi',
            'brand' => 'PANTER',
            'gender' => 'kiz_cocuk',
            'age_group' => 'cocuk',
            'price' => 1999.00,
            'stock' => 12,
            'status' => true,
            'description' => $mixedHtml,
        ]);

        ProductVariant::create([
            'product_id' => $product->id,
            'color' => ['Pembe'],
            'size' => '32',
            'price' => 1999.00,
            'stock' => 12,
        ]);

        ProductImage::create([
            'product_id' => $product->id,
            'image_path' => 'products/panter-labubu.webp',
            'sort_order' => 0,
        ]);

        // 1. Veritabanında description içindeki tüm yazılar kaldırılmış, sadece görsel kalmış olmalı
        $product->refresh();
        $this->assertNotNull($product->description);
        $this->assertStringNotContainsString('<h2>', $product->description);
        $this->assertStringNotContainsString('<h3>', $product->description);
        $this->assertStringNotContainsString('2\'si 1 Arada Tasarım', $product->description);
        $this->assertStringContainsString('sevimli-stil.webp', $product->description);
        $this->assertStringContainsString('data-id="product-descriptions/sevimli-stil.webp"', $product->description);
        $this->assertStringContainsString('alt="Panter Labubu Işıklı Patenli Ayakkabı - Ürün Tanıtım Görseli"', $product->description);
        $this->assertStringContainsString('loading="lazy"', $product->description);

        // 2. Ürün detay sayfasında "Ürün Tanıtımı" görseli görünmeli ancak tanıtım yazıları görünmemeli;
        //    aynı zamanda JSON-LD Schema ve AI context içinde zengin SEO metni yer almalı
        $response = $this->get('/urun/' . $product->slug);
        $response->assertStatus(200);
        $html = $response->getContent();

        $this->assertStringContainsString('Ürün Tanıtımı', $html);
        $this->assertStringContainsString('sevimli-stil.webp', $html);
        $this->assertStringNotContainsString('2\'si 1 Arada Tasarım: Hem Patenli Ayakkabı Hem Günlük Spor Ayakkabı', $html);

        // JSON-LD Product Schema içinde zengin SEO metni bulunmalı
        $this->assertStringContainsString('1 numara büyük tercih edilmesi önerilir', $html);
        $this->assertStringContainsString('gizlenebilir tekerlek mekanizması', $html);

        // 3. Admin düzenleme sayfası RichEditor ile sorunsuz açılmalı
        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin-visual@patenliayakkabilar.com',
            'password' => bcrypt('secret123'),
            'role' => 'admin',
        ]);

        $adminResponse = $this->actingAs($admin, 'admin')
            ->get("/admin/products/{$product->id}/edit");
        $adminResponse->assertStatus(200);
    }

    public function test_strip_text_from_all_descriptions_cleans_legacy_db_rows(): void
    {
        $withImg = Product::create([
            'name' => 'Kelebek Işıklı Patenli Ayakkabı',
            'slug' => 'kelebek-isikli-patenli-ayakkabi',
            'price' => 1799.00,
            'stock' => 5,
            'status' => true,
        ]);

        $withoutImg = Product::create([
            'name' => 'Yıldız Işıklı Patenli Ayakkabı',
            'slug' => 'yildiz-isikli-patenli-ayakkabi',
            'price' => 1799.00,
            'stock' => 5,
            'status' => true,
        ]);

        // Eski veritabanı kayıtlarını simüle etmek için doğrudan DB update yap
        DB::table('products')->where('id', $withImg->id)->update([
            'description' => '<h2>Eski Başlık</h2><p>Uzun SEO yazısı</p><figure><img src="/storage/banner1.jpg"><figcaption>Alt yazı</figcaption></figure>',
        ]);
        DB::table('products')->where('id', $withoutImg->id)->update([
            'description' => '<h2>Sadece Yazı</h2><p>Görselsiz eski otomatik metin</p>',
        ]);

        $cleaned = Product::stripTextFromAllDescriptions();
        $this->assertEquals(2, $cleaned);

        $withImg->refresh();
        $withoutImg->refresh();

        $this->assertStringContainsString('/storage/banner1.jpg', (string) $withImg->description);
        $this->assertStringNotContainsString('Uzun SEO yazısı', (string) $withImg->description);
        $this->assertStringNotContainsString('Alt yazı', (string) $withImg->description);
        $this->assertNull($withoutImg->description);
    }
}
