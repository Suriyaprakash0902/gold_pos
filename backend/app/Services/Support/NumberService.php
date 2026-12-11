<?php

namespace App\Services\Support;

use App\Models\BusinessLocation;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Gap-free, concurrency-safe document numbers per location / document type / financial year.
 * Must be called inside the business transaction so a rollback also rolls back the number.
 */
class NumberService
{
    private const CODES = [
        'sale' => '', 'quotation' => 'QT', 'purchase' => 'PU', 'exchange' => 'EX', 'credit_note' => 'CN',
        'purchase_return' => 'PR', 'transfer' => 'TR', 'adjustment' => 'ADJ', 'count' => 'SC', 'payment' => 'RC',
        'expense' => 'EXP', 'old_metal' => 'OM', 'chit' => 'CH', 'chit_receipt' => 'CR',
    ];

    public function __construct(private TenantContext $ctx) {}

    public function financialYear(?CarbonImmutable $date = null, int $startMonth = 4): string
    {
        $date ??= CarbonImmutable::now('Asia/Kolkata');
        $y = $date->month >= $startMonth ? $date->year : $date->year - 1;

        return $y.'-'.substr((string) ($y + 1), -2);
    }

    public function next(string $docType, ?int $locationId = null): string
    {
        $locationId ??= $this->ctx->requireLocation();
        $tenantId = $this->ctx->requireTenant();
        $tenant = Tenant::find($tenantId);
        $tz = $tenant?->timezone ?? 'Asia/Kolkata';
        $fy = $this->financialYear(CarbonImmutable::now($tz), (int) ($tenant?->financial_year_start_month ?? 4));

        // Atomic upsert + increment; row lock serialises concurrent cashiers.
        $n = DB::selectOne(
            'INSERT INTO invoice_sequences (tenant_id, location_id, doc_type, financial_year, last_number, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, now(), now())
             ON CONFLICT (tenant_id, location_id, doc_type, financial_year)
             DO UPDATE SET last_number = invoice_sequences.last_number + 1, updated_at = now()
             RETURNING last_number',
            [$tenantId, $locationId, $docType, $fy]
        )->last_number;

        $prefix = BusinessLocation::whereKey($locationId)->value('invoice_prefix') ?? 'INV';
        $code = self::CODES[$docType] ?? strtoupper($docType);
        $fyShort = substr($fy, 2, 2).substr($fy, -2); // 2026-27 -> 2627
        $parts = array_filter([$prefix, $code, $fyShort]);

        // GST: invoice number max 16 chars, unique per FY.
        return implode('/', $parts).'/'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }
}
