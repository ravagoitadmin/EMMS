<?php

namespace App\Filament\Resources\MaintenanceInspections\Tables;

use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionInfolist;
use App\Models\MaintenanceInspection;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class MaintenanceInspectionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('requested_at', 'desc')
            // Refreshes the AppSheet column while an inspection is still waiting to be sent.
            ->poll(fn (): ?string => MaintenanceInspection::query()->where('push_state', MaintenanceInspection::PUSH_PENDING)->exists() ? '10s' : null)
            ->columns([
                TextColumn::make('inspection_no')
                    ->label('Inspection #')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('department_name')
                    ->label('Department')
                    ->visible(fn () => auth()->user()?->hasRole('super_admin') ?? false)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('equipment_name')
                    ->label('Equipment')
                    ->description(fn (MaintenanceInspection $record): ?string => $record->equipment_prc_code)
                    ->placeholder('—')
                    ->searchable(['equipment_name', 'equipment_prc_code']),
                TextColumn::make('checklist_name')
                    ->label('Checklist')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (?string $state): string => MaintenanceInspectionInfolist::statusColor($state))
                    ->sortable(),
                TextColumn::make('push_state')
                    ->label('AppSheet')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => MaintenanceInspectionInfolist::pushLabel($state))
                    ->color(fn (?string $state): string => MaintenanceInspectionInfolist::pushColor($state))
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('requested_by')
                    ->label('Requested By')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('requested_at')
                    ->label('Requested On')
                    ->dateTime('M d, Y h:i A')
                    ->sortable(),
                TextColumn::make('closed_at')
                    ->label('Closed On')
                    ->dateTime('M d, Y h:i A')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(fn (): array => MaintenanceInspection::query()
                        ->visibleTo(auth()->user())
                        ->whereNotNull('status')
                        ->distinct()
                        ->orderBy('status')
                        ->pluck('status', 'status')
                        ->all()),
                SelectFilter::make('push_state')
                    ->label('AppSheet')
                    ->options([
                        MaintenanceInspection::PUSH_SENT => 'Sent',
                        MaintenanceInspection::PUSH_PENDING => 'Waiting to send',
                        MaintenanceInspection::PUSH_FAILED => 'Send failed',
                    ]),
                SelectFilter::make('department_code')
                    ->label('Department')
                    ->options(fn (): array => MaintenanceInspection::query()
                        ->whereNotNull('department_code')
                        ->distinct()
                        ->orderBy('department_name')
                        ->pluck('department_name', 'department_code')
                        ->all())
                    ->visible(fn () => auth()->user()?->hasRole('super_admin') ?? false),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
