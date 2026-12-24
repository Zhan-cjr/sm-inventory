<?php

namespace App\Models\Traits;

use App\Models\Approval;

trait HasApprovals
{
    public function approvals()
    {
        return $this->morphMany(Approval::class, 'approvable');
    }

    public function requestApproval($notes = null, $level = 1)
    {
        $this->update(['status' => 'pending_approval']);
        if ($this instanceof \App\Models\PurchaseOrder) {
            $this->items()->update([
                'is_flagged_rejected' => false,
                'approver_reject_note' => null,
            ]);
        }
        $approval = $this->approvals()->create([
            'status' => 'pending',
            'notes' => $notes,
            'level' => $level,
        ]);

        $model = $this;
        dispatch(function () use ($model, $approval) {
            try {
                $model->sendTelegramNotificationNow($approval);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Async Telegram Approval Notification Error: ' . $e->getMessage());
            }
        })->afterResponse();

        return $approval;
    }

    public function sendTelegramNotificationNow($approval = null)
    {
        $this->sendTelegramNotification($approval);
    }

    protected function sendTelegramNotification($approval = null)
    {
        $token = config('services.telegram.bot_token') ?? env('TELEGRAM_BOT_TOKEN');
        if (!$token) return;

        $branchId = $this->branch_id ?? null;
        
        $modelClass = class_basename($this);
        
        $requiredAuth = 'APPROVE_STOCK_ADJUSTMENT';
        if ($modelClass === 'PurchaseOrder') {
            $requiredAuth = 'APPROVE_PO';
        } elseif ($modelClass === 'WarehouseCheck') {
            $requiredAuth = 'APPROVE_GR_OVERQUANTITY';
        }
        
        $supervisors = \App\Models\User::where('is_active', true)
            ->whereNotNull('telegram_chat_id')
            ->whereJsonContains('custom_authorizations', $requiredAuth)
            ->get();

        $branchName = $this->branch ? $this->branch->name : 'Pusat';
        
        $type = 'Koreksi Stok';
        if ($modelClass === 'PurchaseOrder') {
            $type = 'Purchase Order';
        } elseif ($modelClass === 'WarehouseCheck') {
            $type = 'Pengecekan Gudang (Kelebihan Barang)';
        }
        
        $docNumber = $this->po_number ?? $this->adjustment_number ?? '-';
        if ($modelClass === 'WarehouseCheck' && $this->purchaseOrder) {
            $docNumber = 'Cek PO: ' . $this->purchaseOrder->po_number;
        }
        
        $creatorName = 'System';
        $supplierName = null;
        if ($modelClass === 'PurchaseOrder') {
            $creatorName = $this->creator?->name ?? 'System';
            $supplierName = $this->supplier?->name;
            if ($this->division?->name) {
                $supplierName .= ' (' . $this->division->name . ')';
            }
        } elseif ($modelClass === 'WarehouseCheck') {
            $creatorName = $this->checker?->name ?? 'System';
            $supplierName = $this->purchaseOrder?->supplier?->name;
        } else {
            $creatorName = $this->recorder?->name ?? 'System';
        }
        
        $reasonText = null;
        if ($modelClass === 'PurchaseOrder') {
            $overCount = $this->items()
                ->whereColumn('quantity_ordered', '>', 'quantity_suggested')
                ->where('quantity_suggested', '>', 0)
                ->count();
            if ($overCount > 0) {
                $reasonText = "Terdapat {$overCount} item melebihi saran order (klik Tampilkan Rincian untuk melihat alasan & badge).";
            } elseif (!empty($this->over_order_reason)) {
                $reasonText = "Ada catatan over-order (klik Tampilkan Rincian untuk detail).";
            }
        } elseif ($approval && !empty($approval->notes)) {
            $reasonText = $approval->notes;
        }

        $message = "📄 <b>Permintaan Persetujuan Dokumen</b>\n\n";
        $message .= "<b>Tipe:</b> {$type}\n";
        $message .= "<b>No Dokumen:</b> {$docNumber}\n";
        $message .= "<b>Cabang:</b> {$branchName}\n";
        if ($supplierName) {
            $message .= "<b>Supplier:</b> {$supplierName}\n";
        }
        if ($modelClass === 'PurchaseOrder') {
            $cycleDays = (int) ($this->supplier?->default_inventory_days ?? 14);
            $leadDays = (int) ($this->supplier?->default_lead_time_days ?? 0);
            $leadText = $leadDays > 0 ? " (Lead Time: {$leadDays} hr)" : '';
            $message .= "🔄 <b>Siklus Kunjungan:</b> {$cycleDays} hari{$leadText}\n";
        }
        $message .= "<b>Dibuat oleh:</b> {$creatorName}\n";
        if ($reasonText) {
            $safeReason = htmlspecialchars($reasonText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $message .= "\n📝 <b>Catatan / Alasan:</b>\n<i>{$safeReason}</i>\n";
        }
        if ($modelClass === 'PurchaseOrder') {
            try {
                $risk = app(\App\Services\SuggestedOrderService::class)->summarizePoRisk($this);
                if (($risk['total_count'] ?? 0) > 0 && (($risk['slow_count'] ?? 0) > 0 || ($risk['over_count'] ?? 0) > 0)) {
                    $message .= "\n📊 <b>Analisa Dampak PO:</b>\n";
                    if (($risk['slow_count'] ?? 0) > 0) {
                        $message .= "• Lambat/Belum Laku: <b>{$risk['slow_count']}/{$risk['total_count']} item</b> ({$risk['slow_percent']}% — Rp " . number_format((float)$risk['slow_amount'], 0, ',', '.') . ")\n";
                    }
                    if (($risk['over_count'] ?? 0) > 0) {
                        $message .= "• Melebihi Saran: <b>{$risk['over_count']} item</b> (+" . number_format((float)$risk['over_excess_qty'], 0) . " qty — selisih Rp " . number_format((float)$risk['over_excess_amount'], 0, ',', '.') . ")\n";
                    }
                    $message .= "• Fast Moving: <b>{$risk['healthy_count']} item</b> ({$risk['healthy_percent']}% — Rp " . number_format((float)$risk['healthy_amount'], 0, ',', '.') . ")\n";
                }
            } catch (\Throwable $e) {
                // Skip risk summary if unavailable
            }

            $revisedItems = $this->items()->with('product:id,name')->whereNotNull('revision_status')->get();
            $deletedRevItems = data_get($this->revision_summary, 'deleted_items', []);
            if ($revisedItems->isNotEmpty() || !empty($deletedRevItems)) {
                $message .= "\n🔄 <b>PO Hasil Revisi (Item Berubah):</b>\n";
                foreach ($revisedItems->take(10) as $ri) {
                    $pName = htmlspecialchars((string) ($ri->product?->name ?? 'Produk'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $oldQ = number_format((float) ($ri->previous_qty ?? 0), 0);
                    $newQ = number_format((float) $ri->quantity_ordered, 0);
                    $tag = match ($ri->revision_status) {
                        'revised_rejected' => '✏️ Ex-Ditolak',
                        'added' => '➕ Baru',
                        default => '🔄 Diubah',
                    };
                    $message .= "• [{$tag}] {$pName}: <b>{$oldQ} → {$newQ}</b>\n";
                }
                foreach (array_slice($deletedRevItems, 0, 5) as $di) {
                    $dName = htmlspecialchars((string) ($di['product_name'] ?? 'Produk'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $dQty = number_format((float) ($di['qty'] ?? 0), 0);
                    $message .= "• [🗑️ Dihapus] {$dName} (sebelumnya {$dQty})\n";
                }
            }
        }

        $replyMarkup = null;
        if ($approval) {
            $keyboard = [
                [
                    ['text' => '✅ Setuju', 'callback_data' => "action:approve:{$approval->id}"],
                    ['text' => '❌ Tolak', 'callback_data' => "action:reject:{$approval->id}"]
                ],
                [
                    ['text' => '🔍 Tampilkan Rincian (Review)', 'callback_data' => "action:review:{$approval->id}"]
                ]
            ];
            if ($modelClass === 'PurchaseOrder') {
                $pwaUrl = rtrim((string) (config('app.frontend_url') ?: env('FRONTEND_URL') ?: config('app.url')), '/') . '/pos';
                if (str_starts_with($pwaUrl, 'https://')) {
                    $keyboard[] = [
                        ['text' => '📝 Review & Tandai Item (PWA)', 'url' => $pwaUrl]
                    ];
                }
            }
            $replyMarkup = json_encode(['inline_keyboard' => $keyboard]);
        }

        $sentMessages = [];

        // 1. Send to individuals (Supervisors)
        foreach ($supervisors as $spv) {
            $payload = [
                'chat_id' => $spv->telegram_chat_id,
                'text' => $message,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ];
            if ($replyMarkup) {
                $payload['reply_markup'] = $replyMarkup;
            }
            $response = \Illuminate\Support\Facades\Http::timeout(8)->post("https://api.telegram.org/bot{$token}/sendMessage", $payload);
            if ($response->successful() && $approval) {
                $result = $response->json('result');
                if (isset($result['message_id']) && isset($result['chat']['id'])) {
                    $sentMessages[] = [
                        'chat_id' => $result['chat']['id'],
                        'message_id' => $result['message_id']
                    ];
                }
            }
        }

        // 2. Send to Specific Telegram Group
        $organizationId = $this->organization_id ?? $this->branch?->organization_id ?? \App\Models\Organization::first()?->id;
        if ($organizationId) {
            $org = \App\Models\Organization::find($organizationId);
            if ($org) {
                $groupId = null;
                if ($modelClass === 'PurchaseOrder') {
                    $groupId = $org->telegram_group_po_approval;
                } elseif ($modelClass === 'WarehouseCheck') {
                    $groupId = $org->telegram_group_warehouse_check;
                } else {
                    $groupId = $org->telegram_group_stock_correction;
                }

                if ($groupId) {
                    $payload = [
                        'chat_id' => $groupId,
                        'text' => "👥 <b>Pemberitahuan Grup</b>\n\n" . $message,
                        'parse_mode' => 'HTML',
                        'disable_web_page_preview' => true,
                    ];
                    if ($replyMarkup) {
                        $payload['reply_markup'] = $replyMarkup;
                    }
                    $response = \Illuminate\Support\Facades\Http::timeout(8)->post("https://api.telegram.org/bot{$token}/sendMessage", $payload);
                    if ($response->successful() && $approval) {
                        $result = $response->json('result');
                        if (isset($result['message_id']) && isset($result['chat']['id'])) {
                            $sentMessages[] = [
                                'chat_id' => $result['chat']['id'],
                                'message_id' => $result['message_id']
                            ];
                        }
                    }
                }
            }
        }

        if ($approval && !empty($sentMessages)) {
            $approval->update(['telegram_messages' => $sentMessages]);
        }
    }

    public function approve($userId, $notes = null)
    {
        $approvals = $this->approvals()->where('status', 'pending')->get();
        foreach ($approvals as $approval) {
            $approval->update([
                'status' => 'approved',
                'user_id' => $userId,
                'notes' => $notes,
            ]);
            $this->updateTelegramMessageStatus($approval, 'approve', $userId);
        }
        
        $this->update(['status' => 'approved']);

        if (method_exists($this, 'onApproved')) {
            $this->onApproved();
        }
    }

    public function reject($userId, $notes = null)
    {
        $approvals = $this->approvals()->where('status', 'pending')->get();
        foreach ($approvals as $approval) {
            $approval->update([
                'status' => 'rejected',
                'user_id' => $userId,
                'notes' => $notes,
            ]);
            $this->updateTelegramMessageStatus($approval, 'reject', $userId);
        }
        
        $this->update(['status' => 'rejected']);
    }

    public function cancelPendingApprovals()
    {
        $approvals = $this->approvals()->where('status', 'pending')->get();
        foreach ($approvals as $approval) {
            $approval->update([
                'status' => 'cancelled',
                'notes' => 'Otomatis dibatalkan karena dokumen telah diubah.',
            ]);
            $this->updateTelegramMessageStatus($approval, 'cancel');
        }
    }

    protected function updateTelegramMessageStatus($approval, $action, $userId = null)
    {
        $token = config('services.telegram.bot_token') ?? env('TELEGRAM_BOT_TOKEN');
        if (!$token) return;

        $messages = $approval->telegram_messages;
        if (empty($messages) || !is_array($messages)) return;

        $userName = 'Sistem';
        if ($userId) {
            $user = \App\Models\User::find($userId);
            if ($user) $userName = $user->name;
        } elseif (!empty($approval->notes) && preg_match('/oleh\s+(.+)$/i', $approval->notes, $matches)) {
            $userName = trim($matches[1]);
        }

        $safeUserName = htmlspecialchars($userName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $approvalNotes = $approval->notes;
        $safeNotes = !empty($approvalNotes) ? htmlspecialchars(trim($approvalNotes), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : null;

        $isViaTelegram = !empty($approvalNotes) && str_contains($approvalNotes, 'dari Telegram');
        $channel = $isViaTelegram ? "(via Telegram)" : "(via Sistem)";

        $statusText = "";
        if ($action === 'approve') {
            $statusText = "✅ <b>Disetujui</b> oleh {$safeUserName} {$channel}";
            if ($safeNotes && !$isViaTelegram) {
                $statusText .= "\n📝 <b>Catatan Approval:</b>\n<i>{$safeNotes}</i>";
            }
        } elseif ($action === 'reject') {
            $statusText = "❌ <b>Ditolak</b> oleh {$safeUserName} {$channel}";
            if ($safeNotes && !$isViaTelegram) {
                $statusText .= "\n📝 <b>Catatan Penolakan:</b>\n<i>{$safeNotes}</i>";
            }
        } elseif ($action === 'cancel') {
            $statusText = "🚫 <b>Persetujuan dibatalkan</b> karena dokumen telah diubah.";
        }

        foreach ($messages as $msg) {
            $chatId = $msg['chat_id'] ?? null;
            $messageId = $msg['message_id'] ?? null;
            
            if ($chatId && $messageId) {
                // Fetch the original message text if possible, but Telegram API doesn't allow fetching a single message directly by bot.
                // We will just append the status to a generic text, or better, we can't easily fetch it.
                // Wait! If we use editMessageReplyMarkup with empty markup, it just removes buttons and keeps original text!
                // Let's do that first to remove buttons, then we don't necessarily have to change the text.
                // Actually, editMessageText requires 'text', which would overwrite the original message.
                // To just remove the buttons, we can use `editMessageReplyMarkup`!
                // But the user requested to SEE who approved it.
                // If we must append text, we would need to store the original text too.
                // Or we can just build the original text again?
                // Yes, we can rebuild the original text exactly like in `sendTelegramNotification`!
                
                $branchName = $this->branch ? $this->branch->name : 'Pusat';
                $modelClass = class_basename($this);
                $type = 'Koreksi Stok';
                if ($modelClass === 'PurchaseOrder') $type = 'Purchase Order';
                elseif ($modelClass === 'WarehouseCheck') $type = 'Pengecekan Gudang';
                
                $docNumber = $this->po_number ?? $this->adjustment_number ?? '-';
                
                $creatorName = 'System';
                $supplierName = null;
                if ($modelClass === 'PurchaseOrder') {
                    $creatorName = $this->creator?->name ?? 'System';
                    $supplierName = $this->supplier?->name;
                    if ($this->division?->name) {
                        $supplierName .= ' (' . $this->division->name . ')';
                    }
                } elseif ($modelClass === 'WarehouseCheck') {
                    $creatorName = $this->checker?->name ?? 'System';
                    $supplierName = $this->purchaseOrder?->supplier?->name;
                } else {
                    $creatorName = $this->recorder?->name ?? 'System';
                }

                $reasonText = null;
                if ($modelClass === 'PurchaseOrder' && !empty($this->over_order_reason)) {
                    $reasonText = $this->over_order_reason;
                } elseif (!empty($this->notes)) {
                    $reasonText = $this->notes;
                }

                $baseText = "📄 <b>Permintaan Persetujuan Dokumen</b>\n\n";
                $baseText .= "<b>Tipe:</b> {$type}\n";
                $baseText .= "<b>No Dokumen:</b> {$docNumber}\n";
                $baseText .= "<b>Cabang:</b> {$branchName}\n";
                if ($supplierName) {
                    $baseText .= "<b>Supplier:</b> {$supplierName}\n";
                }
                $baseText .= "<b>Dibuat oleh:</b> {$creatorName}\n";
                if ($reasonText) {
                    $safeReason = htmlspecialchars($reasonText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $baseText .= "\n📝 <b>Catatan / Alasan:</b>\n<i>{$safeReason}</i>\n";
                }
                $baseText .= "\n";
                
                $finalText = $baseText . $statusText;

                \Illuminate\Support\Facades\Http::post("https://api.telegram.org/bot{$token}/editMessageText", [
                    'chat_id' => $chatId,
                    'message_id' => $messageId,
                    'text' => $finalText,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]);
            }
        }
    }
}
