<?php

namespace App\Models;

use Database\Factories\ArrivalReportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the operator reported when a unit came back to the yard. Each maintenance department it was sent to answers
 * it separately (see ArrivalReportResponse). Created by the asset team; changed only until the first department answers.
 */
class ArrivalReport extends Model
{
    /** @use HasFactory<ArrivalReportFactory> */
    use HasFactory;

    protected $fillable = [
        'asset_id',
        'asset_movement_id',
        'report_date',
        'lessee_id',
        'lessee_name',
        'operator_name',
        'pulled_out_at',
        'arrived_at',
        'yard_id',
        'yard_name',
        'problem_during_operation',
        'problem_during_travel',
        'damages',
        'reported_by_name',
        'needs_work_order',
        'created_by',
        'created_by_name',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['needs_work_order' => true];

    protected function casts(): array
    {
        return [
            'report_date' => 'date',
            'pulled_out_at' => 'date',
            'arrived_at' => 'date',
            'needs_work_order' => 'boolean',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Equipment::class, 'asset_id', 'eqm_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(AssetMovement::class, 'asset_movement_id');
    }

    public function lessee(): BelongsTo
    {
        return $this->belongsTo(Lessee::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'created_by', 'user_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(ArrivalReportResponse::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ArrivalReportLog::class);
    }

    public function workOrders(): HasMany
    {
        return $this->hasMany(WorkOrder::class, 'wo_arrival_report_id');
    }

    /**
     * The report can be corrected only while no department has answered it.
     */
    public function canBeEdited(): bool
    {
        return ! $this->responses()->whereIn('status', [ArrivalReportResponse::WORK_ORDER, ArrivalReportResponse::NOT_NEEDED])->exists();
    }

    /**
     * The reports sent to a department; every report when none is given.
     *
     * @param  Builder<ArrivalReport>  $query
     * @return Builder<ArrivalReport>
     */
    public function scopeSentTo(Builder $query, ?int $departmentId): Builder
    {
        return $query->when($departmentId, fn (Builder $reports) => $reports
            ->whereHas('responses', fn (Builder $responses) => $responses->where('department_id', $departmentId)));
    }

    /**
     * Reports still waiting for an answer: from the given department, or from any department when none is given.
     *
     * @param  Builder<ArrivalReport>  $query
     * @return Builder<ArrivalReport>
     */
    public function scopeAwaitingDepartment(Builder $query, ?int $departmentId = null): Builder
    {
        return $query->whereHas('responses', fn (Builder $responses) => $responses
            ->where('status', ArrivalReportResponse::PENDING)
            ->when($departmentId, fn (Builder $pending) => $pending->where('department_id', $departmentId)));
    }

    public function title(): string
    {
        return 'Arrival report — '.($this->asset?->eqm_name ?? 'unit #'.$this->asset_id);
    }
}
