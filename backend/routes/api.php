<?php

use App\Http\Controllers\Api\Platform\PlatformController as P;
use App\Http\Controllers\Api\V1\AdminController as Adm;
use App\Http\Controllers\Api\V1\ApprovalController as Apr;
use App\Http\Controllers\Api\V1\AuthController as Auth;
use App\Http\Controllers\Api\V1\ChitController as Chit;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\ExchangeController as Ex;
use App\Http\Controllers\Api\V1\FinanceController as Fin;
use App\Http\Controllers\Api\V1\InventoryController as Inv;
use App\Http\Controllers\Api\V1\MasterDataController as Md;
use App\Http\Controllers\Api\V1\MetalRateController as Rate;
use App\Http\Controllers\Api\V1\PartyController as Party;
use App\Http\Controllers\Api\V1\ProductController as Prod;
use App\Http\Controllers\Api\V1\PurchaseController as Pur;
use App\Http\Controllers\Api\V1\ReportController as Rep;
use App\Http\Controllers\Api\V1\SaleController as Sale;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\InitializeTenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('health', function () {
    try {
        DB::select('SELECT 1');
        $db = true;
    } catch (\Throwable) {
        $db = false;
    }

    return response()->json(['status' => $db ? 'ok' : 'degraded', 'database' => $db, 'time' => now()->toIso8601String()], $db ? 200 : 503);
});

