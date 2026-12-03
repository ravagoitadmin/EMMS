<?php

namespace App\Filament\Resources\Technicians\Tables;

use App\Filament\Resources\Technicians\TechnicianResource;
use App\Filament\Support\UserDeleteActions;
use App\Models\Technician;
use App\Services\AppSheet\MemberRoles;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class TechniciansTable
{
    /**
     * A switch that gives or takes away the role; the change is sent to AppSheet. Disabled for members the user may
     * not change (another department, or someone with other roles such as a manager).
     */
    public static function roleToggle(string $role, string $label): ToggleColumn
    {
        return ToggleColumn::make("has_{$role}_role")
            ->label($label)
            ->getStateUsing(fn (Technician $record): bool => $record->roles->contains('name', $role))
            ->disabled(fn (Technician $record): bool => ! (auth()->user()?->can('update', $record) ?? false))
            ->updateStateUsing(function (Technician $record, bool $state) use ($role, $label): bool {
                try {
                    app(MemberRoles::class)->set($record, $role, $state, auth()->user());
                } catch (AuthorizationException|ValidationException $exception) {
                    Notification::make()
                        ->title("{$label} role not changed")
                        ->body($exception instanceof ValidationException ? collect($exception->errors())->flatten()->first() : $exception->getMessage())
                        ->danger()
                        ->send();

                    return ! $state;
                }

                Notification::make()
                    ->title($state ? "{$label} role given" : "{$label} role taken away")
                    ->body('AppSheet is being updated.')
                    ->success()
                    ->send();

                return $state;
            });
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user_fname')
                    ->label('First Name')
                    ->searchable(),
                TextColumn::make('user_mname')
                    ->label('Middle Name')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('user_lname')
                    ->label('Last Name')
                    ->searchable(),
                TextColumn::make('user_email')
                    ->label('Email')
                    ->searchable(),
                TextColumn::make('user_contact_no')
                    ->label('Contact')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable(),
                TextColumn::make('department.dep_name')
                    ->sortable(),
                TextColumn::make('roles.display_name')
                    ->label('Roles')
                    ->badge()
                    ->color('warning')
                    ->separator(',')
                    ->searchable()
                    ->wrap(),
                self::roleToggle('technician', 'Technician'),
                self::roleToggle('verifier', 'Verifier'),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->sortable(),
            ])
            ->recordUrl(
                fn (Model $record): string => TechnicianResource::getUrl('view', ['record' => $record]),
            )
            ->filters([
                SelectFilter::make('role')
                    ->relationship('roles', 'display_name')
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->iconButton()
                    ->tooltip('View'),
                EditAction::make()
                    ->iconButton()
                    ->tooltip('Edit'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    UserDeleteActions::bulkDelete(),
                ]),
            ]);
    }
}
