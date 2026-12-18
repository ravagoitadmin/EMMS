<?php

namespace App\Filament\Resources\ArrivalReports\RelationManagers;

use App\Services\ArrivalReports\ArrivalReportService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * The report's history. Read-only: entries are only ever added by the system.
 */
class LogsRelationManager extends RelationManager
{
    protected static string $relationship = 'logs';

    protected static ?string $title = 'History';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('message')
            // A department sees the report's own history and its own answers, not the other departments'.
            ->modifyQueryUsing(function (Builder $query): Builder {
                $departmentId = app(ArrivalReportService::class)->visibleDepartmentId(Auth::user());

                return $query->when($departmentId, fn (Builder $logs) => $logs->where(fn (Builder $own) => $own
                    ->whereNull('department_id')
                    ->orWhere('department_id', $departmentId)));
            })
            ->defaultSort('logged_at', 'desc')
            ->paginated([10, 25, 50])
            ->columns([
                TextColumn::make('logged_at')->label('Date & Time')->dateTime('M d, Y h:i A')->sortable(),
                TextColumn::make('department.dep_name')->label('Department')->placeholder('—'),
                TextColumn::make('message')->label('What happened')->wrap(),
                TextColumn::make('user_name')->label('By')->placeholder('System'),
            ]);
    }
}
