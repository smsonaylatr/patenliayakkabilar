<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Setting;
use Illuminate\Console\Command;

class UpdateShoeProductsSeoCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'products:update-shoe-seo {--only-missing : Sadece Patenli Ayakkabı kelimesi eksik olanları güncelle}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tüm ayakkabı modellerinin kısa açıklama ve SEO (meta title, meta description, AIO) alanlarını günceller; Tanıtım alanında yalnızca görselleri bırakır.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Ürün başlık/slug temizliği, Tanıtım görsel sadeleştirmesi ve arka plan SEO güncellemesi başlatılıyor...');

        $force = !$this->option('only-missing');
        $updatedCount = Product::cleanAllSlugsAndTitles($force);
        $strippedCount = Product::stripTextFromAllDescriptions();

        try {
            Setting::updateOrCreate(
                ['key' => 'shoe_remove_spor_and_seo_v2_applied'],
                ['value' => '1']
            );
            Setting::updateOrCreate(
                ['key' => 'shoe_visual_only_description_v1_applied'],
                ['value' => '1']
            );
        } catch (\Throwable) {
        }

        $this->info("Tamamlandı: {$updatedCount} ürünün SEO verisi güncellendi, {$strippedCount} ürünün Tanıtım alanındaki yazılar temizlendi.");

        return self::SUCCESS;
    }
}
