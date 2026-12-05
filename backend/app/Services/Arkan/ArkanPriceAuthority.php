<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ArkanPriceAuthority
{
    public function __construct(private readonly ArkanIntegrationSettings $settings) {}

    public function isAuthoritative(int $productId): bool
    {
        $state = $this->settings->snapshot();
        if (! config('arkan.allow_runtime_authority', false)
            || ! $state['enabled'] || ! $state['products_enabled']
            || ! $state['price_authority_enabled'] || ! Schema::hasTable('arkan_import_links')) {
            return false;
        }

        return DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->where('target_id', $productId)->exists();
    }

    /**
     * Overlay current selected Arkan prices without mutating FOODEX price rules.
     * A normal OFF toggle returns all original results unmodified.
     *
     * @param  array<string,array<string,mixed>>  $resolved
     * @param  list<array{store_id:int,product_id:int}>  $targets
     * @return array<string,array<string,mixed>>
     */
    public function apply(array $resolved, array $targets, ?int $priceTierId): array
    {
        $state = $this->settings->snapshot();
        if (! config('arkan.allow_runtime_authority', false)
            || ! $state['enabled'] || ! $state['products_enabled']
            || ! $state['price_authority_enabled'] || $targets === []) {
            return $resolved;
        }

        $ids = array_values(array_unique(array_column($targets, 'product_id')));
        $links = DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->whereIn('target_id', $ids)
            ->get(['target_id', 'source_key']);
        $sourceKeysByProduct = [];
        foreach ($links as $link) {
            $productId = (int) $link->target_id;
            if (isset($sourceKeysByProduct[$productId])
                && $sourceKeysByProduct[$productId] !== (string) $link->source_key) {
                throw new HttpException(409, 'Arkan product has conflicting source identities.');
            }
            $sourceKeysByProduct[$productId] = (string) $link->source_key;
        }
        if ($sourceKeysByProduct === []) {
            return $resolved;
        }
        if (app(ArkanSourceIdentityGuard::class)->conflictingProductIds($sourceKeysByProduct) !== []) {
            throw new HttpException(409, 'Arkan product source mapping conflicts with import provenance.');
        }

        $tier = 5;
        if ($priceTierId !== null) {
            $sourceTiers = Schema::hasTable('legacy_import_mappings')
                ? DB::table('legacy_import_mappings')
                    ->where('source_system', 'foodex_sqlserver')
                    ->where('source_table', 'wh_PriceTypes')
                    ->where('target_table', 'b2b_price_tiers')
                    ->where('target_id', $priceTierId)
                    ->distinct()->limit(2)->pluck('source_key')
                : collect();
            $sourceTier = $sourceTiers->count() === 1 ? (string) $sourceTiers->first() : null;
            if ($sourceTier === null || ! ctype_digit($sourceTier)
                || (int) $sourceTier < 1 || (int) $sourceTier > 5) {
                // Never silently bill an assigned B2B tier using Arkan tier 5.
                // Unlinked/native products have already returned unchanged above.
                throw new HttpException(409, 'Arkan price tier mapping is not approved for this B2B account.');
            }
            $tier = (int) $sourceTier;
        }

        $observations = DB::table('arkan_price_observations')
            ->whereIn('product_id', array_keys($sourceKeysByProduct))
            ->where('package_number', 1)
            ->where('tier_number', $tier)
            ->orderByDesc('id')
            ->get(['product_id', 'source_item_key', 'source_price']);

        $currentPrices = [];
        foreach ($observations as $observation) {
            $productId = (int) $observation->product_id;
            if ((string) ($sourceKeysByProduct[$productId] ?? '') !== (string) $observation->source_item_key) {
                continue;
            }
            $currentPrices[$productId] ??= (float) $observation->source_price;
        }

        foreach ($targets as $target) {
            $productId = (int) $target['product_id'];
            $storeId = (int) $target['store_id'];
            $allowed = DB::table('products')
                ->join('catalogs', 'catalogs.id', '=', 'products.catalog_id')
                ->where('products.id', $productId)
                ->where('catalogs.store_id', $storeId)
                ->whereRaw('LOWER(catalogs.channel) = ?', ['b2b'])
                ->where('catalogs.is_active', true)
                ->where('catalogs.is_migration_quarantine', false)
                ->exists();

            if (! $allowed) {
                continue;
            }
            if (isset($sourceKeysByProduct[$productId]) && ! isset($currentPrices[$productId])) {
                // A linked product with no observation for the approved source
                // and customer tier cannot silently fall back to native pricing.
                throw new HttpException(409, 'Arkan price observation is missing for the approved source and tier.');
            }
            if (! isset($currentPrices[$productId])) {
                continue;
            }

            $key = $storeId.':'.$productId;
            $native = $resolved[$key] ?? [
                'minimum_quantity' => 1.0,
                'ordering_increment' => 1.0,
                'pack_size' => 1.0,
                'case_size' => null,
                'pack_label' => null,
                'retail_reference_price' => null,
            ];
            $resolved[$key] = ['price' => $currentPrices[$productId], ...$native];
            // Native payload may already contain price: the Arkan authority MUST win.
            $resolved[$key]['price'] = $currentPrices[$productId];
        }

        return $resolved;
    }
}
