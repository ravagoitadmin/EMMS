<?php

namespace App\Models;

use Carbon\CarbonInterface;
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
     * Movements waiting for the asset team to verify or reject them: every one, not only the unit's latest.
     */
    public function scopeForVerification(Builder $query): Builder
    {
        return $query->where('check_status', AssetMovement::CHECK_WAITING);
    }

    public function isOut(): bool
    {
        return $this->direction === self::OUT;
    }

    /**
     * Who verified or rejected this reading, when and why (from the trip).
     */
    public function checkedBy(): ?AppUser
    {
        return $this->isOut() ? $this->trip?->outCheckedBy : $this->trip?->inCheckedBy;
    }

    public function checkedAt(): ?CarbonInterface
    {
        return $this->isOut() ? $this->trip?->out_checked_at : $this->trip?->in_checked_at;
    }

    public function checkRemarks(): ?string
    {
        return $this->isOut() ? $this->trip?->out_check_remarks : $this->trip?->in_check_remarks;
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
