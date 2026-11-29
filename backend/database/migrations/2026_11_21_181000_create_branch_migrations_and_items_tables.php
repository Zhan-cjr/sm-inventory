<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('branch_migrations')) {
            Schema::create('branch_migrations', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('organization_id')->index();
                $table->uuid('branch_id')->index();
                $table->string('file_name');
                $table->string('file_path')->nullable();
                $table->string('status', 30)->default('DRAFT')->index(); // DRAFT, ANALYZING, READY_FOR_REVIEW, EXECUTING, COMPLETED, FAILED, CANCELLED
                $table->integer('total_rows')->default(0);
                $table->integer('matched_exact_count')->default(0);
                $table->integer('matched_similarity_count')->default(0);
                $table->integer('collision_count')->default(0);
                $table->integer('new_product_count')->default(0);
                $table->integer('processed_count')->default(0);
                $table->text('error_message')->nullable();
                $table->json('mapping_config')->nullable();
                $table->uuid('created_by')->nullable()->index();
                $table->timestamps();

                $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('branch_migration_items')) {
            Schema::create('branch_migration_items', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('branch_migration_id')->index();
                $table->integer('row_index')->default(0);
                
                // Raw data from Branch Excel
                $table->string('raw_barcode', 100)->nullable()->index();
                $table->string('raw_name');
                $table->decimal('raw_cost_price', 15, 2)->default(0);
                $table->decimal('raw_selling_price', 15, 2)->default(0);
                $table->decimal('raw_stock_qty', 12, 3)->default(0);
                $table->string('raw_uom', 50)->nullable();
                $table->string('raw_supplier')->nullable();
                $table->string('raw_category')->nullable();

                // Target mapped entity IDs
                $table->uuid('mapped_supplier_id')->nullable()->index();
                $table->uuid('mapped_category_id')->nullable()->index();

                // Match analysis
                $table->uuid('matched_product_id')->nullable()->index();
                $table->string('match_type', 30)->default('NEW_PRODUCT')->index(); // EXACT_BARCODE, EXACT_NAME, SIMILARITY, COLLISION, NEW_PRODUCT
                $table->decimal('match_score', 5, 2)->default(0);
                $table->string('suggested_action', 30)->default('CREATE_NEW'); // UPDATE_STOCK, MERGE_AS_ALIAS, CREATE_NEW, RESOLVE_COLLISION, SKIP
                $table->string('user_action', 30)->default('AUTO')->index(); // AUTO, MERGE_AS_ALIAS, CREATE_NEW, OVERRIDE_BARCODE, SKIP
                $table->boolean('is_reviewed')->default(false)->index();
                $table->boolean('is_executed')->default(false)->index();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->foreign('branch_migration_id')->references('id')->on('branch_migrations')->onDelete('cascade');
                $table->foreign('matched_product_id')->references('id')->on('products')->onDelete('set null');
                $table->index(['branch_migration_id', 'match_type']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_migration_items');
        Schema::dropIfExists('branch_migrations');
    }
};

