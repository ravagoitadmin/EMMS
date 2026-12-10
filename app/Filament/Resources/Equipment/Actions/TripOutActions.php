<?php

namespace App\Filament\Resources\Equipment\Actions;

use App\Enums\LifecycleStatus;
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
 * "Verify trip out" and "Reject trip out" on a unit in Trip Out (an equipment unit that timed out of the yard).
 *
 * Verifying asks why it left: a deployment (where to, the lessee and remarks; it becomes Deployed) or a yard transfer
 * for parking (which yard and remarks; it becomes Available there). Rejecting (a wrong time out) puts it back to the
 * status it had before.
 *
 * Shown on the unit's page, and on the time out (Equipment Movements) and the trip (Equipment Trips) that put it in
 * Trip Out; there they act on that unit.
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
            ->modalDescription(fn (Model $record): string => self::description(self::unit($record)))
            ->modalIcon(Heroicon::OutlinedCheckBadge)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Verify')
            ->schema([
                Radio::make('purpose')
                    ->label('Why did it leave?')
                    ->options(TripOutService::purposes())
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
                Textarea::make('remarks')
                    ->label('Remarks')
                    ->required()
                    ->rows(3)
                    ->maxLength(2000)
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => filled($get('purpose'))),
            ])
            ->action(function (array $data, Model $record, Action $action, Component $livewire): void {
                $deployment = ($data['purpose'] ?? null) === TripOutService::DEPLOYMENT;

                try {
                    app(TripOutService::class)->verify(self::unitOrFail($record), [
                        'purpose' => $data['purpose'] ?? null,
                        'location_id' => $deployment ? ($data['deploy_to_id'] ?? null) : ($data['transfer_to_id'] ?? null),
                        'lessee_id' => $deployment ? ($data['lessee_id'] ?? null) : null,
                        'remarks' => (string) ($data['remarks'] ?? ''),
                    ], self::user());
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Trip out verified')
                    ->body($deployment ? 'The unit is now Deployed.' : 'The unit is now Available at the other yard.')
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
            ->modalDescription(fn (Model $record): string => self::description(self::unit($record)).' Rejecting puts it back to the status it had before. To also remove the wrong trip, disregard it in Equipment Trips.')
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
                    app(TripOutService::class)->reject(self::unitOrFail($record), (string) $data['reason'], self::user());
                } catch (DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()->title('Trip out rejected')->body('The unit is back to its status before this time out.')->success()->send();

                self::reload($livewire);
            });
    }

    /**
     * The unit the button acts on: the unit itself on its page; on a time out or a trip, its unit, but only when that
     * is the time out that put the unit in Trip Out (its latest one).
     */
    private static function unit(Model $record): ?Equipment
    {
        if ($record instanceof Equipment) {
            return $record;
        }

        [$asset, $tripId] = match (true) {
            $record instanceof EquipmentMovement => [$record->direction === EquipmentMovement::OUT ? $record->asset : null, $record->asset_movement_id],
            $record instanceof AssetMovement => [$record->asset, $record->getKey()],
            default => [null, null],
        };

        // Only a unit in Trip Out needs the trip looked up, so a list of movements stays cheap.
        if ($asset === null || $asset->lifecycle() !== LifecycleStatus::TripOut || (int) app(TripOutService::class)->tripFor($asset)?->getKey() !== (int) $tripId) {
            return null;
        }

        return $asset;
    }

    /**
     * @throws DomainException when the unit is no longer waiting (for example it came back since)
     */
    private static function unitOrFail(Model $record): Equipment
    {
        return self::unit($record) ?? throw new DomainException('This unit is no longer waiting for trip out verification.');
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

    private static function description(?Equipment $record): string
    {
        $trip = $record === null ? null : app(TripOutService::class)->tripFor($record);

        if ($trip?->time_out === null) {
            return 'Timed out of the yard.';
        }

        $yard = $trip->yardOut?->name ?? 'the yard';

        return "Timed out of {$yard} on {$trip->time_out->format('M d, Y h:i A')}.";
    }

    private static function user(): AppUser
    {
        /** @var AppUser */
        return Auth::user();
    }
}
