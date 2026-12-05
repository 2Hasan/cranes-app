<?php

namespace App\Models;

use App\Enums\MaintenanceType;
use Database\Factories\ServicePlanFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One service a crane needs on its own cycle, by days, by kilometres, or both.
 */
#[UseFactory(ServicePlanFactory::class)]
class ServicePlan extends Model
{
    /** @use HasFactory<ServicePlanFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'crane_id',
        'service_template_id',
        'name',
        'interval_days',
        'interval_km',
        'last_service_date',
        'last_service_km',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'interval_days' => 'integer',
            'interval_km' => 'integer',
            'last_service_date' => 'date',
            'last_service_km' => 'integer',
        ];
    }

    /** @return BelongsTo<Crane, $this> */
    public function crane(): BelongsTo
    {
        return $this->belongsTo(Crane::class);
    }

    /** @return BelongsTo<ServiceTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ServiceTemplate::class, 'service_template_id');
    }

    /**
     * Periodic services done for this plan, newest first.
     *
     * @return HasMany<MaintenanceRecord, $this>
     */
    public function serviceRecords(): HasMany
    {
        return $this->hasMany(MaintenanceRecord::class)
            ->where('type', MaintenanceType::Periodic->value)
            ->orderByDesc('performed_on')
            ->orderByDesc('id');
    }
}
