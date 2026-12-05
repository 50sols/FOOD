<?php

namespace App\Services;

use App\Services\Arkan\ArkanStockAuthority;
use Illuminate\Support\Facades\DB;

final class ProductAvailabilityService
{
    public function __construct(private readonly WholesalePrincipal $principal) {}

    public const AVAILABLE = 'AVAILABLE';

    public const OUT_OF_STOCK = 'OUT_OF_STOCK';

    /** @return array{available_quantity:float|null,is_available:bool,availability_state:string} */
    public function forStoreProduct(int $storeId, int $productId): array
    {
        $query = DB::table('inventories')
            ->join('warehouses', 'warehouses.id', '=', 'inventories.warehouse_id')
            ->where('warehouses.store_id', $storeId)
            ->where('warehouses.is_active', true)
            ->where('inventories.product_id', $productId);

        $isWholesale = DB::table('stores')
            ->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
            ->where('stores.id', $storeId)
            ->where('store_types.code', 'B2B')
            ->exists();

        if ($isWholesale) {
            $query->where('warehouses.id', $this->principal->warehouseId());
        }

        $rows = $query->get(['inventories.quantity', 'inventories.reserved_quantity']);

        $available = $rows->isEmpty()
            ? ($isWholesale ? 0.0 : null)
            : round((float) $rows->sum(
                static fn (object $row): float => max(
                    0.0,
                    (float) $row->quantity - (float) $row->reserved_quantity,
                ),
            ), 3);
        if ($isWholesale && $available !== null && $rows->isNotEmpty()) {
            $stock = app(ArkanStockAuthority::class)->availableForWarehouse(
                $productId,
                $this->principal->warehouseId(),
                $available,
                (float) $rows->sum(static fn (object $row): float => (float) $row->reserved_quantity),
            );
            if ($stock !== null) {
                $available = round(min($available, $stock), 3);
            }
        }

        $isAvailable = $available === null || $available > 0;

        return [
            'available_quantity' => $available,
            'is_available' => $isAvailable,
            'availability_state' => $isAvailable ? self::AVAILABLE : self::OUT_OF_STOCK,
        ];
    }
}
