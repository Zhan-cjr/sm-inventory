<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('branch_migration_items')) {
            Schema::table('branch_migration_items', function (Blueprint $table) {
                if (!Schema::hasColumn('branch_migration_items', 'raw_cost_price_tax')) {
                    $table->decimal('raw_cost_price_tax', 15, 2)->default(0)->after('raw_cost_price');
                }
                if (!Schema::hasColumn('branch_migration_items', 'is_taxable')) {
                    $table->boolean('is_taxable')->default(false)->after('raw_cost_price_tax');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('branch_migration_items')) {
            Schema::table('branch_migration_items', function (Blueprint $table) {
                $cols = [];
                foreach (['raw_cost_price_tax', 'is_taxable'] as $col) {
                    if (Schema::hasColumn('branch_migration_items', $col)) {
                        $cols[] = $col;
                    }
                }
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
