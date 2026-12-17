<?php

namespace App\Filament\Resources\InspectionChecklists\Schemas;

use App\Models\InspectionChecklist;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InspectionChecklistInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Checklist')
                    ->inlineLabel()
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('name')->label('Checklist Name'),
                        TextEntry::make('type')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => InspectionChecklist::TYPES[$state] ?? (string) $state),
                        TextEntry::make('department.dep_name')
                            ->label('Department')
                            ->placeholder(fn (InspectionChecklist $record): string => $record->department_code),
                    ]),
                Section::make('Items')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('name')->hiddenLabel(),
                            ]),
                    ]),
            ]);
    }
}
