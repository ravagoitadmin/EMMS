<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\TechnicianWorkOrders\TechnicianWorkOrderResource;
use App\Filament\Support\WorkOrderFields;
use App\Models\TechnicianWorkOrder;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * Technician: the assigned work orders that are not finished yet - the ones the manager sent back first, then the ones
 * in progress, then the ones waiting for the manager's approval; in each group the oldest last log entry comes first. Each
 * row says what was last logged and when. Tap one to open it.
 */
class MyPendingWorkOrdersWidget extends BaseWidget
{
    protected static ?int $sort = -3;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Auth::user()?->hasRole('technician') ?? false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(new HtmlString('<a href="'.e(TechnicianWorkOrderResource::getUrl()).'" class="hover:underline transition">My Pending Work Orders</a>'))
            // The same query as the technician's work order list, so every row here can be opened.
            ->query(fn () => TechnicianWorkOrderResource::getEloquentQuery()
                ->with('latestLog')
                ->whereIn('wo_status_id', ['inprog', 'rca', 'pca'])
                ->whereHas('workers', fn ($workers) => $workers->where('user_id', Auth::id()))
                ->orderByRaw("case when wo_status_id = 'pca' then 2 when wo_status_id = 'rca' or wo_completion_requested_dt is not null then 0 else 1 end")
                ->orderByLastLogged()
                ->orderBy('wo_id'))
            ->columns([
                TextColumn::make('wo_no')
                    ->label('Work Order')
                    ->description(fn (TechnicianWorkOrder $record): ?string => str($record->wo_desc ?: $record->wo_req_desc)->limit(60)->toString() ?: null),
                TextColumn::make('equipment.eqm_name')
                    ->label('Equipment')
                    ->placeholder('—'),
                TextColumn::make('priority.prio_name')
                    ->label('Priority')
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('status.status_title')
                    ->label('Status')
                    ->badge()
                    ->color(fn (TechnicianWorkOrder $record): string => $record->status?->status_color ?? 'gray')
                    ->description(fn (TechnicianWorkOrder $record): string => collect([$record->lastLoggedAction(), $record->lastLoggedAt()?->diffForHumans()])->filter()->implode(' · ')),
            ])
            ->emptyStateHeading('No pending work orders')
            ->emptyStateDescription('Work orders assigned to you appear here until the manager approves the completed work.')
            ->emptyStateIcon('heroicon-o-check-circle')
            ->recordUrl(fn (TechnicianWorkOrder $record): string => TechnicianWorkOrderResource::getUrl('view', ['record' => $record]))
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->poll(WorkOrderFields::REFRESH_EVERY);
    }
}
