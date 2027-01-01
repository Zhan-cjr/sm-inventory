<?php

namespace App\Filament\Resources\PurchaseOrders\Tables;

use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use App\Filament\Filters\DateFilterHelper;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\BulkAction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Collection;

class PurchaseOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('organization.name')
                    ->label('Organisasi')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('branch.name')
                    ->label('Cabang')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('supplier.name')
                    ->label('Supplier')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('division.name')
                    ->label('Sub Divisi')
                    ->placeholder('-')
                    ->badge()
                    ->color('info')
                    ->searchable()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('po_number')
                    ->label('No. PO')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('po_date')
                    ->label('Tgl PO')
                    ->date()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('expected_delivery_date')
                    ->label('Tgl Pengiriman')
                    ->date()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('expired_date')
                    ->label('Tgl Kedaluwarsa')
                    ->date()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'draft' => 'gray',
                        'pending_approval' => 'warning',
                        'approved' => 'success',
                        'rejected' => 'danger',
                        default => 'primary',
                    })
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('computed_approver_name')
                    ->label('Diperiksa Oleh')
                    ->state(function ($record) {
                        $latestApproval = $record->approvals()->latest()->first();
                        return $latestApproval && $latestApproval->status !== 'pending' 
                            ? $latestApproval->user?->name 
                            : '-';
                    })
                    ->toggleable(),
                TextColumn::make('computed_approval_notes')
                    ->label('Catatan Approval')
                    ->state(function ($record) {
                        $latestApproval = $record->approvals()->latest()->first();
                        return $latestApproval && $latestApproval->status !== 'pending' 
                            ? $latestApproval->notes 
                            : '-';
                    })
                    ->limit(50)
                    ->tooltip(function (TextColumn $column): ?string {
                        $state = $column->getState();
                        return ($state && strlen($state) > 50) ? $state : null;
                    })
                    ->toggleable(),
                TextColumn::make('over_order_reason')
                    ->label('Alasan Over-Order')
                    ->limit(50)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_amount')
                    ->label('Total Nominal')
                    ->numeric()
                    ->sortable()
                    ->summarize(\Filament\Tables\Columns\Summarizers\Sum::make()->numeric()),
                TextColumn::make('creator.name')
                    ->label('Dibuat Oleh')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Dibuat Pada')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Diperbarui Pada')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                DateFilterHelper::make('po_date'),
                SelectFilter::make('supplier_id')
                    ->label('Supplier')
                    ->relationship('supplier', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('supplier_division_id')
                    ->label('Sub Divisi')
                    ->relationship('division', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('branch_id')
                    ->label('Cabang')
                    ->relationship('branch', 'name')
                    ->hidden(fn () => Auth::user()->branch_id !== null),
            ])
            ->recordActions([
                Action::make('cetak_nota')
                    ->label('Cetak Nota')
                    ->icon('heroicon-o-printer')
                    ->color('info')
                    ->url(fn (\App\Models\PurchaseOrder $record) => route('print.document', ['type' => 'po', 'ids' => [$record->id]]))
                    ->openUrlInNewTab()
                    ->visible(fn (\App\Models\PurchaseOrder $record) => strtolower($record->status) === 'approved' && (!$record->expired_date || $record->expired_date >= now()->toDateString())),

                Action::make('activate_expired')
                    ->label('Aktifkan')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Aktifkan Kembali PO Expired')
                    ->modalDescription(fn (\App\Models\PurchaseOrder $record) => "Perpanjang masa berlaku PO {$record->po_number} agar muncul kembali di Pengecekan Gudang.")
                    ->visible(fn (\App\Models\PurchaseOrder $record) => $record->isExpiredForReceiving())
                    ->form([
                        \Filament\Forms\Components\DatePicker::make('new_expired_date')
                            ->label('Tanggal Expired Baru')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->format('Y-m-d')
                            ->default(fn () => now()->addDays(3)->format('Y-m-d'))
                            ->minDate(fn () => now()->toDateString())
                            ->required(),
                        \Filament\Forms\Components\Textarea::make('reason')
                            ->label('Alasan Pengaktifan (Opsional)')
                            ->placeholder('Contoh: Pengiriman supplier terhambat, barang sudah tiba'),
                    ])
                    ->action(function (\App\Models\PurchaseOrder $record, array $data) {
                        $record->reactivateExpired($data['new_expired_date'], $data['reason'] ?? null);
                        $formattedDate = \Carbon\Carbon::parse($data['new_expired_date'])->format('d/m/Y');
                        \Filament\Notifications\Notification::make()
                            ->title("PO {$record->po_number} Diaktifkan Kembali")
                            ->body("Masa berlaku diperpanjang hingga {$formattedDate}.")
                            ->success()
                            ->send();
                    }),
                Action::make('request_approval')
                    ->label('Request Approval')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(fn (\App\Models\PurchaseOrder $record) => $record->status === 'draft' || $record->status === 'rejected')
                    ->action(fn (\App\Models\PurchaseOrder $record) => $record->requestApproval()),

                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (\App\Models\PurchaseOrder $record) => $record->status === 'pending_approval' && auth()->user()->hasCustomAuthorization('APPROVE_PO'))
                    ->form([
                        \Filament\Forms\Components\Textarea::make('notes')->label('Catatan (Opsional)')
                    ])
                    ->action(fn (\App\Models\PurchaseOrder $record, array $data) => $record->approve(auth()->id(), $data['notes'] ?? null)),

                Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (\App\Models\PurchaseOrder $record) => $record->status === 'pending_approval' && auth()->user()->hasCustomAuthorization('APPROVE_PO'))
                    ->form(fn (\App\Models\PurchaseOrder $record) => [
                        \Filament\Forms\Components\CheckboxList::make('flagged_item_ids')
                            ->label('Tandai Item yang Mengganjal (Opsional)')
                            ->options(
                                $record->items()->with('product:id,name')->get()->mapWithKeys(function ($item) {
                                    $name = $item->product?->name ?? '-';
                                    $ord = number_format((float) $item->quantity_ordered, 0);
                                    $saran = number_format((float) ($item->quantity_suggested ?? 0), 0);
                                    return [$item->id => "{$name} (Order: {$ord} | Saran: {$saran})"];
                                })->toArray()
                            )
                            ->columns(1),
                        \Filament\Forms\Components\Textarea::make('notes')->label('Alasan Penolakan')->required(),
                    ])
                    ->action(fn (\App\Models\PurchaseOrder $record, array $data) => $record->rejectWithFlaggedItems(auth()->id(), $data['notes'], $data['flagged_item_ids'] ?? [])),

                ViewAction::make(),
                EditAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    \Filament\Actions\BulkAction::make('cetak_nota_massal')
                        ->label('Cetak Nota')
                        ->icon('heroicon-o-printer')
                        ->color('info')
                        ->action(function (Collection $records) {
                            $ids = $records->filter(fn ($record) => strtolower($record->status) === 'approved')->pluck('id')->toArray();
                            if (empty($ids)) {
                                \Filament\Notifications\Notification::make()->title('Tidak ada PO yang disetujui')->danger()->send();
                                return;
                            }
                            $url = route('print.document', ['type' => 'po']) . '?' . http_build_query(['ids' => $ids]);
                            // Redirect is tricky in bulk action closures for new tabs, so we send a notification with a button or dispatch event.
                            // Better: use url() to open direct
                        })
                        ->url(fn (Collection $records) => route('print.document', ['type' => 'po', 'ids' => $records->pluck('id')->toArray()]))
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
                        'type' => 'pesanan-pembelian',
                        'tableFilters' => $livewire->tableFilters,
                        'tableSearchQuery' => method_exists($livewire, 'getTableSearch') ? $livewire->getTableSearch() : null
                    ]), true),
                \Filament\Actions\ActionGroup::make([
    \Filament\Actions\ExportAction::make('export_excel')
                    ->label('Export Xlsx (Raw Data)')
                    ->exporter(\App\Filament\Exports\PurchaseOrderExporter::class)
                    ->formats([\Filament\Actions\Exports\Enums\ExportFormat::Xlsx, \Filament\Actions\Exports\Enums\ExportFormat::Csv])
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('success')
                    ->modalHeading('Pilih Kolom Export')
                    ->modalSubmitActionLabel('Proses Export'),
    \Filament\Actions\Action::make('export_xls')
        ->label('Export Xlsx (Format Cetak)')
        ->icon('heroicon-o-document-text')
        ->url(fn (\Filament\Tables\Contracts\HasTable $livewire) => route('print.report', [
            'type' => 'pesanan-pembelian',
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
