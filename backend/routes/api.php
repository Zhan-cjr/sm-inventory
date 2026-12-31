<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\TransactionController;

use App\Http\Controllers\Api\V1\EcommerceController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\PosDeviceController;
use App\Http\Controllers\Api\V1\AuthorizationController;
use App\Http\Controllers\Api\V1\StockOpnameApiController;

// E-Commerce Routes
Route::prefix('v1/ecommerce')->group(function () {
    Route::get('settings', [EcommerceController::class, 'getSettings']);
    Route::get('products', [EcommerceController::class, 'getProducts']);
    Route::get('check-price', [EcommerceController::class, 'checkPrice']);
    Route::get('nearest-branch', [EcommerceController::class, 'findNearestBranch']);
    Route::get('branches', [EcommerceController::class, 'getBranches']);
    Route::post('orders', [EcommerceController::class, 'createOrder']);
    Route::post('shipping-rates', [EcommerceController::class, 'getShippingRates']);
    Route::post('orders/{id}/refresh-payment', [EcommerceController::class, 'refreshPaymentToken']);
    Route::post('orders/{id}/check-status', [EcommerceController::class, 'checkPaymentStatus']);
    Route::get('orders/{id}/tracking', [EcommerceController::class, 'trackOrder']);
    Route::post('payment/notification', [EcommerceController::class, 'paymentNotification']);
    Route::post('members', [EcommerceController::class, 'registerMember'])->middleware('throttle:10,1');
    Route::post('members/login', [EcommerceController::class, 'memberLogin'])->middleware('throttle:15,1');
    Route::get('kiosk/check-points', [EcommerceController::class, 'checkKioskPoints'])->middleware('throttle:30,1');
    Route::get('members/history', [EcommerceController::class, 'getMemberHistory']);
    Route::get('members/profile', [EcommerceController::class, 'getMemberProfile']);
    Route::post('members/forgot-password', [EcommerceController::class, 'forgotPassword'])->middleware('throttle:10,1');
    Route::post('members/reset-password', [EcommerceController::class, 'resetPassword'])->middleware('throttle:10,1');
    Route::get('members/notifications', [EcommerceController::class, 'getNotifications']);
    Route::post('members/notifications/{id}/read', [EcommerceController::class, 'markNotificationRead']);
    Route::post('members/notifications/read-all', [EcommerceController::class, 'markAllNotificationsRead']);
    Route::put('customer/profile', [EcommerceController::class, 'updateMemberProfile']);
    
    // Address Book & Logistics
    Route::get('areas/search', [EcommerceController::class, 'searchShippingAreas']);
    Route::get('customers/addresses', [EcommerceController::class, 'getCustomerAddresses']);
    Route::post('customers/addresses', [EcommerceController::class, 'addCustomerAddress']);
    Route::put('customers/addresses/{id}/set-primary', [EcommerceController::class, 'setPrimaryCustomerAddress']);
    Route::delete('customers/addresses/{id}', [EcommerceController::class, 'deleteCustomerAddress']);
    
    // PPOB Digital Products
    Route::get('ppob/products', [\App\Http\Controllers\Api\V1\EcommercePpobController::class, 'getProducts']);
    Route::post('ppob/orders', [\App\Http\Controllers\Api\V1\EcommercePpobController::class, 'createOrder']);
});

