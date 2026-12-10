<?php

namespace App\Models;

use App\Enums\LifecycleStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One time out or one time in of an equipment unit or service vehicle (the equipment_movements view over the
 * trips). Read-only: change the trip instead.
 */
class EquipmentMovement extends Model
{
    public const OUT = 'out';

    public const IN = 'in';

    protected $table = 'equipment_movements';

    public $timestamps = false;

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'moved_at' => 'datetime',
            'is_manual' => 'boolean',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Equipment::class, 'asset_id', 'eqm_id');
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(AssetMovement::class, 'asset_movement_id');
    }

    public function yard(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'yard_id');
    }

    /**
     * Movements waiting for the asset team: a time out whose unit is in Trip Out, or a time in whose unit is in Trip
     * In, and it is the unit's latest one (the one that put it there).
     */
    public function scopeForVerification(Builder $query): Builder
    {
        return $query->where(fn (Builder $waiting) => $waiting
            ->where(fn (Builder $out) => $out
                ->where('direction', self::OUT)
                ->whereHas('asset', fn (Builder $asset) => $asset->where('lifecycle_status_id', LifecycleStatus::TripOut->value))
                ->whereRaw('moved_at = (SELECT MAX(latest.time_out) FROM asset_movements AS latest WHERE latest.asset_id = equipment_movements.asset_id AND latest.disregarded_at IS NULL)'))
            ->orWhere(fn (Builder $in) => $in
                ->where('direction', self::IN)
                ->whereHas('asset', fn (Builder $asset) => $asset->where('lifecycle_status_id', LifecycleStatus::TripIn->value))
                ->whereRaw('moved_at = (SELECT MAX(latest.time_in) FROM asset_movements AS latest WHERE latest.asset_id = equipment_movements.asset_id AND latest.disregarded_at IS NULL)')));
    }

    public function isOut(): bool
    {
        return $this->direction === self::OUT;
    }

    /**
     * Who typed this time out or time in, when it was entered by hand (from the trip).
     */
    public function enteredBy(): ?AppUser
    {
        return $this->isOut() ? $this->trip?->manualOutBy : $this->trip?->manualInBy;
    }

    /**
     * The remarks typed with a time out or time in entered by hand (from the trip).
     */
    public function manualRemarks(): ?string
    {
        return $this->isOut() ? $this->trip?->manual_out_remarks : $this->trip?->manual_in_remarks;
    }
}
