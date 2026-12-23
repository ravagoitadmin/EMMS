<?php

namespace App\Filament\Resources\Equipment\Actions;

use App\Filament\Resources\Lessees\LesseeResource;
use App\Models\AppUser;
use App\Models\AssetMovement;
use App\Models\Equipment;
use App\Models\EquipmentMovement;
use App\Models\Lessee;
use App\Models\Location;
use App\Services\Lifecycle\TripOutService;
use CodeWithDennis\FilamentSelectTree\SelectTree;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * "Verify trip out" and "Reject trip out" on an equipment time out that is waiting to be checked.
 *
 * Verifying asks why it left: a deployment (where to, the lessee and remarks), a yard transfer for parking (which
 * yard and remarks) or transit (where it went and remarks; it stays of its yard). For the unit's newest reading it
 * becomes Deployed or Available, and rejecting it (a wrong time out) puts it back to the last status a person
 * confirmed. Checking an older time out only completes its record: the unit's status does not change.
 *
 * Shown on the unit's page (for its newest time out), and on every waiting time out (Equipment Movements) and its
 * trip (Equipment Trips).
 */
class TripOutActions
{
    public static function verify(string $label = 'Verify trip out'): Action
    {
        return Action::make('verifyTripOut')
            ->label($label)
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->visible(fn (Model $record): bool => self::can('verifyTripOut', $record))
            ->modalHeading('Verify trip out')
            ->modalDescription(fn (Model $record): string => self::description($record))
            ->modalIcon(Heroicon::OutlinedCheckBadge)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Verify')
            ->schema([
                Radio::make('purpose')
                    ->label('Why did it leave?')
                    ->options(TripOutService::purposes())
                    ->descriptions([TripOutService::TRANSIT => 'Goes to or passes a place, with no assigned work.'])
                    ->required()
                    ->live(),
                SelectTree::make('deploy_to_id')
                    ->label('Deploy to')
                    ->query(fn (): Builder => Location::query(), 'name', 'parent_id')
                    ->withCount()
                    ->searchable()
                    ->enableBranchNode()
                    ->rule('exists:locations,id')
                    ->required()
                    ->visible(fn (Get $get): bool => $get('purpose') === TripOutService::DEPLOYMENT),
                Select::make('lessee_id')
                    ->label('Lessee')
                    ->options(fn (): array => Lessee::query()->where('is_active', true)->orderBy('company_name')->pluck('company_name', 'id')->all())
                    ->searchable()
                    ->preload()
                    ->required()
                    ->createOptionForm(LesseeResource::fields())
                    ->createOptionUsing(fn (array $data): int => Lessee::query()->create($data)->getKey())
                    ->createOptionAction(fn (Action $action) => $action->visible(fn (): bool => Auth::user()?->can('create', Lessee::class) ?? false))
                    ->visible(fn (Get $get): bool => $get('purpose') === TripOutService::DEPLOYMENT),
                SelectTree::make('transfer_to_id')
                    ->label('Transfer to (yard)')
                    ->query(fn (): Builder => Location::query(), 'name', 'parent_id')
                    ->withCount()
                    ->searchable()
                    ->enableBranchNode()
                    ->rule('exists:locations,id')
                    ->required()
                    ->visible(fn (Get $get): bool => $get('purpose') === TripOutService::YARD_TRANSFER),
                SelectTree::make('transit_to_id')
                    ->label('Where did it go?')
                    ->query(fn (): Builder => Location::query(), 'name', 'parent_id')
                    ->withCount()
                    ->searchable()
                    ->enableBranchNode()
                    ->rule('exists:locations,id')
                    ->required()
                    ->visible(fn (Get $get): bool => $get('purpose') === TripOutService::TRANSIT),
                Textarea::make('remarks')
                    ->label('Remarks')
                    ->required()
                    ->rows(3)
                    ->maxLength(2000)
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => filled($get('purpose'))),
            ])
            ->action(function (array $data, Model $record, Action $action, Component $livewire): void {
                $purpose = $data['purpose'] ?? null;
                $deployment = $purpose === TripOutService::DEPLOYMENT;

                $current = self::isCurrent($record);

                try {
                    app(TripOutService::class)->verify(self::unitOrFail($record), [
                        'purpose' => $purpose,
                        'location_id' => match ($purpose) {
                            TripOutService::DEPLOYMENT => $data['deploy_to_id'] ?? null,
                            TripOutService::YARD_TRANSFER => $data['transfer_to_id'] ?? null,
                            default => $data['transit_to_id'] ?? null,
                        },
                        'lessee_id' => $deployment ? ($data['lessee_id'] ?? null) : null,
                        'remarks' => (string) ($data['remarks'] ?? ''),
                    ], self::user(), self::trip($record));
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Trip out verified')
                    ->body(match (true) {
                        ! $current => 'Saved. The unit\'s status was not changed.',
                        $deployment => 'The unit is now Deployed.',
                        $purpose === TripOutService::TRANSIT => 'The unit is now Available. Its yard did not change.',
                        default => 'The unit is now Available at the other yard.',
                    })
                    ->success()
                    ->send();

                self::reload($livewire);
            });
    }

