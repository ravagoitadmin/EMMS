<?php

namespace App\Services\AppSheet;

use App\Models\InspectionChecklist;
use App\Models\InspectionChecklistItem;

/**
 * Makes the AppSheet "checklists" / "checklist_items" rows of a template the same as in EMS: adds or edits the
 * template row, adds new items, renames changed ones and removes items deleted in EMS. Inspections already made keep
 * their own copy of the tasks (insp_items), so changing a template never changes them.
 */
class AppSheetChecklistPusher
{
    public function __construct(private readonly AppSheetClient $client) {}

    public function push(InspectionChecklist $checklist): void
    {
        $id = $checklist->appsheet_id;

        $row = [
            'chk_id' => $id,
            'chk_name' => $checklist->name,
            'chk_type' => $checklist->type,
            'chk_dep_code' => $checklist->department_code,
        ];

        $this->client->find('checklists', '[chk_id] = '.AppSheetClient::quote($id)) === []
            ? $this->client->add('checklists', [$row])
            : $this->client->edit('checklists', [$row]);

        $inSheet = collect($this->client->find('checklist_items', '[chki_chk_id] = '.AppSheetClient::quote($id)))
            ->keyBy(fn (array $row): string => (string) ($row['chki_id'] ?? ''));

        $items = $checklist->items()->get();

        $this->client->add('checklist_items', $items
            ->reject(fn (InspectionChecklistItem $item): bool => $inSheet->has($item->appsheet_id))
            ->map(fn (InspectionChecklistItem $item): array => ['chki_id' => $item->appsheet_id, 'chki_name' => $item->name, 'chki_chk_id' => $id])
            ->values()->all());

        $this->client->edit('checklist_items', $items
            ->filter(fn (InspectionChecklistItem $item): bool => $inSheet->has($item->appsheet_id) && (string) ($inSheet[$item->appsheet_id]['chki_name'] ?? '') !== $item->name)
            ->map(fn (InspectionChecklistItem $item): array => ['chki_id' => $item->appsheet_id, 'chki_name' => $item->name, 'chki_chk_id' => $id])
            ->values()->all());

        $this->client->delete('checklist_items', $inSheet->keys()
            ->reject(fn (string $itemId): bool => $itemId === '' || $items->contains('appsheet_id', $itemId))
            ->map(fn (string $itemId): array => ['chki_id' => $itemId])
            ->values()->all());
    }

    /** Removes a template deleted in EMS (only unused templates can be deleted) and its items. */
    public function remove(string $appsheetId): void
    {
        $this->client->delete('checklist_items', collect($this->client->find('checklist_items', '[chki_chk_id] = '.AppSheetClient::quote($appsheetId)))
            ->map(fn (array $row): array => ['chki_id' => (string) ($row['chki_id'] ?? '')])
            ->filter(fn (array $row): bool => $row['chki_id'] !== '')
            ->values()->all());

        if ($this->client->find('checklists', '[chk_id] = '.AppSheetClient::quote($appsheetId)) !== []) {
            $this->client->delete('checklists', [['chk_id' => $appsheetId]]);
        }
    }
}
