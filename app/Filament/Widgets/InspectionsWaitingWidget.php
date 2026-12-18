<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Filament\Resources\MaintenanceInspections\Schemas\MaintenanceInspectionInfolist;
use App\Models\MaintenanceInspection;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Support\Facades\Auth;

/**
 * The first thing a technician, verifier or manager sees: the inspections that are waiting for them, the
 * latest logged first. Tap one to open it.
 */
class InspectionsWaitingWidget extends BaseWidget
{
    protected static ?int $sort = -2;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Inspections waiting for you';

    public static function canView(): bool
    {
        $user = Auth::user();

        return $user !== null && collect(['Answer', 'Verify', 'Approve'])->contains(fn (string $ability): bool => MaintenanceInspection::allows($user, $ability));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => MaintenanceInspection::query()->waitingFor(Auth::user())->with('latestLog')->orderByLastLogged()->latest('id'))
            ->columns([
                Stack::make([
                    Split::make([
                        TextColumn::make('inspection_no')
                            ->weight(FontWeight::Bold),
                        TextColumn::make('status')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): ?string => MaintenanceInspection::statusLabel($state))
                            ->color(fn (?string $state): string => MaintenanceInspectionInfolist::statusColor($state))
                            ->grow(false),
                    ]),
                    TextColumn::make('equipment_name')
                        ->description(fn (MaintenanceInspection $record): ?string => $record->checklist_name),
                    TextColumn::make('last_logged')
                        ->state(fn (MaintenanceInspection $record): string => collect([$record->lastLoggedAction(), $record->lastLoggedAt()?->diffForHumans()])->filter()->implode(' · '))
                        ->color('gray'),
                ])->space(1),
            ])
            ->recordUrl(fn (MaintenanceInspection $record): string => MaintenanceInspectionResource::getUrl(auth()->user()->can('answer', $record) ? 'answer' : 'view', ['record' => $record]))
            ->emptyStateHeading('Nothing is waiting for you')
            ->emptyStateDescription('New inspections for you show up here.')
            ->emptyStateIcon('heroicon-o-check-circle')
            ->paginated([5, 10])
            ->defaultPaginationPageOption(5);
    }
}
