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
                        TextEntry::make('push_state')
                            ->label('AppSheet')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => self::pushLabel($state))
                            ->color(fn (?string $state): string => self::pushColor($state))
                            ->helperText(fn (InspectionChecklist $record): ?string => $record->push_error),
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

    public static function pushLabel(?string $state): string
    {
        return match ($state) {
            InspectionChecklist::PUSH_SENT => 'Sent',
            InspectionChecklist::PUSH_PENDING => 'Waiting to send',
            InspectionChecklist::PUSH_FAILED => 'Send failed',
            default => '—',
        };
    }

    public static function pushColor(?string $state): string
    {
        return match ($state) {
            InspectionChecklist::PUSH_SENT => 'success',
            InspectionChecklist::PUSH_PENDING => 'warning',
            InspectionChecklist::PUSH_FAILED => 'danger',
            default => 'gray',
        };
    }
}
