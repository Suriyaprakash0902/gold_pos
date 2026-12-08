<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\MetalRate;
use App\Models\Purity;
use App\Services\Audit\AuditService;
use App\Services\Rates\RateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MetalRateController extends ApiController
{
    public function __construct(private RateService $rates, private AuditService $audit) {}

    public function current(): JsonResponse
    {
        return $this->ok($this->rates->current());
    }

    /** Resolve one purity's rate (POS / Quick Sale call this on purity change). */
    public function resolve(Request $r): JsonResponse
    {
        $d = $r->validate(['purity_id' => ['required', 'integer'], 'rate_type' => ['nullable', Rule::in(['sell', 'buy'])]]);
        $p = Purity::findOrFail($d['purity_id']);

        return $this->ok($this->rates->resolve($p, $d['rate_type'] ?? 'sell'));
    }

    public function index(Request $r): JsonResponse
    {
        $q = MetalRate::with(['purity:id,label,metal_id', 'metal:id,name,code', 'creator:id,name', 'location:id,name'])
            ->when($r->query('metal_id'), fn ($q, $v) => $q->where('metal_id', $v))
            ->when($r->query('purity_id'), fn ($q, $v) => $q->where('purity_id', $v))
            ->when($r->query('rate_type'), fn ($q, $v) => $q->where('rate_type', $v))
            ->when($r->query('date'), fn ($q, $v) => $q->whereRaw("(effective_from AT TIME ZONE 'Asia/Kolkata')::date = ?", [$v]))
            ->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $this->ctx()->allowedLocationIds() ?: [0]));

        return $this->page($q, $r, null, ['id', 'effective_from'], '-effective_from');
    }

    public function store(Request $r): JsonResponse
    {
        $this->authorizePerm('metal_rates.create', 'metal_rates.update');
        $d = $r->validate([
            'location_id' => ['nullable', 'integer'],
            'effective_from' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'entries' => ['required', 'array', 'min:1', 'max:60'],
            'entries.*.purity_id' => ['required', 'integer', Rule::exists('purities', 'id')->where('tenant_id', $this->ctx()->tenantId())],
            'entries.*.rate_type' => ['required', Rule::in(['sell', 'buy'])],
            'entries.*.input_unit' => ['required', Rule::in(['gram', '10g', 'kg'])],
            'entries.*.input_value' => ['required', 'numeric', 'gt:0', 'max:100000000'],
        ]);
        if (! empty($d['location_id']) && ! $this->ctx()->canAccessLocation((int) $d['location_id'])) {
            abort(403, 'You are not assigned to this location.');
        }
        if (! empty($d['effective_from']) && \Carbon\Carbon::parse($d['effective_from'])->isBefore(now()->subMinutes(5)) && ! $this->can('metal_rates.update')) {
            abort(403, 'Back-dated rates need rate correction permission.');
        }
        $rows = $this->rates->record($d['entries'], $d['location_id'] ?? null, $d['effective_from'] ?? null, $d['remarks'] ?? null, $r->user()->id);
        foreach ($rows as $row) {
            $this->audit->log('metal_rate.created', $row, null, $row->only(['purity_id', 'rate_type', 'rate_per_gram', 'location_id', 'effective_from']), $d['remarks'] ?? null);
        }

        return $this->ok(['created' => count($rows), 'current' => $this->rates->current()], 201);
    }
}
