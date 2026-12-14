<?php

namespace App\Filament\Resources\ArrivalReports\Schemas;

use App\Filament\Resources\ArrivalReports\Support\DepartmentAnswer;
use App\Models\ArrivalReport;
use App\Models\ArrivalReportResponse;
use App\Services\ArrivalReports\ArrivalReportService;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

class ArrivalReportInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Equipment arrival report')
                ->schema([
                    Grid::make(3)->schema([
                        TextEntry::make('report_date')->label('Date')->date('M d, Y'),
                        TextEntry::make('asset.eqm_name')
                            ->label('Unit')
                            ->state(fn (ArrivalReport $record): string => trim(($record->asset?->eqm_prc_code ? $record->asset->eqm_prc_code.' — ' : '').($record->asset?->eqm_name ?? ''))),
                        TextEntry::make('lessee_name')->label('Lessee')->placeholder('—'),
                        TextEntry::make('operator_name')->label('Operator / Driver')->placeholder('—'),
                        TextEntry::make('pulled_out_at')->label('Date pulled out')->dateTime('M d, Y h:i A')->placeholder('—'),
                        TextEntry::make('arrived_at')->label('Date arrived at yard')->dateTime('M d, Y h:i A')->placeholder('—'),
                        TextEntry::make('yard_name')->label('Yard')->placeholder('—'),
                        TextEntry::make('reported_by_name')->label('Reported by')->placeholder('—'),
                        TextEntry::make('created_by_name')->label('Entered by')->placeholder('—'),
                    ]),
                    TextEntry::make('problem_during_operation')->label('1) Problem during operation')->placeholder('—')->columnSpanFull(),
                    TextEntry::make('problem_during_travel')->label('2) Problem during travel')->placeholder('—')->columnSpanFull(),
                    TextEntry::make('damages')->label('3) Damages')->placeholder('—')->columnSpanFull(),
                ]),
            Section::make('Answers by department')
                ->schema([
                    RepeatableEntry::make('responses')
                        ->hiddenLabel()
                        ->state(function (ArrivalReport $record): Collection {
                            $departmentId = app(ArrivalReportService::class)->visibleDepartmentId(Auth::user());

                            return $record->responses
                                ->when($departmentId, fn (Collection $all) => $all->where('department_id', $departmentId))
                                ->values();
                        })
                        ->schema([
                            TextEntry::make('department.dep_name')->label('Department'),
                            TextEntry::make('answer')
                                ->label('Answer')
                                ->state(fn (ArrivalReportResponse $record): string => DepartmentAnswer::html($record->report, $record))
                                ->html(),
                            TextEntry::make('reason')->label('Reason')->placeholder('—')->visible(fn (ArrivalReportResponse $record): bool => $record->status === ArrivalReportResponse::NOT_NEEDED),
                            TextEntry::make('responded_by_name')
                                ->label('Answered by')
                                ->state(fn (ArrivalReportResponse $record): ?string => $record->responded_at === null ? null : "{$record->responded_by_name} · {$record->responded_at->format('M d, Y h:i A')}")
                                ->placeholder('—'),
                        ])
                        ->columns(4),
                ]),
        ]);
    }
}
