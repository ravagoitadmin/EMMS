<?php

namespace App\Filament\Resources\WorkOrders\Actions;

use App\Models\WorkOrder;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * "Preview": opens the printable work order in a new tab with the print dialog ready. Shown to managers, next to
 * "Export PDF".
 */
class PreviewWorkOrderAction
{
    public static function make(): Action
    {
        return Action::make('previewWorkOrder')
            ->label('Preview')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->visible(fn (): bool => Auth::user()?->hasRole('manager') ?? false)
            ->url(fn (WorkOrder $record): string => route('work-orders.print', $record))
            ->openUrlInNewTab();
    }
}
