<?php

namespace App\Services;

use App\Models\StockTransfer;
use App\Models\Stock;
use App\Models\InventoryLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Exception;

class StockTransferService
{
    /**
     * Mark transfer as in transit and deduct stock from source branch
     */
    public function markAsInTransit(StockTransfer $transfer, $userId)
    {
        if ($transfer->status !== 'pending') {
            throw new Exception("Hanya transfer berstatus pending yang dapat dikirim.");
        }

        $user = $userId ? \App\Models\User::find($userId) : null;
        if ($user && !empty($user->branch_id) && $user->branch_id !== $transfer->from_branch_id) {
            throw new Exception("Hanya cabang pengirim yang dapat mengirim transfer ini.");
        }

        DB::beginTransaction();
        try {
            $transfer->status = 'in_transit';
            $transfer->save();

            foreach ($transfer->items->sortBy('product_id') as $item) {
                $stock = Stock::where('branch_id', $transfer->from_branch_id)
                    ->where('product_id', $item->product_id)
                    ->lockForUpdate()
                    ->first();

                if (!$stock) {
                    $stock = Stock::create([
                        'id' => Str::uuid()->toString(),
                        'branch_id' => $transfer->from_branch_id,
                        'product_id' => $item->product_id,
                        'quantity_on_hand' => 0,
                    ]);
                }

                if ($stock->quantity_on_hand < $item->quantity) {
                    throw new Exception("Stok tidak mencukupi untuk produk ID: {$item->product_id}");
                }

                $stock->quantity_on_hand -= $item->quantity;
                $stock->log_type = 'TRANSFER_OUT';
                $stock->reason_code = 'STOCK_TRANSFER';
                $stock->reference_doc_type = 'STOCK_TRANSFER';
                $stock->reference_doc_id = $transfer->transfer_number ?: $transfer->id;
                $stock->recorded_by = $userId;
                $stock->notes = "Transfer out to Branch ID: {$transfer->to_branch_id}";
                $stock->save();
            }

            DB::commit();
            return true;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Mark transfer as received and add stock to destination branch.
     * Supports partial receive per item via $receivedItems keyed by stock_transfer_item.id.
     */
    public function markAsReceived(StockTransfer $transfer, $userId, array $receivedItems = [])
    {
        if ($transfer->status !== 'in_transit') {
            throw new Exception("Hanya transfer berstatus in_transit yang dapat diterima.");
        }

        $transfer->loadMissing('toBranch', 'items.product');
        $isLegacyDestination = (bool) ($transfer->toBranch?->is_legacy_system ?? false);

        $user = $userId ? \App\Models\User::find($userId) : null;
        if ($user && !empty($user->branch_id)) {
            if ($isLegacyDestination && $user->branch_id !== $transfer->from_branch_id) {
                throw new Exception("Hanya cabang pengirim atau admin pusat yang dapat menyelesaikan Surat Jalan legacy ini.");
            }
            if (!$isLegacyDestination && $user->branch_id !== $transfer->to_branch_id) {
                throw new Exception("Hanya cabang tujuan yang dapat mengonfirmasi penerimaan transfer ini.");
            }
        }

        DB::beginTransaction();
        try {
            $transfer->status = 'received';
            $transfer->received_date = now()->toDateString();
            $transfer->received_by = $userId;
            $discrepancyNotes = [];

            if (!$isLegacyDestination) {
                foreach ($transfer->items->sortBy('product_id') as $item) {
                    $qtySent = (float) $item->quantity;
                    $entry = $receivedItems[$item->id] ?? [];
                    $rawQtyReceived = array_key_exists('quantity_received', $entry) && $entry['quantity_received'] !== null && $entry['quantity_received'] !== ''
                        ? (float) $entry['quantity_received']
                        : $qtySent;

                    $qtyReceived = max(0.0, min($qtySent, $rawQtyReceived));
                    $shortage = max(0.0, round($qtySent - $qtyReceived, 3));
                    $shortageAction = $shortage > 0 ? ($entry['shortage_action'] ?? 'return_to_origin') : null;
                    $shortageNotes = $shortage > 0 ? (trim((string) ($entry['shortage_notes'] ?? '')) ?: null) : null;

                    $item->update([
                        'quantity_received' => $qtyReceived,
                        'shortage_action' => $shortageAction,
                        'shortage_notes' => $shortageNotes,
                    ]);

                    if ($qtyReceived > 0) {
                        $stock = Stock::where('branch_id', $transfer->to_branch_id)
                            ->where('product_id', $item->product_id)
                            ->lockForUpdate()
                            ->first();

                        if (!$stock) {
                            $stock = Stock::create([
                                'id' => Str::uuid()->toString(),
                                'branch_id' => $transfer->to_branch_id,
                                'product_id' => $item->product_id,
                                'quantity_on_hand' => 0,
                            ]);
                        }

                        $stock->quantity_on_hand += $qtyReceived;
                        $transferPrice = (float) ($item->unit_price ?? 0);
                        if ($transferPrice > 0) {
                            $stock->cost_price = $transferPrice;
                            $stock->cost_price_tax = $transferPrice;
                        }
                        $stock->log_type = 'TRANSFER_IN';
                        $stock->reason_code = 'STOCK_TRANSFER';
                        $stock->reference_doc_type = 'STOCK_TRANSFER';
                        $stock->reference_doc_id = $transfer->transfer_number ?: $transfer->id;
                        $stock->recorded_by = $userId;
                        $stock->notes = "Transfer in from Branch ID: {$transfer->from_branch_id}" . ($shortage > 0 ? " (Diterima {$qtyReceived}/{$qtySent})" : '');
                        $stock->save();
                    }

                    if ($shortage > 0) {
                        $prodName = $item->product?->name ?? $item->product_id;
                        if ($shortageAction === 'return_to_origin') {
                            $originStock = Stock::where('branch_id', $transfer->from_branch_id)
                                ->where('product_id', $item->product_id)
                                ->lockForUpdate()
                                ->first();

                            if (!$originStock) {
                                $originStock = Stock::create([
                                    'id' => Str::uuid()->toString(),
                                    'branch_id' => $transfer->from_branch_id,
                                    'product_id' => $item->product_id,
                                    'quantity_on_hand' => 0,
                                ]);
                            }

                            $originStock->quantity_on_hand += $shortage;
                            $originStock->log_type = 'TRANSFER_SHORTAGE_RETURN';
                            $originStock->reason_code = 'STOCK_TRANSFER';
                            $originStock->reference_doc_type = 'STOCK_TRANSFER';
                            $originStock->reference_doc_id = $transfer->transfer_number ?: $transfer->id;
                            $originStock->recorded_by = $userId;
                            $originStock->notes = "Pengembalian selisih transfer ({$shortage} pcs tertinggal)" . ($shortageNotes ? " - {$shortageNotes}" : '');
                            $originStock->save();

                            $discrepancyNotes[] = "[Selisih {$prodName}: Kirim {$qtySent}, Terima {$qtyReceived}, Kembali ke pengirim +{$shortage}]" . ($shortageNotes ? " ({$shortageNotes})" : '');
                        } else {
                            $discrepancyNotes[] = "[Selisih {$prodName}: Kirim {$qtySent}, Terima {$qtyReceived}, Rusak/Hilang -{$shortage} (Rekonsiliasi Admin)]" . ($shortageNotes ? " ({$shortageNotes})" : '');
                        }
                    }
                }
            }

            if (!empty($discrepancyNotes)) {
                $existingNotes = trim((string) $transfer->notes);
                $transfer->notes = trim(($existingNotes !== '' ? $existingNotes . "\n" : '') . implode("\n", $discrepancyNotes));
            }

            $transfer->save();

            DB::commit();

            // Post-commit: Catat jurnal akuntansi di luar DB::transaction agar lock stok langsung dilepas
            try {
                app(\App\Services\AccountingService::class)->recordStockTransferJournal($transfer);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Post-commit StockTransfer Journal Error: ' . $e->getMessage());
            }

            return true;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Cancel or reject transfer
     */
    public function rejectTransfer(StockTransfer $transfer, $userId)
    {
        if (!in_array($transfer->status, ['pending', 'in_transit'])) {
            throw new Exception("Transfer ini tidak dapat dibatalkan/ditolak pada status saat ini.");
        }

        $transfer->loadMissing('toBranch');
        $isLegacyDestination = (bool) ($transfer->toBranch?->is_legacy_system ?? false);
        $user = $userId ? \App\Models\User::find($userId) : null;
        if ($user && !empty($user->branch_id)) {
            if ($transfer->status === 'pending' && $user->branch_id !== $transfer->from_branch_id) {
                throw new Exception("Hanya cabang pengirim yang dapat membatalkan transfer berstatus pending.");
            }
            if ($transfer->status === 'in_transit') {
                $allowedBranch = $isLegacyDestination ? $transfer->from_branch_id : $transfer->to_branch_id;
                if ($user->branch_id !== $allowedBranch) {
                    throw new Exception("Anda tidak berwenang menolak transfer ini pada status dikirim.");
                }
            }
        }

        DB::beginTransaction();
        try {
            $oldStatus = $transfer->status;
            
            $transfer->status = 'rejected';
            $transfer->save();

            // Jika sebelumnya sudah in_transit (barang sudah dipotong), maka harus dikembalikan ke asal
            if ($oldStatus === 'in_transit') {
                foreach ($transfer->items as $item) {
                    $stock = Stock::where('branch_id', $transfer->from_branch_id)
                        ->where('product_id', $item->product_id)
                        ->first();

                    if ($stock) {
                        $stock->quantity_on_hand += $item->quantity;
                        $stock->log_type = 'TRANSFER_REJECTED';
                        $stock->reason_code = 'STOCK_TRANSFER';
                        $stock->reference_doc_type = 'STOCK_TRANSFER';
                        $stock->reference_doc_id = $transfer->transfer_number ?: $transfer->id;
                        $stock->recorded_by = $userId;
                        $stock->notes = "Transfer ditolak, stok dikembalikan";
                        $stock->save();
                    }
                }
            }

            DB::commit();
            return true;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
}
