<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ArkanManagedProductGuard
{
    public function __construct(
        private readonly ArkanPriceAuthority $priceAuthority,
        private readonly ArkanIntegrationSettings $settings,
    ) {}

    public function assertPriceEditable(int $productId): void
    {
        if ($this->priceAuthority->isAuthoritative($productId)) {
            throw ValidationException::withMessages([
                'price' => ['Arkan controls pricing for this linked product. Disable Arkan pricing to restore native FOODEX edits.'],
            ]);
        }
    }

    public function assertQuantityEditable(int $productId): void
    {
        $state = $this->settings->snapshot();
        if (! config('arkan.allow_runtime_authority', false)
            || ! $state['enabled'] || ! $state['products_enabled'] || ! $state['stock_authority_enabled']) {
            return;
        }

        $linked = DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->where('target_id', $productId)->exists();

        if ($linked && DB::table('arkan_stock_observations')
            ->where('product_id', $productId)->exists()) {
            throw ValidationException::withMessages([
                'quantity' => ['Arkan controls stock for this linked product. Disable Arkan stock authority to restore native FOODEX edits.'],
            ]);
        }
    }
}
