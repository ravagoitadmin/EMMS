<?php

namespace App\Models;

use App\Models\Concerns\LogsChanges;
use App\Services\Lifecycle\TripInService;
use App\Services\Lifecycle\TripOutService;
use Carbon\CarbonInterface;
use Closure;
use Database\Factories\AssetMovementFactory;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One trip of an equipment unit: the OUT scan and the IN scan that belong together, and how the trip was verified.
 *
 * Status is derived from the columns and never stored (first match wins):
 * disregarded, acknowledged, pending acknowledgement (both times), missing time out, missing time in.
 */
class AssetMovement extends Model
{
    /** @use HasFactory<AssetMovementFactory> */
    use HasFactory;

    use LogsChanges;

    /** The counts behind the list tabs and the dashboard; cleared whenever a trip changes. */
    public const STATUS_COUNTS_CACHE_KEY = 'asset_movements.status_counts';

    public const STATUS_DISREGARDED = 'disregarded';

    public const STATUS_ACKNOWLEDGED = 'acknowledged';

    public const STATUS_PENDING_ACKNOWLEDGEMENT = 'pending_acknowledgement';

    public const STATUS_MISSING_TIME_OUT = 'missing_time_out';

    public const STATUS_MISSING_TIME_IN = 'missing_time_in';

    /** The check of one equipment reading (out_check, in_check). Empty: an older reading nobody was asked about. */
    public const CHECK_WAITING = 'waiting';

    public const CHECK_VERIFIED = 'verified';

    public const CHECK_REJECTED = 'rejected';

