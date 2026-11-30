<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table): void {
            // Empty value is a stable identity for pre-existing base-unit carts.
            // Nullable selling_unit_code cannot safely participate in a SQL UNIQUE index.
            $table->string('selling_unit_key', 80)->default('');
        });

        DB::table('cart_items')->whereNotNull('selling_unit_code')->update([
            'selling_unit_key' => DB::raw('UPPER(TRIM(selling_unit_code))'),
        ]);

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->dropUnique('cart_items_cart_id_product_id_unique');
            $table->unique(['cart_id', 'product_id', 'selling_unit_key'], 'cart_items_product_unit_unique');
        });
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

        Schema::table('cart_items', function (Blueprint $table): void {
            $table->dropUnique('cart_items_product_unit_unique');
            $table->dropColumn('selling_unit_key');
            $table->unique(['cart_id', 'product_id']);
        });
    }
};
