<?php

namespace App\Filament\Resources\WorkOrders\Schemas;

use App\Filament\Resources\WorkOrders\Pages\CreateWorkOrder;
use App\Filament\Support\WorkOrderFields;
use App\Models\AppUser;
use App\Models\Equipment;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class WorkOrderForm
{
    /**
     * The unit of the arrival report the work order is being made for, if any (the unit is then fixed).
     */
    protected static function arrivalReportAssetId(mixed $livewire): ?int
    {
        return $livewire instanceof CreateWorkOrder ? $livewire->arrivalReport()?->asset_id : null;
    }

    protected static function resolveDepartmentId(Get $get): ?int
    {
        return auth()->user()->hasRole('super_admin')
            ? $get('wo_dep_id')
            : auth()->user()->user_dep_id;
    }

    protected static function activeTechnicians(?int $depId)
    {
        if (! $depId) {
            return AppUser::whereRaw('1 = 0')->get();
        }

        return AppUser::whereHas('roles', fn ($q) => $q->where('name', 'technician'))
            ->where('user_dep_id', $depId)
            ->where('is_active', 1)
            ->get();
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Wizard::make([
                    Step::make('Work Order Form')
                        ->icon('heroicon-o-wrench-screwdriver')
                        ->schema([
                            Select::make('wo_eqm_id')
                                ->label('Equipment')
                                ->relationship(
                                    'equipment',
                                    'eqm_name',
                                    fn (Builder $query, $livewire) => $query->where(function (Builder $units) use ($livewire): void {
                                        $units->where(fn (Builder $regular) => $regular->equipmentAssets()->inService());

                                        // A work order made from an arrival report is for that unit, even a service vehicle.
                                        if (($reportAssetId = static::arrivalReportAssetId($livewire)) !== null) {
                                            $units->orWhere($units->getModel()->getQualifiedKeyName(), $reportAssetId);
                                        }
                                    })
                                )
                                ->searchable(['eqm_name', 'eqm_prc_code'])
                                ->getOptionLabelFromRecordUsing(function (Equipment $record): string {
                                    return "($record->eqm_prc_code) {$record->eqm_name}";
                                })
                                ->preload()
                                ->required()
                                ->native(false)
                                ->live()
                                ->disabled(fn ($livewire): bool => static::arrivalReportAssetId($livewire) !== null)
                                ->dehydrated(),
                            Select::make('wo_dep_id')
                                ->label('Department')
                                ->relationship(
                                    'department',
                                    'dep_name',
                                    fn (Builder $query) => $query->where('is_maintenance', 1)
                                )
                                ->searchable()
                                ->preload()
                                ->required()
                                ->native(false)
                                ->live()
                                ->visible(fn () => auth()->user()->hasRole('super_admin')),
                            Select::make('wo_prio_id')
                                ->label('Priority')
                                ->relationship('priority', 'prio_name')
                                ->searchable()
                                ->preload()
                                ->required()
                                ->native(false),
                            ...WorkOrderFields::typeFields(),
                            WorkOrderFields::requestedAt(),
                            // TextInput::make('wo_title')
                            //     ->label('Subject')
                            //     ->required(),
                            Textarea::make('wo_desc')
                                ->label('What Is the Problem?')
                                ->required()
                                ->rows(5)
                                ->autosize()
                                ->placeholder('Describe the problem: what is wrong and where')
                                ->columnSpanFull(),
                            FileUpload::make('wo_attachments')
                                ->preventFilePathTampering()
                                ->label('Photos or Files')
                                ->multiple()
                                ->nullable()
                                ->columnSpanFull()
                                ->maxFiles(10)
                                ->maxParallelUploads(5)
                                ->panelLayout('grid')
                                ->reorderable()
                                ->appendFiles()
                                ->openable()
                                ->downloadable()
                                ->previewable()
                                ->maxSize(10240) // 10MB per file
                                // ->acceptedFileTypes([
                                //     'image/*',
                                //     'application/pdf',
                                //     'application/msword',
                                //     'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                //     'application/vnd.ms-excel',
                                //     'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                //     'text/csv',
                                // ])
                                ->imageEditor(),

                        ]),

                    Step::make('Assign Workers')
                        ->icon('heroicon-o-users')
                        ->schema([
                            Select::make('worker_ids')
                                ->label('Assigned Technicians')
                                ->relationship(
                                    name: 'workers',
                                    titleAttribute: 'user_fname',
                                    modifyQueryUsing: fn (Builder $query, Get $get) => $query
                                        ->where('is_active', true)
                                        ->where('user_dep_id', static::resolveDepartmentId($get))
                                )
                                ->options(fn (Get $get) => static::activeTechnicians(static::resolveDepartmentId($get))
                                    ->mapWithKeys(fn ($user) => [
                                        $user->user_id => "{$user->user_fname} {$user->user_lname}",
                                    ]))
                                ->multiple()
                                ->required()
                                ->native(false)
                                ->searchable()
                                ->rules([
                                    fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get): void {
                                        $depId = static::resolveDepartmentId($get);
                                        $validIds = static::activeTechnicians($depId)->pluck('user_id')->all();
                                        $invalid = array_diff((array) $value, $validIds);

                                        if (! empty($invalid)) {
                                            $fail('One or more selected workers are not active technicians for this department.');
                                        }
                                    },
                                ]),
                        ]),
                ]),
            ]);
    }
}
