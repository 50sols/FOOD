<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL DDL is not transactionally rollbackable; support retry if an
        // interrupted install already added the column or either unique index.
        if (! Schema::hasColumn('cart_items', 'selling_unit_key')) {
            Schema::table('cart_items', function (Blueprint $table): void {
                // Empty key preserves a unique identity for legacy base-unit carts.
                $table->string('selling_unit_key', 80)->default('');
            });
        }

        DB::table('cart_items')->whereNotNull('selling_unit_code')->update([
            'selling_unit_key' => DB::raw('UPPER(TRIM(selling_unit_code))'),
        ]);

        $indexes = array_column(Schema::getIndexes('cart_items'), 'name');
        if (! in_array('cart_items_product_unit_unique', $indexes, true)) {
            // Create the replacement *before* removing the former index.
            // MySQL uses the (cart_id, product_id) prefix to support its
            // foreign-key indexes, otherwise DROP INDEX fails with SQLSTATE 1553.
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->unique(
                    ['cart_id', 'product_id', 'selling_unit_key'],
                    'cart_items_product_unit_unique',
                );
            });
        }

        $indexes = array_column(Schema::getIndexes('cart_items'), 'name');
        if (in_array('cart_items_cart_id_product_id_unique', $indexes, true)) {
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->dropUnique('cart_items_cart_id_product_id_unique');
            });
        }
    }

    public function down(): void
    {
        $duplicates = DB::table('cart_items')
            ->select('cart_id', 'product_id')
            ->groupBy('cart_id', 'product_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if ($duplicates) {
            throw new \RuntimeException(
                'Cannot downgrade cart uniqueness while mixed-unit cart lines exist.',
            );
        }

        $indexes = array_column(Schema::getIndexes('cart_items'), 'name');
        if (! in_array('cart_items_cart_id_product_id_unique', $indexes, true)) {
            // Keep supporting indexes in place throughout a MySQL downgrade.
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->unique(
                    ['cart_id', 'product_id'],
                    'cart_items_cart_id_product_id_unique',
                );
            });
        }

        $indexes = array_column(Schema::getIndexes('cart_items'), 'name');
        if (in_array('cart_items_product_unit_unique', $indexes, true)) {
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->dropUnique('cart_items_product_unit_unique');
            });
        }
        if (Schema::hasColumn('cart_items', 'selling_unit_key')) {
            Schema::table('cart_items', function (Blueprint $table): void {
                $table->dropColumn('selling_unit_key');
            });
        }
    }
};
