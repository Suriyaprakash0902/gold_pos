<?php

namespace App\Services\Approvals;

use App\Models\AppNotification;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\Access\AccessService;
use App\Services\Audit\AuditService;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Generic maker-checker workflow: request → approve / reject (with note) → optional execution.
 *
 * - Requester can never decide their own request (also a DB check constraint).
 * - The decider needs the permission mapped to the request type AT THE REQUEST'S LOCATION.
 * - For discount / rate-override, approvals are "tokens" the requester consumes once at checkout.
 */
class ApprovalService
{
    /** @var array<string, array{approve?: Closure, reject?: Closure}> */
    private static array $handlers = [];

    public function __construct(private TenantContext $ctx, private AccessService $access, private AuditService $audit) {}

    public static function handle(string $type, ?Closure $onApprove = null, ?Closure $onReject = null): void
    {
        self::$handlers[$type] = ['approve' => $onApprove, 'reject' => $onReject];
    }

    public function request(string $type, string $title, string $reason, array $payload = [], ?Model $subject = null, ?string $amount = null, ?int $locationId = null): ApprovalRequest
    {
        if (! array_key_exists($type, config('permissions.approval_permissions'))) {
            throw ValidationException::withMessages(['type' => 'Unknown approval type.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Please give a reason for this request.']);
        }
        $locationId ??= $this->ctx->locationId();
        if ($locationId && ! $this->ctx->canAccessLocation($locationId)) {
            throw new AuthorizationException('Not assigned to this location.');
        }
        // One pending request per subject & type.
        if ($subject && ApprovalRequest::where('type', $type)->where('subject_type', class_basename($subject))
            ->where('subject_id', $subject->getKey())->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['approval' => 'An approval request is already pending for this item.']);
        }

        $req = ApprovalRequest::create([
            'location_id' => $locationId,
            'type' => $type, 'status' => 'pending',
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'title' => substr($title, 0, 200), 'payload' => $payload,
            'amount' => $amount !== null ? Dec::money($amount) : null,
            'reason' => $reason, 'requested_by' => $this->ctx->userId(),
            'expires_at' => in_array($type, ['discount', 'rate_override'], true) ? now()->addHours(4) : null,
        ]);
        $this->audit->log('approval.requested', $req, null, ['type' => $type, 'title' => $title], $reason);
        $this->notifyApprovers($req);

