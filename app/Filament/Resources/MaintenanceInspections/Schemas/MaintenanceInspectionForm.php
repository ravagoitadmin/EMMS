<?php

namespace App\Filament\Resources\MaintenanceInspections\Schemas;

use App\Models\AppUser;
use App\Models\Department;
use App\Models\Equipment;
use App\Models\InspectionChecklist;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

/**
 * Creating a maintenance inspection in EMS. It is sent to AppSheet, where the technicians fill in the checklist and
 * the verifiers approve it. It has nothing to do with work orders.
 */
class MaintenanceInspectionForm
{
    /** The department the inspection is for: chosen by a super admin, otherwise the manager's own. */
    public static function departmentCode(Get $get): ?string
    {
        return auth()->user()?->hasRole('super_admin')
            ? $get('department_code')
            : auth()->user()?->department?->dep_code;
    }

    /**
     * Active users of the department with the role: email => name.
     *
     * @return array<string, string>
     */
    public static function people(string $role, ?string $departmentCode): array
    {
        if (blank($departmentCode)) {
            return [];
        }

        return AppUser::query()
            ->where('is_active', true)
            ->whereNotNull('user_email')
            ->whereHas('roles', fn ($query) => $query->where('name', $role))
            ->whereHas('department', fn ($query) => $query->where('dep_code', $departmentCode))
            ->orderBy('user_fname')
            ->get(['user_email', 'user_fname', 'user_lname'])
            ->mapWithKeys(fn (AppUser $user): array => [$user->user_email => trim("{$user->user_fname} {$user->user_lname}")])
            ->all();
    }

    /**
     * Inspectable equipment and service vehicles matching the search (asset code or name), sorted by asset code:
     * id => "code – name".
     *
     * @return array<int, string>
     */
    public static function equipmentOptions(?string $search = null, int $limit = 50): array
    {
        $search = trim((string) $search);

        return Equipment::query()
            ->inspectable()
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('eqm_prc_code', 'like', "%{$search}%")
                ->orWhere('eqm_name', 'like', "%{$search}%")))
            ->orderBy('eqm_prc_code')
            ->orderBy('eqm_name')
            ->limit($limit)
            ->get(['eqm_id', 'eqm_name', 'eqm_prc_code'])
            ->mapWithKeys(fn (Equipment $equipment): array => [$equipment->eqm_id => static::equipmentLabel($equipment)])
            ->all();
    }

    public static function equipmentLabel(Equipment $equipment): string
    {
        return filled($equipment->eqm_prc_code)
            ? "{$equipment->eqm_prc_code} – {$equipment->eqm_name}"
            : (string) $equipment->eqm_name;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('New Inspection')
                    ->description('Saved in EMS and sent to AppSheet at once. Technicians see it in AppSheet as Pending - Tech Submission.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('department_code')
                            ->label('Department')
                            ->options(fn (): array => Department::query()->where('is_maintenance', true)->orderBy('dep_name')->pluck('dep_name', 'dep_code')->all())
                            ->required()
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function (Set $set): void {
                                $set('inspection_checklist_id', null);
                                $set('technician_emails', []);
                                $set('verifier_emails', []);
                            })
                            ->visible(fn (): bool => auth()->user()?->hasRole('super_admin') ?? false)
                            ->columnSpanFull(),
                        Select::make('equipment_id')
                            ->label('Equipment')
                            ->required()
                            ->native(false)
                            ->searchable()
                            // The first 15 are listed as soon as the field opens; typing searches all of them.
                            ->options(fn (): array => static::equipmentOptions(limit: 15))
                            ->getSearchResultsUsing(fn (string $search): array => static::equipmentOptions($search))
                            ->getOptionLabelUsing(function (mixed $value): ?string {
                                $equipment = Equipment::query()->inspectable()->find($value, ['eqm_id', 'eqm_name', 'eqm_prc_code']);

                                return $equipment === null ? null : static::equipmentLabel($equipment);
                            })
                            ->helperText('Equipment and service vehicles that are deployed, available or under maintenance. Type the asset code or name.')
                            ->columnSpanFull(),
                        Select::make('inspection_checklist_id')
                            ->label('Checklist')
                            ->options(fn (Get $get): array => InspectionChecklist::query()
                                ->where('department_code', static::departmentCode($get))
                                ->has('items')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->required()
                            ->native(false)
                            ->searchable()
                            ->helperText('Templates are kept under Inspection Checklists.')
                            ->columnSpanFull(),
                        Select::make('technician_emails')
                            ->label('Technicians')
                            ->options(fn (Get $get): array => static::people('technician', static::departmentCode($get)))
                            ->multiple()
                            ->required()
                            ->native(false)
                            ->searchable(),
                        Select::make('verifier_emails')
                            ->label('Verifiers')
                            ->options(fn (Get $get): array => static::people('verifier', static::departmentCode($get)))
                            ->multiple()
                            ->required()
                            ->native(false)
                            ->searchable()
                            ->helperText('Users with the Verifier role in this department.'),
                        Textarea::make('note')
                            ->label('Note for the technicians')
                            ->rows(3)
                            ->maxLength(1000)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
