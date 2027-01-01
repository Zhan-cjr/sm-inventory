<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            if (!Schema::hasColumn('stock_transfer_items', 'quantity_received')) {
                $table->decimal('quantity_received', 12, 3)->nullable()->after('quantity');
            }
            if (!Schema::hasColumn('stock_transfer_items', 'shortage_action')) {
                $table->string('shortage_action', 32)->nullable()->after('quantity_received');
            }
            if (!Schema::hasColumn('stock_transfer_items', 'shortage_notes')) {
                $table->string('shortage_notes', 255)->nullable()->after('shortage_action');
            }
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            foreach (['shortage_notes', 'shortage_action', 'quantity_received'] as $col) {
                if (Schema::hasColumn('stock_transfer_items', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
