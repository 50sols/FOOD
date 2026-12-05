<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arkan_sync_schedules', function (Blueprint $table): void {
            $table->id();
            $table->string('environment', 20);
            $table->string('domain', 25);
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('catalog_id')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->string('mode', 12)->default('preview');
            $table->unsignedInteger('interval_minutes')->default(60);
            $table->timestamp('first_run_at')->nullable();
            $table->boolean('enabled')->default(false);
            $table->timestamp('next_due_at')->nullable();
            $table->timestamp('last_queued_at')->nullable();
            $table->timestamp('last_finished_at')->nullable();
            $table->string('last_status', 20)->default('configured');
            $table->string('last_error_code', 50)->nullable();
            $table->uuid('dispatch_token')->nullable();
            $table->uuid('last_run_id')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['environment', 'domain', 'store_id'], 'arkan_sync_schedule_scope_uq');
            $table->index(['enabled', 'next_due_at'], 'arkan_sync_schedule_due_idx');
        });

        Schema::table('arkan_sync_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('schedule_id')->nullable();
            $table->index(['environment', 'status', 'created_at'], 'arkan_sync_runs_report_idx');
            $table->index(['schedule_id', 'created_at'], 'arkan_sync_runs_schedule_idx');
        });
    }

    public function down(): void
    {
        Schema::table('arkan_sync_runs', function (Blueprint $table): void {
            $table->dropIndex('arkan_sync_runs_report_idx');
            $table->dropIndex('arkan_sync_runs_schedule_idx');
            $table->dropColumn(['store_id', 'schedule_id']);
        });
        Schema::dropIfExists('arkan_sync_schedules');
    }
};