// ======================================================================= tenant API v1
Route::prefix('v1')->group(function () {
    Route::post('auth/login', [Auth::class, 'login'])->middleware('throttle:login');

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::post('auth/logout', [Auth::class, 'logout']);
        Route::post('auth/mfa/setup', [Auth::class, 'mfaSetup']);
        Route::post('auth/mfa/enable', [Auth::class, 'mfaEnable']);
        Route::post('auth/mfa/verify', [Auth::class, 'mfaVerify']);

        Route::middleware(InitializeTenantContext::class)->group(function () {
            Route::get('me', [Auth::class, 'me']);
            Route::post('auth/password', [Auth::class, 'changePassword']);
            Route::post('locations/switch', [Auth::class, 'switchLocation']);
            Route::get('dashboard', [DashboardController::class, 'index']);

            // masters
            Route::get('masters', [Md::class, 'masters']);
            Route::post('metals', [Md::class, 'storeMetal']);
            Route::post('purities', [Md::class, 'storePurity']);
            Route::put('purities/{purity}', [Md::class, 'updatePurity']);
            Route::post('categories', [Md::class, 'storeCategory']);
            Route::put('categories/{category}', [Md::class, 'updateCategory']);
            Route::delete('categories/{category}', [Md::class, 'destroyCategory']);
            Route::post('tax-rates', [Md::class, 'storeTaxRate']);
            Route::put('tax-rates/{taxRate}', [Md::class, 'updateTaxRate']);

            // rates
            Route::get('metal-rates/current', [Rate::class, 'current']);
            Route::get('metal-rates/resolve', [Rate::class, 'resolve']);
            Route::get('metal-rates', [Rate::class, 'index']);
            Route::post('metal-rates', [Rate::class, 'store']);

            // products & tags
            Route::get('products/lookup', [Prod::class, 'lookup']);
            Route::get('products/export', [Prod::class, 'export'])->middleware('throttle:exports');
            Route::post('products/import', [Prod::class, 'import']);
            Route::get('products', [Prod::class, 'index']);
            Route::post('products', [Prod::class, 'store']);
            Route::get('products/{product}', [Prod::class, 'show']);
            Route::put('products/{product}', [Prod::class, 'update']);
            Route::delete('products/{product}', [Prod::class, 'destroy']);
            Route::post('products/{product}/duplicate', [Prod::class, 'duplicate']);
            Route::get('tags', [Prod::class, 'tags']);
            Route::put('tags/{tag}', [Prod::class, 'updateTag']);

            // sales
            Route::post('sales/preview', [Sale::class, 'preview']);
            Route::post('sales/quick', [Sale::class, 'store'])->defaults('quick', true);
            Route::post('sales/hold', [Sale::class, 'hold']);
            Route::post('sales/quotation', [Sale::class, 'quotation']);
            Route::get('sales/returns', [Sale::class, 'returnsIndex']);
            Route::get('sales/returns/inspection', [Sale::class, 'pendingInspection']);
            Route::post('sales/returns/items/{item}/inspect', [Sale::class, 'inspect']);
            Route::get('sales', [Sale::class, 'index']);
            Route::post('sales', [Sale::class, 'store']);
            Route::get('sales/{sale}', [Sale::class, 'show']);
            Route::get('sales/{sale}/resume', [Sale::class, 'resume']);
            Route::post('sales/{sale}/discard', [Sale::class, 'discardDraft']);
            Route::post('sales/{sale}/cancel', [Sale::class, 'cancel']);
            Route::post('sales/{sale}/collect', [Sale::class, 'collect']);
            Route::post('sales/{sale}/printed', [Sale::class, 'printed']);
            Route::get('sales/{sale}/pdf', [Sale::class, 'pdf']);
            Route::post('sales/{sale}/returns/preview', [Sale::class, 'previewReturn']);
            Route::post('sales/{sale}/returns', [Sale::class, 'storeReturn']);

            // exchange & old metal
            Route::post('exchanges/preview', [Ex::class, 'preview']);
            Route::get('exchanges', [Ex::class, 'index']);
            Route::post('exchanges', [Ex::class, 'store']);
            Route::get('exchanges/{exchange}', [Ex::class, 'show']);
            Route::post('exchanges/{exchange}/settle', [Ex::class, 'settle']);
            Route::get('old-metal', [Ex::class, 'batches']);
            Route::post('old-metal/{batch}/status', [Ex::class, 'transitionBatch']);

            // chit / savings schemes
            Route::get('chit-schemes', [Chit::class, 'schemes']);
            Route::post('chit-schemes', [Chit::class, 'saveScheme']);
            Route::put('chit-schemes/{id}', [Chit::class, 'saveScheme'])->whereNumber('id');
            Route::get('chits/summary', [Chit::class, 'summary']);
            Route::get('chits', [Chit::class, 'index']);
            Route::post('chits', [Chit::class, 'enroll']);
            Route::get('chits/{chit}', [Chit::class, 'show'])->whereNumber('chit');
            Route::post('chits/{chit}/collect', [Chit::class, 'collect'])->whereNumber('chit');
            Route::post('chits/{chit}/close', [Chit::class, 'close'])->whereNumber('chit');

            // purchases
            Route::post('purchases/preview', [Pur::class, 'preview']);
            Route::get('purchases/returns', [Pur::class, 'returnsIndex']);
            Route::get('purchases', [Pur::class, 'index']);
            Route::post('purchases', [Pur::class, 'store']);
            Route::get('purchases/{purchase}', [Pur::class, 'show']);
            Route::put('purchases/{purchase}', [Pur::class, 'update']);
            Route::post('purchases/{purchase}/cancel', [Pur::class, 'cancel']);
            Route::post('purchases/{purchase}/pay', [Pur::class, 'pay']);
            Route::post('purchases/{purchase}/returns', [Pur::class, 'storeReturn']);

            // parties
            Route::get('customers/walk-in', [Party::class, 'walkIn']);
            Route::get('customers/duplicates', [Party::class, 'duplicates']);
            Route::get('customers', [Party::class, 'customers']);
            Route::post('customers', [Party::class, 'storeCustomer']);
            Route::get('customers/{customer}', [Party::class, 'showCustomer']);
            Route::put('customers/{customer}', [Party::class, 'updateCustomer']);
            Route::get('customers/{customer}/ledger', [Party::class, 'customerLedger']);
            Route::post('customers/{customer}/advance', [Party::class, 'receiveAdvance']);
            Route::get('suppliers', [Party::class, 'suppliers']);
            Route::post('suppliers', [Party::class, 'storeSupplier']);
            Route::get('suppliers/{supplier}', [Party::class, 'showSupplier']);
            Route::put('suppliers/{supplier}', [Party::class, 'updateSupplier']);
            Route::get('suppliers/{supplier}/ledger', [Party::class, 'supplierLedger']);
            Route::post('suppliers/{supplier}/pay', [Party::class, 'paySupplier']);

            // inventory
            Route::get('inventory', [Inv::class, 'summary']);
            Route::get('inventory/movements', [Inv::class, 'movements']);
            Route::get('inventory/aging', [Inv::class, 'aging']);
            Route::get('stock-transfers', [Inv::class, 'transfers']);
            Route::post('stock-transfers', [Inv::class, 'storeTransfer']);
            Route::get('stock-transfers/{id}', [Inv::class, 'showTransfer'])->whereNumber('id');
            Route::post('stock-transfers/{id}/{action}', [Inv::class, 'transferAction'])->whereNumber('id')->whereIn('action', ['submit', 'dispatch', 'receive', 'cancel']);
            Route::get('stock-adjustments', [Inv::class, 'adjustments']);
            Route::post('stock-adjustments', [Inv::class, 'storeAdjustment']);
            Route::get('stock-adjustments/{adjustment}', [Inv::class, 'showAdjustment']);
            Route::get('stock-counts', [Inv::class, 'counts']);
            Route::post('stock-counts', [Inv::class, 'openCount']);
            Route::get('stock-counts/{count}', [Inv::class, 'showCount']);
            Route::post('stock-counts/{count}/record', [Inv::class, 'recordCount']);
            Route::post('stock-counts/{count}/submit', [Inv::class, 'submitCount']);

            // finance
            Route::get('cash-registers', [Fin::class, 'registers']);
            Route::post('cash-registers', [Fin::class, 'storeRegister']);
            Route::post('cash-registers/open', [Fin::class, 'openRegister']);
            Route::post('cash-registers/close', [Fin::class, 'closeRegister']);
            Route::post('cash-registers/movement', [Fin::class, 'cashMovement']);
            Route::get('cash-registers/sessions', [Fin::class, 'sessions']);
            Route::get('cash-registers/sessions/{session}', [Fin::class, 'sessionDetail']);
            Route::get('payments', [Fin::class, 'payments']);
            Route::get('expense-categories', [Fin::class, 'expenseCategories']);
            Route::post('expense-categories', [Fin::class, 'storeExpenseCategory']);
            Route::get('expenses', [Fin::class, 'expenses']);
            Route::post('expenses', [Fin::class, 'storeExpense']);
            Route::post('expenses/{expense}/reverse', [Fin::class, 'reverseExpense']);

            // approvals
            Route::get('approvals/counts', [Apr::class, 'counts']);
            Route::get('approvals', [Apr::class, 'index']);
            Route::post('approvals', [Apr::class, 'store']);
            Route::get('approvals/{approval}', [Apr::class, 'show']);
            Route::post('approvals/{approval}/decide', [Apr::class, 'decide']);
            Route::post('approvals/{approval}/cancel', [Apr::class, 'cancel']);

            // reports
            Route::get('reports', [Rep::class, 'index']);
            Route::get('reports/exports', [Rep::class, 'exports']);
            Route::get('reports/exports/{export}/download', [Rep::class, 'download']);
            Route::get('reports/{key}', [Rep::class, 'run'])->where('key', '[a-z_]+\.[a-z_]+');
            Route::get('reports/{key}/export', [Rep::class, 'export'])->where('key', '[a-z_]+\.[a-z_]+')->middleware('throttle:exports');

            // administration
            Route::get('users', [Adm::class, 'users']);
            Route::post('users', [Adm::class, 'storeUser']);
            Route::put('users/{id}', [Adm::class, 'updateUser'])->whereNumber('id');
            Route::post('users/{id}/password', [Adm::class, 'resetUserPassword'])->whereNumber('id');
            Route::get('permissions', [Adm::class, 'permissionCatalogue']);
            Route::get('roles', [Adm::class, 'roles']);
            Route::post('roles', [Adm::class, 'saveRole']);
            Route::put('roles/{id}', [Adm::class, 'saveRole'])->whereNumber('id');
            Route::delete('roles/{id}', [Adm::class, 'deleteRole'])->whereNumber('id');
            Route::post('roles/{id}/duplicate', [Adm::class, 'duplicateRole'])->whereNumber('id');
            Route::get('roles/{id}/history', [Adm::class, 'roleHistory'])->whereNumber('id');
            Route::get('locations', [Adm::class, 'locations']);
            Route::post('locations', [Adm::class, 'saveLocation']);
            Route::put('locations/{id}', [Adm::class, 'saveLocation'])->whereNumber('id');
            Route::get('settings', [Adm::class, 'settings']);
            Route::put('settings', [Adm::class, 'updateSettings']);
            Route::post('settings/logo', [Adm::class, 'uploadLogo']);
            Route::get('audit-logs', [Adm::class, 'auditLogs']);
            Route::get('notifications', [Adm::class, 'notifications']);
            Route::post('notifications/read', [Adm::class, 'readNotifications']);
        });
    });
});

