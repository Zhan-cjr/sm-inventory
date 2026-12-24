<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->json('revision_summary')->nullable()->after('over_order_reason');
        });

        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->string('revision_status', 32)->nullable()->after('approver_reject_note');
            $table->decimal('previous_qty', 12, 2)->nullable()->after('revision_status');
            $table->text('previous_reject_note')->nullable()->after('previous_qty');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn(['revision_status', 'previous_qty', 'previous_reject_note']);
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn('revision_summary');
        });
    }
};
