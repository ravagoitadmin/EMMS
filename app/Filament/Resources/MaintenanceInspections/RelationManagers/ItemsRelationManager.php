<?php

namespace App\Filament\Resources\MaintenanceInspections\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The tasks and their answers, one card per task so nothing scrolls sideways on a phone.
 */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Inspection Tasks';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('task')
            ->paginated(false)
            ->columns([
                Stack::make([
                    Split::make([
                        TextColumn::make('task')
                            ->label('Task')
                            ->weight(FontWeight::Medium)
                            ->wrap(),
                        TextColumn::make('result')
                            ->label('Result')
                            ->badge()
                            ->color(fn (?string $state): string => match ($state) {
                                'Passed' => 'success',
                                'Failed' => 'danger',
                                default => 'gray',
                            })
                            ->placeholder('Not answered yet')
                            ->grow(false),
                    ]),
                    TextColumn::make('remarks')
                        ->label('Remarks')
                        ->color('gray')
                        ->wrap(),
                ])->space(2),
            ]);
    }
}
