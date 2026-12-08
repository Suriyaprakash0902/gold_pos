<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

class AuditService
{
    private const REDACT = ['password', 'password_confirmation', 'token', 'remember_token', 'secret', 'mfa_secret',
        'cvv', 'card_number', 'otp', 'api_key', 'current_password'];

    public function __construct(private TenantContext $ctx) {}

    public function log(string $action, Model|string|null $entity = null, ?array $old = null, ?array $new = null, ?string $reason = null, ?int $entityId = null): void
    {
        $req = request();
        $type = $entity instanceof Model ? class_basename($entity) : $entity;
        $id = $entity instanceof Model ? $entity->getKey() : $entityId;
        if ($old !== null && $new !== null) {
            // Store only what changed.
            $changedKeys = array_keys(array_filter($new, fn ($v, $k) => ! array_key_exists($k, $old) || $old[$k] != $v, ARRAY_FILTER_USE_BOTH));
            $old = array_intersect_key($old, array_flip($changedKeys));
            $new = array_intersect_key($new, array_flip($changedKeys));
        }

        AuditLog::create([
            'tenant_id' => $this->ctx->tenantId(),
            'location_id' => $this->ctx->locationId(),
            'actor_id' => $this->ctx->userId() ?? $req?->user()?->id,
            'impersonator_id' => $this->ctx->supportSessionId() ? $req?->user()?->id : null,
            'action' => $action,
            'entity_type' => $type,
            'entity_id' => $id,
            'old_values' => $old ? $this->redact($old) : null,
            'new_values' => $new ? $this->redact($new) : null,
            'reason' => $reason,
            'ip_address' => $req?->ip(),
            'user_agent' => substr((string) $req?->userAgent(), 0, 500),
            'request_id' => $req?->attributes->get('request_id'),
        ]);
    }

    private function redact(array $data): array
    {
        foreach ($data as $k => $v) {
            if (in_array(strtolower((string) $k), self::REDACT, true)) {
                $data[$k] = '[REDACTED]';
            } elseif (is_array($v)) {
                $data[$k] = $this->redact($v);
            }
        }

        return $data;
    }
}
