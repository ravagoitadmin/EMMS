<?php

namespace App\Services\Assets;

use App\Enums\LifecycleStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds retired / disposed assets that are an old copy of an asset still in service: records that were entered again
 * under a new code instead of being renamed, and then set Inactive (now Retired).
 *
 * Groups:
 *  - certain: the old record's name is the current asset's code (the old EQ### numbering), the same code written
 *    differently, or the same name with the same unit number;
 *  - check: a near-identical name with the same unit number, or the same plate / serial / chassis number;
 *  - not: alike, but the model numbers differ (2 vs 3 axles, AC100 vs AC200): different machines.
 */
class DuplicateAssetFinder
{
    public const CERTAIN = 'certain';

    public const CHECK = 'check';

    public const NOT = 'not';

    /**
     * @return list<array{group: string, old: object, current: object, evidence: string}>
     */
    public function find(): array
    {
        $units = DB::table('equipment_units')->get(['eqm_id', 'eqm_prc_code', 'eqm_name', 'lifecycle_status_id', 'eqm_plate_num', 'eqm_serial_num', 'eqm_chassis_no']);
        $isOut = fn (object $unit): bool => in_array($unit->lifecycle_status_id, LifecycleStatus::outOfService(), true);
        $inService = $units->reject($isOut)->values();
        $inServiceByCode = $inService->keyBy(fn (object $unit): string => $this->code($unit->eqm_prc_code));
        $pairs = [];

        foreach ($units->filter($isOut) as $old) {
            $pair = $this->byCode($old, $inServiceByCode) ?? $this->byNameOrIdentity($old, $inService);

            if ($pair !== null) {
                $pairs[] = ['old' => $old, ...$pair];
            }
        }

        usort($pairs, fn (array $a, array $b): int => [$a['group'], (string) $a['current']->eqm_prc_code] <=> [$b['group'], (string) $b['current']->eqm_prc_code]);

        return $pairs;
    }

    /**
     * @param  Collection<string, object>  $inServiceByCode
     * @return array{group: string, current: object, evidence: string}|null
     */
    private function byCode(object $old, Collection $inServiceByCode): ?array
    {
        if ($inServiceByCode->has($this->code($old->eqm_name))) {
            return ['group' => self::CERTAIN, 'current' => $inServiceByCode[$this->code($old->eqm_name)], 'evidence' => "old record's name is the current asset's code"];
        }

        if ($this->code($old->eqm_prc_code) !== '' && $inServiceByCode->has($this->code($old->eqm_prc_code))) {
            return ['group' => self::CERTAIN, 'current' => $inServiceByCode[$this->code($old->eqm_prc_code)], 'evidence' => 'same code written differently'];
        }

        return null;
    }

    /**
     * @param  Collection<int, object>  $inService
     * @return array{group: string, current: object, evidence: string}|null
     */
    private function byNameOrIdentity(object $old, Collection $inService): ?array
    {
        $best = null;

        foreach ($inService as $current) {
            $evidence = [];

            foreach (['eqm_plate_num' => 'plate', 'eqm_serial_num' => 'serial', 'eqm_chassis_no' => 'chassis'] as $column => $label) {
                if ($this->identifier($old->{$column}) !== null && $this->identifier($old->{$column}) === $this->identifier($current->{$column})) {
                    $evidence[] = "same {$label} ({$old->{$column}})";
                }
            }

            similar_text($this->name($old->eqm_name), $this->name($current->eqm_name), $percent);
            $sameUnitNumber = $this->unitNumber($old->eqm_name) !== null && $this->unitNumber($old->eqm_name) === $this->unitNumber($current->eqm_name);

            if ($sameUnitNumber && $percent >= 80) {
                $evidence[] = 'name '.round($percent).'% alike, same unit number';
            }

            if ($evidence === []) {
                continue;
            }

            $score = count($evidence) * 100 + $percent;

            if ($best === null || $score > $best['score']) {
                $best = ['current' => $current, 'evidence' => $evidence, 'percent' => $percent, 'score' => $score];
            }
        }

        if ($best === null) {
            return null;
        }

        $sameIdentifier = (bool) array_filter($best['evidence'], fn (string $why): bool => str_starts_with($why, 'same '));
        $group = match (true) {
            ! $sameIdentifier && $this->modelsDiffer($old->eqm_name, $best['current']->eqm_name) => self::NOT,
            $best['percent'] >= 99 => self::CERTAIN,
            default => self::CHECK,
        };

        return ['group' => $group, 'current' => $best['current'], 'evidence' => implode('; ', $best['evidence'])];
    }

    /** A code without spaces and symbols, so "XGC55 #1" and "XGC55#1" are the same. */
    private function code(?string $code): string
    {
        return mb_strtolower((string) preg_replace('/[^a-z0-9]/i', '', (string) $code));
    }

    /** A name without symbols and without words such as "(INACTIVE)", "old" or "No.". */
    private function name(?string $name): string
    {
        $name = mb_strtolower((string) $name);
        $name = (string) preg_replace('/\((inactiv|inactive|old|duplicate|dup|do not use|sold)[^)]*\)?/i', ' ', $name);
        $name = (string) preg_replace('/\b(inactive|inactiv|old|duplicate|unit|no|number)\b\.?/i', ' ', $name);

        return (string) preg_replace('/[^a-z0-9]/', '', $name);
    }

    /** The unit number at the end of a name ("... #12" => 12). */
    private function unitNumber(?string $name): ?string
    {
        return preg_match('/(\d+)\D*$/', (string) $name, $match) ? ltrim($match[1], '0') : null;
    }

    /**
     * Whether the names carry different model numbers (axles, tons, models) besides the unit number. A number of the
     * old name must appear in the current one ("13" matches "13.5"); an extra one such as "4 Lamps" does not count.
     */
    private function modelsDiffer(?string $old, ?string $current): bool
    {
        $numbers = function (?string $name): array {
            preg_match_all('/\d+(?:\.\d+)?/', (string) preg_replace('/#?\s*\d+\D*$/', '', (string) $name), $match);

            return $match[0];
        };
        $currentNumbers = $numbers($current);

        foreach ($numbers($old) as $number) {
            if (! array_filter($currentNumbers, fn (string $n): bool => $n === $number || str_starts_with($n, $number.'.'))) {
                return true;
            }
        }

        return false;
    }

    /** A plate / serial / chassis number, or null for placeholders such as "NOT APPLICABLE". */
    private function identifier(?string $value): ?string
    {
        $value = mb_strtolower((string) preg_replace('/\s+/', '', (string) $value));

        return ($value === '' || preg_match('/^(n\/?a|na|none|notapplicable|notfound|tbd|unknown|-+|0+)$/', $value)) ? null : $value;
    }
}
