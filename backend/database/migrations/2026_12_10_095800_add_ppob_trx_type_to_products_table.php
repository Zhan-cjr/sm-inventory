<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'ppob_trx_type')) {
                $table->string('ppob_trx_type', 20)
                    ->default('topup')
                    ->after('ppob_provider')
                    ->comment('Metode transaksi PPOB: topup (topUpRequest) atau inq_pay (INQ -> PAY)');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'ppob_trx_type')) {
                $table->dropColumn('ppob_trx_type');
            }
        });
    }
};
