<?php

namespace App\Filament\Resources\PurchaseOrders\Pages;

use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

class ViewPurchaseOrder extends Page
{
    protected static string $resource = PurchaseOrderResource::class;

    protected string $view = 'filament.pages.edit-purchase-order';

    public function getMaxContentWidth(): Width | string | null
    {
        return Width::Full;
    }

    public $record;

    public function mount($record): void
    {
        $this->record = PurchaseOrderResource::getModel()::findOrFail($record);
    }

    public function getTitle(): string | Htmlable
    {
        return 'Lihat Pesanan Pembelian';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('activate_expired')
                ->label('Aktifkan')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Aktifkan Kembali PO Expired')
                ->modalDescription(fn () => "Perpanjang masa berlaku PO {$this->record->po_number} agar muncul kembali di Pengecekan Gudang.")
                ->visible(fn () => $this->record->isExpiredForReceiving())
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
                ->action(function (array $data) {
                    $this->record->reactivateExpired($data['new_expired_date'], $data['reason'] ?? null);
                    $this->record->refresh();
                    $formattedDate = \Carbon\Carbon::parse($data['new_expired_date'])->format('d/m/Y');
                    \Filament\Notifications\Notification::make()
                        ->title("PO {$this->record->po_number} Diaktifkan Kembali")
                        ->body("Masa berlaku diperpanjang hingga {$formattedDate}.")
                        ->success()
                        ->send();
                }),

            Action::make('approve')
                ->label('Approve PO')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Setujui Pesanan Pembelian')
                ->modalDescription(fn () => "Setujui PO {$this->record->po_number} senilai Rp " . number_format((float) $this->record->total_amount, 2) . '?')
                ->visible(fn () => strtolower((string) $this->record->status) === 'pending_approval' && (bool) auth()->user()?->hasCustomAuthorization('APPROVE_PO'))
                ->form([
                    \Filament\Forms\Components\Textarea::make('notes')->label('Catatan Approval (Opsional)'),
                ])
                ->action(function (array $data) {
                    $this->record->approve(auth()->id(), $data['notes'] ?? null);
                    \Filament\Notifications\Notification::make()
                        ->title("PO {$this->record->po_number} Berhasil Disetujui")
                        ->success()
                        ->send();

                    return redirect()->to(PurchaseOrderResource::getUrl('index'));
                }),

            Action::make('reject')
                ->label('Tolak PO')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Tolak Pesanan Pembelian')
                ->visible(fn () => strtolower((string) $this->record->status) === 'pending_approval' && (bool) auth()->user()?->hasCustomAuthorization('APPROVE_PO'))
                ->form(fn () => [
                    \Filament\Forms\Components\CheckboxList::make('flagged_item_ids')
                        ->label('Tandai Item yang Mengganjal (Opsional)')
                        ->options(
                            $this->record->items()->with('product:id,name')->get()->mapWithKeys(function ($item) {
                                $name = $item->product?->name ?? '-';
                                $ord = number_format((float) $item->quantity_ordered, 0);
                                $saran = number_format((float) ($item->quantity_suggested ?? 0), 0);
                                return [$item->id => "{$name} (Order: {$ord} | Saran: {$saran})"];
                            })->toArray()
                        )
                        ->columns(1),
                    \Filament\Forms\Components\Textarea::make('notes')->label('Alasan Penolakan')->required(),
                ])
                ->action(function (array $data) {
                    $this->record->rejectWithFlaggedItems(auth()->id(), $data['notes'], $data['flagged_item_ids'] ?? []);
                    \Filament\Notifications\Notification::make()
                        ->title("PO {$this->record->po_number} Ditolak")
                        ->warning()
                        ->send();

                    return redirect()->to(PurchaseOrderResource::getUrl('index'));
                }),

            Action::make('edit')
                ->label('Edit')
                ->icon('heroicon-o-pencil-square')
                ->url(fn () => PurchaseOrderResource::getUrl('edit', ['record' => $this->record])),
        ];
    }
}

