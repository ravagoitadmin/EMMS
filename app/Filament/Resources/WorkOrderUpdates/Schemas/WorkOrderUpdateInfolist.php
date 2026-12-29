<?php

namespace App\Filament\Resources\WorkOrderUpdates\Schemas;

use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Filament\Support\WorkOrderFields;
use App\Models\AppUser;
use App\Models\WorkOrderLogUpdate;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class WorkOrderUpdateInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextEntry::make('workOrder.wo_no')
                    ->label('WO #')
                    ->color('primary')
                    ->url(fn (WorkOrderLogUpdate $record): ?string => WorkOrderResource::canView($record->workOrder)
                        ? WorkOrderResource::getUrl('view', ['record' => $record->wolu_wo_id])
                        : null),
                TextEntry::make('equipment')
                    ->label('Equipment')
                    ->state(fn (WorkOrderLogUpdate $record): ?string => $record->workOrder->equipment?->assetCodeAndName())
                    ->placeholder('—'),
                TextEntry::make('technicians')
                    ->label('Technicians')
                    ->state(fn (WorkOrderLogUpdate $record): array => $record->workOrder->workers
                        ->map(fn (AppUser $worker): string => "{$worker->user_fname} {$worker->user_lname}")
                        ->all())
                    ->badge()
                    ->placeholder('—'),
                TextEntry::make('location')
                    ->label('Yard / Location')
                    ->state(fn (WorkOrderLogUpdate $record): ?string => $record->workOrder->equipment?->effectiveLocation()?->full_path)
                    ->visible(fn (): bool => EquipmentResource::canViewLocation())
                    ->placeholder('—'),
                TextEntry::make('added_by')
                    ->label('Added by')
                    ->state(fn (WorkOrderLogUpdate $record): ?string => $record->by
                        ? "{$record->by->user_fname} {$record->by->user_lname}"
                        : null)
                    ->placeholder('—'),
                TextEntry::make('wolu_dt')
                    ->label('Date & Time')
                    ->dateTime('M d, Y | h:i A'),
                TextEntry::make('wolu_reply_subject')
                    ->label('Subject')
                    ->visible(fn (WorkOrderLogUpdate $record): bool => filled($record->wolu_reply_subject))
                    ->columnSpanFull(),
                TextEntry::make('wolu_update_note')
                    ->label('Update Comment')
                    ->columnSpanFull(),
                ...WorkOrderFields::photoEntries('wolu_attachments', 'Attachments'),
            ]);
    }
}
