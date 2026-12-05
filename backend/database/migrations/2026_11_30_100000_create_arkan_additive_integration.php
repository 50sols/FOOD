<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arkan_sync_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('environment', 20);
            $table->string('domain', 25);
            $table->string('mode', 12);
            $table->string('status', 20)->default('running');
            $table->string('source_identity', 128);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->json('summary')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamps();
            $table->index(['domain', 'created_at'], 'arkan_sync_runs_domain_idx');
        });

        Schema::create('arkan_import_links', function (Blueprint $table): void {
            $table->id();
            $table->string('source_system', 64);
            $table->string('source_table', 80);
            $table->string('source_key', 190);
            $table->string('target_table', 80);
            $table->string('scope_key', 40)->default('global');
            $table->unsignedBigInteger('target_id');
            $table->timestamps();
            $table->unique(
                ['source_system', 'source_table', 'source_key', 'target_table', 'scope_key'],
                'arkan_import_links_identity_uq',
            );
            $table->index(['target_table', 'target_id'], 'arkan_import_links_target_idx');
        });

        Schema::create('arkan_import_conflicts', function (Blueprint $table): void {
            $table->id();
            $table->string('source_table', 80);
            $table->string('source_key', 190);
            $table->string('reason', 100);
            $table->string('scope_key', 40)->default('global');
            $table->timestamps();
            $table->unique(
                ['source_table', 'source_key', 'reason', 'scope_key'],
                'arkan_import_conflicts_identity_uq',
            );
        });

        Schema::create('arkan_sales_representatives', function (Blueprint $table): void {
            $table->id();
            $table->string('source_system', 64)->default('foodex_sqlserver');
            $table->string('source_key', 190);
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_active_at_import')->default(true);
            $table->timestamps();
            $table->unique(['source_system', 'source_key'], 'arkan_sales_reps_source_uq');
        });

        Schema::create('arkan_rep_assignment_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('b2b_customer_id');
            $table->unsignedBigInteger('representative_id')->nullable();
            $table->string('source_customer_key', 190);
            $table->unsignedBigInteger('sequence');
            $table->string('reason', 40)->default('source_observed');
            $table->timestamp('observed_at');
            $table->timestamps();
            $table->unique(['source_customer_key', 'sequence'], 'arkan_rep_assignments_version_uq');
            $table->index(['b2b_customer_id', 'id'], 'arkan_rep_assignments_latest_idx');
        });

        Schema::create('arkan_price_observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('source_item_key', 190);
            $table->unsignedTinyInteger('package_number');
            $table->unsignedTinyInteger('tier_number');
            $table->decimal('source_price', 14, 3);
            $table->unsignedInteger('sequence');
            $table->timestamp('observed_at');
            $table->timestamps();
            $table->unique(['source_item_key', 'package_number', 'tier_number', 'sequence'],
                'arkan_price_observations_source_version_uq');
            $table->index(['product_id', 'id'], 'arkan_price_observations_latest_idx');
        });

        Schema::create('arkan_stock_observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('source_item_key', 190);
            $table->string('source_warehouse_key', 190);
            $table->decimal('source_quantity', 14, 3);
            $table->unsignedInteger('sequence');
            $table->timestamp('observed_at');
            $table->timestamps();
            $table->unique(['source_item_key', 'source_warehouse_key', 'sequence'],
                'arkan_stock_observations_source_version_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arkan_stock_observations');
        Schema::dropIfExists('arkan_price_observations');
        Schema::dropIfExists('arkan_rep_assignment_events');
        Schema::dropIfExists('arkan_sales_representatives');
        Schema::dropIfExists('arkan_import_conflicts');
        Schema::dropIfExists('arkan_import_links');
        Schema::dropIfExists('arkan_sync_runs');
    }
};
