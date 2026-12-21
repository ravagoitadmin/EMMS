<?php

namespace App\Filament\Support;

use App\Models\Department;
use App\Models\WorkOrder;
use App\Models\WorkOrderLogUpdate;
use App\Support\Media\UpdateAttachments;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use finfo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Fields shared by every screen that creates or lists work orders.
 */
class WorkOrderFields
{
    /** How often work order pages and lists reload themselves, so technicians and managers see each other's changes. */
    public const REFRESH_EVERY = '20s';

    /**
     * When the work was actually requested. Empty by default, which means the moment it is submitted; a work order
     * entered later (at night, on a weekend or holiday nobody could reach EMS) can be set to any earlier date and
     * time, never a future one. The moment it is entered is still kept separately. Inspections ask it the same way.
     */
    public static function requestedAt(string $name = 'wo_requested_dt'): DateTimePicker
    {
        return DateTimePicker::make($name)
            ->label('Date Requested')
            ->helperText('Only when entering it late: when the request was actually made. Leave empty to use the time you submit.')
            ->maxDate(fn (): string => now()->endOfMinute()->format('Y-m-d H:i:s'))
            ->seconds(false)
            // The browser's own picker: the time is typed in directly.
            ->native()
            ->visibleOn('create');
    }

    /** The note of a work order update; limited in length. */
    public static function updateNote(): Textarea
    {
        return Textarea::make('wolu_update_note')
            ->label('Progress Update')
            ->required()
            ->maxLength(WorkOrderLogUpdate::MAX_NOTE_LENGTH)
            ->rows(4);
    }

