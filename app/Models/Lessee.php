<?php

namespace App\Models;

use App\Jobs\PushLesseeToAppSheet;
use App\Services\AppSheet\AppSheetClient;
use Database\Factories\LesseeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lessee extends Model
{
    /** @use HasFactory<LesseeFactory> */
    use HasFactory;

    protected $fillable = [
        'company_name',
        'contact_person',
        'contact_number',
        'email',
        'address',
        'is_active',
    ];

    protected static function booted(): void
    {
        static::creating(function (Lessee $lessee): void {
            $lessee->appsheet_id ??= AppSheetClient::newId();
        });

        // The AppSheet "lessees" tab follows every change made in EMS (id and name only).
        static::created(function (Lessee $lessee): void {
            PushLesseeToAppSheet::dispatch($lessee->getKey())->afterCommit();
        });

        static::updated(function (Lessee $lessee): void {
            if ($lessee->wasChanged('company_name')) {
                PushLesseeToAppSheet::dispatch($lessee->getKey())->afterCommit();
            }
        });

        static::deleted(function (Lessee $lessee): void {
            PushLesseeToAppSheet::dispatch(null, $lessee->appsheet_id)->afterCommit();
        });
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function lifecycleLogs(): HasMany
    {
        return $this->hasMany(LifecycleLog::class, 'lessee_id');
    }

    /**
     * A lessee that appears in any history can only be switched off, never deleted.
     */
    public function isUsed(): bool
    {
        return $this->lifecycleLogs()->exists();
    }
}
