<?php

namespace App\Filament\Resources\InspectionChecklists\Tables;

use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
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
                TextColumn::make('updated_at')
                    ->label('Last Updated')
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
