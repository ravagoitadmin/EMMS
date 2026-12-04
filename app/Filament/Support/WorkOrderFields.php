<?php

namespace App\Filament\Support;

use App\Models\WorkOrder;
use Filament\Forms\Components\DateTimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;

/**
 * Fields shared by every screen that creates or lists work orders.
 */
class WorkOrderFields
{
    /**
     * When the work was actually requested. Empty by default, which means the moment it is submitted; a work order
     * entered later (at night, on a weekend or holiday nobody could reach EMS) can be set to any earlier date and
     * time, never a future one. The moment it is entered is still kept separately.
     */
    public static function requestedAt(): DateTimePicker
    {
        return DateTimePicker::make('wo_requested_dt')
            ->label('Requested Date & Time')
            ->helperText('Only when entering it late: when the request was actually made. Leave empty to use the time you submit.')
            ->maxDate(fn (): string => now()->endOfMinute()->format('Y-m-d H:i:s'))
            ->seconds(false)
            // The browser's own picker: the time is typed in directly.
            ->native()
            ->visibleOn('create');
    }

    /** The requested date in a list; a work order entered late also says when it was entered. */
    public static function requestedAtColumn(string $label = 'Date Requested'): TextColumn
    {
        return TextColumn::make('wo_requested_dt')
            ->label($label)
            ->dateTime('M d, Y h:i A')
            ->sortable()
            ->description(fn (WorkOrder $record): ?string => $record->wasEnteredLate()
                ? 'Entered '.$record->wo_created_dt->format('M d, Y h:i A')
                : null);
    }

    /** The requested date on a work order's page; a work order entered late also says when it was entered. */
    public static function requestedAtEntry(): TextEntry
    {
        return TextEntry::make('wo_requested_dt')
            ->label('Date Requested')
            ->dateTime('M d, Y | h:i A')
            ->helperText(fn (WorkOrder $record): ?string => $record->wasEnteredLate()
                ? 'Entered late, on '.$record->wo_created_dt->format('M d, Y | h:i A')
                : null);
    }
}
