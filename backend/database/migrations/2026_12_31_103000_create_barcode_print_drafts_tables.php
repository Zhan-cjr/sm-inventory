<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('barcode_print_drafts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('draft_number', 50)->unique();
            $table->string('title', 150)->nullable();
            $table->foreignUuid('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('DRAFT')->index(); // DRAFT, PRINTED
            $table->text('notes')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('barcode_print_draft_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('barcode_print_draft_id')->constrained('barcode_print_drafts')->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('copies')->default(1);
            $table->string('scanned_barcode', 100)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('barcode_print_draft_items');
        Schema::dropIfExists('barcode_print_drafts');
    }
};
