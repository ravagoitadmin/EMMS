<?php

namespace App\Filament\Resources\ArrivalReports\Tables;

use App\Filament\Resources\ArrivalReports\ArrivalReportResource;
use App\Filament\Resources\ArrivalReports\Support\DepartmentAnswer;
use App\Models\ArrivalReport;
use App\Models\Department;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ArrivalReportsTable
{
    public static function configure(Table $table): Table
    {
        $columns = [
            TextColumn::make('asset.eqm_prc_code')
                ->label('Unit')
                ->description(fn (ArrivalReport $record): ?string => $record->asset?->eqm_name)
                ->searchable(['eqm_prc_code', 'eqm_name']),
            TextColumn::make('arrived_at')
                ->label('Date Arrived')
                ->dateTime('M d, Y h:i A')
                ->placeholder('—')
                ->sortable(),
            TextColumn::make('lessee_name')->label('Lessee')->placeholder('—')->searchable(),
            TextColumn::make('yard_name')->label('Yard')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
        ];

        foreach (Department::query()->where('is_maintenance', true)->orderBy('dep_id')->get() as $department) {
            $columns[] = TextColumn::make('department_'.$department->getKey())
                ->label($department->dep_name)
                ->state(fn (ArrivalReport $record): string => DepartmentAnswer::html($record, DepartmentAnswer::response($record, (int) $department->getKey())))
                ->html();
        }

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['asset', 'responses', 'workOrders']))
            ->defaultSort('arrived_at', 'desc')
            ->columns($columns)
            ->recordUrl(fn (ArrivalReport $record): string => ArrivalReportResource::getUrl('view', ['record' => $record]))
            ->recordActions([ViewAction::make()]);
    }
}
