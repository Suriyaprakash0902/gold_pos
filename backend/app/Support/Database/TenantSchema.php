<?php

namespace App\Support\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

final class TenantSchema
{
    /** Register NUMERIC column macros: money (20,2), weight (18,3), rate (20,6). */
    public static function registerMacros(): void
    {
        Blueprint::macro('money', function (string $col) {
            /** @var Blueprint $this */
            return $this->decimal($col, 20, 2)->default(0);
        });
        Blueprint::macro('weight', function (string $col) {
            /** @var Blueprint $this */
            return $this->decimal($col, 18, 3)->default(0);
        });
        Blueprint::macro('rate', function (string $col) {
            /** @var Blueprint $this */
            return $this->decimal($col, 20, 6)->default(0);
        });
        Blueprint::macro('tenant', function () {
            /** @var Blueprint $this */
            return $this->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
        });
        Blueprint::macro('tenantLocation', function () {
            /** @var Blueprint $this */
            $this->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $this->unsignedBigInteger('location_id');
            $this->index(['tenant_id', 'location_id']);
        });
    }

    /** Makes (tenant_id, id) referenceable by composite foreign keys. */
    public static function tenantKey(string $table): void
    {
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_tenant_id_id_unique UNIQUE (tenant_id, id)");
    }

    /**
     * Composite FK: child (tenant_id, $column) → parent (tenant_id, id).
     * Guarantees a row can never reference another tenant's record.
     */
    public static function tenantFk(string $table, string $column, string $parent, string $onDelete = 'RESTRICT'): void
    {
        $name = substr("{$table}_{$column}_tfk", 0, 63);
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY (tenant_id, {$column}) REFERENCES {$parent} (tenant_id, id) ON DELETE {$onDelete}");
    }

    public static function check(string $table, string $name, string $expr): void
    {
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$name}_chk CHECK ({$expr})");
    }

    public static function enum(string $table, string $column, array $values): void
    {
        $list = implode(',', array_map(fn ($v) => "'".str_replace("'", "''", $v)."'", $values));
        self::check($table, $column, "{$column} IN ({$list})");
    }
}
