<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use SoftDeletes;

    protected $guarded = ['id', 'status', 'suspension_reason'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function locations(): HasMany
    {
        return $this->hasMany(BusinessLocation::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->latestOfMany('ends_on');
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Default tenant settings – merged with stored settings. */
    public static function defaultSettings(): array
    {
        return [
            'rounding_step' => '1',
            'tax_inclusive' => false,
            'costing_method' => 'weighted_average',
            'require_exchange_approval_above' => '100000',
            'allow_negative_stock' => false,
            'invoice' => [
                'template' => 'a4',
                'language' => 'en',
                'footer' => 'Thank you for your purchase.',
                'terms' => "1. Goods once sold will be exchanged as per store policy.\n2. Old gold exchange is subject to purity testing.",
                'show_hallmark' => true,
                'show_stone_weight' => true,
            ],
            'loyalty' => ['enabled' => false, 'points_per_1000' => 1],
        ];
    }

    public function effectiveSettings(): array
    {
        return array_replace_recursive(self::defaultSettings(), $this->settings ?? []);
    }
}
