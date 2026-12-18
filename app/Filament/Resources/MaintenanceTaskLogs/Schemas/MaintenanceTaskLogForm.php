<?php

namespace App\Filament\Resources\MaintenanceTaskLogs\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class MaintenanceTaskLogForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('mtl_mt_id')
                    ->label('Maintenance Task')
                    ->required()
                    ->numeric(),
                TextInput::make('mtl_status_id')
                    ->label('Status')
                    ->required(),
                DateTimePicker::make('mtl_due_dt')
                    ->label('Due Date'),
                TextInput::make('mtl_last_act_made')
                    ->label('Last Action')
                    ->default(null),
                Textarea::make('mtl_remarks')
                    ->label('Remarks')
                    ->default(null)
                    ->columnSpanFull(),
                TextInput::make('mtl_by')
                    ->label('Done By')
                    ->numeric()
                    ->default(null),
                DateTimePicker::make('mtl_dt')
                    ->label('Date & Time')
                    ->required(),
            ]);
    }
}
