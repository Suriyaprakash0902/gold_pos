<?php

namespace App\Services\Rates;

use App\Models\MetalRate;
use App\Models\Purity;
use App\Models\Tenant;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RateService
{
    public function __construct(private TenantContext $ctx) {}

    public static function toPerGram(string $value, string $unit): string
    {
        return Dec::rate(match ($unit) {
            'gram' => $value,
            '10g' => Dec::div($value, '10'),
            'kg' => Dec::div($value, '1000'),
            default => throw ValidationException::withMessages(['input_unit' => 'Invalid unit.']),
        });
    }

    private function version(): int
    {
        return (int) Cache::get($this->ctx->cacheKey('rates:version'), 1);
    }

    public function bumpVersion(): void
    {
        $k = $this->ctx->cacheKey('rates:version');
        Cache::forever($k, $this->version() + 1);
    }

    /** Latest stored row for purity/type preferring location over business-wide. */
    private function latestRow(int $purityId, string $type, ?int $locationId, ?CarbonImmutable $at = null): ?object
    {
        $at ??= CarbonImmutable::now();

        return DB::table('metal_rates')
            ->where('tenant_id', $this->ctx->requireTenant())
            ->where('purity_id', $purityId)->where('rate_type', $type)
            ->where('effective_from', '<=', $at)
            ->where(fn ($q) => $q->whereNull('location_id')->when($locationId, fn ($q) => $q->orWhere('location_id', $locationId)))
            ->orderByRaw('location_id IS NULL') // location-specific first
            ->orderByDesc('effective_from')->orderByDesc('id')
            ->first();
    }

    /**
     * Resolve the applicable per-gram rate for one purity.
     * Returns null when no rate exists at all.
     */
    public function resolve(Purity $purity, string $type = 'sell', ?int $locationId = null): ?array
    {
        $locationId ??= $this->ctx->locationId();
        $row = $this->latestRow($purity->id, $type, $locationId);
        if ($row) {
            return $this->present($row, $purity, $row->source, null);
        }

        // Derived from the metal's reference purity – only when no purity-specific rate exists (no double conversion).
        $ref = Purity::where('metal_id', $purity->metal_id)->where('is_reference', true)->first();
        if ($ref && $ref->id !== $purity->id) {
            $refRow = $this->latestRow($ref->id, $type, $locationId);
            if ($refRow) {
                $derived = Dec::rate(Dec::div(Dec::mul($refRow->rate_per_gram, $purity->fineness), $ref->fineness));
                $p = $this->present($refRow, $purity, 'derived', $ref);
                $p['rate_per_gram'] = $derived;
                $p['rate_per_10g'] = Dec::money(Dec::mul($derived, '10'));
                $p['rate_per_kg'] = Dec::money(Dec::mul($derived, '1000'));

                return $p;
            }
        }

        return null;
    }

    private function present(object $row, Purity $purity, string $source, ?Purity $ref): array
    {
        $tz = $this->tenantTz();
        $eff = CarbonImmutable::parse($row->effective_from)->setTimezone($tz);

        return [
            'metal_rate_id' => (int) $row->id,
            'purity_id' => $purity->id,
            'rate_type' => $row->rate_type,
            'rate_per_gram' => Dec::rate($row->rate_per_gram),
            'rate_per_10g' => Dec::money(Dec::mul($row->rate_per_gram, '10')),
            'rate_per_kg' => Dec::money(Dec::mul($row->rate_per_gram, '1000')),
            'source' => $source,
            'scope' => $row->location_id ? 'location' : 'business',
            'derived_from' => $ref?->label,
            'effective_from' => $eff->toIso8601String(),
            'is_current' => $eff->isSameDay(CarbonImmutable::now($tz)),
        ];
    }

    /** Rate valid for billing; throws a clear error if missing or stale. */
    public function requireForBilling(Purity $purity, string $type = 'sell', ?int $locationId = null): array
    {
        $r = $this->resolve($purity, $type, $locationId);
        $label = $purity->label.' '.($type === 'sell' ? 'selling' : 'buying');
        if (! $r) {
            throw ValidationException::withMessages(['rate' => "No {$label} rate has been set. Enter today's rate in Daily Metal Rates."]);
        }
        $requireDaily = (bool) data_get(Tenant::find($this->ctx->requireTenant())?->effectiveSettings(), 'require_daily_rate', true);
        if ($requireDaily && ! $r['is_current']) {
            throw ValidationException::withMessages(['rate' => "Today's {$label} rate is not set (last rate is from ".substr($r['effective_from'], 0, 10).')']);
        }

        return $r;
    }

    /** Fine (1000) buying rate for exchange valuation on fine-metal basis. */
    public function fineBuyRate(int $metalId, ?int $locationId = null): ?array
    {
        $ref = Purity::where('metal_id', $metalId)->where('is_reference', true)->first();
        if (! $ref) {
            return null;
        }
        $r = $this->resolve($ref, 'buy', $locationId);
        if (! $r) {
            return null;
        }
        $r['fine_rate_per_gram'] = Dec::rate(Dec::div(Dec::mul($r['rate_per_gram'], '1000'), $ref->fineness));

        return $r;
    }

    /** All current rates for the location (cached, versioned). */
    public function current(?int $locationId = null): array
    {
        $locationId ??= $this->ctx->locationId();
        $key = $this->ctx->cacheKey('rates:current:v'.$this->version().':l'.($locationId ?? 0).':d'.CarbonImmutable::now($this->tenantTz())->toDateString());

        return Cache::remember($key, 300, function () use ($locationId) {
            $purities = Purity::with('metal:id,code,name')->where('is_active', true)->orderBy('metal_id')->orderBy('sort')->get();

            return $purities->map(fn (Purity $p) => [
                'purity_id' => $p->id,
                'metal_id' => $p->metal_id,
                'metal_code' => $p->metal->code,
                'metal' => $p->metal->name,
                'label' => $p->label,
                'karat' => $p->karat,
                'fineness' => $p->fineness,
                'is_reference' => $p->is_reference,
                'sell' => $this->resolve($p, 'sell', $locationId),
                'buy' => $this->resolve($p, 'buy', $locationId),
            ])->values()->all();
        });
    }

    /**
     * Record new rate versions. Rows are immutable; a correction is simply a newer version.
     *
     * @param  array  $entries  [{purity_id, rate_type, input_unit, input_value}]
     */
    public function record(array $entries, ?int $locationId, ?string $effectiveFrom, ?string $remarks, int $userId, string $source = 'manual'): array
    {
        $eff = $effectiveFrom ? CarbonImmutable::parse($effectiveFrom, $this->tenantTz())->utc() : CarbonImmutable::now();
        $created = [];
        DB::transaction(function () use ($entries, $locationId, $eff, $remarks, $userId, $source, &$created) {
            foreach ($entries as $e) {
                $purity = Purity::findOrFail($e['purity_id']);
                $perGram = self::toPerGram(Dec::of($e['input_value']), $e['input_unit'] ?? 'gram');
                if (! Dec::gt($perGram, '0')) {
                    throw ValidationException::withMessages(['entries' => 'Rates must be greater than zero.']);
                }
                $created[] = MetalRate::create([
                    'location_id' => $locationId,
                    'metal_id' => $purity->metal_id,
                    'purity_id' => $purity->id,
                    'rate_type' => $e['rate_type'],
                    'rate_per_gram' => $perGram,
                    'input_unit' => $e['input_unit'] ?? 'gram',
                    'input_value' => Dec::rate($e['input_value']),
                    'source' => $source,
                    'effective_from' => $eff,
                    'created_by' => $userId,
                    'remarks' => $remarks,
                ]);
            }
        });
        $this->bumpVersion();

        return $created;
    }

    private function tenantTz(): string
    {
        static $cache = [];
        $tid = $this->ctx->tenantId();

        return $cache[$tid] ??= (Tenant::whereKey($tid)->value('timezone') ?: 'Asia/Kolkata');
    }
}
