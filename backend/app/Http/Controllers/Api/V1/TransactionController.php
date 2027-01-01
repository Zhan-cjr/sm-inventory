<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\Stock;
use App\Models\InventoryLog;
use App\Models\StockBatch;
use App\Models\StockBatchDeduction;
use App\Models\Bank;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TransactionController extends Controller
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

    public function store(Request $request)
    {
        // Normalisasi payload jika frontend mengirim camelCase (productId, unitPrice, dll)
        $rawItems = $request->input('items', []);
        if (is_array($rawItems)) {
            $normalizedItems = [];
            foreach ($rawItems as $item) {
                $normalizedItems[] = [
                    'product_id' => $item['product_id'] ?? $item['productId'] ?? null,
                    'quantity' => $item['quantity'] ?? $item['qty'] ?? 1,
                    'unit_price' => $item['unit_price'] ?? $item['unitPrice'] ?? $item['price'] ?? 0,
                    'manual_discount' => $item['manual_discount'] ?? $item['manualDiscount'] ?? 0,
                    'discount_per_item' => $item['discount_per_item'] ?? $item['discountPerItem'] ?? 0,
                    'customer_no' => $item['customer_no'] ?? $item['customerNo'] ?? null,
                    'customer_wa_phone' => $item['customer_wa_phone'] ?? $item['customerWaPhone'] ?? null,
                    'ppob_ref_id' => $item['ppob_ref_id'] ?? $item['ppobRefId'] ?? null,
                    'ppob_cost_price' => $item['ppob_cost_price'] ?? $item['ppobCostPrice'] ?? null,
                    'ppob_customer_name' => $item['ppob_customer_name'] ?? $item['ppobCustomerName'] ?? null,
                    'promotionId' => $item['promotionId'] ?? $item['promotion_id'] ?? null,
                    'originalTransactionId' => $item['originalTransactionId'] ?? $item['original_transaction_id'] ?? null,
                ];
            }
            $request->merge(['items' => $normalizedItems]);
        }
        if ($request->has('paymentMethod') && !$request->has('payment_method')) {
            $request->merge(['payment_method' => $request->input('paymentMethod')]);
        }
        if ($request->has('totalAmount') && !$request->has('total_amount')) {
            $request->merge(['total_amount' => $request->input('totalAmount')]);
        }
        if ($request->has('finalAmount') && !$request->has('final_amount')) {
            $request->merge(['final_amount' => $request->input('finalAmount')]);
        }
        if ($request->has('discountAmount') && !$request->has('discount_amount')) {
            $request->merge(['discount_amount' => $request->input('discountAmount')]);
        }

        $validated = $request->validate([
            'total_amount' => 'required|numeric',
            'discount_amount' => 'nullable|numeric',
            'final_amount' => 'required|numeric',
            'payment_method' => 'required|string',
            'customer_id' => 'nullable|uuid|exists:customers,id',
            'items' => 'required|array',
            'items.*.product_id' => 'required|uuid',
            'items.*.quantity' => 'required|numeric|not_in:0',
            'items.*.unit_price' => 'required|numeric',
            'items.*.discount_per_item' => 'nullable|numeric',
            'items.*.customer_no' => 'nullable|string',
            'items.*.ppob_ref_id' => 'nullable|string',
            'items.*.ppob_cost_price' => 'nullable|numeric',
            'items.*.ppob_customer_name' => 'nullable|string',
            'items.*.promotionId' => 'nullable|uuid',
        ]);

        $user = $this->getUser();
        $terminalId = $request->input('terminal_id') ?? $request->header('X-Terminal-Id') ?? null;
        $resolvedShiftId = $request->input('shift_id') ?? null;
        if (empty($resolvedShiftId)) {
            $openShiftQuery = \App\Models\Shift::where('user_id', $user->id)
                ->where('status', 'OPEN');
            if (!empty($terminalId)) {
                $openShiftQuery->where('terminal_id', $terminalId);
            }
            $resolvedShiftId = $openShiftQuery->latest('start_time')->value('id');
        }
        if (empty($resolvedShiftId)) {
            return response()->json([
                'message' => 'Tidak ada shift aktif (OPEN) untuk kasir/terminal ini. Harap buka shift terlebih dahulu.'
            ], 422);
        }

        $transaction = null;

        try {
            DB::transaction(function () use ($validated, $user, $request, $terminalId, $resolvedShiftId, &$transaction) {
                $paymentMethod = $validated['payment_method'] ?? 'CASH';
                $paymentDetails = null;
                $requestPayments = $request->input('payments');

                if (is_array($requestPayments) && count($requestPayments) > 1) {
                    $paymentMethod = 'MULTI';
                    $paymentDetails = $requestPayments;
                } else if (is_array($requestPayments) && count($requestPayments) === 1) {
                    $paymentMethod = $requestPayments[0]['method'];
                    $paymentDetails = $requestPayments;
                }

                // Validasi minimal transaksi bank / QRIS
                $bankId = $request->input('bankId') ?? $request->input('bank_id');
                if ($bankId) {
                    $bank = Bank::find($bankId);
                    if ($bank && $bank->min_transaction_amount > 0) {
                        $paidForBank = (float) ($request->input('receivedAmount') ?? $request->input('received_amount') ?? $validated['final_amount']);
                        if ($paidForBank < (float) $bank->min_transaction_amount) {
                            throw new \Exception("Nominal pembayaran via {$bank->name} minimal Rp " . number_format($bank->min_transaction_amount, 0, ',', '.') . "!");
                        }
                    }
                }
                if (is_array($requestPayments)) {
                    foreach ($requestPayments as $p) {
                        $pBankId = $p['bankId'] ?? $p['bank_id'] ?? null;
                        if (!empty($pBankId)) {
                            $bank = Bank::find($pBankId);
                            if ($bank && $bank->min_transaction_amount > 0 && ((float) ($p['amount'] ?? 0)) < (float) $bank->min_transaction_amount) {
                                throw new \Exception("Nominal porsi pembayaran via {$bank->name} minimal Rp " . number_format($bank->min_transaction_amount, 0, ',', '.') . "!");
                            }
                        }
                    }
                }

                $receivedAmount = (float) ($request->input('received_amount') ?? $request->input('receivedAmount') ?? $validated['final_amount']);
                $changeAmount = (float) ($request->input('change_amount') ?? $request->input('changeAmount') ?? 0);
                $shiftId = $resolvedShiftId;
                $txType = $request->input('transaction_type', 'SALES');

                $transaction = Transaction::create([
                    'organization_id' => $user->organization_id,
                    'branch_id' => $user->branch_id,
                    'customer_id' => $validated['customer_id'] ?? null,
                    'terminal_id' => $terminalId,
                    'shift_id' => $shiftId,
                    'transaction_type' => $txType,
                    'transaction_date' => now(),
                    'cashier_id' => $user->id,
                    'total_amount' => $validated['total_amount'] ?? 0,
                    'discount_amount' => $validated['discount_amount'] ?? 0,
                    'manual_discount' => $request->input('manualDiscount', $request->input('manual_discount', $validated['discount_amount'] ?? 0)),
                    'promo_discount' => $request->input('promoDiscount', $request->input('promo_discount', 0)),
                    'final_amount' => $validated['final_amount'] ?? 0,
                    'payment_method' => $paymentMethod,
                    'payment_details' => $paymentDetails,
                    'bank_id' => $bankId,
                    'received_amount' => $receivedAmount,
                    'change_amount' => $changeAmount,
                    'sync_status' => 'SYNCED',
                    'receipt_number' => $request->receipt_number ?? ('SMI-' . strtoupper(substr(uniqid(), -6))),
                ]);

                if (is_array($requestPayments)) {
                    foreach ($requestPayments as $payment) {
                        if (($payment['method'] === 'VOUCHER' || $payment['method'] === 'MULTI') && isset($payment['voucherId'])) {
                            \App\Models\Voucher::where('id', $payment['voucherId'])->update([
                                'is_used' => true,
                                'used_at' => now(),
                                'transaction_id' => $transaction->id,
                            ]);
                        }
                        
                        // Handle Point Redemption
                        if ($payment['method'] === 'POINT' && isset($payment['points_deducted'])) {
                            $org = \App\Models\Organization::find($user->organization_id);
                            if (!$org || !$org->point_redemption_enabled) {
                                throw new \Exception('Penukaran poin saat ini dinonaktifkan oleh Perusahaan.');
                            }

                            $minPoints = $org->minimum_points_to_redeem ?? 100;
                            if ($payment['points_deducted'] < $minPoints) {
                                throw new \Exception("Minimal penukaran poin adalah {$minPoints} poin.");
                            }

                            $customer = \App\Models\Customer::find($transaction->customer_id);
                            if ($customer) {
                                $customer->deductPoints(
                                    $payment['points_deducted'], 
                                    'REDEMPTION', 
                                    $transaction->id, 
                                    "Penukaran Poin di Kasir: #{$transaction->receipt_number}"
                                );
                            }
                        }
                    }
                }

                // Update customer points if applicable
                if ($transaction->customer_id) {
                    $customer = \App\Models\Customer::find($transaction->customer_id);
                    if ($customer) {
                        $pointConversionRate = $user->organization?->point_conversion_rate ?? 1000;
                        $earnedPoints = floor($transaction->final_amount / $pointConversionRate);
                        if ($earnedPoints > 0) {
                            $customer->addPoints($earnedPoints, 'TRANSACTION', $transaction->id, "Poin Belanja POS: #{$transaction->receipt_number}");
                        }
                    }
                }

                $sortedItems = collect($validated['items'])->sortBy('product_id')->values();
                $productIds = $sortedItems->pluck('product_id')->unique();
                $productsMap = \App\Models\Product::with(['assemblies', 'conversions'])
                    ->whereIn('id', $productIds)
                    ->get()
                    ->keyBy('id');

                foreach ($sortedItems as $item) {
                    $product = $productsMap->get($item['product_id']);
                    if ($product && $product->product_type === 'digital' && abs((float) ($item['quantity'] ?? 1) - 1.0) > 0.0001) {
                        throw new \Exception("Produk PPOB/Digital ({$product->name}) hanya diperbolehkan Qty = 1 per transaksi.");
                    }

                    $txItem = TransactionItem::create([
                        'transaction_id' => $transaction->id,
                        'product_id' => $item['product_id'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'discount_per_item' => min((float)$item['unit_price'], (float)($item['discountPerItem'] ?? $item['discount_per_item'] ?? 0)),
                        'promotion_id' => $item['promotionId'] ?? $item['promotion_id'] ?? null,
                        'original_transaction_id' => $item['originalTransactionId'] ?? $item['original_transaction_id'] ?? null,
                    ]);

                    // Check Assembly (using in-memory relation, no extra query)
                    if ($product && $product->assemblies && $product->assemblies->isNotEmpty()) {
                        foreach ($product->assemblies as $assembly) {
                            TransactionItem::create([
                                'transaction_id' => $transaction->id,
                                'product_id' => $assembly->child_product_id,
                                'quantity' => $assembly->quantity * $item['quantity'],
                                'unit_price' => 0,
                                'discount_per_item' => 0,
                                'is_assembly_component' => true,
                                'assembly_parent_id' => $product->id,
                            ]);
                        }
                    }

                    if ($product && $product->product_type === 'digital' && !empty($product->ppob_sku)) {
                        $customerNo = $item['customer_no'] ?? null;
                        if ($customerNo) {
                            // Smart Cooldown Guard: Cegah transaksi ganda jika nomor & SKU sama masih 'Pending' dalam 5 menit terakhir
                            $recentPendingPpob = \App\Models\PpobTransaction::where('customer_no', $customerNo)
                                ->where('buyer_sku_code', $product->ppob_sku)
                                ->where('status', 'Pending')
                                ->where('created_at', '>=', now()->subMinutes(5))
                                ->latest()
                                ->first();

                            if ($recentPendingPpob) {
                                $pendingRef = $recentPendingPpob->ref_id;
                                throw new \Exception("Nomor {$customerNo} sedang dalam proses pengisian {$product->name} (No Ref: {$pendingRef}). Mohon tunggu status selesai dan silahkan cek di pos kasir anda di menu PPOB(F12)");
                            }

                            $user = auth()->user();
                            $additionalInfo = $user ? [$user->organization_id ?? 'Toko', $user->name] : [];
                            $isInqPay = ($product->ppob_trx_type ?? 'topup') === 'inq_pay';

                            if ($isInqPay) {
                                $ppobRefId = $item['ppob_ref_id'] ?? null;
                                if (empty($ppobRefId)) {
                                    throw new \App\Exceptions\PpobFailedException(
                                        "Produk {$product->name} memerlukan proses Inquiry (Cek Paket) terlebih dahulu sebelum pembayaran.",
                                        [
                                            'product_id' => $product->id,
                                            'product_name' => $product->name,
                                            'customer_no' => $customerNo,
                                            'provider_message' => 'Referensi Inquiry (ppob_ref_id) tidak ditemukan.',
                                        ]
                                    );
                                }
                                $refId = $ppobRefId;
                            } else {
                                $refId = $transaction->receipt_number;
                                $existingPpobCount = \App\Models\PpobTransaction::where('transaction_id', $transaction->id)->count();
                                if ($existingPpobCount > 0) {
                                    $refId .= '-' . ($existingPpobCount + 1);
                                }
                            }

                            try {
                                $ppobService = \App\Services\PpobServiceManager::make($product->ppob_provider);
                                if ($isInqPay && $ppobService instanceof \App\Contracts\PpobInqPayInterface) {
                                    $res = $ppobService->pay($product->ppob_sku, $customerNo, $refId, $additionalInfo);
                                } else {
                                    $res = $ppobService->topup($product->ppob_sku, $customerNo, $refId, $additionalInfo);
                                }
                            } catch (\Exception $e) {
                                \Illuminate\Support\Facades\Log::error('PPOB Service Error: ' . $e->getMessage());
                                $res = ['data' => ['status' => 'Gagal', 'message' => $e->getMessage()]];
                            }

                            $status = 'Pending';
                            if (isset($res['data']['status'])) {
                                $status = $res['data']['status'];
                            }
                            
                            $customerName = isset($res['data']) ? $this->extractCustomerName($res['data']) : null;
                            if (empty($customerName) && !empty($item['ppob_customer_name'])) {
                                $customerName = $item['ppob_customer_name'];
                            }
                            
                            // Pre-Flight Check: Jika provider langsung merespon Gagal (Nomor Salah / Gangguan / Saldo Kurang),
                            // batalkan seluruh transaksi agar kasir tidak perlu mem-void dan laci kasir tidak selisih!
                            if (strtolower($status) === 'gagal') {
                                $providerMsg = $res['data']['message'] ?? 'Pengisian ditolak oleh operator/provider.';
                                throw new \App\Exceptions\PpobFailedException(
                                    "Pengisian {$product->name} Gagal: {$providerMsg}",
                                    [
                                        'product_id' => $product->id,
                                        'product_name' => $product->name,
                                        'customer_no' => $customerNo,
                                        'provider_message' => $providerMsg,
                                    ]
                                );
                            }

                            $customerWaPhone = $item['customer_wa_phone'] ?? null;
                            $resolvedCostPrice = ($isInqPay && isset($item['ppob_cost_price']) && (float) $item['ppob_cost_price'] > 0)
                                ? (float) $item['ppob_cost_price']
                                : (($res['data']['price'] ?? 0) > 0 ? $res['data']['price'] : ($product->cost_price ?? 0));

                            \App\Models\PpobTransaction::create([
                                'transaction_id' => $transaction->id,
                                'provider' => $product->ppob_provider ?? 'digiflazz',
                                'ref_id' => $refId,
                                'customer_no' => $customerNo,
                                'customer_name' => $customerName,
                                'customer_wa_phone' => $customerWaPhone,
                                'buyer_sku_code' => $product->ppob_sku,
                                'price' => $resolvedCostPrice,
                                'status' => $status,
                                'rc' => $res['data']['rc'] ?? null,
                                'sn' => $res['data']['sn'] ?? null,
                                'message' => $res['data']['message'] ?? null,
                                'raw_response' => json_encode($res)
                            ]);
                        }
                    }
                }

            });

            // Post-commit: Accounting journal & cache invalidation outside DB::transaction to keep stock row locks brief
            try {
                $accountingService = new \App\Services\AccountingService();
                $accountingService->recordTransactionJournal($transaction);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Post-commit Accounting Error for TX ' . $transaction->id . ': ' . $e->getMessage());
            }

            try {
                Cache::tags(['inventory', "branch:{$user->branch_id}"])->flush();
            } catch (\Throwable $e) {
                // Ignore if cache driver does not support tags
            }

            // Broadcast the new transaction to the branch channel
            event(new \App\Events\TransactionCreated($transaction->branch_id, [
                'id' => $transaction->id,
                'receipt_number' => $transaction->receipt_number,
                'transaction_date' => $transaction->transaction_date,
                'total_amount' => $transaction->total_amount,
                'final_amount' => $transaction->final_amount,
            ]));

            return response()->json([
                'success' => true,
                'message' => 'Transaction created successfully',
                'transaction' => [
                    'id' => $transaction->id,
                    'receipt_number' => $transaction->receipt_number,
                    'transaction_date' => $transaction->transaction_date,
                    'total_amount' => $transaction->total_amount,
                    'final_amount' => $transaction->final_amount,
                ]
            ], 201);

        } catch (\App\Exceptions\PpobFailedException $e) {
            Log::warning('PPOB Pre-flight Rejected: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => 'PPOB_FAILED',
                'message' => $e->getMessage(),
                'failed_item' => $e->getFailedItem(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Transaction creation failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 422);
        }
    }

    private function refreshPendingPpobTransactions($transaction)
    {
        if (!$transaction || !$transaction->ppobTransactions) return;

        $hasPending = false;
        $ppobServices = [];

        foreach ($transaction->ppobTransactions as $ppob) {
            if ($ppob->status === 'Pending') {
                if (!isset($ppobServices[$ppob->provider])) {
                    $ppobServices[$ppob->provider] = \App\Services\PpobServiceManager::make($ppob->provider);
                }
                $hasPending = true;

                $res = $ppobServices[$ppob->provider]->checkStatus($ppob->buyer_sku_code, $ppob->customer_no, $ppob->ref_id);

                if (isset($res['data'])) {
                    $newStatus = $res['data']['status'] ?? 'Pending';
                    if ($newStatus !== 'Pending') {
                        $updateData = [
                            'status' => $newStatus,
                            'sn' => $res['data']['sn'] ?? $ppob->sn,
                            'rc' => $res['data']['rc'] ?? $ppob->rc,
                            'message' => $res['data']['message'] ?? $ppob->message,
                            'raw_response' => json_encode($res),
                        ];
                        
                        $customerName = $this->extractCustomerName($res['data']);
                        if ($customerName) {
                            $updateData['customer_name'] = $customerName;
                        }
                        
                        $ppob->update($updateData);
                    }
                }
            }
        }

        if ($hasPending) {
            $transaction->load('ppobTransactions');
        }
    }

    public function getLatestTransaction(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $terminalId = $request->header('X-Terminal-ID');
        
        $query = Transaction::where('branch_id', $user->branch_id)
            ->with(['items.product', 'ppobTransactions']);
            
        if ($terminalId) {
            $query->where('terminal_id', $terminalId);
        }

        $transaction = $query->latest('created_at')->first();

        if (!$transaction) {
            return response()->json(['message' => 'Belum ada transaksi di kassa ini.'], 404);
        }

        $this->refreshPendingPpobTransactions($transaction);

        return response()->json($transaction);
    }

    public function getTransactionByReceipt($receipt)
    {
        $transaction = Transaction::where('id', $receipt)
            ->orWhere('receipt_number', $receipt)
            ->orWhere('local_transaction_id', $receipt)
            ->with(['items.product', 'ppobTransactions'])
            ->first();

        if (!$transaction) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        $returnsMap = \App\Models\TransactionItem::where('original_transaction_id', $transaction->id)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as total_returned')
            ->pluck('total_returned', 'product_id');

        foreach ($transaction->items as $item) {
            $returnedQuantity = $returnsMap->get($item->product_id, 0);
            $item->returned_quantity = abs($returnedQuantity);
        }

        $this->refreshPendingPpobTransactions($transaction);

        return response()->json($transaction);
    }

    public function getTodayPpobTransactions(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $branchId = $user->branch_id;
        $todayStart = \Carbon\Carbon::today()->startOfDay();
        $todayEnd = \Carbon\Carbon::today()->endOfDay();

        $transactions = Transaction::where('branch_id', $branchId)
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->whereHas('ppobTransactions')
            ->with(['ppobTransactions', 'items.product', 'cashier'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($transactions);
    }

    public function checkPpobStatus(Request $request, $ppobTransactionId)
    {
        $user = $request->user();
        $ppob = \App\Models\PpobTransaction::with('transaction.items.product')->find($ppobTransactionId);

        if (!$ppob) {
            return response()->json(['message' => 'PPOB Transaction not found'], 404);
        }

        if ($user && $ppob->transaction && $ppob->transaction->branch_id !== $user->branch_id && !in_array(strtoupper($user->role), ['ADMIN', 'SUPER_ADMIN', 'SUPERADMIN'])) {
            return response()->json(['message' => 'Unauthorized: Transaksi ini milik cabang lain'], 403);
        }

        if ($ppob->status !== 'Pending') {
            return response()->json([
                'message' => 'Status is already updated',
                'data' => $ppob
            ]);
        }

        $ppobService = \App\Services\PpobServiceManager::make($ppob->provider);
        $res = $ppobService->checkStatus($ppob->buyer_sku_code, $ppob->customer_no, $ppob->ref_id);

        if (isset($res['data'])) {
            $newStatus = $res['data']['status'] ?? 'Pending';
            if ($newStatus !== 'Pending') {
                $updateData = [
                    'status' => $newStatus,
                    'sn' => $res['data']['sn'] ?? $ppob->sn,
                    'rc' => $res['data']['rc'] ?? $ppob->rc,
                    'message' => $res['data']['message'] ?? $ppob->message,
                    'raw_response' => json_encode($res),
                ];
                
                $customerName = $this->extractCustomerName($res['data']);
                if ($customerName) {
                    $updateData['customer_name'] = $customerName;
                }
                
                $ppob->update($updateData);

                $branchId = $ppob->transaction?->branch_id ?? $user?->branch_id;
                if ($branchId) {
                    event(new \App\Events\PpobStatusUpdated($branchId, $ppob->fresh()->load('transaction.items.product')));
                }
            }
        }

        return response()->json([
            'message' => 'Status checked successfully',
            'data' => $ppob->fresh()
        ]);
    }

    /**
     * Refund dana PPOB yang gagal ke konsumen (Tunai Laci atau Non-Tunai Transfer).
     * Jika Tunai: mencatat CashMovement CASH_OUT pada shift aktif kasir yang bertugas,
     * sehingga target cash laci saat close shift otomatis berkurang dan tidak selisih!
     */
    public function refundPpobTransaction(Request $request, $ppobTransactionId)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'refund_method' => 'required|in:CASH,TRANSFER,EWALLET',
            'notes' => 'nullable|string|max:255',
            'terminal_id' => 'nullable|string',
        ]);

        $ppob = \App\Models\PpobTransaction::with(['transaction.items.product'])->find($ppobTransactionId);
        if (!$ppob) {
            return response()->json(['message' => 'Transaksi PPOB tidak ditemukan'], 404);
        }

        // Validasi kepemilikan cabang ketat
        $branchId = $ppob->transaction?->branch_id ?? $user->branch_id;
        if ($branchId !== $user->branch_id && !in_array(strtoupper($user->role), ['ADMIN', 'SUPER_ADMIN', 'SUPERADMIN'])) {
            return response()->json(['message' => 'Unauthorized: Transaksi ini milik cabang lain'], 403);
        }

        // Hanya transaksi berstatus Gagal yang bisa direfund
        if (strtolower($ppob->status) !== 'gagal') {
            return response()->json(['message' => 'Hanya transaksi berstatus Gagal yang dapat direfund'], 422);
        }

        if ($ppob->refund_status === 'REFUNDED') {
            return response()->json(['message' => 'Transaksi PPOB ini sudah pernah direfund sebelumnya'], 422);
        }

        // Tentukan nominal refund: ambil dari harga jual item transaksi, atau fallback ke price
        $refundAmount = 0;
        if ($ppob->transaction && $ppob->transaction->items) {
            $matchedItem = $ppob->transaction->items->first(function ($item) use ($ppob) {
                return $item->product && $item->product->ppob_sku === $ppob->buyer_sku_code;
            });
            if ($matchedItem) {
                $refundAmount = (float) $matchedItem->unit_price;
            }
        }
        if ($refundAmount <= 0) {
            $refundAmount = (float) $ppob->price;
        }

        return DB::transaction(function () use ($ppob, $validated, $user, $refundAmount, $branchId, $request) {
            $shift = null;
            $terminalId = $validated['terminal_id'] ?? $request->header('X-Terminal-Id');
            
            // Cari shift OPEN milik kasir saat ini di cabang ini
            $shiftQuery = \App\Models\Shift::where('branch_id', $user->branch_id)
                ->where('user_id', $user->id)
                ->where('status', 'OPEN');
            if ($terminalId) {
                $shiftQuery->where('terminal_id', $terminalId);
            }
            $shift = $shiftQuery->latest()->first();

            // Fallback: jika kasir berganti tapi terminal sama
            if (!$shift && $terminalId) {
                $shift = \App\Models\Shift::where('branch_id', $user->branch_id)
                    ->where('terminal_id', $terminalId)
                    ->where('status', 'OPEN')
                    ->latest()
                    ->first();
            }

            $origTx = $ppob->transaction;
            $refundMethod = strtoupper($validated['refund_method'] ?? 'CASH');

            // 1. Terbitkan Transaksi Retur / Refund Penjualan agar tercatat resmi di Laporan Penjualan Per Kassa & EOD
            $returnReceiptNumber = 'RET-' . ($origTx?->receipt_number ?? 'PPOB-' . date('ymdHis'));
            $existingRetTx = \App\Models\Transaction::where('receipt_number', $returnReceiptNumber)->first();

            if (!$existingRetTx) {
                $returnTx = \App\Models\Transaction::create([
                    'organization_id' => $origTx?->organization_id ?? $user->organization_id,
                    'branch_id' => $branchId,
                    'terminal_id' => $shift?->terminal_id ?? $origTx?->terminal_id,
                    'shift_id' => $shift?->id ?? $origTx?->shift_id,
                    'transaction_type' => 'RETURN',
                    'transaction_date' => now(),
                    'cashier_id' => $user->id,
                    'customer_id' => $origTx?->customer_id,
                    'total_amount' => -$refundAmount,
                    'discount_amount' => 0,
                    'manual_discount' => 0,
                    'promo_discount' => 0,
                    'final_amount' => -$refundAmount,
                    'payment_method' => $refundMethod,
                    'received_amount' => -$refundAmount,
                    'change_amount' => 0,
                    'payment_details' => [
                        [
                            'label' => $refundMethod === 'CASH' ? 'Tunai' : $refundMethod,
                            'amount' => -$refundAmount,
                            'method' => $refundMethod,
                            'bankId' => null,
                        ]
                    ],
                    'receipt_number' => $returnReceiptNumber,
                    'sync_status' => 'SYNCED',
                ]);

                $origItem = $origTx?->items?->first();
                \App\Models\TransactionItem::create([
                    'transaction_id' => $returnTx->id,
                    'original_transaction_id' => $origTx?->id,
                    'product_id' => $origItem?->product_id,
                    'quantity' => -1,
                    'unit_price' => $refundAmount,
                    'discount_per_item' => 0,
                ]);
            }

            // 2. Jika refund tunai dan ada shift aktif, update total_cash_returns agar seimbang di EOD
            if ($shift && $refundMethod === 'CASH') {
                $shift->total_cash_returns = ($shift->total_cash_returns ?? 0) + $refundAmount;
                $shift->save();
            }

            $ppob->update([
                'refund_status' => 'REFUNDED',
                'refund_method' => $refundMethod,
                'refund_amount' => $refundAmount,
                'refunded_by' => $user->id,
                'refunded_at' => now(),
                'refund_notes' => $validated['notes'] ?? null,
            ]);

            // Broadcast status terupdate ke WebSocket cabang ini
            event(new \App\Events\PpobStatusUpdated($branchId, $ppob->fresh()->load('transaction.items.product')));

            return response()->json([
                'success' => true,
                'message' => 'Pengembalian dana PPOB berhasil diproses dan tercatat sebagai Retur Penjualan.',
                'data' => $ppob->fresh(),
                'return_transaction_recorded' => true,
            ]);
        });
    }

    /**
     * Perform PPOB Inquiry (INQ) for dynamic-price products like Omni Channel Telkomsel.
     * Generates a ref_id that MUST be reused on checkout PAY.
     */
    public function inquiryPpob(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'required|uuid|exists:products,id',
            'customer_no' => 'required|string|max:100',
            'ref_id' => 'nullable|string|max:100',
        ]);

        $product = \App\Models\Product::find($validated['product_id']);
        if (!$product || $product->product_type !== 'digital' || empty($product->ppob_sku)) {
            return response()->json([
                'success' => false,
                'message' => 'Produk bukan merupakan produk digital/PPOB yang valid.',
            ], 422);
        }

        $customerNo = trim($validated['customer_no']);
        $user = $this->getUser();
        $additionalInfo = $user ? [$user->organization_id ?? 'Toko', $user->name] : [];

        // Reuse POS-generated receipt_number (e.g. CAB-XXXXXX) if provided so INQ, PAY, ppob_transactions.ref_id, and receipt_number are identical
        $refId = !empty($validated['ref_id'])
            ? trim($validated['ref_id'])
            : ('SMI-' . strtoupper(substr(uniqid(), -6)));

        try {
            $ppobService = \App\Services\PpobServiceManager::make($product->ppob_provider);
            if (!($ppobService instanceof \App\Contracts\PpobInqPayInterface)) {
                return response()->json([
                    'success' => false,
                    'message' => "Provider {$product->ppob_provider} tidak mendukung metode Inquiry (INQ).",
                ], 422);
            }

            $res = $ppobService->inquiry($product->ppob_sku, $customerNo, $refId, $additionalInfo);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('PPOB Inquiry Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Gagal melakukan inquiry ke provider: ' . $e->getMessage(),
            ], 500);
        }

        $data = $res['data'] ?? [];
        if (strtolower((string) ($data['status'] ?? '')) !== 'sukses') {
            return response()->json([
                'success' => false,
                'message' => $data['message'] ?? 'Inquiry gagal diproses oleh provider.',
                'rc' => $data['rc'] ?? null,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'ref_id' => $data['ref_id'] ?? $refId,
                'target_no' => $data['target_no'] ?? $customerNo,
                'product_name' => $data['product_name'] ?? $product->name,
                'base_price' => (float) ($data['base_price'] ?? 0),
                'admin_fee' => (float) ($data['admin_fee'] ?? 0),
                'selling_price' => (float) ($data['selling_price'] ?? 0),
                'cost_price' => (float) ($data['cost_price'] ?? 0),
                'store_profit' => (float) ($data['store_profit'] ?? 0),
                'sn' => $data['sn'] ?? '',
                'raw_message' => $data['raw_message'] ?? ($data['message'] ?? ''),
            ],
        ]);
    }
}
