<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * The history of an arrival report. Append-only: an entry is never changed or deleted.
 */
class ArrivalReportLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'arrival_report_id',
        'department_id',
        'event',
        'message',
        'user_id',
        'user_name',
        'logged_at',
    ];

    protected function casts(): array
    {
        return ['logged_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException('The arrival report history cannot be changed.');
        });

        static::deleting(function (): void {
            throw new RuntimeException('The arrival report history cannot be deleted.');
        });
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ArrivalReport::class, 'arrival_report_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id', 'dep_id');
    }
}
