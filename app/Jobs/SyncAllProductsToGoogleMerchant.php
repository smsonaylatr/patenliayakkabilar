<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\GoogleMerchantService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncAllProductsToGoogleMerchant implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public function handle(GoogleMerchantService $merchantService): void
    {
        $products = Product::where('status', true)
            ->where('stock', '>', 0)
            ->whereNull('deleted_at')
            ->with(['images', 'variants', 'categories'])
            ->get();

        foreach ($products as $product) {
            usleep(150000);
            $merchantService->syncProduct($product);
        }
    }
}