    protected static function booted(): void
    {
        // These return nothing on purpose: a listener that returns false (Cache::forget does, for a key that is not
        // cached) stops every listener after it.
        static::saved(function (): void {
            Cache::forget(self::STATUS_COUNTS_CACHE_KEY);
        });
        static::deleted(function (): void {
            Cache::forget(self::STATUS_COUNTS_CACHE_KEY);
        });

        // Every time out and time in of equipment waits for the asset team to check it, and the newest one puts the
        // unit in Trip Out or Trip In. A service vehicle keeps its status, but its location follows its time in. It
        // must never stop the trip from saving.
        static::saved(function (self $movement): void {
            try {
                $movement->markNewReadingsWaiting();

                if ($movement->time_in !== null && ($movement->wasRecentlyCreated || $movement->wasChanged(['time_in', 'yard_in_id']))) {
                    app(TripInService::class)->markOnReturn($movement);
                    app(TripInService::class)->placeServiceVehicleOnReturn($movement);
                } elseif ($movement->time_in === null && $movement->time_out !== null && ($movement->wasRecentlyCreated || $movement->wasChanged(['time_out', 'yard_out_id']))) {
                    app(TripOutService::class)->markOnLeave($movement);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    protected $fillable = [
        'asset_id',
        'tag_id',
        'out_log_id',
        'in_log_id',
        'aims_log_id',
        'time_out',
        'time_in',
        'yard_out_id',
        'yard_in_id',
        'manual_out_by',
        'manual_out_at',
        'manual_out_remarks',
        'manual_in_by',
        'manual_in_at',
        'manual_in_remarks',
        'acknowledged_by',
        'acknowledged_at',
        'acknowledgement_remarks',
        'disregarded_by',
        'disregarded_at',
        'disregard_remarks',
        'out_check',
        'out_checked_by',
        'out_checked_at',
        'out_check_remarks',
        'in_check',
        'in_checked_by',
        'in_checked_at',
        'in_check_remarks',
    ];

    protected function casts(): array
    {
        return [
            'time_out' => 'datetime',
            'time_in' => 'datetime',
            'manual_out_at' => 'datetime',
            'manual_in_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'disregarded_at' => 'datetime',
            'out_checked_at' => 'datetime',
            'in_checked_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string> check => label
     */
    public static function checkLabels(): array
    {
        return [
            self::CHECK_WAITING => 'Waiting',
            self::CHECK_VERIFIED => 'Verified',
            self::CHECK_REJECTED => 'Rejected',
        ];
    }

    /**
     * A time out or time in just saved for an equipment unit starts as Waiting.
     */
    private function markNewReadingsWaiting(): void
    {
        $new = array_values(array_filter(['out', 'in'], fn (string $side): bool => $this->{"time_{$side}"} !== null
            && ($this->wasRecentlyCreated || $this->wasChanged("time_{$side}"))
            && $this->{"{$side}_check"} === null));

        if ($new === [] || $this->disregarded_at !== null || ! Equipment::query()->find($this->asset_id)?->isEquipmentAsset()) {
            return;
        }

        foreach ($new as $side) {
            $this->markWaiting($side);
        }
    }

    /**
     * Leaves a check someone already made as it is. Written without model events, so it does not save the trip again.
     *
     * @param  'out'|'in'  $side
     */
    public function markWaiting(string $side): void
    {
        self::query()->whereKey($this->getKey())->whereNull("{$side}_check")->update(["{$side}_check" => self::CHECK_WAITING]);

        if ($this->{"{$side}_check"} === null) {
            $this->setAttribute("{$side}_check", self::CHECK_WAITING);
            $this->syncOriginalAttribute("{$side}_check");
        }
    }

    /**
     * @return array<string, string> status => label
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_PENDING_ACKNOWLEDGEMENT => 'Pending acknowledgement',
            self::STATUS_MISSING_TIME_OUT => 'Missing time out',
            self::STATUS_MISSING_TIME_IN => 'Missing time in',
            self::STATUS_ACKNOWLEDGED => 'Acknowledged',
            self::STATUS_DISREGARDED => 'Disregarded',
        ];
    }

    /**
     * How many trips are in each state, from one query. "attention" is every trip nobody has acknowledged or
     * disregarded; the next three split it up. Used by the list tabs and the dashboard.
     *
     * @return array{attention: int, pending: int, missing_out: int, missing_in: int, acknowledged: int, disregarded: int}
     */
    public static function statusCounts(): array
    {
        return Cache::remember(self::STATUS_COUNTS_CACHE_KEY, now()->addSeconds(60), fn (): array => self::queryStatusCounts());
    }

    /**
     * @return array{attention: int, pending: int, missing_out: int, missing_in: int, acknowledged: int, disregarded: int}
     */
    private static function queryStatusCounts(): array
    {
        $open = 'disregarded_at IS NULL AND acknowledged_at IS NULL';

        $row = (array) self::query()
            ->selectRaw("SUM({$open}) as attention")
            ->selectRaw("SUM({$open} AND time_out IS NOT NULL AND time_in IS NOT NULL) as pending")
            ->selectRaw("SUM({$open} AND time_out IS NULL) as missing_out")
            ->selectRaw("SUM({$open} AND time_in IS NULL) as missing_in")
            ->selectRaw('SUM(disregarded_at IS NULL AND acknowledged_at IS NOT NULL) as acknowledged')
            ->selectRaw('SUM(disregarded_at IS NOT NULL) as disregarded')
            ->toBase()
            ->first();

        return [
            'attention' => (int) ($row['attention'] ?? 0),
            'pending' => (int) ($row['pending'] ?? 0),
            'missing_out' => (int) ($row['missing_out'] ?? 0),
            'missing_in' => (int) ($row['missing_in'] ?? 0),
            'acknowledged' => (int) ($row['acknowledged'] ?? 0),
            'disregarded' => (int) ($row['disregarded'] ?? 0),
        ];
    }

    public function arrivalReport(): HasOne
    {
        return $this->hasOne(ArrivalReport::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Equipment::class, 'asset_id', 'eqm_id');
    }

    public function tag(): BelongsTo
    {
        return $this->belongsTo(AssetTag::class, 'tag_id', 'tag_id');
    }

    public function outLog(): BelongsTo
    {
        return $this->belongsTo(AssetTagLog::class, 'out_log_id');
    }

    public function inLog(): BelongsTo
    {
        return $this->belongsTo(AssetTagLog::class, 'in_log_id');
    }

    public function yardOut(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'yard_out_id');
    }

    public function yardIn(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'yard_in_id');
    }

    public function manualOutBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'manual_out_by', 'user_id');
    }

    public function manualInBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'manual_in_by', 'user_id');
    }

    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'acknowledged_by', 'user_id');
    }

    public function outCheckedBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'out_checked_by', 'user_id');
    }

    public function inCheckedBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'in_checked_by', 'user_id');
    }

    public function disregardedBy(): BelongsTo
    {
        return $this->belongsTo(AppUser::class, 'disregarded_by', 'user_id');
    }

    public function getStatusAttribute(): string
    {
        return match (true) {
            $this->disregarded_at !== null => self::STATUS_DISREGARDED,
            $this->acknowledged_at !== null => self::STATUS_ACKNOWLEDGED,
            $this->time_out !== null && $this->time_in !== null => self::STATUS_PENDING_ACKNOWLEDGEMENT,
            $this->time_out === null => self::STATUS_MISSING_TIME_OUT,
            default => self::STATUS_MISSING_TIME_IN,
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return self::statusLabels()[$this->status];
    }

    /**
     * Time away from the yard, once both times are known.
     */
    public function getDurationAttribute(): ?string
    {
        if ($this->time_out === null || $this->time_in === null) {
            return null;
        }

        return $this->time_out->diffForHumans($this->time_in, ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2]);
    }

    public function isManualOut(): bool
    {
        return $this->manual_out_by !== null;
    }

    public function isManualIn(): bool
    {
        return $this->manual_in_by !== null;
    }

    public function canBeAcknowledged(): bool
    {
        return $this->status === self::STATUS_PENDING_ACKNOWLEDGEMENT;
    }

    public function canRecordManualOut(): bool
    {
        return $this->status === self::STATUS_MISSING_TIME_OUT;
    }

    public function canRecordManualIn(): bool
    {
        return $this->status === self::STATUS_MISSING_TIME_IN;
    }

    /**
     * Only a verified trip is printed: it is the record the printout stands for, and an open or disregarded trip
     * can still change (or be thrown out) after it has been handed round.
     */
    public function isPrintable(): bool
    {
        return $this->status === self::STATUS_ACKNOWLEDGED;
    }

    public function canBeDisregarded(): bool
    {
        return ! in_array($this->status, [self::STATUS_DISREGARDED, self::STATUS_ACKNOWLEDGED], true);
    }

    /**
     * Trips that nobody has acknowledged or disregarded yet.
     *
     * @param  Builder<AssetMovement>  $query
     * @return Builder<AssetMovement>
     */
    public function scopeNeedingAttention(Builder $query): Builder
    {
        return $query->whereNull('disregarded_at')->whereNull('acknowledged_at');
    }

    /**
     * @param  Builder<AssetMovement>  $query
     * @return Builder<AssetMovement>
     */
    public function scopePendingAcknowledgement(Builder $query): Builder
    {
        return $query->needingAttention()->whereNotNull('time_out')->whereNotNull('time_in');
    }

    /**
     * @param  Builder<AssetMovement>  $query
     * @return Builder<AssetMovement>
     */
    public function scopeMissingTimeOut(Builder $query): Builder
    {
        return $query->needingAttention()->whereNull('time_out');
    }

    /**
     * @param  Builder<AssetMovement>  $query
     * @return Builder<AssetMovement>
     */
    public function scopeMissingTimeIn(Builder $query): Builder
    {
        return $query->needingAttention()->whereNull('time_in');
    }

    /**
     * @param  Builder<AssetMovement>  $query
     * @return Builder<AssetMovement>
     */
    public function scopeAcknowledged(Builder $query): Builder
    {
        return $query->whereNull('disregarded_at')->whereNotNull('acknowledged_at');
    }

    /**
     * @param  Builder<AssetMovement>  $query
     * @return Builder<AssetMovement>
     */
    public function scopeDisregarded(Builder $query): Builder
    {
        return $query->whereNotNull('disregarded_at');
    }

    /**
     * Trips that have left and not come back (and nobody has dealt with): the ones a new IN scan closes.
     *
     * @param  Builder<AssetMovement>  $query
     * @return Builder<AssetMovement>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->missingTimeIn();
    }

    /**
     * Time-ins of the last 30 days that nobody has made an arrival report for yet.
     *
     * @param  Builder<AssetMovement>  $query
     * @return Builder<AssetMovement>
     */
    public function scopeWithoutArrivalReport(Builder $query): Builder
    {
        return $query->whereNull('disregarded_at')
            ->whereNotNull('time_out')
            ->whereNotNull('time_in')
            ->where('time_in', '>=', now()->subDays(30))
            ->whereDoesntHave('arrivalReport');
    }

    public function acknowledge(int $userId, string $remarks): void
    {
        $this->transition(function (self $movement) use ($userId, $remarks): void {
            if (! $movement->canBeAcknowledged()) {
                throw new DomainException('Only a trip with both a time out and a time in can be acknowledged.');
            }

            $movement->update([
                'acknowledged_by' => $userId,
                'acknowledged_at' => now(),
                'acknowledgement_remarks' => $remarks,
            ]);
        });
    }

    /**
     * Fills in a missing time out. Whoever does this has checked the trip, so the same step acknowledges it,
     * with the same remarks.
     */
    public function recordManualOut(CarbonInterface $timeOut, int $userId, string $remarks): void
    {
        $this->transition(function (self $movement) use ($timeOut, $userId, $remarks): void {
            if (! $movement->canRecordManualOut()) {
                throw new DomainException('A manual out is only possible when the time out is missing.');
            }

            if ($timeOut->isFuture()) {
                throw new DomainException('The time out cannot be in the future.');
            }

            if ($timeOut->greaterThan($movement->time_in)) {
                throw new DomainException('The time out cannot be later than the time in.');
            }

            $movement->update([
                'time_out' => $timeOut,
                'manual_out_by' => $userId,
                'manual_out_at' => now(),
                'manual_out_remarks' => $remarks,
            ] + $movement->manualAcknowledgement($userId, $remarks));
        });
    }

    /**
     * Fills in a missing time in. Like a manual out, it also acknowledges the trip.
     */
    public function recordManualIn(CarbonInterface $timeIn, int $userId, string $remarks, ?int $yardInId = null): void
    {
        $this->transition(function (self $movement) use ($timeIn, $userId, $remarks, $yardInId): void {
            if (! $movement->canRecordManualIn()) {
                throw new DomainException('A manual in is only possible when the time in is missing.');
            }

            if ($timeIn->isFuture()) {
                throw new DomainException('The time in cannot be in the future.');
            }

            if ($timeIn->lessThan($movement->time_out)) {
                throw new DomainException('The time in cannot be earlier than the time out.');
            }

            $movement->update(array_filter(['yard_in_id' => $yardInId], fn ($yard): bool => $yard !== null) + [
                'time_in' => $timeIn,
                'manual_in_by' => $userId,
                'manual_in_at' => now(),
                'manual_in_remarks' => $remarks,
            ] + $movement->manualAcknowledgement($userId, $remarks));
        });
    }

    /**
     * Creates a trip by hand, for a yard without a scanner: no scan logs and no tag, only the times a person entered.
     * With a time in it is a whole trip and is acknowledged straight away (the person entering it is the check, as
     * with a manual in/out). With only a time out the equipment is out; its time in is entered later (Manual in)
     * or comes from a scan.
     *
     * @throws DomainException when the times make no sense, or the equipment already has a trip at that time
     */
    public static function recordManualTrip(
        Equipment $asset,
        CarbonInterface $timeOut,
        int $yardOutId,
        ?CarbonInterface $timeIn,
        ?int $yardInId,
        int $userId,
        string $remarks,
    ): self {
        if (! $asset->isMovementTracked()) {
            throw new DomainException('Only equipment and service vehicles have trips.');
        }

        if ($timeOut->isFuture()) {
            throw new DomainException('The time out cannot be in the future.');
        }

        if ($timeIn !== null) {
            if ($timeIn->isFuture()) {
                throw new DomainException('The time in cannot be in the future.');
            }

            if ($timeIn->lessThan($timeOut)) {
                throw new DomainException('The time in cannot be earlier than the time out.');
            }

            if ($yardInId === null) {
                throw new DomainException('Choose the yard it came back to.');
            }
        }

        return DB::transaction(function () use ($asset, $timeOut, $yardOutId, $timeIn, $yardInId, $userId, $remarks): self {
            // One person at a time per equipment, so two entries cannot both pass the check below.
            Equipment::query()->lockForUpdate()->findOrFail($asset->getKey());

            self::assertNoClashingTrip($asset, $timeOut, $timeIn);

            $times = [
                'time_out' => $timeOut,
                'yard_out_id' => $yardOutId,
                'manual_out_by' => $userId,
                'manual_out_at' => now(),
                'manual_out_remarks' => $remarks,
            ];

            if ($timeIn !== null) {
                $times += [
                    'time_in' => $timeIn,
                    'yard_in_id' => $yardInId,
                    'manual_in_by' => $userId,
                    'manual_in_at' => now(),
                    'manual_in_remarks' => $remarks,
                    'acknowledged_by' => $userId,
                    'acknowledged_at' => now(),
                    'acknowledgement_remarks' => $remarks,
                ];
            }

            return self::query()->create(['asset_id' => $asset->getKey()] + $times);
        });
    }

    /**
     * A piece of equipment cannot be out twice at once: the new trip must not overlap one of its other trips
     * (disregarded trips do not count). A trip that has left and not come back lasts until it is closed.
     */
    private static function assertNoClashingTrip(Equipment $asset, CarbonInterface $timeOut, ?CarbonInterface $timeIn): void
    {
        $clash = self::query()
            ->where('asset_id', $asset->getKey())
            ->whereNull('disregarded_at')
            ->where(fn (Builder $trip) => $trip->whereNull('time_in')->orWhere('time_in', '>', $timeOut))
            ->when($timeIn !== null, fn (Builder $trip) => $trip->whereRaw('COALESCE(time_out, time_in) < ?', [$timeIn]))
            ->orderBy('time_out')
            ->first();

        if ($clash === null) {
            return;
        }

        throw new DomainException(match (true) {
            $clash->time_out === null => "This equipment has a trip with only a time in ({$clash->time_in->format('M d, Y h:i A')}, trip #{$clash->getKey()}). Enter that trip's time out (Manual out) instead of creating a new trip.",
            $clash->time_in === null => "This equipment is still out since {$clash->time_out->format('M d, Y h:i A')} (trip #{$clash->getKey()}). Record that trip's time in, or disregard it, first.",
            default => "This overlaps trip #{$clash->getKey()} of the same equipment ({$clash->time_out->format('M d, Y h:i A')} - {$clash->time_in->format('M d, Y h:i A')}).",
        });
    }

    public function disregard(int $userId, string $remarks): void
    {
        $this->transition(function (self $movement) use ($userId, $remarks): void {
            if (! $movement->canBeDisregarded()) {
                throw new DomainException('This trip has already been acknowledged or disregarded.');
            }

            $movement->update([
                'disregarded_by' => $userId,
                'disregarded_at' => now(),
                'disregard_remarks' => $remarks,
            ]);
        });
    }

    /**
     * Acknowledges many trips with one locked read and one UPDATE. Only the selected trips that are still waiting
     * for acknowledgement are changed, so a trip someone else has just dealt with is left alone.
     *
     * @param  array<int, int|string>  $ids
     * @return int how many trips were acknowledged
     */
    public static function acknowledgeMany(array $ids, int $userId, string $remarks): int
    {
        return self::changeMany(
            $ids,
            fn (Builder $query): Builder => $query->pendingAcknowledgement(),
            [
                'acknowledged_by' => $userId,
                'acknowledged_at' => now(),
                'acknowledgement_remarks' => $remarks,
            ],
        );
    }

    /**
     * Disregards many trips with one locked read and one UPDATE. Trips that are already acknowledged or
     * disregarded are left alone.
     *
     * @param  array<int, int|string>  $ids
     * @return int how many trips were disregarded
     */
    public static function disregardMany(array $ids, int $userId, string $remarks): int
    {
        return self::changeMany(
            $ids,
            fn (Builder $query): Builder => $query->needingAttention(),
            [
                'disregarded_by' => $userId,
                'disregarded_at' => now(),
                'disregard_remarks' => $remarks,
            ],
        );
    }

    /**
     * Applies the same change to every selected trip that is still eligible. The UPDATE skips model events, so each
     * changed trip is written to the activity log here, in the same shape a model update would have produced,
     * and the cached counts are cleared once.
     *
     * @param  array<int, int|string>  $ids
     * @param  Closure(Builder<self>): Builder<self>  $eligible
     * @param  array<string, mixed>  $changes
     */
    private static function changeMany(array $ids, Closure $eligible, array $changes): int
    {
        if ($ids === []) {
            return 0;
        }

        return DB::transaction(function () use ($ids, $eligible, $changes): int {
            $trips = $eligible(self::query()->whereIn('id', $ids))->lockForUpdate()->get();

            if ($trips->isEmpty()) {
                return 0;
            }

            self::query()->whereIn('id', $trips->modelKeys())->update($changes + ['updated_at' => now()]);

            $new = collect($changes)->map(fn (mixed $value): mixed => $value instanceof CarbonInterface ? $value->format('Y-m-d H:i:s') : $value)->all();
            $old = array_map(fn (): mixed => null, $new);

            foreach ($trips as $trip) {
                activity()
                    ->performedOn($trip)
                    ->event('updated')
                    ->withProperties(['attributes' => $new, 'old' => $old])
                    ->log('updated');
            }

            Cache::forget(self::STATUS_COUNTS_CACHE_KEY);

            return $trips->count();
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function manualAcknowledgement(int $userId, string $remarks): array
    {
        return [
            'acknowledged_by' => $userId,
            'acknowledged_at' => now(),
            'acknowledgement_remarks' => $remarks,
        ];
    }

    /**
     * Runs a state change on the freshly locked row, so two people acting on the same trip cannot both succeed.
     * This instance is refreshed with the result.
     *
     * @param  callable(self): void  $change
     */
    private function transition(callable $change): void
    {
        DB::transaction(function () use ($change): void {
            $locked = self::query()->lockForUpdate()->findOrFail($this->getKey());

            $change($locked);

            $this->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }
}
