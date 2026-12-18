<?php

namespace App\Filament\Resources\MaintenanceInspections\Schemas;

use App\Filament\Resources\Equipment\EquipmentResource;
use App\Models\MaintenanceInspection;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;

class MaintenanceInspectionInfolist
{
    public static function statusColor(?string $status): string
    {
        return match ($status) {
            MaintenanceInspection::STATUS_COMPLETED => 'success',
            MaintenanceInspection::STATUS_CANCELLED => 'gray',
            MaintenanceInspection::STATUS_REJECTED => 'danger',
            MaintenanceInspection::STATUS_PENDING_TECH => 'info',
            default => 'warning',
        };
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Callout::make('Sent back by the verifier')
                    ->description(fn (MaintenanceInspection $record): ?string => $record->verifier_remarks)
                    ->danger()
                    ->visible(fn (MaintenanceInspection $record): bool => $record->status_code === MaintenanceInspection::CODE_PENDING_TECH && $record->verifier_action === 'Rejected'),

                Section::make('Inspection Details')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->inlineLabel()
                    ->schema([
                        TextEntry::make('inspection_no')
                            ->label('Inspection #'),
                        TextEntry::make('status')
                            ->formatStateUsing(fn (?string $state): ?string => MaintenanceInspection::statusLabel($state))
                            ->badge()
                            ->color(fn (string $state): string => self::statusColor($state)),
                        TextEntry::make('department_name')
                            ->label('Department')
                            ->placeholder('—'),
                        TextEntry::make('equipment_name')
                            ->label('Equipment')
                            ->formatStateUsing(fn (MaintenanceInspection $record): string => trim("{$record->equipment_name} ({$record->equipment_prc_code})", ' ()'))
                            ->url(fn (MaintenanceInspection $record): ?string => $record->equipment ? EquipmentResource::getUrl('view', ['record' => $record->equipment]) : null)
                            ->icon(fn (MaintenanceInspection $record): ?string => $record->equipment ? 'heroicon-o-arrow-top-right-on-square' : null)
                            ->iconPosition(IconPosition::After)
                            ->placeholder('—'),
                        TextEntry::make('checklist_name')
                            ->label('Checklist')
                            ->placeholder('—'),
                        TextEntry::make('requested_by')
                            ->label('Requested By')
                            ->placeholder('—'),
                        TextEntry::make('requested_at')
                            ->label('Date Requested')
                            ->dateTime('M d, Y | h:i A')
                            ->placeholder('—'),
                        TextEntry::make('closed_at')
                            ->label('Date Closed')
                            ->dateTime('M d, Y | h:i A')
                            ->placeholder('—'),
                        TextEntry::make('cancel_remarks')
                            ->label('Cancel Reason')
                            ->placeholder('—')
                            ->visible(fn (MaintenanceInspection $record): bool => $record->status === MaintenanceInspection::STATUS_CANCELLED),
                    ]),

                Section::make('Approval & Submission')
                    ->icon('heroicon-o-check-badge')
                    ->inlineLabel()
                    ->schema([
                        TextEntry::make('asset_admin_manager_note')->label('Request Note')->placeholder('—'),
                        ImageEntry::make('request_attachments')->label('Request Photos')->imageHeight(80)->visible(fn (MaintenanceInspection $record): bool => filled($record->request_attachments)),
                        TextEntry::make('manager_action')->label('Manager Decision')->placeholder('—'),
                        TextEntry::make('manager_action_by')->label('Decided By')->placeholder('—'),
                        TextEntry::make('manager_remarks')->label('Manager Remarks')->placeholder('—'),
                        TextEntry::make('technicians')->label('Assigned Technicians')->placeholder('—'),
                        TextEntry::make('tech_action')->label("Technician's Answers")->placeholder('—'),
                        TextEntry::make('tech_action_by')->label('Submitted By')->placeholder('—'),
                        TextEntry::make('submitted_at')->label('Date Submitted')->dateTime('M d, Y | h:i A')->placeholder('—'),
                        TextEntry::make('tech_remarks')->label('Technician Remarks')->placeholder('—'),
                        ImageEntry::make('tech_attachments')->label('Technician Photos')->imageHeight(80)->visible(fn (MaintenanceInspection $record): bool => filled($record->tech_attachments)),
                        TextEntry::make('verifiers')->label('Assigned Verifiers')->placeholder('—'),
                        TextEntry::make('verifier_action')->label("Verifier's Decision")->placeholder('—'),
                        TextEntry::make('verifier_action_by')->label('Verified By')->placeholder('—'),
                        TextEntry::make('verifier_remarks')->label('Verifier Remarks')->placeholder('—'),
                        ImageEntry::make('verifier_attachments')->label('Verifier Photos')->imageHeight(80)->visible(fn (MaintenanceInspection $record): bool => filled($record->verifier_attachments)),
                    ]),
            ]);
    }
}
