<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->boolean('is_flagged_rejected')->default(false)->after('over_order_reason');
            $table->string('approver_reject_note', 255)->nullable()->after('is_flagged_rejected');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_items', function (Blueprint $table) {
            $table->dropColumn(['is_flagged_rejected', 'approver_reject_note']);
        });
    }
};
