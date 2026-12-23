<?php

namespace App\Filament\Resources\ArrivalReports\Schemas;

use App\Filament\Resources\ArrivalReports\Support\DepartmentAnswer;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Models\ArrivalReport;
use App\Models\ArrivalReportResponse;
use App\Services\ArrivalReports\ArrivalReportService;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

class ArrivalReportInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Equipment arrival report')
                ->icon('heroicon-o-clipboard-document-check')
                ->inlineLabel()
                ->columns(1)
                ->schema([
                    TextEntry::make('report_date')->label('Date')->date('M d, Y'),
                    TextEntry::make('asset.eqm_name')
                        ->label('Unit')
                        ->state(fn (ArrivalReport $record): string => trim(($record->asset?->eqm_prc_code ? $record->asset->eqm_prc_code.' — ' : '').($record->asset?->eqm_name ?? '')))
                        // Opens the unit's page, for whoever may see it.
                        ->url(fn (ArrivalReport $record): ?string => $record->asset !== null && (Auth::user()?->can('view', $record->asset) ?? false)
                            ? EquipmentResource::getUrl('view', ['record' => $record->asset_id])
                            : null)
                        ->color(fn (TextEntry $component): ?string => $component->getUrl() === null ? null : 'primary')
                        ->icon(fn (TextEntry $component): ?string => $component->getUrl() === null ? null : 'heroicon-o-arrow-top-right-on-square')
                        ->iconPosition(IconPosition::After),
                    TextEntry::make('needs_work_order')
                        ->label('Work order')
                        ->badge()
                        ->formatStateUsing(fn (bool $state): string => $state ? 'Needs a work order' : 'No need to create work order (info only)')
                        ->color(fn (bool $state): string => $state ? 'warning' : 'gray'),
                    TextEntry::make('lessee_name')->label('Lessee')->placeholder('—'),
                    TextEntry::make('operator_name')->label('Operator / Driver')->placeholder('—'),
                    TextEntry::make('pulled_out_at')->label('Date pulled out')->date('M d, Y')->placeholder('—'),
                    TextEntry::make('arrived_at')->label('Date arrived at yard')->date('M d, Y')->placeholder('—'),
                    TextEntry::make('yard_name')->label('Yard')->placeholder('—'),
                    TextEntry::make('reported_by_name')->label('Reported by')->placeholder('—'),
                    TextEntry::make('created_by_name')->label('Entered by')->placeholder('—'),
                    TextEntry::make('problem_during_operation')->label('1) Problem during operation')->placeholder('—'),
                    TextEntry::make('problem_during_travel')->label('2) Problem during travel')->placeholder('—'),
                    TextEntry::make('damages')->label('3) Damages')->placeholder('—'),
                ]),
            // A department sees only its own answer, so the heading says so.
            Section::make(fn (): string => app(ArrivalReportService::class)->visibleDepartmentId(Auth::user()) === null
                ? 'Answers by department'
                : "Your department's answer")
                ->icon('heroicon-o-users')
                ->inlineLabel()
                ->schema(function (ArrivalReport $record): array {
                    $departmentId = app(ArrivalReportService::class)->visibleDepartmentId(Auth::user());

                    return $record->responses
                        ->when($departmentId, fn (Collection $all) => $all->where('department_id', $departmentId))
                        ->map(fn (ArrivalReportResponse $response): Group => self::answer($record, $response))
                        ->values()
                        ->all();
                }),
        ])
            // Two cards side by side on wide screens, one under the other on phones.
            ->columns(['default' => 1, 'lg' => 2]);
    }

    /**
     * One department's answer, as plain rows of the card.
     */
    private static function answer(ArrivalReport $report, ArrivalReportResponse $response): Group
    {
        $name = "response_{$response->getKey()}";

        return Group::make([
            TextEntry::make("{$name}_department")
                ->label('Department')
                ->state($response->department?->dep_name)
                ->weight(FontWeight::Bold),
            TextEntry::make("{$name}_answer")
                ->label('Answer')
                ->state(fn (): string => DepartmentAnswer::html($report, $response))
                ->html(),
            TextEntry::make("{$name}_reason")
                ->label('Reason')
                ->state($response->reason)
                ->placeholder('—')
                ->visible($response->status === ArrivalReportResponse::NOT_NEEDED),
            TextEntry::make("{$name}_answered_by")
                ->label('Answered by')
                ->state($response->responded_at === null ? null : "{$response->responded_by_name} · {$response->responded_at->format('M d, Y h:i A')}")
                ->placeholder('—')
                ->visible($response->status !== ArrivalReportResponse::FOR_INFO),
        ]);
    }
}
