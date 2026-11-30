<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Treat new Arkan links and pre-existing import mappings as one provenance
 * graph. Do not repair disagreements automatically or mutate legacy rows.
 */
final class ArkanSourceIdentityGuard
{
    public function conflicts(string $sourceTable, string $sourceKey, string $targetTable, int $targetId): bool
    {
        foreach (['arkan_import_links', 'legacy_import_mappings'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $links = DB::table($table)
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', $sourceTable)
                ->where('target_table', $targetTable)
                ->where(function ($query) use ($sourceKey, $targetId): void {
                    $query->where('source_key', $sourceKey)->orWhere('target_id', $targetId);
                })
                ->get(['source_key', 'target_id']);
            foreach ($links as $link) {
                if ((string) $link->source_key !== $sourceKey || (int) $link->target_id !== $targetId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Batch-check both directions of product-source provenance for quote pricing.
     *
     * @param  array<int,string>  $keysByProductId
     * @return list<int>
     */
    public function conflictingProductIds(array $keysByProductId): array
    {
        if ($keysByProductId === []) {
            return [];
        }

        $productsByKey = [];
        foreach ($keysByProductId as $productId => $key) {
            if (isset($productsByKey[$key]) && $productsByKey[$key] !== (int) $productId) {
                return array_map('intval', array_keys($keysByProductId));
            }
            $productsByKey[$key] = (int) $productId;
        }

        $conflicts = [];
        foreach (['arkan_import_links', 'legacy_import_mappings'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $links = DB::table($table)
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', 'wh_Items')
                ->where('target_table', 'products')
                ->where(function ($query) use ($keysByProductId): void {
                    $query->whereIn('target_id', array_keys($keysByProductId))
                        ->orWhereIn('source_key', array_values($keysByProductId));
                })
                ->get(['source_key', 'target_id']);
            foreach ($links as $link) {
                $targetId = (int) $link->target_id;
                $key = (string) $link->source_key;
                if (isset($keysByProductId[$targetId]) && $keysByProductId[$targetId] !== $key) {
                    $conflicts[$targetId] = true;
                }
                if (isset($productsByKey[$key]) && $productsByKey[$key] !== $targetId) {
                    $conflicts[$productsByKey[$key]] = true;
                }
            }
        }

        return array_map('intval', array_keys($conflicts));
    }
}
