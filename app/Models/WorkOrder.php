<?php

namespace App\Models;

use App\Services\ArrivalReports\ArrivalReportService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class WorkOrder extends Model
{
    use LogsActivity;

    /**
     * Work orders still being worked on: not completed, cancelled or rejected. A rejected completion goes back to the
     * technician, so it is still open.
     *
     * @var list<string>
     */
    public const OPEN_STATUSES = ['pnd', 'pndwor', 'inprog', 'pca', 'rca'];

    /**
     * Work orders waiting for the department manager: new requests and completion requests.
     *
     * @var list<string>
     */
    public const AWAITING_MANAGER_STATUSES = ['pndwor', 'pca'];

    protected $table = 'work_orders';

    protected $primaryKey = 'wo_id';

    /**
     * The next work order number of the department for the day the work was requested: WO{first letter of the
     * department code}{yymmdd}{sequence of that day, 3 digits}, e.g. WOM261201003 for Mechanical. The sequence
     * follows the order of entry. That day's earlier work orders keep counting whatever their format, and a number
     * already taken (two departments with the same first letter) is skipped.
     */
    public static function nextNumber(int|string $departmentId, CarbonInterface $requestedAt): string
    {
        $departmentCode = (string) DB::table('departments')->where('dep_id', $departmentId)->value('dep_code');
        $prefix = 'WO'.strtoupper(substr($departmentCode, 0, 1)).$requestedAt->format('ymd');

        $sequence = DB::table('work_orders')
            ->where('wo_dep_id', $departmentId)
            // Old records may have no requested time; they count on the day they were entered.
            ->whereRaw('date(coalesce(wo_requested_dt, wo_created_dt)) = ?', [$requestedAt->toDateString()])
            ->count() + 1;

        $taken = DB::table('work_orders')->where('wo_no', 'like', $prefix.'%')->pluck('wo_no')->all();

        do {
            $number = $prefix.str_pad((string) $sequence++, 3, '0', STR_PAD_LEFT);
        } while (in_array($number, $taken, true));

        return $number;
    }

    /**
     * When the work was requested: the chosen one (any time in the past, for work orders entered late), otherwise the
     * moment it is entered. The future is refused. A work order keeps only the date of it; inspections use this too,
     * naming their own field, and keep the time.
     *
     * @throws ValidationException
     */
    public static function requestedAt(mixed $value, CarbonInterface $enteredAt, string $field = 'wo_requested_dt'): CarbonInterface
    {
        if (blank($value)) {
            return $enteredAt;
        }

        $requestedAt = Carbon::parse($value);

        if ($requestedAt->greaterThan($enteredAt)) {
            $what = $field === 'wo_requested_dt' ? 'date' : 'date and time';

            throw ValidationException::withMessages([$field => "The requested {$what} cannot be in the future."]);
        }

        return $requestedAt;
    }

    /** The date requested is stored without a time, whatever is assigned to it. */
    protected function woRequestedDt(): Attribute
    {
        return Attribute::make(
            set: fn (mixed $value): ?string => blank($value) ? null : Carbon::parse($value)->toDateString(),
        );
    }

    /** Entered in EMS on a later day than it was requested, e.g. the next morning. */
    public function wasEnteredLate(): bool
    {
        return $this->wo_requested_dt !== null
            && $this->wo_created_dt !== null
            && $this->wo_requested_dt->lt($this->wo_created_dt->copy()->startOfDay());
    }

    public function activityLabel(): string
    {
        return trim("{$this->wo_no} — {$this->wo_title}", ' —') ?: '#'.$this->getKey();
    }

    public $timestamps = false;

    protected $fillable = [
        'wo_no',
        'wo_eqm_id',
        'wo_dep_id',
        'wo_mt_id',
        'wo_title',
        'wo_req_desc',
        'wo_desc',
        'wo_root_cause',
        'wo_corrective_action',
        'wo_prio_id',
        'wo_status_id',
        'wo_attachments',
        'wo_created_by',
        'wo_created_dt',
        'wo_requested_dt',
        'wo_closed_dt',
        'wo_arrival_report_id',
        'wo_work_type',
        'wo_critical_type',
        'wo_problem_found',
        'wo_parts_replaced',
        'wo_parts_details',
        'wo_defective_parts',
        'wo_defective_returned_to',
        'wo_failure_codes',
        'wo_work_started_at',
        'wo_work_ended_at',
        'wo_completion_remarks',
        'wo_completion_attachments',
        'wo_completion_requested_by',
        'wo_completion_requested_dt',
        'wo_completion_corrections',
        'wo_completion_draft',
    ];

    protected $casts = [
        'wo_attachments' => 'array',
        'wo_created_dt' => 'datetime',
        'wo_requested_dt' => 'date',
        'wo_parts_replaced' => 'boolean',
        'wo_defective_parts' => 'boolean',
        'wo_failure_codes' => 'array',
        'wo_work_started_at' => 'datetime',
        'wo_work_ended_at' => 'datetime',
        'wo_completion_attachments' => 'array',
        'wo_completion_requested_dt' => 'datetime',
        'wo_completion_corrections' => 'array',
        'wo_completion_draft' => 'array',
    ];

    protected static function booted(): void
    {
        // A work order made for an arrival report that is cancelled or rejected sends the department's answer back to Pending.
        static::updated(function (WorkOrder $workOrder): void {
            if ($workOrder->wo_arrival_report_id === null || ! $workOrder->wasChanged('wo_status_id')) {
                return;
            }

            ArrivalReportService::safely(fn () => app(ArrivalReportService::class)->handleWorkOrderEnded($workOrder));
        });
    }

    public function arrivalReport(): BelongsTo
    {
        return $this->belongsTo(ArrivalReport::class, 'wo_arrival_report_id');
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class, 'wo_eqm_id', 'eqm_id');
    }

    /** The arrival reports of the unit this work order is for. */
    public function unitArrivalReports(): HasMany
    {
        return $this->hasMany(ArrivalReport::class, 'asset_id', 'wo_eqm_id');
    }

    /** The inspections of the unit this work order is for (matched by the unit's PRC code). */
    public function unitInspections(): HasManyThrough
    {
        return $this->hasManyThrough(MaintenanceInspection::class, Equipment::class, 'eqm_id', 'equipment_prc_code', 'wo_eqm_id', 'eqm_prc_code');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'wo_dep_id', 'dep_id');
    }

    public function maintenanceTask(): BelongsTo
    {
        return $this->belongsTo(MaintenanceTask::class, 'wo_mt_id', 'mt_id');
    }

    public function priority(): BelongsTo
    {
        return $this->belongsTo(Priority::class, 'wo_prio_id', 'prio_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class, 'wo_status_id', 'status_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'wo_created_by', 'user_id');
    }

    /** The technician who sent the work in for the manager's approval. */
    public function completionRequestedBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'wo_completion_requested_by', 'user_id');
    }

    /** Statuses in which the assigned technicians still work on it: in progress, or sent back by the manager. */
    public const TECHNICIAN_WORKING_STATUSES = ['inprog', 'rca'];

    public function isBeingWorkedOn(): bool
    {
        return in_array($this->wo_status_id, self::TECHNICIAN_WORKING_STATUSES, true);
    }

    /**
     * Whether the manager sent the submitted work back and it has not been submitted again: it is in progress although
     * completion was already asked for. ("rca" is how work sent back earlier was marked.)
     */
    public function wasSentBack(): bool
    {
        return $this->wo_status_id === 'rca'
            || ($this->wo_status_id === 'inprog' && $this->wo_completion_requested_dt !== null);
    }

    /** Completed and closed: the manager approved the finished work. */
    public function isCompleted(): bool
    {
        return $this->wo_status_id === 'cmp';
    }

    /** What the manager asked the technicians to fix when sending the completion back. */
    public function sendBackNote(): ?string
    {
        if (! $this->wasSentBack()) {
            return null;
        }

        $note = $this->logs()->where('wol_a_id', 'reject')->latest('wol_id')->value('wol_note');

        return filled($note) ? $note : null;
    }

    /** Hours between the work's begin and end time, or null when either is missing. */
    public function workDurationLabel(): ?string
    {
        if ($this->wo_work_started_at === null || $this->wo_work_ended_at === null) {
            return null;
        }

        $minutes = (int) $this->wo_work_started_at->diffInMinutes($this->wo_work_ended_at);

        return intdiv($minutes, 60).' h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).' min';
    }

    /**
     * What the technician reported when submitting the completed work, as label => text, for emails.
     * Parts that were not filled in are left out.
     *
     * @return array<string, string|null>
     */
    public function completionSummary(): array
    {
        $codes = collect($this->wo_failure_codes ?? [])
            ->map(fn (string $code): string => $code.' - '.config("work_orders.failure_codes.{$code}", $code))
            ->implode("\n");

        return [
            'What Was Found Wrong' => $this->wo_problem_found,
            'Cause of the Damage' => $this->wo_root_cause,
            'Work Done to Fix It' => $this->wo_corrective_action,
            'Parts Replaced' => $this->wo_parts_replaced === null ? null : ($this->wo_parts_replaced ? ($this->wo_parts_details ?: 'Yes') : 'No parts replaced'),
            'Defective Parts' => $this->wo_defective_parts === null ? null : ($this->wo_defective_parts ? 'Returned to '.$this->wo_defective_returned_to : 'None'),
            'Failure Codes' => $codes ?: null,
            'Work Time' => $this->wo_work_started_at && $this->wo_work_ended_at
                ? $this->wo_work_started_at->format('M d, Y h:i A').' to '.$this->wo_work_ended_at->format('M d, Y h:i A').' ('.$this->workDurationLabel().')'
                : null,
            'Remarks / Testing' => $this->wo_completion_remarks,
        ];
    }

    /**
     * The manager's corrections to the technician's answers, one line each, for screens and emails.
     *
     * @return list<string>
     */
    public function correctionLines(): array
    {
        $corrections = $this->wo_completion_corrections;

        if (blank($corrections)) {
            return [];
        }

        $oneLine = fn (?string $value): string => filled($value) ? str_replace("\n", ', ', $value) : '-';

        return [
            ...array_map(fn (array $change): string => "{$change['field']}: {$oneLine($change['from'])} → {$oneLine($change['to'])}", $corrections['changes']),
            "Reason: {$corrections['reason']} ({$corrections['by_name']})",
        ];
    }

    public function workers(): BelongsToMany
    {
        return $this->belongsToMany(AppUser::class, 'work_order_assignments', 'woa_wo_id', 'woa_worker_id', 'wo_id', 'user_id');
    }

    public function logUpdates(): HasMany
    {
        return $this->hasMany(WorkOrderLogUpdate::class, 'wolu_wo_id', 'wo_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(WorkOrderLog::class, 'wol_wo_id', 'wo_id');
    }

    /** The latest entry of the work order's history (its Logs tab). */
    public function latestLog(): HasOne
    {
        return $this->hasOne(WorkOrderLog::class, 'wol_wo_id', 'wo_id')->latestOfMany(['wol_dt', 'wol_id']);
    }

    /** When something was last logged; a work order without history counts from when it was created. */
    public function lastLoggedAt(): ?CarbonInterface
    {
        $loggedAt = $this->latestLog?->wol_dt;

        return $loggedAt === null ? $this->wo_created_dt : Carbon::parse($loggedAt);
    }

    /** What that last entry was, in the words of the screens. */
    public function lastLoggedAction(): string
    {
        if ($this->wasSentBack()) {
            return 'Sent back by the manager';
        }

        if ($this->wo_status_id === 'pndwor' && $this->latestLog?->wol_a_id === 'create') {
            return 'Requested';
        }

        return $this->latestLog?->wol_a_log ?: 'Created';
    }

    /** Oldest last entry first: the one that has waited the longest. */
    public function scopeOrderByLastLogged(Builder $query): Builder
    {
        return $query->orderByRaw('coalesce((select max(wol_dt) from work_order_logs where work_order_logs.wol_wo_id = work_orders.wo_id), work_orders.wo_created_dt)');
    }

    public function reportSubmissions(): HasMany
    {
        return $this->hasMany(ReportSubmission::class, 'rs_wo_id', 'wo_id');
    }

    public function notes()
    {
        return $this->hasMany(WorkOrderNote::class, 'won_wo_id', 'wo_id');
    }

    // public function getRouteKeyName()
    // {
    //     return 'wo_no';
    // }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            // Half-written answers: what counts is what gets submitted.
            ->logExcept(['wo_completion_draft'])
            ->logOnlyDirty()
            ->useLogName('WorkOrder')
            ->setDescriptionForEvent(fn (string $eventName) => "Work Order has been {$eventName}")
            ->dontSubmitEmptyLogs();
    }
}
