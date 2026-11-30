<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_devices') && !Schema::hasColumn('pos_devices', 'device_mode')) {
            Schema::table('pos_devices', function (Blueprint $table) {
                $table->string('device_mode', 32)->default('POS_KASIR')->after('terminal_id');
            });

            // Backfill existing devices:
            // Smartphones (Mobile/iPhone in User-Agent and not explicitly Tablet) -> PWA_ADMIN
            // Desktop/Laptop/Electron/Tablet -> POS_KASIR
            $devices = DB::table('pos_devices')->select(['id', 'name', 'user_agent'])->get();
            foreach ($devices as $dev) {
                $ua = (string) ($dev->user_agent ?? '');
                $name = (string) ($dev->name ?? '');
                $isExplicitTablet = (bool) preg_match('/tablet|\btab\b|ipad/i', $name . ' ' . $ua);
                $isPhone = !$isExplicitTablet && (bool) preg_match('/iphone|mobile/i', $ua);

                DB::table('pos_devices')
                    ->where('id', $dev->id)
                    ->update(['device_mode' => $isPhone ? 'PWA_ADMIN' : 'POS_KASIR']);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pos_devices') && Schema::hasColumn('pos_devices', 'device_mode')) {
            Schema::table('pos_devices', function (Blueprint $table) {
                $table->dropColumn('device_mode');
            });
        }
    }
};