Route::prefix('v1')->group(function () {
    
    // Public Routes
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/devices/handshake', [PosDeviceController::class, 'handshake']);
    Route::post('/webhook/digiflazz', [\App\Http\Controllers\Api\DigiflazzWebhookController::class, 'handle']);
    Route::match(['get', 'post'], '/webhook/ama', [\App\Http\Controllers\Api\AmaWebhookController::class, 'handle']);
    Route::post('/webhook/telegram', [\App\Http\Controllers\Api\V1\TelegramWebhookController::class, 'handle']);

    // Protected Routes
    Route::middleware('auth:sanctum')->group(function () {
        \Illuminate\Support\Facades\Broadcast::routes(['middleware' => ['auth:sanctum']]);
        
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        
        // POS Authorization
        Route::get('/pos-authorizers', [\App\Http\Controllers\Api\V1\PosAuthController::class, 'getAuthorizers']);
        Route::post('/authorize-action', [\App\Http\Controllers\Api\V1\PosAuthController::class, 'authorizeAction']);
        
        // Remote Authorization
        Route::post('/authorizations', [AuthorizationController::class, 'requestAuthorization']);
        Route::get('/authorizations/pending', [AuthorizationController::class, 'getPendingRequests']);
        Route::get('/authorizations/{id}', [AuthorizationController::class, 'checkStatus']);
        Route::post('/authorizations/{id}/approve', [AuthorizationController::class, 'approveRequest']);
        Route::post('/authorizations/{id}/reject', [AuthorizationController::class, 'rejectRequest']);
        
        // Document Approvals (PO & Stock Adjustments)
        Route::get('/document-approvals/pending', [\App\Http\Controllers\Api\V1\DocumentApprovalController::class, 'pending']);
        Route::get('/document-approvals/stock-card/{productId}', [\App\Http\Controllers\Api\V1\DocumentApprovalController::class, 'stockCard']);
        Route::get('/document-approvals/{id}/details', [\App\Http\Controllers\Api\V1\DocumentApprovalController::class, 'details']);
        Route::post('/document-approvals/{id}/{action}', [\App\Http\Controllers\Api\V1\DocumentApprovalController::class, 'action']);
        
        // E-Commerce Management for Staff/Admin
        Route::get('/ecommerce/pending', [EcommerceController::class, 'getPendingOrders']);
        Route::post('/ecommerce/{id}/process', [EcommerceController::class, 'processOrder']);
        
        // Transaction retrieval for POS Return
        Route::get('/transactions/latest', [\App\Http\Controllers\Api\V1\TransactionController::class, 'getLatestTransaction']);
        Route::get('/transactions/receipt/{receipt}', [\App\Http\Controllers\Api\V1\TransactionController::class, 'getTransactionByReceipt']);
        Route::get('/transactions/ppob/today', [\App\Http\Controllers\Api\V1\TransactionController::class, 'getTodayPpobTransactions']);
        Route::post('/ppob/inquiry', [\App\Http\Controllers\Api\V1\TransactionController::class, 'inquiryPpob']);
        Route::post('/transactions/ppob/{ppobTransactionId}/check-status', [\App\Http\Controllers\Api\V1\TransactionController::class, 'checkPpobStatus']);
        Route::post('/transactions/ppob/{ppobTransactionId}/refund', [\App\Http\Controllers\Api\V1\TransactionController::class, 'refundPpobTransaction']);

        Route::get('/user', function (Request $request) {
            $user = $request->user();
            $spatieRoles = array_map('strtolower', $user->roles->pluck('name')->toArray());
            $dbRole = $user->role;
            $role = $dbRole ?: 'CASHIER';
            if (in_array('superadmin', $spatieRoles) || in_array('super_admin', $spatieRoles) || strtolower((string) $dbRole) === 'superadmin' || strtolower((string) $dbRole) === 'super_admin') {
                $role = 'SUPER_ADMIN';
            } elseif (in_array('admin', $spatieRoles) || strtolower((string) $dbRole) === 'admin') {
                $role = 'ADMIN';
            }

            return response()->json([
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $role,
                    'branch_id' => $user->branch_id,
                    'branch_name' => $user->branch?->name,
                    'branch_code' => $user->branch?->code,
                    'branch_address' => $user->branch?->address,
                    'branch_phone' => $user->branch?->phone,
                    'organization_id' => $user->organization_id,
                    'organization_name' => $user->organization?->name,
                    'point_conversion_rate' => $user->organization?->point_conversion_rate ?? 1000,
                    'point_redemption_value' => $user->organization?->point_redemption_value ?? 1,
                    'minimum_points_to_redeem' => $user->organization?->minimum_points_to_redeem ?? 100,
                    'point_redemption_enabled' => (bool) ($user->organization?->point_redemption_enabled ?? true),
                    'allow_minus_stock' => (bool) ($user->organization?->allow_minus_stock ?? true),
                    'scale_barcode_enabled' => (bool) ($user->organization?->scale_barcode_enabled ?? false),
                    'scale_barcode_prefix' => $user->organization?->scale_barcode_prefix ?? '20',
                    'scale_barcode_item_code_length' => $user->organization?->scale_barcode_item_code_length ?? 5,
                    'scale_barcode_weight_length' => $user->organization?->scale_barcode_weight_length ?? 5,
                    'scale_barcode_weight_decimal_places' => $user->organization?->scale_barcode_weight_decimal_places ?? 3,
                    'pos_authorizations' => $user->pos_authorizations,
                    'custom_authorizations' => $user->custom_authorizations,
                    'can_access_pos' => $user->can('access_pos') || $user->can('AccessPos'),
                    'can_access_warehouse_check' => $user->can('ViewAny:WarehouseCheck') || $user->can('Create:WarehouseCheck'),
                ]
            ]);
        });

        // Offline-first Sync Endpoint
        Route::post('/transactions/batch-sync', [SyncController::class, 'batchSync']);
        
        // Standard Transactions
        Route::post('/transactions', [TransactionController::class, 'store']);

        // Get Products for POS Terminal (Filtered by Branch & Branch-specific pricing)
        Route::get('/products', [\App\Http\Controllers\Api\V1\PosCatalogController::class, 'getProducts']);

        // Get Active Promotions
        Route::get('/promotions', [\App\Http\Controllers\Api\V1\PosCatalogController::class, 'getPromotions']);

        // Backoffice Product Search (Exact match priority & Substring search)
        Route::get('/backoffice/products/search', function (Request $request) {
            $query = trim((string) $request->query('q', ''));
            if (empty($query)) {
                return response()->json([]);
            }
            $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $query);
            $results = \App\Models\Product::query()
                ->where('is_active', true)
                ->where(function ($q) use ($escaped) {
                    $q->where('barcode', 'like', "%{$escaped}%")
                      ->orWhere('sku', 'like', "%{$escaped}%")
                      ->orWhere('name', 'like', "%{$escaped}%")
                      ->orWhere('metadata', 'like', "%{$escaped}%");
                })
                ->orderByRaw("
                    CASE 
                        WHEN barcode LIKE ? OR sku LIKE ? THEN 1
                        WHEN barcode LIKE ? OR sku LIKE ? THEN 2
                        WHEN name LIKE ? THEN 3
                        ELSE 4
                    END
                ", ["{$escaped}%", "{$escaped}%", "%{$escaped}%", "%{$escaped}%", "{$escaped}%"])
                ->take(50)
                ->get();
            return response()->json($results);
        });

        // Get Active Banks
        Route::get('/banks', function () {
            return response()->json(\App\Models\Bank::where('is_active', true)->get());
        });
        
        // Get Customers for POS
        Route::get('/customers', function () {
            return response()->json(\App\Models\Customer::where('is_active', true)->get());
        });

        // Get Active Services for POS (Jasa/Layanan)
        Route::get('/services', function (Request $request) {
            $orgId = $request->query('organization_id');
            $query = \App\Models\Service::where('is_active', true);
            if ($orgId) {
                $query->where('organization_id', $orgId);
            }
            return response()->json($query->orderBy('name')->get());
        });

        // Voucher Validation
        Route::get('/vouchers/validate', function (Request $request) {
            $code = $request->query('code');
            if (!$code) {
                return response()->json(['valid' => false, 'message' => 'Kode voucher tidak valid'], 400);
            }
            
            $voucher = \App\Models\Voucher::where('code', $code)->first();
            
            if (!$voucher) {
                return response()->json(['valid' => false, 'message' => 'Voucher tidak ditemukan'], 404);
            }
            
            if ($voucher->is_used) {
                return response()->json(['valid' => false, 'message' => 'Voucher sudah digunakan'], 400);
            }
            
            if ($voucher->valid_until && $voucher->valid_until < now()) {
                return response()->json(['valid' => false, 'message' => 'Voucher sudah kadaluarsa'], 400);
            }
            
            return response()->json([
                'valid' => true,
                'voucher' => [
                    'id' => $voucher->id,
                    'code' => $voucher->code,
                    'name' => $voucher->name,
                    'nominal_value' => $voucher->nominal_value,
                ]
            ]);
        });


        // Get POS Settings
        Route::get('/pos-settings', function (\Illuminate\Http\Request $request) {
            $user = $request->user();
            return response()->json(
                \App\Models\PosSetting::where('organization_id', $user->organization_id)
                    ->where('is_active', true)
                    ->get()
            );
        });

        // Get Branches
        Route::get('/branches', function (\Illuminate\Http\Request $request) {
            $user = $request->user();
            if ($user->branch_id) {
                return response()->json(\App\Models\Branch::where('id', $user->branch_id)->get());
            }
            return response()->json(\App\Models\Branch::all());
        });

        // Get Terminals
        Route::get('/terminals', function (\Illuminate\Http\Request $request) {
            $branchId = $request->query('branch_id');
            $query = \App\Models\Terminal::with('branch')->where('is_active', true);
            if ($branchId) {
                $query->where('branch_id', $branchId);
            }
            return response()->json($query->get());
        });

        // Shift Management
        Route::get('/shifts/active', [\App\Http\Controllers\Api\V1\ShiftController::class, 'getActiveShift']);
        Route::post('/shifts/open', [\App\Http\Controllers\Api\V1\ShiftController::class, 'openShift']);
        Route::post('/shifts/close', [\App\Http\Controllers\Api\V1\ShiftController::class, 'closeShift']);
        Route::post('/shifts/cash-movement', [\App\Http\Controllers\Api\V1\ShiftController::class, 'cashMovement']);

        // BI Dashboard endpoints
        Route::get('/bi/heatmap', [\App\Http\Controllers\Api\V1\BIDashboardController::class, 'heatmap']);
        Route::get('/bi/apriori', [\App\Http\Controllers\Api\V1\BIDashboardController::class, 'apriori']);

        // AI Service Proxy
        Route::post('/ai-proxy/ask', function (\Illuminate\Http\Request $request) {
            $user = $request->user();
            $branchId = $user ? $user->branch_id : null;

            $aiUrl = config('services.ai_service.url') ?? env('AI_SERVICE_URL', 'http://ai-service:8001');
            $response = \Illuminate\Support\Facades\Http::timeout(60)->post($aiUrl . '/api/v1/ai/ask', [
                'question' => $request->input('question') ?? $request->input('query'),
                'branch_id' => $branchId,
                'chat_history' => $request->input('chat_history', []),
            ]);
            return response()->json($response->json(), $response->status());
        });

        // Mobile Stock Opname
        Route::get('/stock-opname/active', [StockOpnameApiController::class, 'getActiveSessions']);
        Route::post('/stock-opname/scan', [StockOpnameApiController::class, 'scanProduct']);
        Route::post('/stock-opname/lock-rack', [StockOpnameApiController::class, 'lockRack']);

        // Sidak Audit Stok (Mobile PWA)
        Route::get('/stock-audits/racks', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'getActiveRacks']);
        Route::get('/stock-audits/search-products', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'searchProduct']);
        Route::post('/stock-audits/assign-branch-product', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'assignBranchProduct']);
        Route::get('/stock-audits', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'index']);
        Route::post('/stock-audits', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'store']);
        Route::get('/stock-audits/{id}', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'show']);
        Route::post('/stock-audits/{id}/items', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'recordItem']);
        Route::delete('/stock-audits/{id}/items/{itemId}', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'removeItem']);
        Route::post('/stock-audits/{id}/finish', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'finish']);
        Route::post('/stock-audits/{id}/adjust', [\App\Http\Controllers\Api\V1\StockAuditApiController::class, 'applyAdjustment']);

        // Warehouse Check (Pengecekan Gudang PWA & Offline Sync)
        Route::get('/warehouse-checks/sync-data', [\App\Http\Controllers\Api\V1\WarehouseCheckApiController::class, 'syncData']);
        Route::post('/warehouse-checks/submit/{po_id}', [\App\Http\Controllers\Api\V1\WarehouseCheckApiController::class, 'submit']);

        // Manager Dashboard Metrics
        Route::get('/dashboard/metrics', [\App\Http\Controllers\Api\V1\DashboardController::class, 'metrics']);
        Route::get('/dashboard/low-stock', [\App\Http\Controllers\Api\V1\DashboardController::class, 'lowStockProducts']);

        // Get Server Time for Sync
        Route::get('/server-time', function () {
            $now = now();
            return response()->json([
                'timestamp' => $now->getPreciseTimestamp(3),
                'formatted' => $now->format('H:i:s'),
                'timezone' => config('app.timezone'),
                'wib_timestamp' => $now->timezone('Asia/Jakarta')->getPreciseTimestamp(3)
            ]);
        });
        // Get Suppliers
        Route::get('/suppliers', function () {
            return response()->json(\App\Models\Supplier::where('is_active', true)->orderBy('name')->get());
        });

        // Suggested Orders
        Route::get('/suggested-orders', [\App\Http\Controllers\Api\V1\SuggestedOrderController::class, 'index']);
        Route::post('/purchase-orders/create-from-suggestion', [\App\Http\Controllers\Api\V1\PurchaseOrderController::class, 'createFromSuggestion']);
        Route::post('/purchase-orders/create-bulk-from-suggestions', [\App\Http\Controllers\Api\V1\PurchaseOrderController::class, 'createBulkFromSuggestions']);

        // Barcode Print Drafts (PWA Scan -> PC Print)
        Route::get('/barcode-drafts', [\App\Http\Controllers\Api\V1\BarcodeDraftApiController::class, 'index']);
        Route::post('/barcode-drafts', [\App\Http\Controllers\Api\V1\BarcodeDraftApiController::class, 'store']);
        Route::delete('/barcode-drafts/{id}', [\App\Http\Controllers\Api\V1\BarcodeDraftApiController::class, 'destroy']);
    });
});


use App\Http\Controllers\Api\CompanyProfileController;

Route::prefix('company-profile')->group(function () {
    Route::get('/settings', [CompanyProfileController::class, 'settings']);
    Route::get('/branches', [CompanyProfileController::class, 'branches']);
    Route::get('/facilities', [CompanyProfileController::class, 'facilities']);
    Route::get('/articles', [CompanyProfileController::class, 'articles']);
    Route::get('/testimonials', [CompanyProfileController::class, 'testimonials']);
    Route::get('/member-tiers', [CompanyProfileController::class, 'memberTiers']);
    Route::post('/partnership', [CompanyProfileController::class, 'storePartnership']);
});
