<?php

namespace App\Services\Approvals;

use App\Models\ApprovalRequest;
use App\Models\CashRegisterSession;
use App\Models\ExchangeTransaction;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\StockAdjustment;
use App\Models\StockCount;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\Exchange\ExchangeService;
use App\Services\Finance\CashRegisterService;
use App\Services\Inventory\AdjustmentService;
use App\Services\Inventory\TransferService;
use App\Services\Purchases\PurchaseService;
use App\Services\Sales\SaleReturnService;
use App\Services\Sales\SaleService;
use App\Support\Tenancy\TenantContext;

/**
 * What happens when each approval type is approved / rejected.
 * Handlers run inside the decision transaction (all-or-nothing).
 * Actions that act at a location run with that location as the active context.
 */
final class ApprovalHandlers
{
    public static function register(): void
    {
        $atLocation = function (ApprovalRequest $r, callable $fn) {
            $ctx = app(TenantContext::class);
            $prevLoc = $ctx->locationId();
            $allowed = $ctx->allowedLocationIds();
            if ($r->location_id) {
                $ctx->setLocation((int) $r->location_id, $allowed);
            }
            try {
                return $fn();
            } finally {
                $ctx->setLocation($prevLoc, $allowed);
            }
        };

        // Discount / rate-override: approval is a one-time token consumed at checkout – nothing to execute.
        ApprovalService::handle('discount');
        ApprovalService::handle('rate_override');
        ApprovalService::handle('exchange_payout');

        // Cancellation / refund move money through the requesting cashier's register, so the approval is a
        // token: the requester completes the action after approval (see SaleService::requestCancel).
        ApprovalService::handle('sale_cancel');
        ApprovalService::handle('refund');

        ApprovalService::handle('stock_adjustment',
            fn (ApprovalRequest $r, User $u) => $atLocation($r, fn () => app(AdjustmentService::class)->apply(StockAdjustment::findOrFail($r->payload['adjustment_id']), $u, $r->payload['tags'] ?? [])),
            fn (ApprovalRequest $r, User $u) => app(AdjustmentService::class)->reject(StockAdjustment::findOrFail($r->payload['adjustment_id']), $u, $r->decision_note));

        ApprovalService::handle('stock_count',
            fn (ApprovalRequest $r, User $u) => StockCount::whereKey($r->payload['stock_count_id'])->update(['status' => 'approved', 'approved_by' => $u->id, 'approved_at' => now()]),
            fn (ApprovalRequest $r, User $u) => StockCount::whereKey($r->payload['stock_count_id'])->update(['status' => 'rejected']));

        ApprovalService::handle('stock_transfer',
            fn (ApprovalRequest $r, User $u) => app(TransferService::class)->approve(StockTransfer::findOrFail($r->payload['transfer_id']), $u),
            fn (ApprovalRequest $r, User $u) => app(TransferService::class)->reject(StockTransfer::findOrFail($r->payload['transfer_id']), $u, $r->decision_note));

        ApprovalService::handle('exchange',
            fn (ApprovalRequest $r, User $u) => $atLocation($r, fn () => app(ExchangeService::class)->markApproved(ExchangeTransaction::findOrFail($r->payload['exchange_id']), $u)),
            fn (ApprovalRequest $r, User $u) => app(ExchangeService::class)->reject(ExchangeTransaction::findOrFail($r->payload['exchange_id'])));

        ApprovalService::handle('purchase',
            fn (ApprovalRequest $r, User $u) => $atLocation($r, fn () => app(PurchaseService::class)->finalize(Purchase::findOrFail($r->payload['purchase_id']), $u, [])),
            fn (ApprovalRequest $r, User $u) => Purchase::whereKey($r->payload['purchase_id'])->where('status', 'pending_approval')->update(['status' => 'draft']));

        ApprovalService::handle('register_close',
            fn (ApprovalRequest $r, User $u) => app(CashRegisterService::class)->approveClose(CashRegisterSession::findOrFail($r->payload['session_id']), $u->id),
            fn (ApprovalRequest $r, User $u) => app(CashRegisterService::class)->rejectClose(CashRegisterSession::findOrFail($r->payload['session_id'])));
    }
}
