<?php

namespace App\Services\AppSheet;

use App\Models\Lessee;

/**
 * Keeps the AppSheet "lessees" tab (l_id, l_name) the same as the lessees in EMS: adds a new one, renames a changed
 * one and removes one deleted in EMS. Only the id and the name are shared; contact details stay in EMS.
 */
class AppSheetLesseePusher
{
    public const TABLE = 'lessees';

    public function __construct(private readonly AppSheetClient $client) {}

    public function push(Lessee $lessee): void
    {
        $row = ['l_id' => $lessee->appsheet_id, 'l_name' => $lessee->company_name];

        $this->exists($lessee->appsheet_id) ? $this->client->edit(self::TABLE, [$row]) : $this->client->add(self::TABLE, [$row]);
    }

    public function remove(string $appsheetId): void
    {
        if ($this->exists($appsheetId)) {
            $this->client->delete(self::TABLE, [['l_id' => $appsheetId]]);
        }
    }

    /**
     * Brings EMS and the tab together: lessees only in AppSheet are created in EMS, lessees only in EMS are added to
     * AppSheet, and a lessee with the same id but another name takes the name from EMS.
     *
     * @return array{pulled: int, pushed: int, renamed: int, skipped: int}
     */
    public function syncAll(): array
    {
        $result = ['pulled' => 0, 'pushed' => 0, 'renamed' => 0, 'skipped' => 0];

        $sheet = collect($this->client->find(self::TABLE))
            ->filter(fn (array $row): bool => filled($row['l_id'] ?? null) && filled($row['l_name'] ?? null))
            ->keyBy(fn (array $row): string => (string) $row['l_id']);

        foreach ($sheet as $id => $row) {
            if (Lessee::query()->where('appsheet_id', $id)->exists()) {
                continue;
            }

            // The same company (capitals and spaces aside) is never added twice: an EMS lessee without an AppSheet
            // id is linked to the row; one already linked to another row is left alone (a duplicate in the sheet).
            $byName = Lessee::query()->whereRaw('LOWER(company_name) = ?', [mb_strtolower((string) Lessee::normalizeName($row['l_name']))])->first();

            if ($byName !== null && $byName->appsheet_id !== null) {
                $result['skipped']++;

                continue;
            }

            $byName
                ? $byName->forceFill(['appsheet_id' => $id])->saveQuietly()
                : Lessee::query()->make(['company_name' => $row['l_name']])->forceFill(['appsheet_id' => $id])->saveQuietly();

            $result['pulled']++;
        }

        foreach (Lessee::query()->orderBy('id')->get() as $lessee) {
            $inSheet = $sheet->get($lessee->appsheet_id);

            if ($inSheet === null) {
                $this->client->add(self::TABLE, [['l_id' => $lessee->appsheet_id, 'l_name' => $lessee->company_name]]);
                $result['pushed']++;
            } elseif ((string) $inSheet['l_name'] !== $lessee->company_name) {
                $this->client->edit(self::TABLE, [['l_id' => $lessee->appsheet_id, 'l_name' => $lessee->company_name]]);
                $result['renamed']++;
            }
        }

        return $result;
    }

    private function exists(string $appsheetId): bool
    {
        return $this->client->find(self::TABLE, '[l_id] = '.AppSheetClient::quote($appsheetId)) !== [];
    }
}
