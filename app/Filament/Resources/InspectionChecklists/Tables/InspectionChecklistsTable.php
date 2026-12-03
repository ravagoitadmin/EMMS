<?php

namespace App\Filament\Resources\InspectionChecklists\Tables;

use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
use App\Filament\Resources\InspectionChecklists\Schemas\InspectionChecklistInfolist;
use App\Models\InspectionChecklist;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class InspectionChecklistsTable
{
    public static function configure(Table $table): Table
    {
        $isSuperAdmin = fn (): bool => auth()->user()?->hasRole('super_admin') ?? false;

        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label('Checklist')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => InspectionChecklist::TYPES[$state] ?? (string) $state),
                TextColumn::make('department_code')
                    ->label('Department')
                    ->visible($isSuperAdmin)
                    ->sortable(),
                TextColumn::make('items_count')
                    ->label('Items')
                    ->sortable(),
                TextColumn::make('push_state')
                    ->label('AppSheet')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => InspectionChecklistInfolist::pushLabel($state))
                    ->color(fn (?string $state): string => InspectionChecklistInfolist::pushColor($state)),
                TextColumn::make('updated_at')
                    ->label('Last Changed')
                    ->since()
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->options(InspectionChecklist::TYPES),
                SelectFilter::make('department_code')
                    ->label('Department')
                    ->options(fn (): array => InspectionChecklistResource::departmentOptions())
                    ->visible($isSuperAdmin),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
