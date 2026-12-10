<?php

namespace App\Filament\Resources\Equipment\Actions;

use App\Enums\LifecycleStatus;
use App\Filament\Resources\ArrivalReports\Actions\CreateArrivalReportAction;
use App\Models\AppUser;
use App\Models\ArrivalReport;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\EquipmentMovement;
use App\Services\ArrivalReports\ArrivalReportService;
use App\Services\Lifecycle\TripInService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * "Verify trip in" and "Reject trip in" on a unit in Trip In (a deployed equipment unit that timed in).
 *
 * Verifying makes it Available where it timed in and can add the operator's arrival report in the same form;
 * rejecting (a wrong time in) puts it back to Deployed at its last site.
 *
 * Shown on the unit's page, and on the time in (Equipment Movements) and the trip (Equipment Trips) that put it in
 * Trip In; there they act on that unit.
 */
class TripInActions
{
    public static function verify(string $label = 'Verify trip in'): Action
    {
        return Action::make('verifyTripIn')
            ->label($label)
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->visible(fn (Model $record): bool => self::can('verifyTripIn', $record))
            ->modalHeading('Verify trip in')
            ->modalDescription(fn (Model $record): string => self::description(self::unit($record)).' It becomes Available there.')
            ->modalIcon(Heroicon::OutlinedCheckBadge)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Verify')
            ->fillForm(function (Model $record): array {
                $unit = self::unit($record);

                if ($unit === null) {
                    return [];
                }

                $trip = app(TripInService::class)->tripFor($unit);

                return [
                    'with_arrival_report' => self::canAddReport($unit),
                    'arrival_report' => app(ArrivalReportService::class)->defaultsFor($unit, $trip),
                ];
            })
            ->schema(fn (Model $record): array => [
                Textarea::make('remarks')
                    ->label('Remarks')
                    ->helperText('For example: the condition of the unit when it arrived.')
                    ->required()
                    ->rows(3)
                    ->maxLength(2000)
                    ->columnSpanFull(),
                Toggle::make('with_arrival_report')
                    ->label('Add the operator\'s arrival report')
                    ->helperText('The managers of the maintenance departments are told when it is saved. You can also add it later from Arrival Reports.')
                    ->live()
                    ->visible(self::canAddReport(self::unit($record))),
                Section::make('Equipment arrival report')
                    ->description('Copy what the operator wrote on the paper form.')
                    ->visible(fn (Get $get): bool => self::canAddReport(self::unit($record)) && (bool) $get('with_arrival_report'))
                    ->schema([
                        Group::make(CreateArrivalReportAction::fields(askForAsset: false))
                            ->statePath('arrival_report')
                            ->columns(2),
                    ]),
            ])
            ->action(function (array $data, Model $record, Action $action, Component $livewire): void {
                $report = ($data['with_arrival_report'] ?? false) ? ($data['arrival_report'] ?? null) : null;

                try {
                    $created = app(TripInService::class)->verify(self::unitOrFail($record), (string) $data['remarks'], self::user(), $report);
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Trip in verified')
                    ->body($created === null ? 'The unit is now Available.' : 'The unit is now Available, and the managers of the maintenance departments were notified of the arrival report.')
                    ->success()
                    ->send();

                self::reload($livewire);
            });
    }

    public static function reject(string $label = 'Reject trip in'): Action
    {
        return Action::make('rejectTripIn')
            ->label($label)
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Model $record): bool => self::can('rejectTripIn', $record))
            ->modalHeading('Reject trip in')
            ->modalDescription(fn (Model $record): string => self::description(self::unit($record)).' Rejecting puts it back to Deployed, at the site and with the lessee of its last deployment (or back to Trip Out if it was waiting there). To also remove the wrong trip, disregard it in Equipment Trips.')
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalIconColor('danger')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Reject')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->helperText('For example: wrong scan, the unit is still at the site.')
                    ->required()
                    ->rows(3)
                    ->maxLength(2000)
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, Model $record, Action $action, Component $livewire): void {
                try {
                    app(TripInService::class)->reject(self::unitOrFail($record), (string) $data['reason'], self::user());
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()->title('Trip in rejected')->body('The unit is back to its status before this time in.')->success()->send();

                self::reload($livewire);
            });
    }

    /**
     * The unit the button acts on: the unit itself on its page; on a time in or a trip, its unit, but only when that
     * is the time in that put the unit in Trip In (its latest one).
     */
    private static function unit(Model $record): ?Equipment
    {
        if ($record instanceof Equipment) {
            return $record;
        }

        [$asset, $tripId] = match (true) {
            $record instanceof EquipmentMovement => [$record->direction === EquipmentMovement::IN ? $record->asset : null, $record->asset_movement_id],
            $record instanceof AssetMovement => [$record->asset, $record->getKey()],
            default => [null, null],
        };

        // Only a unit in Trip In needs the trip looked up, so a list of movements stays cheap.
        if ($asset === null || $asset->lifecycle() !== LifecycleStatus::TripIn || (int) app(TripInService::class)->tripFor($asset)?->getKey() !== (int) $tripId) {
            return null;
        }

        return $asset;
    }

    /**
     * @throws DomainException when the unit is no longer waiting (for example another time in came since)
     */
    private static function unitOrFail(Model $record): Equipment
    {
        return self::unit($record) ?? throw new DomainException('This unit is no longer waiting for trip in verification.');
    }

    private static function can(string $ability, Model $record): bool
    {
        $unit = self::unit($record);

        return $unit !== null && (Auth::user()?->can($ability, $unit) ?? false);
    }

    /**
     * Open the same page again, so its buttons and details show the unit's new status.
     */
    private static function reload(Component $livewire): void
    {
        if ($livewire instanceof ViewRecord) {
            $livewire->redirect($livewire->getResource()::getUrl('view', ['record' => $livewire->getRecord()]), navigate: true);
        }
    }

    /**
     * The arrival report section is offered when the trip can still get one and the user may create reports.
     */
    private static function canAddReport(?Equipment $record): bool
    {
        if ($record === null) {
            return false;
        }

        $trip = app(TripInService::class)->tripFor($record);

        return $trip !== null
            && (Auth::user()?->can('create', ArrivalReport::class) ?? false)
            && app(ArrivalReportService::class)->canReportTrip($trip);
    }

    private static function description(?Equipment $record): string
    {
        if ($record === null) {
            return '';
        }

        $trip = app(TripInService::class)->tripFor($record);
        $yard = $record->location?->name ?? 'the yard';

        return $trip?->time_in === null
            ? "Timed in at {$yard}."
            : "Timed in at {$yard} on {$trip->time_in->format('M d, Y h:i A')}.";
    }

    private static function user(): AppUser
    {
        /** @var AppUser */
        return Auth::user();
    }
}
