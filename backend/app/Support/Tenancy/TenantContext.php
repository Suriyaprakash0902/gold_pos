<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Per-request / per-job tenant & location context.
 * Mirrors itself into PostgreSQL session variables so Row-Level Security policies apply.
 */
final class TenantContext
{
    private ?int $tenantId = null;
    private ?int $locationId = null;
    private ?int $userId = null;
    private bool $platform = false;
    private bool $readOnly = false;
    private ?int $supportSessionId = null;
    /** @var int[] */
    private array $allowedLocationIds = [];

    public function setTenant(int $tenantId, ?int $userId = null): void
    {
        $this->tenantId = $tenantId;
        $this->userId = $userId;
        $this->sync();
    }

    public function setLocation(?int $locationId, array $allowedLocationIds = []): void
    {
        $this->locationId = $locationId;
        $this->allowedLocationIds = array_values(array_map('intval', $allowedLocationIds));
    }

    public function enablePlatform(int $userId): void
    {
        $this->platform = true;
        $this->userId = $userId;
        $this->sync();
    }

    public function setReadOnly(bool $readOnly, ?int $supportSessionId = null): void
    {
        $this->readOnly = $readOnly;
        $this->supportSessionId = $supportSessionId;
        DB::statement("SELECT set_config('default_transaction_read_only', ?, false)", [$readOnly ? 'on' : 'off']);
    }

    /**
     * Run a callback with platform (cross-tenant) visibility – used only by super-admin services.
     */
    public function asPlatform(callable $fn): mixed
    {
        $prev = $this->platform;
        $this->platform = true;
        $this->sync();
        try {
            return $fn();
        } finally {
            $this->platform = $prev;
            $this->sync();
        }
    }

    /** Run a callback inside another tenant context (e.g. platform creating a tenant's data). */
    public function runAs(int $tenantId, callable $fn, ?int $locationId = null): mixed
    {
        $prev = [$this->tenantId, $this->locationId, $this->allowedLocationIds];
        $this->tenantId = $tenantId;
        $this->locationId = $locationId;
        $this->allowedLocationIds = $locationId ? [$locationId] : [];
        $this->sync();
        try {
            return $fn();
        } finally {
            [$this->tenantId, $this->locationId, $this->allowedLocationIds] = $prev;
            $this->sync();
        }
    }

    public function clear(): void
    {
        $hadState = $this->tenantId !== null || $this->platform || $this->readOnly;
        $this->tenantId = null;
        $this->locationId = null;
        $this->userId = null;
        $this->platform = false;
        $this->supportSessionId = null;
        $this->allowedLocationIds = [];
        if ($hadState) {
            try {
                DB::statement("SELECT set_config('app.tenant_id', '', false), set_config('app.platform', 'off', false), set_config('default_transaction_read_only', 'off', false)");
            } catch (\Throwable) {
                // connection already gone – nothing to leak
            }
        }
        $this->readOnly = false;
    }

    public function tenantId(): ?int { return $this->tenantId; }
    public function locationId(): ?int { return $this->locationId; }
    public function userId(): ?int { return $this->userId; }
    public function isPlatform(): bool { return $this->platform; }
    public function isReadOnly(): bool { return $this->readOnly; }
    public function supportSessionId(): ?int { return $this->supportSessionId; }
    /** @return int[] */
    public function allowedLocationIds(): array { return $this->allowedLocationIds; }
    public function hasTenant(): bool { return $this->tenantId !== null; }

    public function requireTenant(): int
    {
        if ($this->tenantId === null) {
            throw new RuntimeException('Tenant context is not initialised.');
        }

        return $this->tenantId;
    }

    public function requireLocation(): int
    {
        if ($this->locationId === null) {
            abort(422, 'Select a business location to continue.');
        }

        return $this->locationId;
    }

    public function canAccessLocation(?int $locationId): bool
    {
        return $locationId !== null && in_array($locationId, $this->allowedLocationIds, true);
    }

    public function cacheKey(string $key, bool $withLocation = false): string
    {
        return 't'.($this->tenantId ?? 'p').($withLocation ? ':l'.($this->locationId ?? 0) : '').':'.$key;
    }

    private function sync(): void
    {
        DB::statement(
            "SELECT set_config('app.tenant_id', ?, false), set_config('app.platform', ?, false)",
            [$this->tenantId !== null ? (string) $this->tenantId : '', $this->platform ? 'on' : 'off']
        );
    }
}
