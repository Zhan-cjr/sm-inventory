<?php

namespace App\Filament\Resources\StockTransfers\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Actions\Action;
use App\Services\StockTransferService;
use Filament\Tables\Table;
use App\Filament\Filters\DateFilterHelper;
use Filament\Tables\Filters\Filter;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Collection;

class StockTransfersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference_number')->searchable(),
                TextColumn::make('fromBranch.name')->label('Dari Cabang'),
                TextColumn::make('toBranch.name')
                    ->label('Ke Cabang')
                    ->description(fn ($record) => $record->toBranch?->is_legacy_system ? 'Aplikasi Lama (Surat Jalan)' : null),
                TextColumn::make('transfer_date')->date(),
                TextColumn::make('total_amount')
                    ->label('Nominal')
                    ->numeric()
                    ->sortable()
                    ->summarize(\Filament\Tables\Columns\Summarizers\Sum::make()->numeric()),
                TextColumn::make('status')
                    ->badge()
                    ->colors([
                        'warning' => 'pending',
                        'primary' => 'in_transit',
                        'success' => 'received',
                        'danger' => 'rejected',
                    ]),
            ])
            ->filters([
                DateFilterHelper::make('transfer_date'),
                Filter::make('branch')
                    ->form([
                        Select::make('branch_id')
                            ->label('Cabang')
                            ->options(fn () => \App\Models\Branch::withLegacy()
                                ->orderBy('is_legacy_system')
                                ->orderBy('name')
                                ->get()
                                ->mapWithKeys(fn ($b) => [$b->id => $b->name . ($b->is_legacy_system ? ' (Aplikasi Lama)' : '')])
                                ->all())
                            ->hidden(fn () => Auth::user()->branch_id !== null)
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['branch_id'],
                                fn (Builder $query, $branchId): Builder => $query->where(function ($q) use ($branchId) {
                                    $q->where('from_branch_id', $branchId)
                                      ->orWhere('to_branch_id', $branchId);
                                }),
                            );
                    })
                    ->indicateUsing(function (array $data): ?string {
                        if (!$data['branch_id']) {
                            return null;
                        }
                        return 'Cabang: ' . \App\Models\Branch::withLegacy()->find($data['branch_id'])?->name;
                    }),
            ])
            ->recordActions([
                \Filament\Actions\Action::make('cetak_nota')
                    ->label(fn (\App\Models\StockTransfer $record) => $record->status === 'received' ? 'Cetak Penerimaan' : 'Cetak Surat Jalan')
                    ->icon('heroicon-o-printer')
                    ->color('info')
                    ->url(fn (\App\Models\StockTransfer $record) => route('print.document', ['type' => 'transfer', 'ids' => [$record->id]]))
                    ->openUrlInNewTab(),
                \Filament\Actions\Action::make('cetak_surat_jalan_ulang')
                    ->label('Cetak Surat Jalan')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('gray')
                    ->visible(fn (\App\Models\StockTransfer $record) => $record->status === 'received')
                    ->url(fn (\App\Models\StockTransfer $record) => route('print.document', ['type' => 'transfer', 'ids' => [$record->id], 'doc_mode' => 'surat_jalan']))
                    ->openUrlInNewTab(),
                ViewAction::make(),
                EditAction::make(),
                Action::make('Kirim')
                    ->icon('heroicon-o-truck')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->visible(function ($record) {
                        if ($record->status !== 'pending') {
                            return false;
                        }
                        $userBranchId = Auth::user()?->branch_id;
                        return empty($userBranchId) || $userBranchId === $record->from_branch_id;
                    })
                    ->action(function ($record) {
                        $service = new StockTransferService();
                        $service->markAsInTransit($record, \Illuminate\Support\Facades\Auth::id());
                    }),
                Action::make('Terima')
                    ->label(fn ($record) => $record->toBranch?->is_legacy_system ? 'Selesai (Legacy)' : 'Terima')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->modalWidth(fn ($record) => $record->toBranch?->is_legacy_system ? 'md' : '4xl')
                    ->requiresConfirmation(fn ($record) => (bool) $record->toBranch?->is_legacy_system)
                    ->modalHeading(fn ($record) => $record->toBranch?->is_legacy_system
                        ? 'Konfirmasi Surat Jalan Diterima (Cabang Aplikasi Lama)'
                        : 'Konfirmasi Penerimaan Transfer Stok')
                    ->modalDescription(fn ($record) => $record->toBranch?->is_legacy_system
                        ? 'Cabang tujuan masih memakai aplikasi lama. Stok cabang tujuan TIDAK akan ditambah di SM Inventory dan sistem hanya mencatat jurnal keluar (JV-TF-OUT) pada cabang pengirim.'
                        : 'Sesuaikan Qty Terima jika ada selisih. Jika kurang/ketinggalan di pengirim, stok selisih otomatis dikembalikan ke cabang pengirim.')
                    ->visible(function ($record) {
                        if ($record->status !== 'in_transit') {
                            return false;
                        }
                        $userBranchId = Auth::user()?->branch_id;
                        if (empty($userBranchId)) {
                            return true;
                        }
                        if ($record->toBranch?->is_legacy_system) {
                            return $userBranchId === $record->from_branch_id;
                        }
                        return $userBranchId === $record->to_branch_id;
                    })
                    ->fillForm(function ($record) {
                        if ($record->toBranch?->is_legacy_system) {
                            return [];
                        }
                        $record->loadMissing('items.product');
                        return [
                            'receive_items' => $record->items->map(fn ($item) => [
                                'item_id' => $item->id,
                                'product_name' => $item->product?->name ?? '-',
                                'qty_sent' => (float) $item->quantity,
                                'quantity_received' => (float) $item->quantity,
                                'shortage_action' => 'return_to_origin',
                                'shortage_notes' => '',
                            ])->values()->all(),
                        ];
                    })
                    ->form(function ($record) {
                        if ($record->toBranch?->is_legacy_system) {
                            return [];
                        }
                        return [
                            \Filament\Forms\Components\Repeater::make('receive_items')
                                ->label('Daftar Barang Diterima')
                                ->addable(false)
                                ->deletable(false)
                                ->reorderable(false)
                                ->columns(12)
                                ->schema([
                                    \Filament\Forms\Components\Hidden::make('item_id'),
                                    \Filament\Forms\Components\TextInput::make('product_name')
                                        ->label('Produk')
                                        ->disabled()
                                        ->dehydrated(false)
                                        ->columnSpan(4),
                                    \Filament\Forms\Components\TextInput::make('qty_sent')
                                        ->label('Qty Kirim')
                                        ->numeric()
                                        ->disabled()
                                        ->dehydrated(false)
                                        ->columnSpan(2),
                                    \Filament\Forms\Components\TextInput::make('quantity_received')
                                        ->label('Qty Terima')
                                        ->numeric()
                                        ->minValue(0)
                                        ->required()
                                        ->live()
                                        ->columnSpan(2),
                                    \Filament\Forms\Components\Select::make('shortage_action')
                                        ->label('Perlakuan Selisih')
                                        ->options([
                                            'return_to_origin' => 'Ketinggalan di Pengirim (+stok asal)',
                                            'discrepancy' => 'Rusak / Hilang (Rekonsiliasi Admin)',
                                        ])
                                        ->default('return_to_origin')
                                        ->visible(fn (callable $get) => (float) $get('quantity_received') < (float) $get('qty_sent'))
                                        ->required(fn (callable $get) => (float) $get('quantity_received') < (float) $get('qty_sent'))
                                        ->columnSpan(4),
                                    \Filament\Forms\Components\TextInput::make('shortage_notes')
                                        ->label('Catatan Selisih (Opsional)')
                                        ->placeholder('Contoh: 2 pcs tertinggal di tray / penyok')
                                        ->visible(fn (callable $get) => (float) $get('quantity_received') < (float) $get('qty_sent'))
                                        ->columnSpanFull(),
                                ]),
                        ];
                    })
                    ->action(function ($record, array $data) {
                        $receivedMap = [];
                        foreach ($data['receive_items'] ?? [] as $row) {
                            if (!empty($row['item_id'])) {
                                $receivedMap[$row['item_id']] = [
                                    'quantity_received' => $row['quantity_received'],
                                    'shortage_action' => $row['shortage_action'] ?? 'return_to_origin',
                                    'shortage_notes' => $row['shortage_notes'] ?? null,
                                ];
                            }
                        }
                        $service = new StockTransferService();
                        $service->markAsReceived($record, \Illuminate\Support\Facades\Auth::id(), $receivedMap);
                        \Filament\Notifications\Notification::make()
                            ->title('Transfer Berhasil Diterima')
                            ->success()
                            ->send();
                    }),
                Action::make('Tolak')
                    ->label(fn ($record) => $record->status === 'pending' ? 'Batal' : 'Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn ($record) => $record->status === 'pending' ? 'Batalkan Draft Transfer?' : 'Tolak Penerimaan Transfer?')
                    ->modalDescription(fn ($record) => $record->status === 'pending'
                        ? 'Transfer akan ditandai rejected.'
                        : 'Transfer akan ditolak dan stok yang sudah terpotong akan dikembalikan ke cabang pengirim.')
                    ->visible(function ($record) {
                        if (!in_array($record->status, ['pending', 'in_transit'], true)) {
                            return false;
                        }
                        $userBranchId = Auth::user()?->branch_id;
                        if (empty($userBranchId)) {
                            return true;
                        }
                        if ($record->status === 'pending') {
                            return $userBranchId === $record->from_branch_id;
                        }
                        if ($record->toBranch?->is_legacy_system) {
                            return $userBranchId === $record->from_branch_id;
                        }
                        return $userBranchId === $record->to_branch_id;
                    })
                    ->action(function ($record) {
                        $service = new StockTransferService();
                        $service->rejectTransfer($record, \Illuminate\Support\Facades\Auth::id());
                    }),
                Action::make('export_csv_items')
                    ->label('CSV Item')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('gray')
                    ->tooltip('Unduh daftar item Surat Jalan (CSV) untuk input di aplikasi lama')
                    ->action(function (\App\Models\StockTransfer $record) {
                        $record->loadMissing('items.product', 'fromBranch', 'toBranch');
                        $filename = 'surat-jalan-' . preg_replace('/[^A-Za-z0-9\-_]/', '_', $record->reference_number) . '.csv';

                        return response()->streamDownload(function () use ($record) {
                            $out = fopen('php://output', 'w');
                            fputcsv($out, ['No Referensi', 'Dari Cabang', 'Ke Cabang', 'Tanggal', 'SKU', 'Barcode', 'Nama Produk', 'Qty', 'Harga Transfer', 'Subtotal']);
                            foreach ($record->items as $item) {
                                $unitPrice = (float) ($item->unit_price ?: ($item->product?->cost_price ?? 0));
                                fputcsv($out, [
                                    $record->reference_number,
                                    $record->fromBranch?->name ?? '',
                                    $record->toBranch?->name ?? '',
                                    $record->transfer_date,
                                    $item->product?->sku ?? '',
                                    $item->product?->barcode ?? '',
                                    $item->product?->name ?? '',
                                    $item->quantity,
                                    $unitPrice,
                                    $item->quantity * $unitPrice,
                                ]);
                            }
                            fclose($out);
                        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
                    }),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    \Filament\Actions\BulkAction::make('cetak_nota_massal')
                        ->label('Cetak Nota')
                        ->icon('heroicon-o-printer')
                        ->color('info')
                        ->action(function (Collection $records) {
                            $ids = $records->pluck('id')->toArray();
                            if (empty($ids)) return;
                        })
                        ->url(fn (Collection $records) => route('print.document', ['type' => 'transfer', 'ids' => $records->pluck('id')->toArray()]))
                        ->openUrlInNewTab()
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->headerActions([
                \Filament\Actions\Action::make('cetak_daftar')
                    ->label('Cetak Daftar')
                    ->icon('heroicon-o-printer')
                    ->color('info')
                    ->url(fn (\Filament\Tables\Contracts\HasTable $livewire) => route('print.report', [
                        'type' => 'stock-transfer',
                        'tableFilters' => $livewire->tableFilters,
                        'tableSearchQuery' => method_exists($livewire, 'getTableSearch') ? $livewire->getTableSearch() : null
                    ]), true),
                \Filament\Actions\ActionGroup::make([
    \Filament\Actions\ExportAction::make('export_excel')
                    ->label('Export Xlsx (Raw Data)')
                    ->exporter(\App\Filament\Exports\StockTransferExporter::class)
                    ->formats([\Filament\Actions\Exports\Enums\ExportFormat::Xlsx, \Filament\Actions\Exports\Enums\ExportFormat::Csv])
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('success')
                    ->modalHeading('Pilih Kolom Export')
                    ->modalSubmitActionLabel('Proses Export'),
    \Filament\Actions\Action::make('export_xls')
        ->label('Export Xlsx (Format Cetak)')
        ->icon('heroicon-o-document-text')
        ->url(fn (\Filament\Tables\Contracts\HasTable $livewire) => route('print.report', [
            'type' => 'stock-transfer',
            'export' => 'xls',
            'tableFilters' => $livewire->tableFilters,
            'tableSearchQuery' => method_exists($livewire, 'getTableSearch') ? $livewire->getTableSearch() : null
        ]), true)
])
->label('Export')
->icon('heroicon-o-arrow-down-tray')
->color('success')
->button(),
            ]);
    }
}
