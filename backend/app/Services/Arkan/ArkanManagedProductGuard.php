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
                'price' => [__('arkan_integration.managed_price_edit_blocked')],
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

        // An empty/unavailable source snapshot is *not* permission to modify
        // native FOODEX stock while Arkan authority is enabled.
        if ($linked) {
            throw ValidationException::withMessages([
                'quantity' => [__('arkan_integration.managed_quantity_edit_blocked')],
            ]);
        }
    }
}