// ======================================================================= platform (super admin)
Route::prefix('platform/v1')->middleware(['auth:sanctum', 'throttle:api', EnsurePlatformAdmin::class])->group(function () {
    Route::post('mfa/setup', [Auth::class, 'mfaSetup']);
    Route::post('mfa/enable', [Auth::class, 'mfaEnable']);
    Route::post('mfa/verify', [Auth::class, 'mfaVerify']);
    Route::get('dashboard', [P::class, 'dashboard']);
    Route::get('tenants', [P::class, 'tenants']);
    Route::post('tenants', [P::class, 'storeTenant']);
    Route::get('tenants/{tenant}', [P::class, 'showTenant']);
    Route::put('tenants/{tenant}', [P::class, 'updateTenant']);
    Route::post('tenants/{tenant}/status', [P::class, 'setTenantStatus']);
    Route::post('tenants/{tenant}/locations', [P::class, 'addLocation']);
    Route::put('tenants/{tenant}/locations/{location}/theme', [P::class, 'setLocationTheme'])->whereNumber('location');
    Route::post('tenants/{tenant}/subscriptions', [P::class, 'renewSubscription']);
    Route::post('tenants/{tenant}/support', [P::class, 'startSupport']);
    Route::post('support/{session}/end', [P::class, 'endSupport']);
    Route::get('plans', [P::class, 'plans']);
    Route::post('plans', [P::class, 'savePlan']);
    Route::put('plans/{id}', [P::class, 'savePlan'])->whereNumber('id');
    Route::get('audit-logs', [P::class, 'auditLogs']);
    Route::get('login-activity', [P::class, 'loginActivity']);
    Route::get('failed-jobs', [P::class, 'failedJobs']);
});
