<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One maintenance department's answer to an arrival report: still pending, a work order (or more), or not needed. A
 * report sent for information only asks for no answer.
 */
class ArrivalReportResponse extends Model
{
    public const PENDING = 'pending';

    public const WORK_ORDER = 'work_order';

    public const NOT_NEEDED = 'not_needed';

    public const FOR_INFO = 'for_info';

    protected $fillable = [
        'arrival_report_id',
        'department_id',
        'status',
        'reason',
        'responded_by',
        'responded_by_name',
        'responded_at',
    ];

    protected function casts(): array
    {
        return ['responded_at' => 'datetime'];
    }

    /**
     * @return array<string, string> status => label
     */
    public static function statusLabels(): array
    {
        return [
            self::PENDING => 'Pending',
            self::WORK_ORDER => 'Work order',
            self::NOT_NEEDED => 'Not needed',
            self::FOR_INFO => 'For information',
        ];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ArrivalReport::class, 'arrival_report_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id', 'dep_id');
    }

    /**
     * The department's work orders linked to this report (cancelled and rejected ones stay listed).
     *
     * @return HasMany<WorkOrder, $this>
     */
    public function workOrders(): HasMany
    {
        return $this->hasMany(WorkOrder::class, 'wo_arrival_report_id', 'arrival_report_id')
            ->where('wo_dep_id', $this->department_id);
    }
}
