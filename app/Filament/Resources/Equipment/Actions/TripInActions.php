<?php

namespace App\Filament\Resources\Equipment\Actions;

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
 * "Verify trip in" and "Reject trip in" on an equipment time in that is waiting to be checked.
 *
 * Verifying the unit's newest reading makes it Available where it timed in and can add the operator's arrival report
 * in the same form; rejecting it (a wrong time in) puts the unit back to the last status a person confirmed. Checking
 * an older time in only completes its record: the unit's status does not change.
 *
 * Shown on the unit's page (for its newest time in), and on every waiting time in (Equipment Movements) and its trip
 * (Equipment Trips).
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
            ->modalDescription(fn (Model $record): string => self::description($record).(self::isCurrent($record) ? ' It becomes Available there.' : ''))
            ->modalIcon(Heroicon::OutlinedCheckBadge)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Verify')
            ->fillForm(function (Model $record): array {
                $unit = self::unit($record);

                if ($unit === null) {
                    return [];
                }

                return [
                    'with_arrival_report' => self::canAddReport($record),
                    'arrival_report' => app(ArrivalReportService::class)->defaultsFor($unit, self::trip($record)),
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
                    ->helperText('The managers of the departments you send it to are told when it is saved. You can also add it later from Arrival Reports.')
                    ->live()
                    ->visible(self::canAddReport($record)),
                Section::make('Equipment arrival report')
                    ->description('Copy what the operator wrote on the paper form.')
                    ->visible(fn (Get $get): bool => self::canAddReport($record) && (bool) $get('with_arrival_report'))
                    ->schema([
                        Group::make(CreateArrivalReportAction::fields(askForAsset: false))
                            ->statePath('arrival_report')
                            ->columns(2),
                    ]),
            ])
            ->action(function (array $data, Model $record, Action $action, Component $livewire): void {
                $report = ($data['with_arrival_report'] ?? false) ? ($data['arrival_report'] ?? null) : null;

                $current = self::isCurrent($record);

                try {
                    $created = app(TripInService::class)->verify(self::unitOrFail($record), (string) $data['remarks'], self::user(), $report, self::trip($record));
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Trip in verified')
                    ->body(($current ? 'The unit is now Available' : 'Saved. The unit\'s status was not changed')
                        .($created === null ? '.' : ', and the managers of the maintenance departments were notified of the arrival report.'))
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
            ->modalDescription(fn (Model $record): string => self::description($record).(self::isCurrent($record)
                ? ' Rejecting puts the unit back to the last status a person confirmed, for example Deployed at its site with its lessee.'
                : ''))
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalIconColor('danger')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Reject')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->helperText('For example: wrong scan, the unit did not go out or come in.')
                    ->required()
                    ->rows(3)
                    ->maxLength(2000)
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, Model $record, Action $action, Component $livewire): void {
                try {
                    $status = app(TripInService::class)->reject(self::unitOrFail($record), (string) $data['reason'], self::user(), self::trip($record));
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Trip in rejected')
                    ->body($status === null ? 'Saved. The unit\'s status was not changed.' : "The unit is now {$status->label()}.")
                    ->success()
                    ->send();

                self::reload($livewire);
            });
    }

    /**
     * The unit the button acts on: the unit itself on its page; on a time in or a trip, its unit while that time in is
     * waiting to be checked.
     */
    private static function unit(Model $record): ?Equipment
    {
        if ($record instanceof Equipment) {
            return $record;
        }

        $asset = match (true) {
            $record instanceof EquipmentMovement && $record->direction === EquipmentMovement::IN && $record->check_status === AssetMovement::CHECK_WAITING => $record->asset,
            $record instanceof AssetMovement && $record->in_check === AssetMovement::CHECK_WAITING && $record->disregarded_at === null => $record->asset,
            default => null,
        };

        return $asset?->isEquipmentAsset() ? $asset : null;
    }

    /**
     * The reading the button is on; on the unit's page, its latest time in.
     */
    private static function trip(Model $record): ?AssetMovement
    {
        return match (true) {
            $record instanceof EquipmentMovement => $record->trip,
            $record instanceof AssetMovement => $record,
            $record instanceof Equipment => app(TripInService::class)->tripFor($record),
            default => null,
        };
    }

    private static function isCurrent(Model $record): bool
    {
        $unit = self::unit($record);

        return $unit !== null && app(TripInService::class)->isCurrent($unit, self::trip($record));
    }

    /**
     * @throws DomainException when it was checked in the meantime
     */
    private static function unitOrFail(Model $record): Equipment
    {
        return self::unit($record) ?? throw new DomainException('This time in is no longer waiting for verification.');
    }

    /**
     * On the unit's page the unit must be in Trip In. A waiting time in can be checked even after the unit moved
     * again, so there only the permission counts.
     */
    private static function can(string $ability, Model $record): bool
    {
        $unit = self::unit($record);

        if ($unit === null) {
            return false;
        }

        return $record instanceof Equipment
            ? (Auth::user()?->can($ability, $unit) ?? false)
            : (Auth::user()?->can(ucfirst($ability).':EquipmentResource') ?? false);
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
    private static function canAddReport(Model $record): bool
    {
        $trip = self::unit($record) === null ? null : self::trip($record);

        return $trip !== null
            && (Auth::user()?->can('create', ArrivalReport::class) ?? false)
            && app(ArrivalReportService::class)->canReportTrip($trip);
    }

    private static function description(Model $record): string
    {
        $unit = self::unit($record);

        if ($unit === null) {
            return '';
        }

        $trip = self::trip($record);
        $yard = $trip?->yardIn?->name ?? $unit->location?->name ?? 'the yard';
        $text = $trip?->time_in === null
            ? "Timed in at {$yard}."
            : "Timed in at {$yard} on {$trip->time_in->format('M d, Y h:i A')}.";

        return self::isCurrent($record) ? $text : "{$text} This only completes the record: the unit's status will not change.";
    }

    private static function user(): AppUser
    {
        /** @var AppUser */
        return Auth::user();
    }
}
