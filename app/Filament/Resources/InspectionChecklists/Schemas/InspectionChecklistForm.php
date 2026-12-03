<?php

namespace App\Filament\Resources\InspectionChecklists\Schemas;

use App\Filament\Resources\InspectionChecklists\InspectionChecklistResource;
use App\Models\InspectionChecklist;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class InspectionChecklistForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Checklist')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label('Checklist Name')
                            ->placeholder('e.g. FORK LIFT MECHANICAL MAINTENANCE CHECKLIST')
                            ->required()
                            ->maxLength(255)
                            // One name per department.
                            ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get, ?InspectionChecklist $record): Unique => $rule
                                ->where('department_code', $get('department_code') ?? $record?->department_code ?? auth()->user()?->department?->dep_code))
                            ->columnSpanFull(),
                        Select::make('type')
                            ->label('Type')
                            ->options(InspectionChecklist::TYPES)
                            ->default('poi')
                            ->required()
                            ->native(false),
                        Select::make('department_code')
                            ->label('Department')
                            ->options(fn (): array => InspectionChecklistResource::departmentOptions())
                            ->required()
                            ->native(false)
                            ->live()
                            // Managers keep their own department's templates; only a super admin chooses.
                            ->visible(fn (): bool => auth()->user()?->hasRole('super_admin') ?? false),
                    ]),

                Section::make('Items')
                    ->description('The tasks the technician checks, in this order. Inspections already created keep their own copy.')
                    ->columnSpanFull()
                    ->schema([
                        Repeater::make('items')
                            ->hiddenLabel()
                            ->relationship()
                            ->orderColumn('sort_order')
                            ->reorderable()
                            ->simple(
                                TextInput::make('name')
                                    ->placeholder('e.g. ENGINE AREA - ENGINE OIL LEVEL')
                                    ->required()
                                    ->maxLength(255),
                            )
                            ->minItems(1)
                            ->defaultItems(1)
                            ->addActionLabel('Add item'),
                    ]),
            ]);
    }
}
