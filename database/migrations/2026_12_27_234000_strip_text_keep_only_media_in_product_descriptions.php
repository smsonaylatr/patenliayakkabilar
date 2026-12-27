<?php

use App\Models\Product;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('products')) {
            return;
        }

        Product::stripTextFromAllDescriptions();

        if (Schema::hasTable('settings')) {
            Setting::updateOrCreate(
                ['key' => 'shoe_visual_only_description_v1_applied'],
                ['value' => '1']
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Veri temizliği geri alınmaz
    }
};
