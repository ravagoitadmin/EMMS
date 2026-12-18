<?php

namespace App\Filament\Resources\MaintenanceInspections\Tables;

use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionInfolist;
use App\Models\MaintenanceInspection;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cards on a phone (tap one to open it), ordinary columns from tablet size up.
 */
class MaintenanceInspectionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('requested_at', 'desc')
            ->recordUrl(fn (MaintenanceInspection $record): string => static::openUrl($record))
            ->columns([
                Stack::make([
                    Split::make([
                        TextColumn::make('card_number')
                            ->state(fn (MaintenanceInspection $record): string => $record->inspection_no)
                            ->weight(FontWeight::Bold),
                        TextColumn::make('card_status')
                            ->state(fn (MaintenanceInspection $record): string => MaintenanceInspection::statusLabel($record->status) ?? '')
                            ->badge()
                            ->color(fn (string $state): string => MaintenanceInspectionInfolist::statusColor(array_search($state, MaintenanceInspection::STATUS_LABELS, true) ?: $state))
                            ->grow(false),
                    ]),
                    TextColumn::make('card_equipment')
                        ->state(fn (MaintenanceInspection $record): string => trim(($record->equipment_prc_code ? $record->equipment_prc_code.' — ' : '').$record->equipment_name)),
                    TextColumn::make('card_checklist')
                        ->state(fn (MaintenanceInspection $record): ?string => $record->checklist_name)
                        ->color('gray'),
                ])->space(1)->hiddenFrom('md'),

                TextColumn::make('inspection_no')
                    ->label('Inspection #')
                    ->searchable()
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('department_name')
                    ->label('Department')
                    ->visible(fn () => auth()->user()?->hasRole('super_admin') ?? false)
                    ->searchable()
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('equipment_name')
                    ->label('Equipment')
                    ->description(fn (MaintenanceInspection $record): ?string => $record->equipment_prc_code)
                    ->placeholder('—')
                    ->searchable(['equipment_name', 'equipment_prc_code'])
                    ->visibleFrom('md'),
                TextColumn::make('checklist_name')
                    ->label('Checklist')
                    ->placeholder('—')
                    ->searchable()
                    ->visibleFrom('md'),
                TextColumn::make('status')
                    ->formatStateUsing(fn (?string $state): ?string => MaintenanceInspection::statusLabel($state))
                    ->badge()
                    ->color(fn (?string $state): string => MaintenanceInspectionInfolist::statusColor($state))
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('requested_by')
                    ->label('Requested By')
                    ->placeholder('—')
                    ->searchable()
                    ->visibleFrom('md'),
                TextColumn::make('requested_at')
                    ->label('Date Requested')
                    ->dateTime('M d, Y h:i A')
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('closed_at')
                    ->label('Date Closed')
                    ->dateTime('M d, Y h:i A')
                    ->placeholder('—')
                    ->sortable()
                    ->visibleFrom('md'),
            ])
            ->filters([
                Filter::make('waiting_for_me')
                    ->label('Waiting for me')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->waitingFor(auth()->user())),
                SelectFilter::make('status')
                    ->options(fn (): array => MaintenanceInspection::query()
                        ->visibleTo(auth()->user())
                        ->whereNotNull('status')
                        ->distinct()
                        ->orderBy('status')
                        ->pluck('status', 'status')
                        ->map(fn (string $status): string => MaintenanceInspection::statusLabel($status) ?? $status)
                        ->all()),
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

    /** A technician with an inspection to do goes straight to answering it. */
    private static function openUrl(MaintenanceInspection $record): string
    {
        return MaintenanceInspectionResource::getUrl(auth()->user()?->can('answer', $record) ? 'answer' : 'view', ['record' => $record]);
    }
}
