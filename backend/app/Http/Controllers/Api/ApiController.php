<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Access\AccessService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class ApiController extends Controller
{
    protected function ctx(): TenantContext
    {
        return app(TenantContext::class);
    }

    protected function access(): AccessService
    {
        return app(AccessService::class);
    }

    protected function can(string $perm): bool
    {
        return $this->access()->has(request()->user(), $perm);
    }

    protected function authorizePerm(string ...$perms): void
    {
        foreach ($perms as $p) {
            if ($this->can($p)) {
                return;
            }
        }
        abort(403, 'You do not have permission to do this.');
    }

    protected function page(Builder $q, Request $r, ?callable $map = null, array $sortable = ['id'], string $defaultSort = '-id'): JsonResponse
    {
        $sort = (string) $r->query('sort', $defaultSort);
        $dir = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $col = ltrim($sort, '-');
        if (in_array($col, $sortable, true)) {
            $q->orderBy($q->getModel()->getTable().'.'.$col, $dir);
        }
        $per = min(max((int) $r->query('per_page', 25), 1), 100);
        /** @var LengthAwarePaginator $p */
        $p = $q->paginate($per);
        $items = $map ? collect($p->items())->map($map)->values() : $p->items();

        return response()->json([
            'data' => $items,
            'meta' => ['current_page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'per_page' => $p->perPage(), 'total' => $p->total()],
        ]);
    }

    protected function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /** Mask a mobile number for users without customers.view_sensitive. */
    protected function maskMobile(?string $m): ?string
    {
        if (! $m || $this->can('customers.view_sensitive') || $this->can('customers.manage')) {
            return $m;
        }

        return strlen($m) > 4 ? str_repeat('•', strlen($m) - 4).substr($m, -4) : $m;
    }

    /** Date range filter in the tenant's timezone → UTC bounds. */
    protected function dateRange(Request $r, string $fromKey = 'from', string $toKey = 'to'): array
    {
        $tz = 'Asia/Kolkata';
        $from = $r->query($fromKey) ? \Carbon\CarbonImmutable::parse($r->query($fromKey), $tz)->startOfDay() : \Carbon\CarbonImmutable::now($tz)->startOfMonth();
        $to = $r->query($toKey) ? \Carbon\CarbonImmutable::parse($r->query($toKey), $tz)->endOfDay() : \Carbon\CarbonImmutable::now($tz)->endOfDay();

        return [$from->utc(), $to->utc()];
    }

    protected function locationFilter(Request $r): ?array
    {
        $ids = $r->query('location_ids') ?? $r->query('location_id');
        if ($ids === null || $ids === '' || $ids === 'all') {
            return null;
        }

        return array_map('intval', is_array($ids) ? $ids : explode(',', (string) $ids));
    }
}
