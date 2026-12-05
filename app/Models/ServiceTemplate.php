<?php

namespace App\Models;

use Database\Factories\ServiceTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A ready-made service (for example "تغيير زيت المحرك كل 250 ساعة") that can be copied into a crane's service plans.
 */
#[UseFactory(ServiceTemplateFactory::class)]
class ServiceTemplate extends Model
{
    /** @use HasFactory<ServiceTemplateFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'name',
        'interval_days',
        'interval_km',
        'notes',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'interval_days' => 'integer',
            'interval_km' => 'integer',
        ];
    }

    /** @return HasMany<ServicePlan, $this> */
    public function servicePlans(): HasMany
    {
        return $this->hasMany(ServicePlan::class);
    }
}
