<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionInfolist;
use App\Filament\Support\WorkOrderFields;
use App\Models\MaintenanceInspection;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

/**
 * Puts the status of a work order or inspection right under the page title, so it is on screen as soon as the page
 * opens, on a phone too.
 */
trait ShowsStatusUnderHeading
{
    public function getSubheading(): ?Htmlable
    {
        // Read again, so it is already right after a button on this page has changed it.
        $record = $this->getRecord()->fresh();

        if ($record instanceof MaintenanceInspection) {
            $label = MaintenanceInspection::statusLabel($record->status);
            $color = MaintenanceInspectionInfolist::statusColor($record->status);
        } else {
            $title = $record?->status?->status_title;
            $label = $title === null ? null : WorkOrderFields::statusLabel($record, $title);
            $color = $record?->status?->status_color ?? 'gray';
        }

        if (blank($label)) {
            return null;
        }

        return new HtmlString(Blade::render(
            '<span style="display: inline-flex; align-items: center; gap: 0.5rem;">Status: <x-filament::badge :color="$color" size="lg">{{ $label }}</x-filament::badge></span>',
            ['label' => $label, 'color' => $color],
        ));
    }
}
