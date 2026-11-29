<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('branch_migration_items')) {
            Schema::table('branch_migration_items', function (Blueprint $table) {
                if (!Schema::hasColumn('branch_migration_items', 'execution_meta')) {
                    $table->json('execution_meta')->nullable()->after('is_executed');
                }
            });

            // Backfill execution_meta for any pre-existing COMPLETED sessions so they can be safely rolled back
            $completedMigrations = DB::table('branch_migrations')->where('status', 'COMPLETED')->get();
            foreach ($completedMigrations as $mig) {
                $createdProdIds = DB::table('products')
                    ->where('created_at', '>=', $mig->created_at)
                    ->where('sku', 'like', 'SKU-%')
                    ->pluck('id')
                    ->flip()
                    ->all();

                $addedBarcodes = DB::table('product_barcodes')
                    ->where('created_at', '>=', $mig->created_at)
                    ->get()
                    ->keyBy(fn ($pb) => $pb->product_id . '|' . $pb->barcode);

                $createdStocks = DB::table('stocks')
                    ->where('branch_id', $mig->branch_id)
                    ->where('created_at', '>=', $mig->created_at)
                    ->pluck('id', 'product_id')
                    ->all();

                $items = DB::table('branch_migration_items')
                    ->where('branch_migration_id', $mig->id)
                    ->where('is_executed', true)
                    ->whereNull('execution_meta')
                    ->orderBy('row_index')
                    ->get();

                foreach ($items as $item) {
                    $action = $item->user_action !== 'AUTO' ? $item->user_action : $item->suggested_action;
                    if ($action === 'SKIP') {
                        DB::table('branch_migration_items')
                            ->where('id', $item->id)
                            ->update(['execution_meta' => json_encode(['action_taken' => 'SKIP'])]);
                        continue;
                    }

                    $prodId = $item->matched_product_id;
                    if (!$prodId && $action === 'CREATE_NEW') {
                        $foundProd = DB::table('products')
                            ->where('created_at', '>=', $mig->created_at)
                            ->where('name', $item->raw_name)
                            ->first();
                        $prodId = $foundProd?->id;
                    }

                    if (!$prodId) {
                        continue;
                    }

                    $meta = [
                        'action_taken' => $action,
                        'created_product_id' => isset($createdProdIds[$prodId]) ? $prodId : null,
                        'stock_id' => $createdStocks[$prodId] ?? null,
                        'stock_was_created' => isset($createdStocks[$prodId]),
                        'added_barcode' => null,
                    ];

                    $bc = trim((string) ($item->raw_barcode ?? ''));
                    if ($bc !== '' && isset($addedBarcodes[$prodId . '|' . $bc])) {
                        $meta['added_barcode'] = $bc;
                    }

                    DB::table('branch_migration_items')
                        ->where('id', $item->id)
                        ->update([
                            'matched_product_id' => $prodId,
                            'execution_meta' => json_encode($meta),
                        ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('branch_migration_items') && Schema::hasColumn('branch_migration_items', 'execution_meta')) {
            Schema::table('branch_migration_items', function (Blueprint $table) {
                $table->dropColumn('execution_meta');
            });
        }
    }
};
