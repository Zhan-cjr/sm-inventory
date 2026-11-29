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
                if (!Schema::hasColumn('branch_migration_items', 'raw_sub_category')) {
                    $table->string('raw_sub_category')->nullable()->after('raw_category');
                }
                if (!Schema::hasColumn('branch_migration_items', 'mapped_supplier_division_id')) {
                    $table->uuid('mapped_supplier_division_id')->nullable()->index()->after('mapped_supplier_id');
                }
                if (!Schema::hasColumn('branch_migration_items', 'mapped_sub_category')) {
                    $table->string('mapped_sub_category')->nullable()->after('mapped_category_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('branch_migration_items')) {
            Schema::table('branch_migration_items', function (Blueprint $table) {
                $cols = [];
                foreach (['raw_sub_category', 'mapped_supplier_division_id', 'mapped_sub_category'] as $col) {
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
