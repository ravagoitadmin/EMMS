<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone assigned to an inspection as a technician or verifier.
 */
class MaintenanceInspectionAssignment extends Model
{
    public const TECHNICIAN = 'technician';

    public const VERIFIER = 'verifier';

    public $timestamps = false;

    protected $fillable = ['maintenance_inspection_id', 'user_id', 'role'];

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(MaintenanceInspection::class, 'maintenance_inspection_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'user_id', 'user_id');
    }
}
