<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\ApprovalRequest;
use App\Services\Approvals\ApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ApprovalController extends ApiController
{
    public function __construct(private ApprovalService $approvals) {}

    private function present(ApprovalRequest $a, $user): array
    {
        return $a->only(['id', 'type', 'status', 'title', 'reason', 'amount', 'payload', 'location_id', 'subject_type', 'subject_id',
            'decision_note', 'decided_at', 'expires_at', 'created_at']) + [
            'requester' => $a->requester?->only(['id', 'name']),
            'decider' => $a->decider?->only(['id', 'name']),
            'location' => $a->location?->name,
            'can_decide' => $a->status === 'pending' && $this->approvals->canDecide($user, $a),
            'is_mine' => (int) $a->requested_by === $user->id,
        ];
    }

    /**
     * box = inbox (waiting for me), mine (I requested), all (history within my locations).
     */
    public function index(Request $r): JsonResponse
    {
        $user = $r->user();
        $box = $r->query('box', 'inbox');
        $allowed = $this->ctx()->allowedLocationIds() ?: [0];
        $q = ApprovalRequest::with(['requester:id,name', 'decider:id,name', 'location:id,name'])
            ->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $allowed))
            ->when($r->query('type'), fn ($q, $v) => $q->where('type', $v))
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v));

        if ($box === 'mine') {
            $q->where('requested_by', $user->id);
        } elseif ($box === 'inbox') {
            // Types this user can approve at some assigned location.
            $types = [];
            foreach (config('permissions.approval_permissions') as $type => $perm) {
                foreach ($allowed as $loc) {
                    if ($this->access()->has($user, $perm, $loc)) {
                        $types[] = $type;
                        break;
                    }
                }
            }
            $q->where('status', 'pending')->whereIn('type', $types ?: ['__none__'])->where('requested_by', '<>', $user->id);
        } else {
            $this->authorizePerm('approvals.view');
        }

        return $this->page($q, $r, fn ($a) => $this->present($a, $user), ['id', 'created_at'], '-id');
    }

    public function counts(Request $r): JsonResponse
    {
        $user = $r->user();
        $allowed = $this->ctx()->allowedLocationIds() ?: [0];
        $pending = ApprovalRequest::with('location:id')->where('status', 'pending')->where('requested_by', '<>', $user->id)
            ->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $allowed))->limit(500)->get();
        $inbox = $pending->filter(fn ($a) => $this->approvals->canDecide($user, $a))->count();
        $mineApproved = ApprovalRequest::where('requested_by', $user->id)->where('status', 'approved')
            ->whereIn('type', ['discount', 'rate_override', 'sale_cancel', 'refund'])->whereRaw("(payload->>'consumed_at') IS NULL")
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();
        $unread = \App\Models\AppNotification::where('user_id', $user->id)->whereNull('read_at')->count();

        return $this->ok(['inbox' => $inbox, 'ready_to_use' => $mineApproved, 'unread_notifications' => $unread]);
    }

    public function show(Request $r, ApprovalRequest $approval): JsonResponse
    {
        if ($approval->location_id && ! $this->ctx()->canAccessLocation((int) $approval->location_id)) {
            abort(404);
        }
        $approval->load(['requester:id,name', 'decider:id,name', 'location:id,name']);

        return $this->ok($this->present($approval, $r->user()));
    }

    /** Ad-hoc requests raised from POS (discount / rate override) before checkout. */
    public function store(Request $r): JsonResponse
    {
        $d = $r->validate([
            'type' => ['required', Rule::in(['discount', 'rate_override'])],
            'percent' => ['required', 'numeric', 'gt:0', 'max:100'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'context' => ['nullable', 'array'],
        ]);
        $this->authorizePerm('sales.create', 'sales.quick_sale');
        $title = $d['type'] === 'discount'
            ? "Discount {$d['percent']}%".(isset($d['amount']) ? " (₹{$d['amount']})" : '')
            : "Rate change {$d['percent']}%";
        $req = $this->approvals->request($d['type'], $title, $d['reason'], ['percent' => (string) $d['percent'], 'context' => $d['context'] ?? []], null, $d['amount'] ?? null);

        return response()->json(['data' => $this->present($req->load('requester', 'location'), $r->user()), 'message' => 'Request sent. You will be notified when a manager decides.'], 201);
    }

    public function decide(Request $r, ApprovalRequest $approval): JsonResponse
    {
        $d = $r->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:500']]);
        $res = $this->approvals->decide($approval, $d['decision'], $d['note'] ?? null, $r->user());

        return response()->json(['data' => $this->present($res, $r->user()), 'message' => $d['decision'] === 'approve' ? 'Approved.' : 'Rejected.']);
    }

    public function cancel(Request $r, ApprovalRequest $approval): JsonResponse
    {
        return response()->json(['data' => $this->present($this->approvals->cancel($approval, $r->user()), $r->user()), 'message' => 'Request withdrawn.']);
    }
}
