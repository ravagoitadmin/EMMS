<?php

namespace App\Models;

use Database\Factories\MaintenanceInspectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A maintenance inspection. Managers create and cancel it in EMS (it is then sent to AppSheet); technicians fill
 * in the checklist and verifiers approve it in AppSheet, and EMS reads that progress from the sheet every minute.
 * Inspections created in AppSheet before this came from the sheet only (push_state null).
 *
 * Department, equipment, checklist and people are also kept as text, so history survives those records changing.
 * Inspections have nothing to do with work orders.
 */
class MaintenanceInspection extends Model
{
    /** @use HasFactory<MaintenanceInspectionFactory> */
    use HasFactory;

    public const STATUS_PENDING_TECH = 'Pending - Tech Submission';

    public const STATUS_COMPLETED = 'Completed';

    public const STATUS_CANCELLED = 'Cancelled';

    /** AppSheet status ids (the "statuses" tab). */
    public const CODE_PENDING_TECH = 'pitt';

    public const CODE_PENDING_VERIFIER = 'piv';

    public const CODE_COMPLETED = 'clrd';

    public const CODE_CANCELLED = 'cncld';

    public const CLOSED_CODES = [self::CODE_COMPLETED, self::CODE_CANCELLED];

    /** Sending an inspection created or cancelled in EMS to AppSheet. */
    public const PUSH_PENDING = 'pending';

    public const PUSH_SENT = 'sent';

    public const PUSH_FAILED = 'failed';

    public $timestamps = false;

    protected $fillable = [
        'appsheet_id',
        'inspection_no',
        'status',
        'status_code',
        'department_code',
        'department_name',
        'equipment_prc_code',
        'equipment_name',
        'equipment_id',
        'checklist_name',
        'inspection_checklist_id',
        'requested_by',
        'requested_at',
        'created_by',
        'asset_admin_manager_note',
        'manager_action',
        'manager_action_by',
        'manager_remarks',
        'technicians',
        'verifiers',
        'tech_action',
        'tech_action_by',
        'tech_remarks',
        'verifier_action',
        'verifier_action_by',
        'verifier_remarks',
        'cancel_remarks',
        'closed_at',
        'sheet_hash',
        'push_state',
        'push_error',
        'push_attempts',
        'push_attempted_at',
        'appsheet_created_at',
        'appsheet_cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'closed_at' => 'datetime',
            'push_attempts' => 'integer',
            'push_attempted_at' => 'datetime',
            'appsheet_created_at' => 'datetime',
            'appsheet_cancelled_at' => 'datetime',
        ];
    }

    /**
     * Whether the user's role alone gives access: super admins, and managers of a maintenance department
     * (Mechanical, Electrical or Preventive). Other roles need the Shield permission.
     */
    public static function roleGrantsAccess(?AppUser $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasRole('super_admin')
            || ($user->hasRole('manager') && (bool) $user->department?->is_maintenance);
    }

    /**
     * Who may create and cancel inspections: super admins, and managers of a maintenance department (their own
     * department only). Technicians and verifiers work in AppSheet.
     */
    public static function canManage(?AppUser $user, ?string $departmentCode = null): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->hasRole('super_admin')) {
            return true;
        }

        if (! $user->hasRole('manager') || ! $user->department?->is_maintenance) {
            return false;
        }

        return $departmentCode === null || strcasecmp((string) $user->department->dep_code, $departmentCode) === 0;
    }

    /**
     * What a user may see: everything for a super admin, otherwise only their own department's inspections.
     *
     * @param  Builder<MaintenanceInspection>  $query
     * @return Builder<MaintenanceInspection>
     */
    public function scopeVisibleTo(Builder $query, ?AppUser $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hasRole('super_admin')) {
            return $query;
        }

        $departmentCode = $user->department?->dep_code;

        return $departmentCode === null
            ? $query->whereRaw('1 = 0')
            : $query->where('department_code', $departmentCode);
    }

    /**
     * Inspections EMS still has to send to AppSheet, or whose last attempt failed.
     *
     * @param  Builder<MaintenanceInspection>  $query
     * @return Builder<MaintenanceInspection>
     */
    public function scopeAwaitingPush(Builder $query): Builder
    {
        return $query->whereIn('push_state', [self::PUSH_PENDING, self::PUSH_FAILED]);
    }

    public function isClosed(): bool
    {
        if ($this->status_code !== null) {
            return in_array($this->status_code, self::CLOSED_CODES, true);
        }

        // Older rows copied from AppSheet before status codes were kept.
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED], true);
    }

    public function isCancelled(): bool
    {
        return $this->status_code === self::CODE_CANCELLED || $this->status === self::STATUS_CANCELLED;
    }

    /** Created in EMS (as opposed to copied from AppSheet). */
    public function isFromEms(): bool
    {
        return $this->push_state !== null;
    }

    /** Cancelled in EMS, but AppSheet does not know yet. */
    public function hasUnsentCancel(): bool
    {
        return $this->isFromEms() && $this->isCancelled() && $this->appsheet_cancelled_at === null;
    }

    /**
     * @return list<string>
     */
    public function technicianEmails(): array
    {
        return self::splitList($this->technicians);
    }

    /**
     * @return list<string>
     */
    public function verifierEmails(): array
    {
        return self::splitList($this->verifiers);
    }

    /**
     * "a@x.com, b@x.com" (or AppSheet's "a@x.com , b@x.com") as a list.
     *
     * @return list<string>
     */
    public static function splitList(?string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), fn (string $part): bool => $part !== ''));
    }

    public function items(): HasMany
    {
        return $this->hasMany(MaintenanceInspectionItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(MaintenanceInspectionLog::class)->orderBy('logged_at')->orderBy('id');
    }

    /**
     * The live equipment record, matched by PRC code. Null when the equipment is gone or has no code.
     */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class, 'equipment_prc_code', 'eqm_prc_code');
    }

    public function checklist(): BelongsTo
    {
        return $this->belongsTo(InspectionChecklist::class, 'inspection_checklist_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'created_by', 'user_id');
    }
}
