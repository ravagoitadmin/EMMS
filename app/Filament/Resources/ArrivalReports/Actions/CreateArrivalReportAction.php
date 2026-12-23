<?php

namespace App\Filament\Resources\ArrivalReports\Actions;

use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Filament\Resources\ArrivalReports\Pages\ViewArrivalReport;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\Lessee;
use App\Models\Location;
use App\Services\ArrivalReports\ArrivalReportService;
use CodeWithDennis\FilamentSelectTree\SelectTree;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * "Create arrival report" / "New arrival report": the asset team fills in the paper form the operator handed in.
 * The same form is used from the trips (the trip is known), from the Arrival Reports menu and from a unit's page
 * (the unit is picked or known), and to edit a report before any department has answered it.
 */
class CreateArrivalReportAction
{
    /** On a trip (list row or trip page): the unit, dates and yard come from the trip. */
    public static function forTrip(): Action
    {
        return self::base('createArrivalReport', 'Create arrival report')
            ->visible(fn (AssetMovement $record): bool => app(ArrivalReportService::class)->canReportTrip($record))
            ->fillForm(fn (AssetMovement $record): array => app(ArrivalReportService::class)->defaultsFor($record->asset, $record))
            ->schema(self::fields(askForAsset: false))
            ->action(fn (array $data, Action $action) => self::save($data, $action));
    }

    /**
     * In the Arrival Reports menu (pick the unit) or on a unit's page (the unit is known).
     */
    public static function make(?Equipment $asset = null): Action
    {
        $action = self::base('newArrivalReport', 'New arrival report')
            ->schema(self::fields(askForAsset: $asset === null))
            ->action(fn (array $data, Action $action) => self::save($data, $action));

        return $asset === null
            ? $action
            : $action->fillForm(fn (): array => app(ArrivalReportService::class)->defaultsFor($asset));
    }

