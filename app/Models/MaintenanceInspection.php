<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\MaintenanceInspectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A maintenance inspection, done entirely in EMS: requested or created, answered by the technicians, approved by the
 * verifiers. Inspections from before this came over from AppSheet and stay as they were.
 *
 * Department, equipment, checklist and people are also kept as text, so history survives those records changing.
 * Inspections have nothing to do with work orders.
 */
class MaintenanceInspection extends Model
{
    /** @use HasFactory<MaintenanceInspectionFactory> */
    use HasFactory;

    public const STATUS_PENDING_MANAGER = 'Pending - Manager Approval';

    public const STATUS_PENDING_TECH = 'Pending - Tech Submission';

    public const STATUS_PENDING_VERIFIER = 'Pending - Verifier Approval';

    public const STATUS_REJECTED = 'Rejected';

    /** What the screens show for the stored statuses that read like system codes. */
    public const STATUS_LABELS = [
        self::STATUS_PENDING_MANAGER => 'Waiting for Manager',
        self::STATUS_PENDING_TECH => 'Waiting for Technician',
        self::STATUS_PENDING_VERIFIER => 'Waiting for Verifier',
    ];

    public static function statusLabel(?string $status): ?string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    public const STATUS_COMPLETED = 'Completed';

    public const STATUS_CANCELLED = 'Cancelled';

    /** AppSheet status ids (the "statuses" tab). */
    public const CODE_PENDING_MANAGER = 'pim';

    public const CODE_PENDING_TECH = 'pitt';

    public const CODE_PENDING_VERIFIER = 'piv';

    public const CODE_COMPLETED = 'clrd';

    public const CODE_CANCELLED = 'cncld';

    public const CODE_REJECTED = 'rej';

    public const CLOSED_CODES = [self::CODE_COMPLETED, self::CODE_CANCELLED, self::CODE_REJECTED];

    /** Permissions are named "Ability:MaintenanceInspectionResource" and ticked per role in Roles & Permissions. */
    public const RESOURCE = 'MaintenanceInspectionResource';

    public $timestamps = false;

    protected $fillable = [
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
        'request_attachments',
        'tech_attachments',
        'verifier_attachments',
        'submitted_at',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'closed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'verified_at' => 'datetime',
            'request_attachments' => 'array',
            'tech_attachments' => 'array',
            'verifier_attachments' => 'array',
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
     * Whether the user may do something with inspections: a super admin always, anyone else when the ability is ticked
     * for one of their roles (Roles & Permissions). Who the inspection is for still applies on top of it.
     */
    public static function allows(?AppUser $user, string $ability): bool
    {
        return $user !== null
            && ($user->hasRole('super_admin') || $user->can("{$ability}:".self::RESOURCE));
    }

    /**
     * What a user may see: everything for a super admin; otherwise the inspections they are a technician or verifier of,
     * the ones they requested, and (with "View Department" ticked) every inspection of their own department.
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

        return $query->where(function (Builder $visible) use ($user, $departmentCode): void {
            $visible->whereHas('assignments', fn (Builder $assignment) => $assignment->where('user_id', $user->user_id))
                ->orWhereRaw('lower(requested_by) = ?', [strtolower((string) $user->user_email)]);

            if ($departmentCode !== null && self::allows($user, 'ViewDepartment')) {
                $visible->orWhere('department_code', $departmentCode);
            }
        });
    }

    /**
     * What is waiting for the user to act on: inspections to answer (technician), to verify (verifier) and requests to
     * approve (manager), as far as the matching permission is ticked.
     *
     * @param  Builder<MaintenanceInspection>  $query
     * @return Builder<MaintenanceInspection>
     */
    public function scopeWaitingFor(Builder $query, AppUser $user): Builder
    {
        $isSuperAdmin = $user->hasRole('super_admin');
        $departmentCode = $user->department?->dep_code;

        return $query->where(function (Builder $waiting) use ($user, $isSuperAdmin, $departmentCode): void {
            $waiting->whereRaw('1 = 0');

            foreach ([
                'Answer' => [self::CODE_PENDING_TECH, MaintenanceInspectionAssignment::TECHNICIAN],
                'Verify' => [self::CODE_PENDING_VERIFIER, MaintenanceInspectionAssignment::VERIFIER],
            ] as $ability => [$code, $role]) {
                if (self::allows($user, $ability)) {
                    $waiting->orWhere(fn (Builder $mine) => $mine->where('status_code', $code)
                        ->whereHas('assignments', fn (Builder $assignment) => $assignment->where('user_id', $user->user_id)->where('role', $role)));
                }
            }

            if (self::allows($user, 'Approve') && ($isSuperAdmin || $departmentCode !== null)) {
                $waiting->orWhere(fn (Builder $requests) => $requests->where('status_code', self::CODE_PENDING_MANAGER)
                    ->when(! $isSuperAdmin, fn (Builder $own) => $own->where('department_code', $departmentCode)));
            }
        });
    }

    public function isVisibleTo(?AppUser $user): bool
    {
        return self::query()->visibleTo($user)->whereKey($this->getKey())->exists();
    }

    /** Whether the user is in the same department as the inspection (a super admin is in every department). */
    public function isInDepartmentOf(AppUser $user): bool
    {
        return $user->hasRole('super_admin')
            || strcasecmp((string) $user->department?->dep_code, (string) $this->department_code) === 0;
    }

    public function isAssignedTo(AppUser $user, string $role): bool
    {
        return $this->assignments()->where('user_id', $user->user_id)->where('role', $role)->exists();
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(MaintenanceInspectionAssignment::class);
    }

    /**
     * The active people who are technicians (or verifiers) of this inspection.
     *
     * @return Collection<int, AppUser>
     */
    public function assignedUsers(string $role): Collection
    {
        return AppUser::query()
            ->where('is_active', true)
            ->whereIn('user_id', $this->assignments()->where('role', $role)->select('user_id'))
            ->get();
    }

    public function isWaitingFor(string $statusCode): bool
    {
        return $this->status_code === $statusCode;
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

    /** The latest entry of the inspection's history. */
    public function latestLog(): HasOne
    {
        return $this->hasOne(MaintenanceInspectionLog::class)->latestOfMany(['logged_at', 'id']);
    }

    /** When something was last logged; an inspection without history counts from when it was requested. */
    public function lastLoggedAt(): ?CarbonInterface
    {
        return $this->latestLog?->logged_at ?? $this->requested_at;
    }

    /** What that last entry was, in the words of the screens. */
    public function lastLoggedAction(): ?string
    {
        $action = $this->latestLog?->action;
        $isWithTechnician = $this->status_code === self::CODE_PENDING_TECH;

        return match (true) {
            $action === 'Approved' && $isWithTechnician => 'Request approved',
            $action === 'Rejected' && $isWithTechnician => 'Sent back by the verifier',
            $action === 'Submitted' => 'Answers submitted',
            default => $action,
        };
    }

    /** Newest last entry first. */
    public function scopeOrderByLastLogged(Builder $query): Builder
    {
        return $query->orderByRaw('coalesce((select max(logged_at) from maintenance_inspection_logs where maintenance_inspection_logs.maintenance_inspection_id = maintenance_inspections.id), maintenance_inspections.requested_at) desc');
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
