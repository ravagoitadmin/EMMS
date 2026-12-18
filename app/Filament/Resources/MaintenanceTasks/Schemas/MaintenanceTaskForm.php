<?php

namespace App\Filament\Resources\MaintenanceTasks\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class MaintenanceTaskForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('mt_eqm_id')
                    ->label('Equipment')
                    ->required()
                    ->numeric(),
                TextInput::make('mt_eqm_log')
                    ->label('Equipment Name')
                    ->default(null),
                TextInput::make('mt_dep_id')
                    ->label('Department')
                    ->required()
                    ->numeric(),
                TextInput::make('mt_task_id')
                    ->label('Task')
                    ->required()
                    ->numeric(),
                TextInput::make('mt_task_log')
                    ->label('Task')
                    ->default(null),
                TextInput::make('mt_status_id')
                    ->label('Status')
                    ->required(),
                DateTimePicker::make('mt_due_dt')
                    ->label('Due Date'),
                Textarea::make('mt_remarks')
                    ->label('Remarks')
                    ->default(null)
                    ->columnSpanFull(),
                DateTimePicker::make('mt_scheduled_dt')
                    ->label('Scheduled Date')
                    ->required(),
                DateTimePicker::make('mt_closed_dt')
                    ->label('Date Closed'),
                TextInput::make('mt_by')
                    ->label('Done By')
                    ->numeric()
                    ->default(null),
                DateTimePicker::make('mt_dt')
                    ->label('Date Added')
                    ->required(),
            ]);
    }
}