    public static function reject(string $label = 'Reject trip out'): Action
    {
        return Action::make('rejectTripOut')
            ->label($label)
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Model $record): bool => self::can('rejectTripOut', $record))
            ->modalHeading('Reject trip out')
            ->modalDescription(fn (Model $record): string => self::description($record).(self::isCurrent($record)
                ? ' Rejecting puts the unit back to the last status a person confirmed.'
                : ''))
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalIconColor('danger')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Reject')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->helperText('For example: wrong scan, the unit did not leave the yard.')
                    ->required()
                    ->rows(3)
                    ->maxLength(2000)
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, Model $record, Action $action, Component $livewire): void {
                try {
                    $status = app(TripOutService::class)->reject(self::unitOrFail($record), (string) $data['reason'], self::user(), self::trip($record));
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Trip out rejected')
                    ->body($status === null ? 'Saved. The unit\'s status was not changed.' : "The unit is now {$status->label()}.")
                    ->success()
                    ->send();

                self::reload($livewire);
            });
    }

    /**
     * The unit the button acts on: the unit itself on its page; on a time out or a trip, its unit while that time out
     * is waiting to be checked.
     */
    private static function unit(Model $record): ?Equipment
    {
        if ($record instanceof Equipment) {
            return $record;
        }

        $asset = match (true) {
            $record instanceof EquipmentMovement && $record->direction === EquipmentMovement::OUT && $record->check_status === AssetMovement::CHECK_WAITING => $record->asset,
            $record instanceof AssetMovement && $record->out_check === AssetMovement::CHECK_WAITING && $record->disregarded_at === null => $record->asset,
            default => null,
        };

        return $asset?->isEquipmentAsset() ? $asset : null;
    }

    /**
     * The reading the button is on; on the unit's page, its latest time out.
     */
    private static function trip(Model $record): ?AssetMovement
    {
        return match (true) {
            $record instanceof EquipmentMovement => $record->trip,
            $record instanceof AssetMovement => $record,
            $record instanceof Equipment => app(TripOutService::class)->tripFor($record),
            default => null,
        };
    }

    private static function isCurrent(Model $record): bool
    {
        $unit = self::unit($record);

        return $unit !== null && app(TripOutService::class)->isCurrent($unit, self::trip($record));
    }

    /**
     * @throws DomainException when it was checked in the meantime
     */
    private static function unitOrFail(Model $record): Equipment
    {
        return self::unit($record) ?? throw new DomainException('This time out is no longer waiting for verification.');
    }

    /**
     * On the unit's page the unit must be in Trip Out. A waiting time out can be checked even after the unit moved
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

    private static function description(Model $record): string
    {
        if (self::unit($record) === null) {
            return '';
        }

        $trip = self::trip($record);
        $yard = $trip?->yardOut?->name ?? 'the yard';
        $text = $trip?->time_out === null
            ? 'Timed out of the yard.'
            : "Timed out of {$yard} on {$trip->time_out->format('M d, Y h:i A')}.";

        return self::isCurrent($record) ? $text : "{$text} This only completes the record: the unit's status will not change.";
    }

    private static function user(): AppUser
    {
        /** @var AppUser */
        return Auth::user();
    }
}