    /** Edit a report that no department has answered yet. */
    public static function edit(): Action
    {
        return Action::make('editArrivalReport')
            ->label('Edit report')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalWidth(Width::ThreeExtraLarge)
            ->authorize(fn (ArrivalReport $record): bool => Auth::user()?->can('update', $record) ?? false)
            ->visible(fn (ArrivalReport $record): bool => $record->canBeEdited())
            ->fillForm(fn (ArrivalReport $record): array => $record->only([
                'asset_id', 'report_date', 'lessee_id', 'operator_name', 'pulled_out_at', 'arrived_at', 'yard_id',
                'problem_during_operation', 'problem_during_travel', 'damages', 'reported_by_name', 'needs_work_order',
            ]) + ['department_ids' => $record->responses()->pluck('department_id')->all()])
            ->schema(self::fields(askForAsset: false))
            ->action(function (array $data, ArrivalReport $record, Action $action, ViewArrivalReport $livewire): void {
                try {
                    app(ArrivalReportService::class)->update($record, $data, self::user());
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()->title('Report updated')->success()->send();
                $livewire->reload();
            });
    }

    private static function base(string $name, string $label): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->color('primary')
            ->modalHeading('Equipment arrival report')
            ->modalDescription('Copy what the operator wrote on the paper form. The managers of the departments you send it to are told when you save it.')
            ->modalSubmitActionLabel('Create report')
            ->modalWidth(Width::ThreeExtraLarge)
            ->authorize(fn (): bool => Auth::user()?->can('create', ArrivalReport::class) ?? false);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function save(array $data, Action $action): void
    {
        try {
            $report = app(ArrivalReportService::class)->create($data, self::user());
        } catch (DomainException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $action->halt();

            return;
        }

        Notification::make()
            ->title('Arrival report created')
            ->body('The managers of the chosen departments were notified.')
            ->success()
            ->send();

        $action->successRedirectUrl(ArrivalReportResource::getUrl('view', ['record' => $report]));
        $action->success();
    }

    private static function user(): AppUser
    {
        /** @var AppUser */
        return Auth::user();
    }

    /**
     * @return list<Component>
     */
    public static function fields(bool $askForAsset): array
    {
        return [
            $askForAsset
                ? Select::make('asset_id')
                    ->label('Unit')
                    ->searchable()
                    ->required()
                    ->live()
                    ->placeholder('Search an asset code or name')
                    ->getSearchResultsUsing(fn (string $search): array => self::assetOptions($search))
                    ->getOptionLabelUsing(fn ($value): ?string => self::assetLabel(Equipment::query()->find($value)))
                    ->afterStateUpdated(function ($state, Set $set): void {
                        $asset = Equipment::query()->movementTracked()->find($state);

                        foreach ($asset === null ? [] : app(ArrivalReportService::class)->defaultsFor($asset) as $field => $value) {
                            $set($field, $value);
                        }
                    })
                : Hidden::make('asset_id'),
            Hidden::make('asset_movement_id'),
            Select::make('department_ids')
                ->label('Send to department')
                ->options(fn (): array => app(ArrivalReportService::class)->maintenanceDepartments()->pluck('dep_name', 'dep_id')->all())
                ->multiple()
                ->required()
                ->helperText('Only the departments you choose receive this report and its email.')
                ->columnSpanFull(),
            ToggleButtons::make('needs_work_order')
                ->label('Do these departments need to make a work order?')
                ->boolean(trueLabel: 'Needs a work order', falseLabel: 'No need to create work order (info only)')
                ->colors([1 => 'primary', 0 => 'gray'])
                ->inline()
                ->required()
                ->columnSpanFull(),
            DatePicker::make('report_date')
                ->label('Date')
                ->default(now())
                ->required()
                ->maxDate(now()),
            Select::make('lessee_id')
                ->label('Lessee')
                ->options(fn (): array => Lessee::query()->orderBy('company_name')->pluck('company_name', 'id')->all())
                ->searchable()
                ->preload()
                ->helperText('Filled in from the deployment when known.'),
            TextInput::make('operator_name')
                ->label('Operator / Driver')
                ->required()
                ->maxLength(255),
            DatePicker::make('pulled_out_at')
                ->label('Date pulled out'),
            DatePicker::make('arrived_at')
                ->label('Date arrived at yard')
                ->required()
                ->maxDate(now()),
            SelectTree::make('yard_id')
                ->label('Yard')
                ->query(fn (): Builder => Location::query(), 'name', 'parent_id')
                ->withCount()
                ->searchable()
                ->enableBranchNode()
                ->rule('exists:locations,id')
                ->required(),
            Textarea::make('problem_during_operation')
                ->label('1) Problem during operation')
                ->rows(3)
                ->maxLength(2000)
                ->columnSpanFull(),
            Textarea::make('problem_during_travel')
                ->label('2) Problem during travel')
                ->rows(3)
                ->maxLength(2000)
                ->columnSpanFull(),
            Textarea::make('damages')
                ->label('3) Damages')
                ->rows(3)
                ->maxLength(2000)
                ->columnSpanFull(),
            TextInput::make('reported_by_name')
                ->label('Reported by')
                ->required()
                ->maxLength(255),
        ];
    }

    /**
     * @return array<int|string, string>
     */
    private static function assetOptions(string $search): array
    {
        return Equipment::query()
            ->with('assetType')
            ->movementTracked()
            ->inService()
            ->where(fn (Builder $query) => $query
                ->where('eqm_prc_code', 'like', "%{$search}%")
                ->orWhere('eqm_name', 'like', "%{$search}%"))
            ->orderBy('eqm_prc_code')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Equipment $asset): array => [$asset->getKey() => self::assetLabel($asset)])
            ->all();
    }

    private static function assetLabel(?Equipment $asset): ?string
    {
        return $asset === null ? null : collect([$asset->eqm_prc_code, $asset->eqm_name])->filter()->implode(' — ');
    }
}