    /**
     * Photos of a work order update. Checked on the server, not only in the browser: at most
     * UpdateAttachments::MAX_FILES photos of UpdateAttachments::MAX_FILE_KB each, and only photos (JPG, PNG, WebP or
     * GIF), judged on their content. Photos are resized before they are stored. Only newly uploaded files are
     * accepted, never a path typed into the request, since the photos are emailed to the people on the work order.
     */
    public static function updateAttachments(string $name = 'wolu_attachments'): FileUpload
    {
        return FileUpload::make($name)
            ->label('Photos')
            ->helperText('Up to '.UpdateAttachments::description().' (JPG, PNG, WebP or GIF). Large photos are resized automatically.')
            ->multiple()
            ->nullable()
            ->image()
            ->maxFiles(UpdateAttachments::MAX_FILES)
            ->maxSize(UpdateAttachments::MAX_FILE_KB)
            ->acceptedFileTypes(UpdateAttachments::mimeTypes())
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                if (! $value instanceof TemporaryUploadedFile) {
                    return;
                }

                // What the file really is, from its content; the upload's own type and name can be made up.
                $realPath = $value->getRealPath();
                $mimeType = is_string($realPath) && is_file($realPath)
                    ? (string) (new finfo(FILEINFO_MIME_TYPE))->file($realPath)
                    : (string) $value->getMimeType();

                if (! UpdateAttachments::isAccepted($value->getClientOriginalName(), $mimeType)) {
                    $fail('Only photos are accepted (JPG, PNG, WebP or GIF).');
                }
            })
            ->preventFilePathTampering()
            ->imageEditor();
    }

    /** The requested date in a list; a work order entered late also says when it was entered. */
    public static function requestedAtColumn(string $label = 'Date Requested'): TextColumn
    {
        return TextColumn::make('wo_requested_dt')
            ->label($label)
            ->dateTime('M d, Y h:i A')
            ->sortable()
            ->description(fn (WorkOrder $record): ?string => $record->wasEnteredLate()
                ? 'Entered '.$record->wo_created_dt->format('M d, Y h:i A')
                : null);
    }

    /** The requested date on a work order's page; a work order entered late also says when it was entered. */
    public static function requestedAtEntry(): TextEntry
    {
        return TextEntry::make('wo_requested_dt')
            ->label('Date Requested')
            ->dateTime('M d, Y | h:i A')
            ->helperText(fn (WorkOrder $record): ?string => $record->wasEnteredLate()
                ? 'Entered late, on '.$record->wo_created_dt->format('M d, Y | h:i A')
                : null);
    }

    /**
     * The work types a department may choose (all of them when the department is unknown or not listed in config).
     *
     * @return array<string, string>
     */
    public static function workTypeOptions(?int $departmentId): array
    {
        return static::limitedToDepartment(config('work_orders.work_types'), $departmentId, 'work_types');
    }

    /**
     * The type of work a new work order starts with: Mechanical for the mechanical department, Electrical for the
     * electrical one, nothing for departments with several types (the manager picks).
     */
    public static function defaultWorkType(?int $departmentId): ?string
    {
        $code = $departmentId === null ? null : Department::query()->whereKey($departmentId)->value('dep_code');

        return $code === null ? null : config("work_orders.departments.{$code}.default_work_type");
    }

    /**
     * The failure codes a department may choose, as "CODE - Description". Codes already saved on the work order stay
     * selectable so a returned work order can be fixed without the form refusing its own earlier answer.
     *
     * @param  list<string>  $alreadyChosen
     * @return array<string, string>
     */
    public static function failureCodeOptions(?int $departmentId, array $alreadyChosen = []): array
    {
        $all = config('work_orders.failure_codes');
        $allowed = static::limitedToDepartment($all, $departmentId, 'failure_codes');

        foreach ($alreadyChosen as $code) {
            if (isset($all[$code])) {
                $allowed[$code] = $all[$code];
            }
        }

        return collect($all)
            ->only(array_keys($allowed))
            ->map(fn (string $description, string $code): string => "{$code} - {$description}")
            ->all();
    }

    /**
     * @param  array<string, string>  $all
     * @return array<string, string>
     */
    private static function limitedToDepartment(array $all, ?int $departmentId, string $list): array
    {
        $code = $departmentId === null ? null : Department::query()->whereKey($departmentId)->value('dep_code');
        $allowed = $code === null ? null : config("work_orders.departments.{$code}.{$list}");

        return $allowed === null ? $all : array_intersect_key($all, array_flip($allowed));
    }

    /**
     * Work type and critical type, chosen by the manager when the work order is made. The work types are limited to
     * what the work order's department does.
     *
     * @param  Closure(): ?int  $departmentId  which department the work order belongs to (evaluated by Filament)
     */
    public static function typeFields(Closure $departmentId): array
    {
        return [
            Select::make('wo_work_type')
                ->label('Type of Work')
                ->options(fn (Select $component): array => static::workTypeOptions($component->evaluate($departmentId)))
                ->default(fn (Select $component): ?string => static::defaultWorkType($component->evaluate($departmentId)))
                ->native(false)
                ->placeholder('Not set'),
            Select::make('wo_critical_type')
                ->label('How Critical Is the Machine?')
                ->options(config('work_orders.critical_types'))
                ->native(false)
                ->placeholder('Not critical / not set'),
        ];
    }

    /** The type of work and how critical the machine is, on a work order's page. */
    public static function typeEntries(): array
    {
        return [
            TextEntry::make('wo_work_type')
                ->label('Type of Work')
                ->formatStateUsing(fn (?string $state): ?string => $state === null ? null : ($state.' - '.(config("work_orders.work_types.{$state}") ?? '')))
                ->placeholder('-'),
            TextEntry::make('wo_critical_type')
                ->label('Critical Type')
                ->badge()
                ->color('danger')
                ->placeholder('-'),
        ];
    }

    /**
     * What the assigned technician fills in when sending the finished work in for the manager's approval: the rest of
     * the paper form. The failure codes are limited to the work order's department.
     *
     * @param  list<string>  $alreadyChosenFailureCodes
     * @return list<Component>
     */
    public static function completionFields(?int $departmentId = null, array $alreadyChosenFailureCodes = []): array
    {
        $now = static fn (): string => now()->endOfMinute()->format('Y-m-d H:i:s');

        return [
            Textarea::make('wo_problem_found')
                ->label('What Did You Find Wrong?')
                ->helperText('Which part of the equipment? Please give details.')
                ->required()
                ->rows(3)
                ->autosize(),
            Textarea::make('wo_root_cause')
                ->label('What Caused the Damage?')
                ->required()
                ->rows(3)
                ->autosize(),
            Textarea::make('wo_corrective_action')
                ->label('What Did You Do to Fix It?')
                ->required()
                ->rows(4)
                ->autosize(),
            ToggleButtons::make('wo_parts_replaced')
                ->label('Were Any Parts Replaced?')
                ->boolean(trueLabel: 'Yes', falseLabel: 'No parts replaced')
                ->inline()
                ->required()
                ->live(),
            Textarea::make('wo_parts_details')
                ->label('Part Numbers / Parts Replaced')
                ->helperText('Write the part number or the details of each part.')
                ->required(fn (Get $get): bool => $get('wo_parts_replaced') === true || $get('wo_parts_replaced') === '1' || $get('wo_parts_replaced') === 1)
                ->visible(fn (Get $get): bool => in_array($get('wo_parts_replaced'), [true, 1, '1'], true))
                ->rows(2)
                ->autosize(),
            ToggleButtons::make('wo_defective_parts')
                ->label('Are There Defective Parts?')
                ->boolean(trueLabel: 'Yes', falseLabel: 'None')
                ->inline()
                ->required()
                ->live(),
            TextInput::make('wo_defective_returned_to')
                ->label('Defective Parts Returned To')
                ->required(fn (Get $get): bool => in_array($get('wo_defective_parts'), [true, 1, '1'], true))
                ->visible(fn (Get $get): bool => in_array($get('wo_defective_parts'), [true, 1, '1'], true))
                ->maxLength(255),
            Select::make('wo_failure_codes')
                ->label('Failure Codes')
                ->helperText('Choose up to '.config('work_orders.max_failure_codes').'.')
                ->options(static::failureCodeOptions($departmentId, $alreadyChosenFailureCodes))
                ->multiple()
                ->maxItems((int) config('work_orders.max_failure_codes'))
                ->searchable()
                ->native(false)
                ->required(),
            DateTimePicker::make('wo_work_started_at')
                ->label('Work Started')
                ->required()
                ->seconds(false)
                ->native()
                ->maxDate($now)
                ->live(onBlur: true),
            DateTimePicker::make('wo_work_ended_at')
                ->label('Work Finished')
                ->required()
                ->seconds(false)
                ->native()
                ->maxDate($now)
                ->afterOrEqual('wo_work_started_at'),
            Textarea::make('wo_completion_remarks')
                ->label('Remarks / Testing')
                ->helperText('How did you test it after the repair? Anything the manager should know?')
                ->rows(3)
                ->autosize(),
            static::updateAttachments('wo_completion_attachments')
                ->label('Photos of the Finished Work'),
        ];
    }

    /**
     * The form's starting values: what the technician already wrote (when the manager sent the work back).
     *
     * @return array<string, mixed>
     */
    public static function completionValues(WorkOrder $workOrder): array
    {
        return [
            'wo_problem_found' => $workOrder->wo_problem_found,
            'wo_root_cause' => $workOrder->wo_root_cause,
            'wo_corrective_action' => $workOrder->wo_corrective_action,
            'wo_parts_replaced' => $workOrder->wo_parts_replaced,
            'wo_parts_details' => $workOrder->wo_parts_details,
            'wo_defective_parts' => $workOrder->wo_defective_parts,
            'wo_defective_returned_to' => $workOrder->wo_defective_returned_to,
            'wo_failure_codes' => $workOrder->wo_failure_codes ?? [],
            'wo_work_started_at' => $workOrder->wo_work_started_at,
            'wo_work_ended_at' => $workOrder->wo_work_ended_at,
            'wo_completion_remarks' => $workOrder->wo_completion_remarks,
            'wo_completion_attachments' => $workOrder->wo_completion_attachments ?? [],
        ];
    }

    /**
     * The completion form's answers as work order columns. Details that do not apply (parts or defective parts
     * answered "none") are cleared, so an old answer never lingers.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function completionAttributes(array $data): array
    {
        $partsReplaced = (bool) ($data['wo_parts_replaced'] ?? false);
        $defectiveParts = (bool) ($data['wo_defective_parts'] ?? false);

        return [
            'wo_problem_found' => $data['wo_problem_found'],
            'wo_root_cause' => $data['wo_root_cause'],
            'wo_corrective_action' => $data['wo_corrective_action'],
            'wo_parts_replaced' => $partsReplaced,
            'wo_parts_details' => $partsReplaced ? ($data['wo_parts_details'] ?? null) : null,
            'wo_defective_parts' => $defectiveParts,
            'wo_defective_returned_to' => $defectiveParts ? ($data['wo_defective_returned_to'] ?? null) : null,
            'wo_failure_codes' => array_values($data['wo_failure_codes'] ?? []),
            'wo_work_started_at' => $data['wo_work_started_at'],
            'wo_work_ended_at' => $data['wo_work_ended_at'],
            'wo_completion_remarks' => filled($data['wo_completion_remarks'] ?? null) ? $data['wo_completion_remarks'] : null,
            'wo_completion_attachments' => array_values($data['wo_completion_attachments'] ?? []),
        ];
    }

    /** A manager reads work waiting for approval as their own pending task. */
    public static function statusLabel(WorkOrder $record, string $title): string
    {
        return $record->wo_status_id === 'pca' && auth()->user()?->hasRole('manager')
            ? 'Pending Completion Approval'
            : $title;
    }

    /** The "sent back" notice for the technicians, with what the manager asked them to fix. */
    public static function sentBackCallout(): Callout
    {
        return Callout::make('Sent back by the manager')
            ->description(fn (WorkOrder $record): ?string => $record->sendBackNote())
            ->danger()
            ->visible(fn (WorkOrder $record): bool => $record->wasSentBack());
    }

    /** What the technician reported when sending the work in; shown on every work order page. */
    public static function completionSection(): Section
    {
        return Section::make('Completion Details')
            ->columnSpan(3)
            ->inlineLabel()
            ->visible(fn (WorkOrder $record): bool => filled($record->wo_root_cause) || filled($record->wo_problem_found))
            ->schema([
                TextEntry::make('wo_completion_requested_by')
                    ->label('Completed Work Submitted By')
                    ->state(fn (WorkOrder $record): ?string => $record->completionRequestedBy?->full_name)
                    ->placeholder('-'),
                TextEntry::make('wo_problem_found')->label('What Was Found Wrong')->placeholder('-'),
                TextEntry::make('wo_root_cause')->label('Cause of the Damage')->placeholder('-'),
                TextEntry::make('wo_corrective_action')->label('Work Done to Fix It')->placeholder('-'),
                TextEntry::make('wo_parts_replaced')
                    ->label('Parts Replaced')
                    ->state(fn (WorkOrder $record): ?string => $record->wo_parts_replaced === null ? null : ($record->wo_parts_replaced ? ($record->wo_parts_details ?: 'Yes') : 'None'))
                    ->placeholder('-'),
                TextEntry::make('wo_defective_parts')
                    ->label('Defective Parts Returned To')
                    ->state(fn (WorkOrder $record): ?string => $record->wo_defective_parts === null ? null : ($record->wo_defective_parts ? ($record->wo_defective_returned_to ?: '-') : 'None'))
                    ->placeholder('-'),
                TextEntry::make('wo_failure_codes')
                    ->label('Failure Codes')
                    ->state(fn (WorkOrder $record): array => collect($record->wo_failure_codes ?? [])
                        ->map(fn (string $code): string => $code.' - '.(config("work_orders.failure_codes.{$code}") ?? ''))
                        ->all())
                    ->listWithLineBreaks()
                    ->placeholder('-'),
                TextEntry::make('wo_work_started_at')
                    ->label('Work Time')
                    ->state(fn (WorkOrder $record): ?string => $record->wo_work_started_at === null || $record->wo_work_ended_at === null
                        ? null
                        : $record->wo_work_started_at->format('M d, Y h:i A').' to '.$record->wo_work_ended_at->format('M d, Y h:i A').' ('.$record->workDurationLabel().')')
                    ->placeholder('-'),
                TextEntry::make('wo_completion_remarks')->label('Remarks / Testing')->placeholder('-'),
                ...static::photoEntries('wo_completion_attachments', 'Photos'),
            ]);
    }

    /**
     * Saved photos: tap one to view it full size in the image viewer (the same one the progress updates list uses),
     * with a download link for each underneath, which the viewer does not offer.
     *
     * @return array<int, ImageEntry|TextEntry>
     */
    public static function photoEntries(string $name, string $label): array
    {
        $disk = config('filament.default_filesystem_disk', config('filesystems.default'));

        return [
            ImageEntry::make($name)
                ->label($label)
                ->disk($disk)
                ->visibility('private')
                ->imageHeight(120)
                ->imageGallery()
                ->visible(fn (Model $record): bool => filled($record->{$name})),
            TextEntry::make("{$name}_downloads")
                ->label('Download')
                ->html()
                ->visible(fn (Model $record): bool => filled($record->{$name}))
                ->state(fn (Model $record): string => collect($record->{$name})
                    ->values()
                    ->map(function (string $file, int $index) use ($disk): string {
                        // The same link for the whole hour, so a refreshing page does not load the file again.
                        $url = e(Storage::disk($disk)->temporaryUrl($file, now()->addMinutes(30)->endOfHour()));
                        $fileName = e(preg_replace('/^[0-9a-f]{12}-/', '', basename($file)));

                        return "<a href='{$url}' download='{$fileName}' style='text-decoration: underline'>Download photo ".($index + 1).'</a>';
                    })
                    ->implode('<br>')),
        ];
    }
}
