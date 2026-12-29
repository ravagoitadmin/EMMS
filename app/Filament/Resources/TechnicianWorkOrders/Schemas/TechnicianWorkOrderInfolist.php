<?php

namespace App\Filament\Resources\TechnicianWorkOrders\Schemas;

use App\Filament\Resources\Departments\DepartmentResource;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Filament\Resources\MaintenanceTasks\MaintenanceTaskResource;
use App\Filament\Support\WorkOrderFields;
use App\Models\WorkOrder;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Illuminate\Support\Facades\Storage;

class TechnicianWorkOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                WorkOrderFields::sentBackCallout()->columnSpanFull(),
                Section::make(WorkOrderFields::forReader('Work Order Details', 'Detalye ng Work Order'))
                    ->columnSpan(2)
                    ->inlineLabel()
                    ->schema([
                        TextEntry::make('wo_no')
                            ->label(WorkOrderFields::forReader('Work Order No.', 'Work Order No.'))
                            ->weight('bold'),
                        TextEntry::make('equipment.eqm_name')
                            ->label(WorkOrderFields::forReader('Equipment', 'Equipment'))
                            ->inlineLabel()
                            ->url(fn ($record) => EquipmentResource::getUrl('view', ['record' => $record->wo_eqm_id]))
                            ->openUrlInNewTab()
                            ->icon('heroicon-o-arrow-top-right-on-square')
                            ->iconPosition(IconPosition::After),
                        TextEntry::make('status.status_title')
                            ->badge()
                            ->formatStateUsing(fn (string $state, WorkOrder $record): string => WorkOrderFields::statusLabel($record, $state))
                            ->color(fn (WorkOrder $record): string => $record->status?->status_color)
                            ->label('Status'),
                        TextEntry::make('priority.prio_name')
                            ->label(WorkOrderFields::forReader('Priority', 'Priority'))
                            ->badge(),
                        ...WorkOrderFields::typeEntries(),
                        TextEntry::make('wo_title')
                            ->label(WorkOrderFields::forReader('Title', 'Tungkol saan'))
                            ->inlineLabel(),
                        TextEntry::make('wo_desc')
                            ->label(WorkOrderFields::forReader('Description', 'Detalye')),
                        TextEntry::make('department.dep_name')
                            ->label('Department')
                            ->visible(fn () => auth()->user()->hasRole('super_admin'))
                            ->url(fn ($record) => DepartmentResource::getUrl('view', ['record' => $record->wo_dep_id]))
                            ->icon('heroicon-o-arrow-top-right-on-square')
                            ->iconPosition(IconPosition::After),
                        TextEntry::make('wo_mt_id')
                            ->label(WorkOrderFields::forReader('Maintenance Task', 'Gawain sa Maintenance'))
                            ->inlineLabel()
                            ->url(
                                fn ($record) => $record->wo_mt_id
                                    ? MaintenanceTaskResource::getUrl('view', ['record' => $record->wo_mt_id])
                                    : null
                            )
                            ->placeholder('-')
                            ->icon('heroicon-o-arrow-top-right-on-square')
                            ->iconPosition(IconPosition::After),
                        TextEntry::make('workers')
                            ->label(WorkOrderFields::forReader('Assigned Technicians', 'Mga Naka-assign na Technician'))
                            ->listWithLineBreaks()
                            ->badge()
                            ->icon('heroicon-o-user-circle')
                            ->state(fn ($record) => $record->workers->map(fn ($w) => "{$w->user_fname} {$w->user_lname}")->toArray()),
                        TextEntry::make('createdBy.full_name')
                            ->label(WorkOrderFields::forReader('Submitted By', 'Nag-request'))
                            ->numeric(),
                        WorkOrderFields::requestedAtEntry(),
                        TextEntry::make('wo_created_dt')
                            ->label(WorkOrderFields::forReader('Date Submitted', 'Petsa na ipinasa'))
                            ->dateTime('M d, Y | h:i A'),
                        TextEntry::make('wo_closed_dt')
                            ->label(WorkOrderFields::forReader('Date Closed', 'Petsa na isinara'))
                            ->dateTime('M d, Y | h:i A')
                            ->placeholder('-'),
                        // ImageEntry::make('wo_attachments')
                        //     ->label('Attachments')
                        //     ->placeholder('-')
                        //     ->columnSpanFull()
                    ]),

                Section::make(WorkOrderFields::forReader('Attachments', 'Mga File'))
                    ->columnSpan(1)
                    ->schema([
                        TextEntry::make('wo_attachments')
                            ->label(WorkOrderFields::forReader('Files', 'Mga File'))
                            ->placeholder('-')
                            ->columnSpanFull()
                            ->html()
                            ->state(function ($record) {
                                if (empty($record->wo_attachments)) {
                                    return null;
                                }

                                $view = WorkOrderFields::forReader('View', 'Tingnan');
                                $download = WorkOrderFields::forReader('Download', 'I-download');

                                return collect($record->wo_attachments)
                                    ->map(function ($file) use ($view, $download) {
                                        $url = Storage::disk('local')->temporaryUrl($file, now()->addMinutes(30));

                                        return "
                                            <div class='flex items-center justify-between gap-3 px-2 py-1 rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800 mb-2'>
                                                <span class='text-xs text-gray-700 dark:text-gray-300 truncate'>".e(basename($file))."</span>
                                                <div class='flex gap-1'>
                                                    <a href='{$url}' target='_blank' title='Preview'
                                                        class='text-xs p-1.5 rounded hover:bg-gray-200 dark:hover:bg-gray-700 text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 transition'>
                                                        {$view}
                                                    </a>
                                                    <a href='{$url}' download='".e(basename($file))."' title='Download'
                                                        class='text-xs p-1.5 rounded hover:bg-gray-200 dark:hover:bg-gray-700 text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 transition'>
                                                        {$download}
                                                    </a>
                                                </div>
                                            </div>
                                        ";
                                    })
                                    ->implode('');
                            }),
                    ]),

                WorkOrderFields::completionSection(),
            ])
            ->columns(3);
    }
}
