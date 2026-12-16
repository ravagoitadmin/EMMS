<?php

namespace App\Filament\Resources\Technicians\Schemas;

use App\Services\AppSheet\AppSheetMemberPusher;
use App\Services\ArrivalReports\ArrivalReportNotifier;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class TechnicianForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Section::make('Personal Information')
                    ->columns(2)
                    ->schema([
                        TextInput::make('user_fname')
                            ->label('First Name')
                            ->required(),
                        TextInput::make('user_mname')
                            ->label('Middle Name')
                            ->default(null),
                        TextInput::make('user_lname')
                            ->label('Last Name')
                            ->required()
                            ->columnSpanFull(),
                    ]),

                Section::make('Contact Information')
                    ->columns(2)
                    ->schema([
                        TextInput::make('user_email')
                            ->label('Email')
                            ->email()
                            ->rule(ArrivalReportNotifier::notAUserRule())
                            ->unique()
                            ->required(),
                        TextInput::make('user_contact_no')
                            ->label('Contact #')
                            ->default(null),
                        Textarea::make('user_fb_profile_link')
                            ->label('Facebook Profile Link')
                            ->default(null)
                            ->columnSpanFull(),
                    ]),

                Section::make('Department and Roles')
                    ->description('Technicians and verifiers are sent to AppSheet, where they do and approve inspections.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        // A manager's members join the manager's own department; only a super admin chooses it.
                        Select::make('user_dep_id')
                            ->label('Department')
                            ->relationship('department', 'dep_name', fn (Builder $query): Builder => $query->where('is_maintenance', true))
                            ->required()
                            ->native(false)
                            ->visible(fn (): bool => auth()->user()?->hasRole('super_admin') ?? false)
                            ->columnSpanFull(),
                        CheckboxList::make('roles')
                            ->label('Roles')
                            ->relationship('roles', 'display_name', fn (Builder $query): Builder => $query->whereIn('name', AppSheetMemberPusher::ROLES))
                            ->required()
                            ->columns(2)
                            ->columnSpanFull(),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->helperText('An inactive member is taken off AppSheet.')
                            ->default(true)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
