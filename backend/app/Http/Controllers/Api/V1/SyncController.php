<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\Stock;
use App\Models\InventoryLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SyncController extends Controller
{
    private function getUser() {
        return auth()->user() ?? (object)[
            'id' => '00000000-0000-0000-0000-000000000001',
            'organization_id' => \App\Models\Organization::first()->id,
            'branch_id' => '00000000-0000-0000-0000-000000000002',
            'role' => 'MANAGER'
        ];
    }

    private function extractCustomerName($data) {
        $customerName = $data['customer_name'] ?? null;
        $sn = $data['sn'] ?? null;
        if (!$customerName && $sn) {
            $parts = explode('/', $sn);
            if (count($parts) > 1) {
                foreach($parts as $part) {
                    $part = trim($part);
                    if (preg_match('/[A-Za-z]{3,}/', $part) && !preg_match('/^(R\d|B\d|S\d)/i', $part)) {
                        $customerName = str_ireplace('SN:', '', $part);
                        return trim($customerName);
                    }
                }
            }
        }
        return $customerName;
    }

    public function batchSync(Request $request)
    {
        $validated = $request->validate([
            'transactions' => 'required|array|min:1',
            'deviceId' => 'required|string',
            'branchId' => 'required|string',
        ]);

        $user = $this->getUser();
        $syncedIds = [];
        $conflicts = [];
        $ppobData = [];

        foreach ($validated['transactions'] as $txData) {
            try {
                $createdTx = null;
                $pendingPpobItems = [];

                DB::transaction(function () use ($txData, $validated, $user, &$syncedIds, &$createdTx, &$pendingPpobItems) {
                    $existing = Transaction::where('organization_id', $user->organization_id)
                        ->where('local_transaction_id', $txData['localId'])
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {
                        if (!in_array($txData['localId'], $syncedIds)) {
                            $syncedIds[] = $txData['localId'];
                        }
                        return; // return from DB::transaction closure, moving to next item
                    }

                    $rawDate = $txData['transactionDate'] ?? $txData['transaction_date'] ?? $txData['createdAt'] ?? $txData['created_at'] ?? $txData['date'] ?? null;
                    if ($rawDate) {
                        try {
                            $parsedDate = \Carbon\Carbon::parse($rawDate)->setTimezone('Asia/Jakarta');
                            $txDate = $parsedDate->format('Y-m-d H:i:s');
                            $createdAt = $parsedDate->format('Y-m-d H:i:s');
                        } catch (\Exception $e) {
                            $txDate = now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s');
                            $createdAt = now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s');
                        }
                    } else {
                        $txDate = now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s');
                        $createdAt = now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s');
                    }

                    $shiftId = $txData['shiftId'] ?? null;
                    if ($shiftId && (!\Illuminate\Support\Str::isUuid((string) $shiftId) || !\App\Models\Shift::where('id', $shiftId)->exists())) {
                        $shiftId = null;
                    }
                    if (!$shiftId && !empty($txData['terminalId'])) {
                        // 1. Find any open shift on this terminal for this cashier
                        $activeShift = \App\Models\Shift::where('terminal_id', $txData['terminalId'])
                            ->where('user_id', $user->id)
                            ->where('status', 'OPEN')
                            ->first();

                        // 2. Fallback: find shift covering this offline transaction timestamp
                        if (!$activeShift) {
                            $activeShift = \App\Models\Shift::where('terminal_id', $txData['terminalId'])
                                ->where('user_id', $user->id)
                                ->where('start_time', '<=', $txDate)
                                ->where(function ($q) use ($txDate) {
                                    $q->whereNull('end_time')->orWhere('end_time', '>=', $txDate);
                                })
                                ->latest('start_time')
                                ->first();
                        }

                        // 3. Fallback: same cashier & terminal on the same date (handles offline tx made minutes before shift synced online)
                        if (!$activeShift) {
                            $txDay = \Carbon\Carbon::parse($txDate)->toDateString();
                            $activeShift = \App\Models\Shift::where('terminal_id', $txData['terminalId'])
                                ->where('user_id', $user->id)
                                ->whereDate('start_time', $txDay)
                                ->orderBy('start_time')
                                ->first();
                        }

                        if ($activeShift) {
                            $shiftId = $activeShift->id;
                        }
                    }

                    $paymentMethod = $txData['paymentMethod'] ?? 'CASH';
                    $paymentDetails = null;

                    if (isset($txData['payments']) && is_array($txData['payments']) && count($txData['payments']) > 1) {
                        $paymentMethod = 'MULTI';
                        $paymentDetails = $txData['payments'];
                    } else if (isset($txData['payments']) && is_array($txData['payments']) && count($txData['payments']) === 1) {
                        $paymentMethod = $txData['payments'][0]['method'];
                        $paymentDetails = $txData['payments'];
                    }

                    $tx = Transaction::create([
                        'organization_id' => $user->organization_id,
                        'branch_id' => $validated['branchId'],
                        'terminal_id' => $txData['terminalId'] ?? null,
                        'customer_id' => $txData['customerId'] ?? null,
                        'shift_id' => $shiftId,
                        'transaction_type' => $txData['transaction_type'] ?? ($txData['finalAmount'] < 0 ? 'RETURN' : 'SALES'),
                        'transaction_date' => $txDate,
                        'cashier_id' => $user->id,
                        'total_amount' => $txData['totalAmount'],
                        'discount_amount' => $txData['discountAmount'] ?? 0,
                        'manual_discount' => $txData['manualDiscount'] ?? ($txData['discountAmount'] ?? 0),
                        'promo_discount' => $txData['promoDiscount'] ?? 0,
                        'final_amount' => $txData['finalAmount'] ?? $txData['totalAmount'],
                        'payment_method' => $paymentMethod,
                        'payment_details' => $paymentDetails,
                        'bank_id' => $txData['bankId'] ?? null,
                        'received_amount' => min($txData['receivedAmount'] ?? 0, 9999999999999),
                        'change_amount' => min($txData['changeAmount'] ?? 0, 9999999999999),
                        'sync_status' => 'SYNCED',
                        'local_transaction_id' => $txData['localId'],
                        'receipt_number' => $txData['receipt_number'] ?? ('SMI-' . strtoupper(substr(uniqid(), -6))),
                        'created_at' => $createdAt,
                    ]);

                    if (isset($txData['payments']) && is_array($txData['payments'])) {
                        foreach ($txData['payments'] as $payment) {
                            if (($payment['method'] === 'VOUCHER' || $payment['method'] === 'MULTI') && isset($payment['voucherId'])) {
                                \App\Models\Voucher::where('id', $payment['voucherId'])->update([
                                    'is_used' => true,
                                    'used_at' => now(),
                                    'transaction_id' => $tx->id,
                                ]);
                            }

                            // Handle Point Redemption
                            if ($payment['method'] === 'POINT' && isset($payment['points_deducted'])) {
                                $customer = \App\Models\Customer::find($tx->customer_id);
                                if ($customer) {
                                    $customer->deductPoints(
                                        $payment['points_deducted'], 
                                        'REDEMPTION', 
                                        $tx->id, 
                                        "Penukaran Poin di Kasir: #{$tx->receipt_number}"
                                    );
                                }
                            }
                        }
                    }

                    // Update customer points if applicable
                    if ($tx->customer_id) {
                        $customer = \App\Models\Customer::find($tx->customer_id);
                        if ($customer) {
                            $pointConversionRate = 1000;
                            if (auth()->user()) {
                                $pointConversionRate = auth()->user()->organization?->point_conversion_rate ?? 1000;
                            } else {
                                $pointConversionRate = \App\Models\Organization::first()?->point_conversion_rate ?? 1000;
                            }
                            $earnedPoints = floor($tx->final_amount / $pointConversionRate);
                            if ($earnedPoints > 0) {
                                $customer->addPoints($earnedPoints, 'TRANSACTION', $tx->id, "Poin Belanja POS (Offline): #{$tx->receipt_number}");
                            }
                        }
                    }

                    $sortedItems = collect($txData['items'])->sortBy(fn ($i) => $i['productId'] ?? '')->values();
                    foreach ($sortedItems as $item) {
                        $isService = isset($item['isService']) && $item['isService'] === true;
                        $isDigital = !$isService && isset($item['productType']) && $item['productType'] === 'digital';
                        if ($isDigital && abs((float) ($item['quantity'] ?? 1) - 1.0) > 0.0001) {
                            throw new \Exception('Produk PPOB/Digital hanya diperbolehkan Qty = 1 per item.');
                        }

                        // Stock deduction is handled by TransactionItemObserver automatically
                        $txItem = TransactionItem::create([
                            'transaction_id' => $tx->id,
                            'product_id' => $isService ? null : $item['productId'],
                            'service_id' => $isService ? $item['productId'] : null,
                            'quantity' => $isDigital ? 1 : $item['quantity'],
                            'unit_price' => $item['unitPrice'],
                            'discount_per_item' => min((float)$item['unitPrice'], (float)(($item['manualDiscount'] ?? 0) + ($item['discountPerItem'] ?? $item['discount_per_item'] ?? 0))),
                            'promotion_id' => $item['promotionId'] ?? $item['promotion_id'] ?? null,
                            'original_transaction_id' => $item['originalTransactionId'] ?? null,
                        ]);

                        if ($isDigital) {
                            $pendingPpobItems[] = $item;
                        }
                    }

                    $createdTx = $tx;
                    $syncedIds[] = $txData['localId'];
                }); // End of DB::transaction closure

                // Post-commit: External PPOB HTTP calls & Accounting journal (never hold InnoDB row locks)
                if ($createdTx) {
                    foreach ($pendingPpobItems as $item) {
                        $product = \App\Models\Product::find($item['productId']);
                        if ($product && !empty($product->ppob_sku)) {
                            $customerNo = $item['customerNo'] ?? null;
                            if ($customerNo) {
                                $refId = $createdTx->receipt_number;
                                $existingPpobCount = \App\Models\PpobTransaction::where('transaction_id', $createdTx->id)->count();
                                if ($existingPpobCount > 0) {
                                    $refId .= '-' . ($existingPpobCount + 1);
                                }

                                $authUser = auth()->user();
                                $additionalInfo = $authUser ? [$authUser->organization_id ?? 'Toko', $authUser->name] : [];

                                try {
                                    $ppobService = \App\Services\PpobServiceManager::make($product->ppob_provider);
                                    $res = $ppobService->topup($product->ppob_sku, $customerNo, $refId, $additionalInfo);
                                } catch (\Exception $e) {
                                    \Illuminate\Support\Facades\Log::error('PPOB Service Error: ' . $e->getMessage());
                                    $res = ['data' => ['status' => 'Gagal', 'message' => $e->getMessage()]];
                                }

                                $status = $res['data']['status'] ?? 'Pending';
                                $customerName = isset($res['data']) ? $this->extractCustomerName($res['data']) : null;

                                \App\Models\PpobTransaction::create([
                                    'transaction_id' => $createdTx->id,
                                    'provider' => $product->ppob_provider ?? 'digiflazz',
                                    'ref_id' => $refId,
                                    'customer_no' => $customerNo,
                                    'customer_name' => $customerName,
                                    'buyer_sku_code' => $product->ppob_sku,
                                    'price' => ($res['data']['price'] ?? 0) > 0 ? $res['data']['price'] : ($product->cost_price ?? 0),
                                    'status' => $status,
                                    'rc' => $res['data']['rc'] ?? null,
                                    'sn' => $res['data']['sn'] ?? null,
                                    'message' => $res['data']['message'] ?? null,
                                    'raw_response' => json_encode($res),
                                ]);

                                if (!isset($ppobData[$txData['localId']])) {
                                    $ppobData[$txData['localId']] = [];
                                }
                                $ppobData[$txData['localId']][] = [
                                    'productId' => $item['productId'],
                                    'sn' => $res['data']['sn'] ?? null,
                                    'status' => $status,
                                    'message' => $res['data']['message'] ?? null,
                                ];
                            }
                        }
                    }

                    try {
                        $accountingService = new \App\Services\AccountingService();
                        $accountingService->recordTransactionJournal($createdTx);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::error('Post-commit Sync Accounting Error: ' . $e->getMessage());
                    }
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('Sync error for localId ' . $txData['localId'] . ': ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
                $conflicts[] = [
                    'localId' => $txData['localId'],
                    'error' => $e->getMessage()
                ];
            }
        }

        return response()->json([
            'success' => true,
            'syncedIds' => $syncedIds,
            'conflicts' => $conflicts,
            'syncedCount' => count($syncedIds),
            'conflictCount' => count($conflicts),
            'ppobData' => $ppobData,
        ]);
    }
}
