<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Models\Transaction;
use App\Models\CashMovement;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class ShiftController extends Controller
{
    public function getActiveShift(Request $request)
    {
        $terminalId = $request->query('terminal_id');
        $userId = auth()->id();
        $user = auth()->user();
        
        if ($terminalId) {
            $terminal = \App\Models\Terminal::find($terminalId);
            if ($terminal && $user->branch_id !== null && $terminal->branch_id !== $user->branch_id) {
                return response()->json([
                    'status' => 'FORBIDDEN',
                    'message' => 'Akun kasir Anda terdaftar di cabang yang berbeda dengan terminal/kassa ini. Anda tidak diperbolehkan membuka kassa atau melakukan transaksi di kassa milik cabang lain demi keamanan data.'
                ], 403);
            }
        }

        // Daftar shift yang sudah CLOSED hari ini (baik di terminal kassa ini ataupun oleh kasir ini)
        $todayStart = Carbon::today();
        $todayEnd = Carbon::tomorrow()->subSecond();

        $closedQuery = Shift::where('status', 'CLOSED')
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->where(function ($q) use ($terminalId, $userId) {
                if ($terminalId) {
                    $q->where('terminal_id', $terminalId);
                }
                $q->orWhere('user_id', $userId);
            });
        $closedShifts = $closedQuery->pluck('shift_name')->unique()->values()->toArray();
        
        // 1. Check if the user has an open shift anywhere
        $userActive = Shift::where('user_id', $userId)
            ->where('status', 'OPEN')
            ->with(['terminal', 'user'])
            ->first();

        // Check if user has shift on another terminal -> BLOCKED (Strict Anti-Roaming Protection)
        if ($userActive && $terminalId && $userActive->terminal_id !== $terminalId) {
            $otherTerminalName = $userActive->terminal ? $userActive->terminal->name : 'kassa lain';
            return response()->json([
                'status' => 'USER_HAS_OTHER_SHIFT',
                'message' => "Akses Terkunci: Anda masih memiliki shift aktif ({$userActive->shift_name}) di kassa {$otherTerminalName}. Silakan kembali ke kassa tersebut untuk menutup shift Anda terlebih dahulu.",
                'shift' => null,
                'closed_shifts' => $closedShifts
            ]);
        }

        // If user has active shift on THIS terminal:
        if ($userActive) {
            // Check if shift is cross-day (started before today)
            $shiftStartDate = Carbon::parse($userActive->start_time)->startOfDay();
            $todayDate = Carbon::today();
            
            if ($shiftStartDate->lt($todayDate)) {
                $formattedDate = Carbon::parse($userActive->start_time)->translatedFormat('d F Y');
                return response()->json([
                    'status' => 'CROSS_DAY_SHIFT_EXPIRED',
                    'message' => "Peringatan: Shift aktif ({$userActive->shift_name}) dibuka pada tanggal {$formattedDate} dan belum ditutup! Demi integritas laporan keuangan, Anda wajib melakukan TUTUP SHIFT tanggal kemarin terlebih dahulu sebelum membuka shift hari ini.",
                    'shift' => $userActive,
                    'closed_shifts' => $closedShifts
                ]);
            }

            // Ideal case: user is on their correct terminal with their active shift
            return response()->json([
                'status' => 'OK',
                'shift' => $userActive,
                'closed_shifts' => $closedShifts
            ]);
        }

        // User does NOT have an active shift on this terminal or anywhere.
        // Check which shifts are currently OPEN on this terminal by other cashiers (e.g. Kasir 1 is on Shift 1)
        $openShiftsOnTerminal = [];
        if ($terminalId) {
            $openShiftsOnTerminal = Shift::where('terminal_id', $terminalId)
                ->where('status', 'OPEN')
                ->pluck('shift_name')
                ->unique()
                ->values()
                ->toArray();
        }

        // Unavailable shifts for opening = closed shifts + shifts currently open by another cashier
        $unavailableShifts = array_unique(array_merge($closedShifts, $openShiftsOnTerminal));

        // No active shift for this user -> Safe to open new shift
        return response()->json([
            'status' => 'NONE',
            'shift' => null,
            'closed_shifts' => array_values($unavailableShifts),
            'open_shifts' => $openShiftsOnTerminal
        ]);
    }

    public function openShift(Request $request)
    {
        $validated = $request->validate([
            'terminal_id' => 'required|uuid',
            'shift_name' => 'required|string|in:Shift 1,Shift 2',
            'starting_cash' => 'required|numeric|min:0',
        ], [
            'shift_name.in' => 'Pilihan shift hanya diperbolehkan Shift 1 atau Shift 2.'
        ]);

        $user = auth()->user();
        $terminalId = $validated['terminal_id'];
        
        // Ensure cashier branch matches terminal branch
        $terminal = \App\Models\Terminal::find($terminalId);
        if (!$terminal) {
            return response()->json(['message' => 'Terminal tidak ditemukan.'], 404);
        }
        if ($user->branch_id !== null && $terminal->branch_id !== $user->branch_id) {
            return response()->json([
                'message' => "Gagal: Akun kasir Anda terdaftar di cabang yang berbeda dengan terminal/kassa ini. Anda tidak diperbolehkan bertransaksi di kassa ini."
            ], 403);
        }

        // ATOMIC LOCK: Mencegah race condition klik ganda (double-click) pada terminal atau user yang sama
        $lockKey = "lock_open_shift_terminal_{$terminalId}";
        $lock = Cache::lock($lockKey, 5);

        if (!$lock->get()) {
            return response()->json([
                'message' => 'Sistem sedang memproses pembukaan shift untuk kassa ini. Harap tunggu beberapa detik.'
            ], 429);
        }

        try {
            return DB::transaction(function () use ($validated, $user, $terminalId) {
                // Rule 2: Check if the user already has an open shift anywhere (with row lock)
                $userActive = Shift::where('user_id', $user->id)
                    ->where('status', 'OPEN')
                    ->lockForUpdate()
                    ->first();
                    
                if ($userActive) {
                    return response()->json([
                        'message' => "Gagal Buka Shift: Anda tidak bisa membuka shift baru ({$validated['shift_name']}) karena shift sebelumnya ({$userActive->shift_name}) belum ditutup (CLOSED). Harap tutup shift aktif Anda terlebih dahulu.",
                        'shift' => $userActive
                    ], 422);
                }

                // Rule 2: Check if there is already an open shift with the SAME shift_name on this terminal
                $sameShiftActive = Shift::where('terminal_id', $terminalId)
                    ->where('shift_name', $validated['shift_name'])
                    ->where('status', 'OPEN')
                    ->lockForUpdate()
                    ->with('user')
                    ->first();
                    
                if ($sameShiftActive) {
                    $activeUserName = $sameShiftActive->user ? $sameShiftActive->user->name : 'kasir lain';
                    return response()->json([
                        'message' => "Gagal Buka Shift: {$validated['shift_name']} di kassa ini sedang aktif digunakan oleh {$activeUserName}. Harap gunakan nama shift lain.",
                        'shift' => $sameShiftActive
                    ], 422);
                }

                $todayStart = Carbon::today();
                $todayEnd = Carbon::tomorrow()->subSecond();

                // Rule 1: Check if this shift name has already been closed on this terminal today (Option 1: Per Kassa)
                $terminalClosedToday = Shift::where('terminal_id', $terminalId)
                    ->where('shift_name', $validated['shift_name'])
                    ->where('status', 'CLOSED')
                    ->whereBetween('created_at', [$todayStart, $todayEnd])
                    ->with('user')
                    ->first();

                if ($terminalClosedToday) {
                    $closedByName = $terminalClosedToday->user ? $terminalClosedToday->user->name : 'kasir sebelumnya';
                    return response()->json([
                        'message' => "Gagal Buka Shift: {$validated['shift_name']} di kassa ini sudah ditutup hari ini (oleh {$closedByName}). Kassa ini tidak dapat membuka kembali shift yang sama hari ini demi integritas laporan keuangan."
                    ], 422);
                }

                // Rule 1b: Also check if this cashier has already closed this shift name today elsewhere
                $cashierClosedToday = Shift::where('user_id', $user->id)
                    ->where('shift_name', $validated['shift_name'])
                    ->where('status', 'CLOSED')
                    ->whereBetween('created_at', [$todayStart, $todayEnd])
                    ->first();

                if ($cashierClosedToday) {
                    return response()->json([
                        'message' => "Gagal Buka Shift: Anda sudah menutup {$validated['shift_name']} hari ini. Sistem menolak pembukaan kembali shift yang sama pada hari yang sama demi integritas laporan keuangan."
                    ], 422);
                }

                $shift = Shift::create([
                    'user_id' => $user->id,
                    'branch_id' => $user->branch_id,
                    'terminal_id' => $terminalId,
                    'shift_name' => $validated['shift_name'],
                    'start_time' => now(),
                    'starting_cash' => $validated['starting_cash'],
                    'status' => 'OPEN'
                ]);

                // Adopsi transaksi offline (shift_id = NULL) milik kasir & terminal ini pada hari yang sama
                // yang mungkin sudah tersinkron sesaat sebelum shift resmi terbuka di server (mencegah Shift "Unk" & selisih EOD)
                $orphanQuery = Transaction::where('cashier_id', $user->id)
                    ->where('terminal_id', $terminalId)
                    ->whereNull('shift_id')
                    ->whereBetween('transaction_date', [$todayStart, $todayEnd]);

                $earliestOrphanDate = (clone $orphanQuery)->min('transaction_date');
                $adoptedCount = $orphanQuery->update(['shift_id' => $shift->id]);

                if ($adoptedCount > 0 && $earliestOrphanDate && Carbon::parse($earliestOrphanDate)->lt($shift->start_time)) {
                    $shift->update(['start_time' => $earliestOrphanDate]);
                }

                return response()->json([
                    'message' => 'Shift berhasil dibuka.',
                    'shift' => $shift->fresh()
                ]);
            });
        } finally {
            $lock->release();
        }
    }

    public function cashMovement(Request $request)
    {
        $validated = $request->validate([
            'shift_id' => 'required|uuid',
            'terminal_id' => 'required|uuid',
            'type' => 'required|in:CASH_IN,CASH_OUT',
            'amount' => 'required|numeric|min:1',
            'description' => 'required|string|max:255',
        ]);

        $shift = Shift::find($validated['shift_id']);
        if (!$shift || $shift->status !== 'OPEN') {
            return response()->json(['message' => 'Shift tidak aktif atau tidak ditemukan.'], 404);
        }

        DB::beginTransaction();
        try {
            $movement = CashMovement::create([
                'shift_id' => $shift->id,
                'user_id' => auth()->id(),
                'terminal_id' => $validated['terminal_id'],
                'type' => $validated['type'],
                'amount' => $validated['amount'],
                'description' => $validated['description'],
            ]);

            if ($validated['type'] === 'CASH_IN') {
                $shift->total_cash_in += $validated['amount'];
            } else {
                $shift->total_cash_out += $validated['amount'];
            }
            $shift->save();

            DB::commit();

            return response()->json([
                'message' => 'Kas ' . ($validated['type'] === 'CASH_IN' ? 'Masuk' : 'Keluar') . ' berhasil dicatat.',
                'movement' => $movement,
                'shift' => $shift
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mencatat pergerakan kas: ' . $e->getMessage()
            ], 500);
        }
    }

    public function closeShift(Request $request)
    {
        try {
            $validated = $request->validate([
                'shift_id' => 'required|uuid',
                'actual_cash' => 'required|numeric|min:0',
                'notes' => 'nullable|string'
            ]);

            $shift = Shift::find($validated['shift_id']);
            
            if (!$shift) {
                return response()->json(['message' => 'Shift tidak ditemukan.'], 404);
            }
            
            if ($shift->status === 'CLOSED') {
                return response()->json(['message' => 'Shift sudah ditutup sebelumnya.'], 422);
            }

            $shiftData = $this->calculateShiftData($shift);

            $shift->end_time = now();
            $shift->total_cash_sales = $shiftData['cash_sales'];
            $shift->total_card_sales = $shiftData['card_sales'];
            $shift->total_voucher_sales = $shiftData['voucher_sales'];
            $shift->total_cash_returns = $shiftData['cash_returns'];
            $shift->total_card_returns = $shiftData['card_returns'];
            $shift->actual_cash = $validated['actual_cash'];
            
            // Expected cash physical in drawer: Start + Cash In - Cash Out + Cash Sales - Cash Returns
            $expectedCash = $shift->starting_cash + $shift->total_cash_sales - $shift->total_cash_returns + $shift->total_cash_in - $shift->total_cash_out;
            $shift->difference = $shift->actual_cash - $expectedCash;
            $shift->status = 'CLOSED';
            $shift->notes = $validated['notes'] ?? null;
            $shift->save();

            // Load cash movements and branch details for EOD report
            $shift->load(['user', 'terminal', 'cashMovements', 'branch.organization']);
            $shift->expected_cash = $expectedCash;
            $shift->card_sales_by_bank = $shiftData['formatted_card_sales'];
            $shift->returns_detail = $shiftData['return_items'];
            $shift->discount_details = $shiftData['discount_details'];

            return response()->json([
                'message' => 'Shift berhasil ditutup.',
                'shift' => $shift
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal menutup shift: ' . $e->getMessage(),
                'error_detail' => $e->getTraceAsString()
            ], 500);
        }
    }

    public function printEod(Shift $shift)
    {
        $shift->load(['user', 'terminal', 'cashMovements', 'branch.organization']);

        $shiftData = $this->calculateShiftData($shift);

        $expectedCash = $shift->starting_cash + $shiftData['cash_sales'] - $shiftData['cash_returns'] + $shift->total_cash_in - $shift->total_cash_out;

        $shift->expected_cash = $expectedCash;
        if ($shift->actual_cash !== null) {
            $shift->difference = $shift->actual_cash - $expectedCash;
        }
        $shift->total_cash_sales = $shiftData['cash_sales'];
        $shift->total_card_sales = $shiftData['card_sales'];
        $shift->total_voucher_sales = $shiftData['voucher_sales'];
        $shift->total_cash_returns = $shiftData['cash_returns'];
        $shift->total_card_returns = $shiftData['card_returns'];
        $shift->card_sales_by_bank = $shiftData['formatted_card_sales'];
        $shift->returns_detail = $shiftData['return_items'];
        $shift->discount_details = $shiftData['discount_details'];

        return view('print.eod-receipt', compact('shift'));
    }

    /**
     * Efficiently calculate all shift transaction totals and returns with eager loaded relations.
     */
    public function calculateShiftData(Shift $shift)
    {
        $transactions = Transaction::with(['items.product', 'bank'])
            ->where('shift_id', $shift->id)
            ->where('is_voided', false)
            ->get();

        $bankMap = \App\Models\Bank::pluck('name', 'id')->toArray();

        $cash_sales = 0;
        $card_sales = 0;
        $voucher_sales = 0;
        $cash_returns = 0;
        $card_returns = 0;
        $cardSalesByBank = [];
        $returnItems = [];

        foreach ($transactions as $tx) {
            $amount = $tx->final_amount;
            $tx_sales = 0;
            $tx_returns = 0;
            $itemDiscounts = 0;

            foreach ($tx->items as $item) {
                $itemDiscount = (float) ($item->discount_per_item ?? 0);
                $effectivePrice = max(0, (float) $item->unit_price - $itemDiscount);

                if ($item->quantity > 0) {
                    $tx_sales += ($item->quantity * $effectivePrice);
                    $itemDiscounts += ($item->quantity * $itemDiscount);
                } else {
                    $tx_returns += (abs($item->quantity) * $effectivePrice);
                    $returnItems[] = [
                        'product_name' => $item->product ? $item->product->name : 'Unknown Item',
                        'quantity' => abs($item->quantity),
                        'total' => abs($item->quantity * $effectivePrice)
                    ];
                }
            }

            // Kurangkan hanya diskon level transaksi yang belum teralokasi di discount_per_item
            $totalTxDiscount = (float) $tx->manual_discount + (float) $tx->promo_discount;
            $unallocatedDiscount = max(0, $totalTxDiscount - $itemDiscounts);
            $tx_sales -= $unallocatedDiscount;
            if ($tx_sales < 0) $tx_sales = 0;

            // Fallback jika transaksi tidak memiliki items (misal PPOB atau layanan langsung)
            if ($tx->items->isEmpty() && $tx_sales == 0) {
                $tx_sales = (float) $tx->final_amount;
            }

            $method = strtoupper($tx->payment_method);
            
            if ($method === 'CASH' || $method === 'POINT') {
                $cash_sales += ($amount + $tx_returns);
                $cash_returns += $tx_returns;
            } elseif ($method === 'CARD') {
                $card_sales += ($amount + $tx_returns);
                $card_returns += $tx_returns;
                $bankName = $tx->bank ? $tx->bank->name : 'EDC';
                $bankName = trim(preg_replace('/^(Card|QRIS):\s*/i', '', $bankName)) ?: 'EDC';
                if (!isset($cardSalesByBank[$bankName])) $cardSalesByBank[$bankName] = 0;
                $cardSalesByBank[$bankName] += ($amount + $tx_returns);
            } elseif ($method === 'VOUCHER') {
                $voucher_sales += ($amount + $tx_returns);
            } elseif ($method === 'MULTI') {
                $details = $tx->payment_details;
                if (is_string($details)) $details = json_decode($details, true);
                if (is_array($details)) {
                    $cash_amt = collect($details)->where('method', 'CASH')->sum('amount');
                    if ($cash_amt > 0) $cash_amt = max(0, $cash_amt - $tx->change_amount);
                    
                    $voucher_amt = collect($details)->where('method', 'VOUCHER')->sum('amount');
                    $voucher_sales += $voucher_amt;
                    
                    $cash_returns += $tx_returns;
                    $cash_sales += ($cash_amt + $tx_returns);
                    
                    $cardDetails = collect($details)->filter(fn ($d) => in_array(strtoupper($d['method'] ?? ''), ['CARD', 'QRIS', 'DEBIT', 'CREDIT']));
                    foreach ($cardDetails as $c) {
                        $card_sales += $c['amount'];
                        $bankId = $c['bankId'] ?? $c['bank_id'] ?? null;
                        if ($bankId && isset($bankMap[$bankId])) {
                            $bankName = $bankMap[$bankId];
                        } else {
                            $bankName = $c['label'] ?? 'EDC';
                        }
                        $bankName = trim(preg_replace('/^(Card|QRIS):\s*/i', '', $bankName)) ?: 'EDC';
                        if (!isset($cardSalesByBank[$bankName])) $cardSalesByBank[$bankName] = 0;
                        $cardSalesByBank[$bankName] += $c['amount'];
                    }
                }
            }
        }

        $formattedCardSales = [];
        foreach ($cardSalesByBank as $name => $total) {
            $formattedCardSales[] = (object)['name' => $name, 'total_amount' => $total];
        }

        $totalManualDiscount = $transactions->sum('manual_discount');
        $totalPromoDiscount = $transactions->sum('promo_discount');
        $totalPointDeduction = $transactions->sum(function ($tx) {
            $pointPayment = 0.0;
            if (!empty($tx->payment_details)) {
                $details = $tx->payment_details;
                if (is_string($details)) $details = json_decode($details, true);
                if (is_array($details)) {
                    $pointPayment = (float) collect($details)->where('method', 'POINT')->sum('amount');
                }
            } elseif (strtoupper($tx->payment_method) === 'POINT') {
                $pointPayment = (float) $tx->final_amount;
            }
            return $pointPayment;
        });

        return [
            'cash_sales' => $cash_sales,
            'card_sales' => $card_sales,
            'voucher_sales' => $voucher_sales,
            'cash_returns' => $cash_returns,
            'card_returns' => $card_returns,
            'formatted_card_sales' => $formattedCardSales,
            'return_items' => $returnItems,
            'discount_details' => [
                'manual_discount' => $totalManualDiscount,
                'promo_discount' => $totalPromoDiscount,
                'point_deduction' => $totalPointDeduction
            ]
        ];
    }
}
