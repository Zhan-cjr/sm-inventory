<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_merges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('merge_number', 50)->unique();
            $table->date('merge_date');
            $table->string('status', 30)->default('DRAFT'); // DRAFT, COMPLETED
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('product_merge_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('product_merge_id')->constrained('product_merges')->cascadeOnDelete();
            $table->foreignUuid('source_product_id')->constrained('products');
            $table->foreignUuid('target_product_id')->constrained('products');
            $table->json('branch_ids')->nullable();
            $table->boolean('transfer_barcode_as_alias')->default(true);
            $table->boolean('discontinue_source')->default(true);
            $table->integer('branches_moved')->default(0);
            $table->decimal('total_qty_moved', 15, 3)->default(0);
            $table->json('barcodes_added')->nullable();
            $table->string('source_new_barcode', 100)->nullable();
            $table->string('status', 30)->default('PENDING'); // PENDING, COMPLETED
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_merge_items');
        Schema::dropIfExists('product_merges');
    }
};
