<?php

namespace App\Services\Finance;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Support\Decimal\Dec;
use App\Support\Tenancy\TenantContext;
use RuntimeException;

/**
 * Balanced double-entry journal. The DB also enforces balance with a deferred constraint trigger.
 */
class JournalService
{
    public const ACCOUNTS = [
        '1000' => ['Cash in Hand', 'asset'],
        '1010' => ['Bank', 'asset'],
        '1020' => ['Card / UPI Clearing', 'asset'],
        '1100' => ['Accounts Receivable (Customers)', 'asset'],
        '1200' => ['Jewellery Inventory', 'asset'],
        '1210' => ['Old Gold / Silver Stock', 'asset'],
        '1300' => ['GST Input Credit', 'asset'],
        '1400' => ['Supplier Advances', 'asset'],
        '2000' => ['Accounts Payable (Suppliers)', 'liability'],
        '2100' => ['Customer Advances & Credit Notes', 'liability'],
        '2150' => ['Chit Scheme Deposits', 'liability'],
        '2201' => ['CGST Output', 'liability'],
        '2202' => ['SGST Output', 'liability'],
        '2203' => ['IGST Output', 'liability'],
        '3000' => ['Owner Capital', 'equity'],
        '4000' => ['Sales Revenue', 'income'],
        '4100' => ['Sales Returns', 'income'],
        '4900' => ['Round Off', 'income'],
        '4910' => ['Stock Adjustment Gain', 'income'],
        '4920' => ['Chit Closure Charges', 'income'],
        '5000' => ['Cost of Goods Sold', 'expense'],
        '5100' => ['Stock Loss / Damage', 'expense'],
        '6000' => ['Operating Expenses', 'expense'],
        '6100' => ['Cash Short / Excess', 'expense'],
        '6200' => ['Chit Scheme Bonus', 'expense'],
    ];

    public const METHOD_ACCOUNT = ['cash' => '1000', 'bank' => '1010', 'cheque' => '1010', 'card' => '1020', 'upi' => '1020', 'advance' => '2100', 'exchange' => '1210', 'credit' => '1100'];

    private array $ids = [];

    public function __construct(private TenantContext $ctx) {}

    public function seedAccounts(): void
    {
        foreach (self::ACCOUNTS as $code => [$name, $type]) {
            Account::firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_system' => true]);
        }
    }

    private function accountId(string $code): int
    {
        $key = $this->ctx->requireTenant().':'.$code;
        if (! isset($this->ids[$key])) {
            $id = Account::where('code', $code)->value('id');
            if (! $id) {
                $this->seedAccounts();
                $id = Account::where('code', $code)->value('id');
            }
            $this->ids[$key] = (int) $id;
        }

        return $this->ids[$key];
    }

    /**
     * @param  array  $lines  [[account_code, debit, credit, memo?], ...]
     */
    public function post(string $narration, ?string $refType, ?int $refId, array $lines, ?int $locationId = null): ?JournalEntry
    {
        $lines = array_values(array_filter($lines, fn ($l) => ! Dec::isZero($l[1]) || ! Dec::isZero($l[2])));
        if (! $lines) {
            return null;
        }
        // Normalise negatives to the opposite side.
        foreach ($lines as &$l) {
            [$code, $dr, $cr] = $l;
            $dr = Dec::money($dr);
            $cr = Dec::money($cr);
            if (Dec::isNeg($dr)) { $cr = Dec::money(Dec::add($cr, Dec::abs($dr))); $dr = '0.00'; }
            if (Dec::isNeg($cr)) { $dr = Dec::money(Dec::add($dr, Dec::abs($cr))); $cr = '0.00'; }
            $l = [$code, $dr, $cr, $l[3] ?? null];
        }
        unset($l);
        $d = array_reduce($lines, fn ($c, $l) => Dec::add($c, $l[1]), '0');
        $c = array_reduce($lines, fn ($c2, $l) => Dec::add($c2, $l[2]), '0');
        if (Dec::cmp($d, $c) !== 0) {
            throw new RuntimeException("Unbalanced journal for {$narration}: Dr {$d} / Cr {$c}");
        }

        $entry = JournalEntry::create([
            'location_id' => $locationId ?? $this->ctx->locationId(),
            'entry_date' => now('Asia/Kolkata')->toDateString(),
            'reference_type' => $refType, 'reference_id' => $refId,
            'narration' => substr($narration, 0, 255), 'created_by' => $this->ctx->userId(),
        ]);
        foreach ($lines as [$code, $dr, $cr, $memo]) {
            JournalEntryLine::create(['journal_entry_id' => $entry->id, 'account_id' => $this->accountId($code), 'debit' => $dr, 'credit' => $cr, 'memo' => $memo]);
        }

        return $entry;
    }
}
