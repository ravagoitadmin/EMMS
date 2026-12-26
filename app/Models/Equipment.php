<?php

namespace App\Models;

use App\Enums\LifecycleStatus;
use Carbon\Carbon;
use Database\Factories\EquipmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Equipment extends Model
{
    /** @use HasFactory<EquipmentFactory> */
    use HasFactory;

    use LogsActivity;

    protected $table = 'equipment_units';

    protected $primaryKey = 'eqm_id';

    protected $fillable = [
        'asset_type_id',
        'parent_id',
        'lifecycle_status_id',
        'location_id',
        'year_model',
        'specifications',

        'eqmc_name',
        'eqm_eqmm_id',
        'eqm_brand_id',
        'eqm_eqmt_id',
        'eqm_chassis_no',
        'eqm_date_purchased',
        'eqm_name',
        'eqm_pm_itrv_type',
        'eqm_pm_itrv_value',
        'eqm_pm_itrv_start_date',
        'eqm_next_pm_due_at',
        'eqm_last_pm_notified_at',
        'eqm_vin',
        'eqm_plate_num',
        'eqm_prc_code',
        'eqm_serial_num',
        'eqm_engine',
        'eqm_updated_at',
    ];

    public $timestamps = false;

    // ✅ With casts - Clean and safe
    protected $casts = [
        'eqm_pm_itrv_start_date' => 'date',
        'eqm_next_pm_due_at' => 'date',
        'eqm_last_pm_notified_at' => 'date',
    ];

    // public function type(): HasOneThrough
    // {
    //     return $this->hasOneThrough(
    //         EquipmentType::class,
    //         EquipmentModel::class,
    //         'eqmm_id',
    //         'eqmt_id',
    //         'eqm_eqmm_id',
    //         'eqmm_eqmt_id'
    //     );
    // }

    public function assetType(): BelongsTo
    {
        return $this->belongsTo(AssetType::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    public function tags(): HasMany
    {
        return $this->hasMany(AssetTag::class, 'asset_parent_id', 'eqm_id');
    }

    /**
     * Logs of every tag attached to this equipment.
     */
    public function tagLogs(): HasManyThrough
    {
        return $this->hasManyThrough(
            AssetTagLog::class,
            AssetTag::class,
            'asset_parent_id', // asset_tags.asset_parent_id -> equipment
            'tag_id',          // asset_tag_logs.tag_id -> asset_tags
            'eqm_id',
            'tag_id',
        );
    }

    /**
     * The equipment's trips (time out / time in) built from its tag scans.
     */
    public function movements(): HasMany
    {
        return $this->hasMany(AssetMovement::class, 'asset_id', 'eqm_id');
    }

    public function arrivalReports(): HasMany
    {
        return $this->hasMany(ArrivalReport::class, 'asset_id', 'eqm_id');
    }

    public function editLogs(): HasMany
    {
        return $this->hasMany(AssetEditLog::class, 'asset_id', 'eqm_id');
    }

    /**
     * Persist the model inside a transaction so the edit-log write (below) is atomic with the save.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if (! $this->exists) {
            return parent::save($options);
        }

        return DB::transaction(fn (): bool => parent::save($options));
    }

    public const ASSET_COUNTS_CACHE_KEY = 'equipment_units.asset_counts';

    /**
     * Asset counts for the sidebar badges, keyed by asset type code plus 'total' (every asset, typed or not).
     * One grouped query shared by all four menu items, kept for a short time and cleared when an asset
     * is saved or deleted (bulk writes that skip model events are picked up when it expires).
     *
     * @return array<string, int>
     */
    public static function assetCounts(): array
    {
        return Cache::remember(self::ASSET_COUNTS_CACHE_KEY, now()->addSeconds(30), function (): array {
            $rows = DB::table('equipment_units as eu')
                ->leftJoin('asset_types as at', 'at.id', '=', 'eu.asset_type_id')
                ->groupBy('at.code')
                ->selectRaw('at.code as code, COUNT(*) as aggregate')
                ->get();

            return [
                'total' => (int) $rows->sum('aggregate'),
                AssetType::EQUIPMENT => (int) $rows->firstWhere('code', AssetType::EQUIPMENT)?->aggregate,
                AssetType::ACCESSORY => (int) $rows->firstWhere('code', AssetType::ACCESSORY)?->aggregate,
                AssetType::SERVICE_VEHICLE => (int) $rows->firstWhere('code', AssetType::SERVICE_VEHICLE)?->aggregate,
            ];
        });
    }

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::ASSET_COUNTS_CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::ASSET_COUNTS_CACHE_KEY));

        // Runs after the UPDATE query and after EquipmentObserver::saving() has
        // mutated fields (parent_id, eqm_eqmt_id, eqm_next_pm_due_at), but before
        // syncOriginal() — so getChanges()/getOriginal() both reflect the true diff.
        static::updated(function (self $equipment): void {
            $diff = collect($equipment->getChanges())
                ->except('eqm_updated_at')
                ->mapWithKeys(fn ($new, $field) => [
                    // Locations are stored by path so the log stays readable after the location is renamed or deleted.
                    $field => $field === 'location_id'
                        ? [
                            'old' => Location::pathForId($equipment->getOriginal($field)),
                            'new' => Location::pathForId($new),
                        ]
                        : [
                            'old' => $equipment->getOriginal($field),
                            'new' => $new,
                        ],
                ])
                ->toArray();

            if (empty($diff)) {
                return;
            }

            $equipment->editLogs()->create([
                'changes' => $diff,
                'performed_by' => Auth::id(),
                'logged_at' => now(),
            ]);
        });
    }

    protected function specifications(): Attribute
    {
        return Attribute::make(
            set: function (?string $value) {
                $stripped = trim(html_entity_decode(strip_tags($value ?? ''), ENT_QUOTES));

                return $stripped === '' ? null : $value;
            },
        );
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id', 'eqm_id');
    }

    public function accessories(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id', 'eqm_id');
    }

    /**
     * How the asset is listed in pickers: "CODE - Name", or the name alone when it has no asset code.
     */
    public function assetCodeAndName(): string
    {
        return filled($this->eqm_prc_code)
            ? "{$this->eqm_prc_code} - {$this->eqm_name}"
            : (string) $this->eqm_name;
    }

    /**
     * An accessory allocated to an equipment has no location of its own;
     * it sits wherever its parent equipment is.
     */
    public function isAllocatedAccessory(): bool
    {
        return $this->isAccessory() && filled($this->parent_id);
    }

    /**
     * The location to display: the parent equipment's location for an allocated
     * accessory, otherwise the asset's own location.
     */
    public function effectiveLocation(): ?Location
    {
        return $this->isAllocatedAccessory()
            ? $this->parent?->location
            : $this->location;
    }

    public function isEquipmentAsset(): bool
    {
        if ($this->relationLoaded('assetType')) {
            return $this->assetType?->isEquipment() === true;
        }

        return (int) $this->asset_type_id === (int) AssetType::equipmentId();
    }

    public function isAccessory(): bool
    {
        if ($this->relationLoaded('assetType')) {
            return $this->assetType?->isAccessory() === true;
        }

        return (int) $this->asset_type_id === (int) AssetType::accessoryId();
    }

    public function isServiceVehicle(): bool
    {
        if ($this->relationLoaded('assetType')) {
            return $this->assetType?->isServiceVehicle() === true;
        }

        return (int) $this->asset_type_id === (int) AssetType::serviceVehicleId();
    }

    /**
     * Assets whose time out / time in are tracked (equipment and service vehicles; accessories are not).
     */
    public function isMovementTracked(): bool
    {
        return $this->isEquipmentAsset() || $this->isServiceVehicle();
    }

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeMovementTracked(Builder $query): Builder
    {
        return $query->whereHas(
            'assetType',
            fn (Builder $assetTypeQuery) => $assetTypeQuery->whereIn('code', [AssetType::EQUIPMENT, AssetType::SERVICE_VEHICLE])
        );
    }

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeOfAssetType(Builder $query, string $code): Builder
    {
        return $query->whereHas(
            'assetType',
            fn (Builder $assetTypeQuery) => $assetTypeQuery->where('code', $code)
        );
    }

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeEquipmentAssets(Builder $query): Builder
    {
        return $query->ofAssetType(AssetType::EQUIPMENT);
    }

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeAccessories(Builder $query): Builder
    {
        return $query->ofAssetType(AssetType::ACCESSORY);
    }

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeServiceVehicles(Builder $query): Builder
    {
        return $query->ofAssetType(AssetType::SERVICE_VEHICLE);
    }

    /**
     * Assets still in service: every lifecycle status except Retired and Disposed (an asset without one counts as in service).
     *
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeInService(Builder $query): Builder
    {
        $column = $query->qualifyColumn('lifecycle_status_id');

        return $query->where(fn (Builder $inService) => $inService
            ->whereNull($column)
            ->orWhereNotIn($column, LifecycleStatus::outOfService()));
    }

    /**
     * Assets a maintenance inspection can be created for: equipment and service vehicles (never accessories) that
     * are Deployed, Available or Under Maintenance.
     *
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeInspectable(Builder $query): Builder
    {
        return $query
            ->whereHas('assetType', fn (Builder $assetTypeQuery) => $assetTypeQuery->whereIn('code', [AssetType::EQUIPMENT, AssetType::SERVICE_VEHICLE]))
            ->whereIn($query->qualifyColumn('lifecycle_status_id'), LifecycleStatus::inspectable());
    }

    /**
     * @param  Builder<Equipment>  $query
     * @return Builder<Equipment>
     */
    public function scopeOutOfService(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('lifecycle_status_id'), LifecycleStatus::outOfService());
    }

    public function lifecycle(): ?LifecycleStatus
    {
        return LifecycleStatus::tryFrom((string) $this->lifecycle_status_id);
    }

    public function isInService(): bool
    {
        return ! $this->lifecycle()?->isOutOfService();
    }

    public function isDisposed(): bool
    {
        return $this->lifecycle() === LifecycleStatus::Disposed;
    }

    public function lifecycleStatus(): BelongsTo
    {
        return $this->belongsTo(Status::class, 'lifecycle_status_id', 'status_id');
    }

    /**
     * Who the unit is deployed to: the lessee of its latest deployment, while it is Deployed.
     */
    public function currentLesseeName(): ?string
    {
        if ($this->lifecycle_status_id !== LifecycleStatus::Deployed->value) {
            return null;
        }

        return $this->lifecycleLogs()
            ->deployments()
            ->whereNotNull('lessee_name')
            ->latest('logged_at')
            ->value('lessee_name');
    }

    public function lifecycleLogs(): HasMany
    {
        return $this->hasMany(LifecycleLog::class, 'asset_id', 'eqm_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            EquipmentCategory::class,
            'equipment_unit_category',
            'eqm_id',
            'eqmc_id',
            'eqm_id',
            'eqmc_id'
        );
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(EquipmentType::class, 'eqm_eqmt_id', 'eqmt_id');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(EquipmentBrand::class, 'eqm_brand_id', 'eqmb_id');
    }

    public function equipmentBrand(): BelongsTo
    {
        return $this->brand();
    }

    public function equipmentModel()
    {
        return $this->belongsTo(EquipmentModel::class, 'eqm_eqmm_id', 'eqmm_id');
    }

    // public function tasks(): BelongsToMany
    // {
    //     return $this->belongsToMany(Task::class, 'equipment_type_task_checklist_template', 'etct_eqmt_id', 'etct_task_id');
    // }

    public function scheduledTasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'equipment_tasks_schedules', 'ets_eqm_id', 'ets_task_id')
            ->withPivot([
                'ets_id',
                'ets_dep_id',
                'ets_sort_order',
                'ets_itrv_years',
                'ets_itrv_months',
                'ets_itrv_weeks',
                'ets_itrv_days',
                'ets_sched_time',
                'ets_due_effectivity_dt',
                'ets_due_dt',
                'ets_assigned_by',
                'ets_assigned_at',
            ]);
    }

    public function equipmentTasksSchedules(): HasMany
    {
        // return $this->hasMany(EquipmentTasksSchedule::class, 'ets_eqm_id', 'eqm_id');
        return $this->hasMany(EquipmentTasksSchedule::class, 'ets_eqm_id', 'eqm_id')
            ->when(
                Auth::check() && ! Auth::user()->hasRole('super_admin'),
                fn ($query) => $query->where('ets_dep_id', Auth::user()->user_dep_id)
            );
    }

    public function equipmentTaskChecklistTemplates(): HasManyThrough
    {
        return $this->hasManyThrough(
            EquipmentTaskChecklistTemplate::class,
            EquipmentModel::class,
            'eqmm_id',
            'etct_eqmt_id',
            'eqm_eqmm_id',
            'eqmm_eqmt_id'
        );
    }

    /**
     * Closed maintenance inspections of this asset. They store the equipment as text, so they are matched by PRC code.
     */
    public function maintenanceInspections(): HasMany
    {
        return $this->hasMany(MaintenanceInspection::class, 'equipment_prc_code', 'eqm_prc_code');
    }

    /**
     * Closed AIMS inspections of this asset, matched by PRC code.
     */
    public function aimsInspections(): HasMany
    {
        return $this->hasMany(AimsInspection::class, 'equipment_prc_code', 'eqm_prc_code');
    }

    public function workOrders(): HasMany
    {
        return $this->hasMany(WorkOrder::class, 'wo_eqm_id', 'eqm_id');
    }

    public function maintenanceTasks(): HasMany
    {
        return $this->hasMany(MaintenanceTask::class, 'mt_eqm_id', 'eqm_id');
    }

    public function calculateNextDueDate(): ?Carbon
    {
        if (! $this->eqm_pm_itrv_start_date || ! $this->eqm_pm_itrv_type || ! $this->eqm_pm_itrv_value) {
            return null;
        }

        // Use last notified date if available, otherwise use start date
        $baseDate = $this->eqm_last_pm_notified_at
            ? Carbon::parse($this->eqm_last_pm_notified_at)
            : Carbon::parse($this->eqm_pm_itrv_start_date);

        if ($this->eqm_pm_itrv_type === 'monthly') {
            return $baseDate->addMonths($this->eqm_pm_itrv_value);
        }

        return $baseDate->addWeeks($this->eqm_pm_itrv_value);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['eqm_name'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
