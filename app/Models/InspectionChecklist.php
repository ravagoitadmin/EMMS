<?php

namespace App\Models;

use App\Services\AppSheet\AppSheetClient;
use Database\Factories\InspectionChecklistFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A checklist template for maintenance inspections (the AppSheet "checklists" tab). Maintained in EMS and sent to
 * AppSheet; appsheet_id is its chk_id there.
 */
class InspectionChecklist extends Model
{
    /** @use HasFactory<InspectionChecklistFactory> */
    use HasFactory;

    /** chk_type values (the "checklist_items_checklists_types" tab). */
    public const TYPES = [
        'poi' => 'Pre-Operational Inspection',
        'pm' => 'Preventive Maintenance',
    ];

    public const PUSH_PENDING = 'pending';

    public const PUSH_SENT = 'sent';

    public const PUSH_FAILED = 'failed';

    protected $fillable = [
        'appsheet_id',
        'name',
        'type',
        'department_code',
        'push_state',
        'push_error',
        'pushed_at',
    ];

    protected function casts(): array
    {
        return [
            'pushed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (InspectionChecklist $checklist): void {
            $checklist->appsheet_id ??= AppSheetClient::newId();
        });
    }

    /**
     * Super admins see every template; anyone else only their own department's.
     *
     * @param  Builder<InspectionChecklist>  $query
     * @return Builder<InspectionChecklist>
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

    public function items(): HasMany
    {
        return $this->hasMany(InspectionChecklistItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(MaintenanceInspection::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_code', 'dep_code');
    }

    /** A template that inspections were made from is kept, so their history still names it. */
    public function isInUse(): bool
    {
        return $this->inspections()->exists();
    }
}