        return $req;
    }

    /** Users who may decide a request (same tenant, assigned to location, hold the permission). */
    public function approverIds(ApprovalRequest $req): array
    {
        $perm = config("permissions.approval_permissions.{$req->type}");

        return DB::table('users as u')
            ->join('user_location_assignments as ula', 'ula.user_id', '=', 'u.id')
            ->join('user_role_assignments as ura', 'ura.user_id', '=', 'u.id')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ura.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('u.tenant_id', $req->tenant_id)->where('u.status', 'active')->whereNull('u.deleted_at')
            ->where('u.id', '<>', $req->requested_by)
            ->where('p.key', $perm)
            ->when($req->location_id, fn ($q) => $q->where('ula.location_id', $req->location_id)
                ->where(fn ($q) => $q->whereNull('ura.location_id')->orWhere('ura.location_id', $req->location_id)))
            ->distinct()->pluck('u.id')->all();
    }

    private function notifyApprovers(ApprovalRequest $req): void
    {
        foreach ($this->approverIds($req) as $uid) {
            AppNotification::create([
                'location_id' => $req->location_id, 'user_id' => $uid, 'type' => 'approval_request',
                'title' => 'Approval needed: '.$req->title, 'body' => $req->reason, 'link' => '/approvals?id='.$req->id,
            ]);
        }
    }

    public function canDecide(User $user, ApprovalRequest $req): bool
    {
        if ($req->status !== 'pending' || (int) $req->requested_by === $user->id) {
            return false;
        }
        if ($req->location_id && ! in_array((int) $req->location_id, $this->access->locationIds($user), true)) {
            return false;
        }
        $perm = config("permissions.approval_permissions.{$req->type}");
        if (! $this->access->has($user, $perm, $req->location_id)) {
            return false;
        }
        // Approval limits: approver's own limit must cover the requested percentage.
        $limits = $this->access->limits($user, $req->location_id);
        if ($req->type === 'discount' && Dec::gt($req->payload['percent'] ?? '0', $limits['max_discount_percent'])) {
            return false;
        }
        if ($req->type === 'rate_override' && Dec::gt($req->payload['percent'] ?? '0', $limits['max_rate_override_percent'])) {
            return false;
        }

        return true;
    }

    public function decide(ApprovalRequest $req, string $decision, ?string $note, User $actor): ApprovalRequest
    {
        if (! in_array($decision, ['approve', 'reject'], true)) {
            throw ValidationException::withMessages(['decision' => 'Decision must be approve or reject.']);
        }
        if ($decision === 'reject' && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'Please give a reason for rejecting.']);
        }

        return DB::transaction(function () use ($req, $decision, $note, $actor) {
            $req = ApprovalRequest::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if ($req->status !== 'pending') {
                throw ValidationException::withMessages(['status' => "This request was already {$req->status}."]);
            }
            if ($req->expires_at && $req->expires_at->isPast()) {
                $req->forceFill(['status' => 'expired'])->save();
                throw ValidationException::withMessages(['status' => 'This request has expired.']);
            }
            if (! $this->canDecide($actor, $req)) {
                throw new AuthorizationException('You are not allowed to decide this request.');
            }

            $req->forceFill([
                'status' => $decision === 'approve' ? 'approved' : 'rejected',
                'decided_by' => $actor->id, 'decision_note' => $note, 'decided_at' => now(),
            ])->save();

            $handler = self::$handlers[$req->type][$decision] ?? null;
            if ($handler) {
                $handler($req, $actor);
            }

            $this->audit->log("approval.{$decision}d", $req, ['status' => 'pending'], ['status' => $req->status], $note);
            AppNotification::create([
                'location_id' => $req->location_id, 'user_id' => $req->requested_by, 'type' => 'approval_decision',
                'title' => ($decision === 'approve' ? 'Approved: ' : 'Rejected: ').$req->title,
                'body' => $note, 'link' => '/approvals?id='.$req->id,
            ]);

            return $req->fresh(['requester:id,name', 'decider:id,name']);
        });
    }

    public function cancel(ApprovalRequest $req, User $actor): ApprovalRequest
    {
        return DB::transaction(function () use ($req, $actor) {
            $req = ApprovalRequest::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if ((int) $req->requested_by !== $actor->id) {
                throw new AuthorizationException('Only the requester can withdraw a request.');
            }
            if ($req->status !== 'pending') {
                throw ValidationException::withMessages(['status' => "This request was already {$req->status}."]);
            }
            $req->forceFill(['status' => 'cancelled'])->save();
            $handler = self::$handlers[$req->type]['reject'] ?? null;
            if ($handler) {
                $handler($req, $actor);
            }
            $this->audit->log('approval.cancelled', $req);

            return $req;
        });
    }

    /**
     * Consume an approved discount / rate-override token at checkout.
     * Must belong to the requester, be unused, unexpired and cover the requested percentage.
     */
    public function consumeToken(?int $approvalId, string $type, string $neededPercent, Model $subject, ?callable $verify = null): void
    {
        $req = $approvalId ? ApprovalRequest::whereKey($approvalId)->lockForUpdate()->first() : null;
        $label = match ($type) { 'discount' => 'discount', 'rate_override' => 'rate change', 'sale_cancel' => 'cancellation', 'refund' => 'refund', default => $type };
        if ($req && $verify && ! $verify($req)) {
            throw ValidationException::withMessages(['approval_required' => 'This approval was given for a different transaction.']);
        }
        if (! $req || $req->type !== $type || (int) $req->requested_by !== $this->ctx->userId()) {
            throw ValidationException::withMessages(['approval_required' => "Manager approval is required for this {$label} ({$neededPercent}%)."])
                ->status(422);
        }
        if ($req->status !== 'approved') {
            throw ValidationException::withMessages(['approval_required' => "Approval request #{$req->id} is {$req->status}."]);
        }
        if (! empty($req->payload['consumed_at']) || ($req->subject_id !== null && in_array($type, ['discount', 'rate_override'], true))) {
            throw ValidationException::withMessages(['approval_required' => 'This approval has already been used.']);
        }
        if ($req->expires_at && $req->expires_at->isPast()) {
            throw ValidationException::withMessages(['approval_required' => 'This approval has expired. Please request again.']);
        }
        if (Dec::gt($neededPercent, $req->payload['percent'] ?? '0')) {
            throw ValidationException::withMessages(['approval_required' => "Approved {$label} is {$req->payload['percent']}%, but {$neededPercent}% was applied."]);
        }
        $req->forceFill([
            'subject_type' => class_basename($subject), 'subject_id' => $subject->getKey(),
            'payload' => array_merge($req->payload ?? [], ['consumed_at' => now()->toIso8601String()]),
        ])->save();
    }
}
