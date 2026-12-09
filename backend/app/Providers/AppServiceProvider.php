<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Models\Stock;
use App\Models\Transaction;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\TransactionItem;
use App\Models\EcommerceOrder;
use App\Observers\StockObserver;
use App\Observers\TransactionObserver;
use App\Observers\TransactionItemObserver;
use App\Observers\GoodsReceiptObserver;
use App\Observers\GoodsReceiptItemObserver;
use App\Observers\EcommerceOrderObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\SuggestedOrderService::class, function ($app) {
            return new \App\Services\SuggestedOrderService();
        });
        $this->app->singleton(\App\Services\SuggestedStockTransferService::class, function ($app) {
            return new \App\Services\SuggestedStockTransferService();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (
            str_starts_with(config('app.url'), 'https') ||
            str_contains(request()->header('X-Forwarded-Proto', ''), 'https') ||
            (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ||
            request()->secure()
        ) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
            request()->headers->set('X-Forwarded-Proto', 'https');
            request()->server->set('HTTP_X_FORWARDED_PROTO', 'https');
            request()->server->set('HTTPS', 'on');
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            $_SERVER['HTTPS'] = 'on';
        }

        \Illuminate\Support\Facades\Gate::before(function ($user, $ability) {
            return $user->hasRole(['superadmin', 'super_admin', 'super-admin']) ? true : null;
        });

        ini_set('memory_limit', '512M');
        
        \Filament\Tables\Table::configureUsing(function (\Filament\Tables\Table $table): void {
            $table
                ->filtersTriggerAction(
                    fn (\Filament\Actions\Action $action) => $action->slideOver(),
                )
                ->persistFiltersInSession()
                ->persistSearchInSession()
                ->persistColumnSearchesInSession()
                ->persistSortInSession();
        });

        // Simpan & pulihkan nomor halaman (pagination) terakhir setiap tabel Filament di session
        $justMountedTables = new \WeakMap();

        \Livewire\Livewire::listen('mount', function ($component) use ($justMountedTables): void {
            if (
                $component instanceof \Filament\Tables\Contracts\HasTable &&
                method_exists($component, 'getTablePaginationPageName') &&
                method_exists($component, 'setPage')
            ) {
                $justMountedTables[$component] = true;
            }
        });

        \Livewire\Livewire::listen('render', function ($component) use ($justMountedTables): void {
            if (!isset($justMountedTables[$component])) {
                return;
            }
            unset($justMountedTables[$component]);

            try {
                $pageName = $component->getTablePaginationPageName();
                $sessionKey = 'tables.' . md5($component::class) . '_page';

                // Jika URL sudah membawa parameter ?page=..., gunakan & simpan nilai dari URL
                $requestedPage = request()->query($pageName);
                if ($requestedPage !== null && is_numeric($requestedPage)) {
                    session()->put($sessionKey, max(1, (int) $requestedPage));
                    return;
                }

                $savedPage = (int) session()->get($sessionKey, 1);
                if ($savedPage > 1) {
                    $component->setPage($savedPage, $pageName);
                    if (method_exists($component, 'flushCachedTableRecords')) {
                        $component->flushCachedTableRecords();
                    }

                    // Cegah mendarat di halaman kosong jika jumlah data menyusut setelah edit/approve/hapus
                    if (method_exists($component, 'getTableRecords')) {
                        $records = $component->getTableRecords();
                        if ($records instanceof \Illuminate\Pagination\LengthAwarePaginator) {
                            $lastPage = max(1, (int) $records->lastPage());
                            if ($savedPage > $lastPage) {
                                $component->setPage($lastPage, $pageName);
                                if (method_exists($component, 'flushCachedTableRecords')) {
                                    $component->flushCachedTableRecords();
                                }
                                session()->put($sessionKey, $lastPage);
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // Abaikan jika komponen memiliki tabel kustom yang belum siap saat render pertama
            }
        });

        \Livewire\Livewire::listen('dehydrate', function ($component): void {
            if (
                !($component instanceof \Filament\Tables\Contracts\HasTable) ||
                !method_exists($component, 'getTablePage')
            ) {
                return;
            }

            try {
                $currentPage = $component->getTablePage();
                if (is_numeric($currentPage)) {
                    $sessionKey = 'tables.' . md5($component::class) . '_page';
                    session()->put($sessionKey, max(1, (int) $currentPage));
                }
            } catch (\Throwable) {
                // Abaikan jika pagination tidak aktif pada tabel ini
            }
        });

        \Filament\Forms\Components\TextInput::macro('rupiah', function () {
            /** @var \Filament\Forms\Components\TextInput $this */
            return $this
                ->prefix('Rp')
                ->extraAlpineAttributes(['x-mask:dynamic' => "\$money(\$input, ',', '.')"])
                ->formatStateUsing(function ($state) {
                    if ($state === null || $state === '') return '';
                    $floatState = (float) $state;
                    $decimals = (floor($floatState) == $floatState) ? 0 : 2;
                    return number_format($floatState, $decimals, ',', '.');
                })
                ->dehydrateStateUsing(function ($state) {
                    if ($state === null || $state === '') return null;
                    $clean = str_replace('.', '', $state);
                    $clean = str_replace(',', '.', $clean);
                    return (float) $clean;
                });
        });

        \Filament\Forms\Components\TextInput::macro('ribuan', function () {
            /** @var \Filament\Forms\Components\TextInput $this */
            return $this
                ->extraAlpineAttributes(['x-mask:dynamic' => "\$money(\$input, ',', '.')"])
                ->formatStateUsing(fn ($state) => $state !== null ? number_format((float)$state, 0, ',', '.') : '')
                ->dehydrateStateUsing(fn ($state) => $state !== null ? (float) str_replace('.', '', $state) : null);
        });

        \Filament\Forms\Components\TextInput::macro('ribuan_desimal', function () {
            /** @var \Filament\Forms\Components\TextInput $this */
            return $this
                ->extraAlpineAttributes(['x-mask:dynamic' => "\$money(\$input, ',', '.')"])
                ->formatStateUsing(function ($state) {
                    if ($state === null || $state === '') return '';
                    $floatState = (float) $state;
                    $decimals = (floor($floatState) == $floatState) ? 0 : 2;
                    return number_format($floatState, $decimals, ',', '.');
                })
                ->dehydrateStateUsing(function ($state) {
                    if ($state === null || $state === '') return null;
                    $clean = str_replace('.', '', $state);
                    $clean = str_replace(',', '.', $clean);
                    return (float) $clean;
                });
        });

        Stock::observe(StockObserver::class);
        Transaction::observe(TransactionObserver::class);
        TransactionItem::observe(TransactionItemObserver::class);
        GoodsReceipt::observe(GoodsReceiptObserver::class);
        GoodsReceiptItem::observe(GoodsReceiptItemObserver::class);
        EcommerceOrder::observe(EcommerceOrderObserver::class);

        \Filament\Actions\Imports\Models\Import::created(function ($import): void {
            if ($import->user_id) {
                try {
                    \Illuminate\Support\Facades\Cache::forget(
                        \App\Livewire\ImportProgressBar::idleCacheKey($import->user_id)
                    );
                } catch (\Throwable) {
                    // Abaikan jika cache sementara tidak tersedia
                }
            }
        });
    }
}
