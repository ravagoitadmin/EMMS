<?php

namespace App\Filament\Support;

use App\Models\Department;
use App\Models\WorkOrder;
use App\Models\WorkOrderLogUpdate;
use App\Support\Media\UpdateAttachments;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use finfo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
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
     * The day the work was actually requested. Empty by default, which means the day it is submitted; a work order
     * entered later (on a weekend or holiday nobody could reach EMS) can be set to any earlier date, never a future
     * one. The moment it is entered is still kept separately.
     */
    public static function requestedDate(): DatePicker
    {
        return DatePicker::make('wo_requested_dt')
            ->label('Date Requested')
            ->helperText('Only when entering it late: the day the request was actually made. Leave empty to use today.')
            ->maxDate(fn (): string => now()->toDateString())
            // The browser's own picker: the date is typed in directly.
            ->native()
            ->visibleOn('create');
    }

    /** The same for inspections, which keep the time as well. */
    public static function requestedAt(string $name): DateTimePicker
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
    public static function updateAttachments(string $name = 'wolu_attachments', string $onlyPhotosMessage = 'Only photos are accepted (JPG, PNG, WebP or GIF).'): FileUpload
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
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($onlyPhotosMessage): void {
                if (! $value instanceof TemporaryUploadedFile) {
                    return;
                }

                // What the file really is, from its content; the upload's own type and name can be made up.
                $realPath = $value->getRealPath();
                $mimeType = is_string($realPath) && is_file($realPath)
                    ? (string) (new finfo(FILEINFO_MIME_TYPE))->file($realPath)
                    : (string) $value->getMimeType();

                if (! UpdateAttachments::isAccepted($value->getClientOriginalName(), $mimeType)) {
                    $fail($onlyPhotosMessage);
                }
            })
            ->preventFilePathTampering()
            ->imageEditor();
    }

    /** What an empty required field says on the technicians' Tagalog forms. */
    public const TAGALOG_REQUIRED = ['required' => 'Kailangan itong sagutan.'];

    /** The work order statuses as the technicians read them. */
    private const TAGALOG_STATUSES = [
        'pnd' => 'Naghihintay',
        'pndwor' => 'Naghihintay sa Manager',
        'inprog' => 'Ginagawa Pa',
        'pca' => 'Naghihintay ng Approval',
        'rca' => 'Ibinalik para Ayusin',
        'cmp' => 'Tapos Na',
        'cnc' => 'Kinansela',
        'rej' => 'Tinanggihan',
    ];

    /** The answers' names and fixed answers, as stored with a manager's corrections, in the technicians' words. */
    private const TAGALOG_ANSWERS = [
        'What Was Found Wrong' => 'Nakitang sira',
        'Cause of the Damage' => 'Dahilan ng pagkasira',
        'Work Done to Fix It' => 'Ginawa para maayos',
        'Parts Replaced' => 'Pinalitang parts',
        'Defective Parts' => 'Sirang parts',
        'Failure Codes' => 'Uri ng sira',
        'Work Time' => 'Oras ng trabaho',
        'Remarks / Testing' => 'Komento',
        'Yes' => 'Oo',
        'None' => 'Wala',
        'No parts replaced' => 'Walang pinalitan',
    ];

    /** The technicians read their work orders in plain Tagalog; everyone else reads them in English. */
    public static function forReader(string $english, string $tagalog): string
    {
        return auth()->user()?->hasRole('technician') ? $tagalog : $english;
    }

    /** A stored answer (or its name) for whoever is reading; what people typed themselves stays as it is. */
    private static function answerForReader(string $text): string
    {
        return static::forReader($text, self::TAGALOG_ANSWERS[$text] ?? $text);
    }

    /** A form window in Tagalog, for the technicians: its title and its two buttons. */
    public static function tagalogModal(Action $action, string $heading, string $submitLabel = 'Ipadala'): Action
    {
        return $action
            ->modalHeading($heading)
            ->modalSubmitActionLabel($submitLabel)
            ->modalCancelActionLabel('Kanselahin');
    }

    /** The work order update note as the technicians see it, in Tagalog. */
    public static function tagalogUpdateNote(): Textarea
    {
        return static::updateNote()
            ->label('Ano na ang nagawa?')
            ->validationMessages([
                ...self::TAGALOG_REQUIRED,
                'max' => 'Masyadong mahaba. Hanggang '.WorkOrderLogUpdate::MAX_NOTE_LENGTH.' letra lang.',
            ]);
    }

    /** The photo field of the technicians' Tagalog forms; the same limits as updateAttachments(). */
    public static function tagalogAttachments(string $name = 'wolu_attachments'): FileUpload
    {
        $maxPhotoMegabytes = UpdateAttachments::MAX_FILE_KB / 1024;
        $photoLimit = UpdateAttachments::MAX_FILES." photo, {$maxPhotoMegabytes} MB bawat isa";
        $onlyPhotos = 'Photo lang ang puwede (JPG, PNG, WebP o GIF).';

        return static::updateAttachments($name, $onlyPhotos)
            ->label('Mga Photo')
            ->helperText("Hanggang {$photoLimit} (JPG, PNG, WebP o GIF). Kusang pinaliliit ang malalaking photo.")
            ->placeholder('Pindutin para pumili ng photo')
            ->validationMessages([
                // The same rule name covers too many photos and a photo that is too big.
                'max' => "Hanggang {$photoLimit} lang.",
                'image' => $onlyPhotos,
                'mimetypes' => $onlyPhotos,
            ]);
    }

    /** The texts inside a searchable dropdown, in Tagalog. */
    public static function tagalogSelect(Select $select): Select
    {
        return $select
            ->placeholder('Pumili')
            ->searchPrompt('Mag-type para maghanap')
            ->searchingMessage('Naghahanap...')
            ->loadingMessage('Naglo-load...')
            ->noSearchResultsMessage('Walang nahanap.')
            ->noOptionsMessage('Walang mapagpipilian.');
    }

    /** The requested date in a list; a work order entered late also says when it was entered. */
    public static function requestedAtColumn(string $label = 'Date Requested'): TextColumn
    {
        return TextColumn::make('wo_requested_dt')
            ->label($label)
            ->date('M d, Y')
            ->sortable()
            ->description(fn (WorkOrder $record): ?string => $record->wasEnteredLate()
                ? 'Entered '.$record->wo_created_dt->format('M d, Y h:i A')
                : null);
    }

    /** The requested date on a work order's page; a work order entered late also says when it was entered. */
    public static function requestedAtEntry(): TextEntry
    {
        return TextEntry::make('wo_requested_dt')
            ->label(static::forReader('Date Requested', 'Petsa ng Request'))
            ->date('M d, Y')
            ->helperText(fn (WorkOrder $record): ?string => $record->wasEnteredLate()
                ? static::forReader('Entered late, on ', 'Naipasok nang huli, noong ').$record->wo_created_dt->format('M d, Y | h:i A')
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
                ->label(static::forReader('Type of Work', 'Uri ng Trabaho'))
                ->formatStateUsing(fn (?string $state): ?string => $state === null ? null : ($state.' - '.(config("work_orders.work_types.{$state}") ?? '')))
                ->placeholder('-'),
            TextEntry::make('wo_critical_type')
                ->label(static::forReader('Critical Type', 'Gaano Ka-kritikal'))
                ->badge()
                ->color('danger')
                ->placeholder('-'),
        ];
    }

    /**
     * What the assigned technician fills in when sending the finished work in for the manager's approval: the rest of
     * the paper form. In plain Tagalog, for the technicians. The manager gets the same fields in English, without the
     * photos, to correct the answers while approving. The failure codes are limited to the work order's department.
     *
     * @param  list<string>  $alreadyChosenFailureCodes
     * @return list<Component>
     */
    public static function completionFields(?int $departmentId = null, array $alreadyChosenFailureCodes = [], bool $inEnglish = false): array
    {
        $say = static fn (string $tagalog, string $english): string => $inEnglish ? $english : $tagalog;
        $now = static fn (): string => now()->endOfMinute()->format('Y-m-d H:i:s');
        // In English, Laravel's own messages are used.
        $required = $inEnglish ? [] : self::TAGALOG_REQUIRED;
        $notFuture = $say('Hindi puwedeng lampas sa oras ngayon.', 'It cannot be later than now.');
        $maxFailureCodes = (int) config('work_orders.max_failure_codes');
        $tooManyFailureCodes = $say("Hanggang {$maxFailureCodes} lang ang puwedeng piliin.", "You can choose up to {$maxFailureCodes}.");

        $failureCodes = Select::make('wo_failure_codes')
            ->label($say('Failure Codes (uri ng sira)', 'Failure Codes'))
            ->helperText($say("Pumili ng hanggang {$maxFailureCodes}.", "Choose up to {$maxFailureCodes}."))
            ->options(static::failureCodeOptions($departmentId, $alreadyChosenFailureCodes))
            ->multiple()
            ->maxItems($maxFailureCodes)
            ->searchable()
            ->native(false)
            ->required()
            ->maxItemsMessage($tooManyFailureCodes)
            ->validationMessages([...$required, 'max' => $tooManyFailureCodes]);

        return [
            Textarea::make('wo_problem_found')
                ->label($say('Ano ang nakita mong sira?', 'What Was Found Wrong'))
                ->helperText($inEnglish ? null : 'Aling parte ng equipment? Isulat ang detalye.')
                ->required()
                ->validationMessages($required)
                ->rows(3)
                ->autosize(),
            Textarea::make('wo_root_cause')
                ->label($say('Ano ang dahilan ng pagkasira?', 'Cause of the Damage'))
                ->required()
                ->validationMessages($required)
                ->rows(3)
                ->autosize(),
            Textarea::make('wo_corrective_action')
                ->label($say('Ano ang ginawa mo para maayos ito?', 'Work Done to Fix It'))
                ->required()
                ->validationMessages($required)
                ->rows(4)
                ->autosize(),
            ToggleButtons::make('wo_parts_replaced')
                ->label($say('May pinalitan bang parts?', 'Were Any Parts Replaced?'))
                ->boolean(trueLabel: $say('Oo', 'Yes'), falseLabel: $say('Walang pinalitan', 'No parts replaced'))
                ->inline()
                ->required()
                ->validationMessages($required)
                ->live(),
            Textarea::make('wo_parts_details')
                ->label($say('Mga pinalitang parts', 'Which Parts Were Replaced'))
                ->helperText($say('Isulat ang part number o detalye ng bawat pinalitan.', 'Part number or details of each part.'))
                ->required(fn (Get $get): bool => $get('wo_parts_replaced') === true || $get('wo_parts_replaced') === '1' || $get('wo_parts_replaced') === 1)
                ->validationMessages($required)
                ->visible(fn (Get $get): bool => in_array($get('wo_parts_replaced'), [true, 1, '1'], true))
                ->rows(2)
                ->autosize(),
            ToggleButtons::make('wo_defective_parts')
                ->label($say('May sirang parts ba?', 'Are There Defective Parts?'))
                ->boolean(trueLabel: $say('Oo', 'Yes'), falseLabel: $say('Wala', 'None'))
                ->inline()
                ->required()
                ->validationMessages($required)
                ->live(),
            TextInput::make('wo_defective_returned_to')
                ->label($say('Saan isinauli ang sirang parts?', 'Defective Parts Returned To'))
                ->required(fn (Get $get): bool => in_array($get('wo_defective_parts'), [true, 1, '1'], true))
                ->visible(fn (Get $get): bool => in_array($get('wo_defective_parts'), [true, 1, '1'], true))
                ->maxLength(255)
                ->validationMessages($inEnglish ? [] : [...$required, 'max' => 'Masyadong mahaba. Hanggang 255 letra lang.']),
            $inEnglish ? $failureCodes : static::tagalogSelect($failureCodes),
            DateTimePicker::make('wo_work_started_at')
                ->label($say('Kailan nagsimula ang trabaho?', 'Work Started'))
                ->required()
                ->seconds(false)
                ->native()
                ->maxDate($now)
                ->validationMessages([...$required, 'before_or_equal' => $notFuture])
                ->live(onBlur: true),
            DateTimePicker::make('wo_work_ended_at')
                ->label($say('Kailan natapos ang trabaho?', 'Work Finished'))
                ->required()
                ->seconds(false)
                ->native()
                ->maxDate($now)
                ->afterOrEqual('wo_work_started_at')
                ->validationMessages([
                    ...$required,
                    'before_or_equal' => $notFuture,
                    'after_or_equal' => $say('Dapat pagkatapos ito ng oras ng pagsimula.', 'It must be after the start time.'),
                ]),
            Textarea::make('wo_completion_remarks')
                ->label($say('Komento', 'Remarks / Testing'))
                ->helperText($inEnglish ? null : 'Paano mo tinesting pagkatapos ayusin? May dapat bang malaman ang manager?')
                ->rows(3)
                ->autosize(),
            // The photos are the technician's proof of the work, so only they add or remove them.
            ...($inEnglish ? [] : [
                static::tagalogAttachments('wo_completion_attachments')
                    ->label('Mga Photo ng Natapos na Trabaho')
                    // Photos kept with a draft are not on the work order yet, so they are allowed here by name.
                    ->preventFilePathTampering(allowFilePathUsing: fn (string $file, ?Model $record): bool => in_array($file, $record?->wo_completion_draft['wo_completion_attachments'] ?? [], true)),
            ]),
        ];
    }

    /**
     * What a manager's corrected answers would change, worded as on the screens. Times count to the minute, the order
     * of the failure codes does not count, and an empty answer is the same as none.
     *
     * @param  array<string, mixed>  $corrected  The correction fields.
     * @return list<array{field: string, from: ?string, to: ?string}>
     */
    public static function completionChanges(WorkOrder $workOrder, array $corrected): array
    {
        $before = clone $workOrder;
        $after = (clone $workOrder)->forceFill(Arr::except(
            static::completionAttributes([...static::completionValues($workOrder), ...$corrected]),
            'wo_completion_attachments',
        ));

        foreach ([$before, $after] as $copy) {
            $copy->wo_failure_codes = array_values(Arr::sort($copy->wo_failure_codes ?? []));
        }

        $old = $before->completionSummary();
        $changes = [];

        foreach ($after->completionSummary() as $field => $to) {
            if (trim((string) $old[$field]) !== trim((string) $to)) {
                $changes[] = ['field' => $field, 'from' => $old[$field], 'to' => $to];
            }
        }

        return $changes;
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
        if (auth()->user()?->hasRole('technician')) {
            return self::TAGALOG_STATUSES[$record->wo_status_id] ?? $title;
        }

        return $record->wo_status_id === 'pca' && auth()->user()?->hasRole('manager')
            ? 'Pending Completion Approval'
            : $title;
    }

    /** The "sent back" notice for the technicians, with what the manager asked them to fix. */
    public static function sentBackCallout(): Callout
    {
        return Callout::make(static::forReader('Sent back by the manager', 'Ibinalik ng manager'))
            ->description(fn (WorkOrder $record): ?string => $record->sendBackNote())
            ->danger()
            ->visible(fn (WorkOrder $record): bool => $record->wasSentBack());
    }

    /** What the technician reported when sending the work in; shown on every work order page. */
    public static function completionSection(): Section
    {
        return Section::make(static::forReader('Completion Details', 'Detalye ng Natapos na Trabaho'))
            ->columnSpan(3)
            ->inlineLabel()
            ->visible(fn (WorkOrder $record): bool => filled($record->wo_root_cause) || filled($record->wo_problem_found))
            ->schema([
                TextEntry::make('wo_completion_requested_by')
                    ->label(static::forReader('Completed Work Submitted By', 'Sino ang nag-submit'))
                    ->state(fn (WorkOrder $record): ?string => $record->completionRequestedBy?->full_name)
                    ->placeholder('-'),
                TextEntry::make('wo_problem_found')->label(static::forReader('What Was Found Wrong', 'Ano ang nakitang sira'))->placeholder('-'),
                TextEntry::make('wo_root_cause')->label(static::forReader('Cause of the Damage', 'Dahilan ng pagkasira'))->placeholder('-'),
                TextEntry::make('wo_corrective_action')->label(static::forReader('Work Done to Fix It', 'Ginawa para maayos'))->placeholder('-'),
                TextEntry::make('wo_parts_replaced')
                    ->label(static::forReader('Parts Replaced', 'Pinalitang parts'))
                    ->state(fn (WorkOrder $record): ?string => $record->wo_parts_replaced === null ? null : ($record->wo_parts_replaced ? ($record->wo_parts_details ?: static::forReader('Yes', 'Oo')) : static::forReader('None', 'Walang pinalitan')))
                    ->placeholder('-'),
                TextEntry::make('wo_defective_parts')
                    ->label(static::forReader('Defective Parts Returned To', 'Saan isinauli ang sirang parts'))
                    ->state(fn (WorkOrder $record): ?string => $record->wo_defective_parts === null ? null : ($record->wo_defective_parts ? ($record->wo_defective_returned_to ?: '-') : static::forReader('None', 'Wala')))
                    ->placeholder('-'),
                TextEntry::make('wo_failure_codes')
                    ->label(static::forReader('Failure Codes', 'Uri ng sira'))
                    ->state(fn (WorkOrder $record): array => collect($record->wo_failure_codes ?? [])
                        ->map(fn (string $code): string => $code.' - '.(config("work_orders.failure_codes.{$code}") ?? ''))
                        ->all())
                    ->listWithLineBreaks()
                    ->placeholder('-'),
                TextEntry::make('wo_work_started_at')
                    ->label(static::forReader('Work Time', 'Oras ng Trabaho'))
                    ->state(fn (WorkOrder $record): ?string => $record->wo_work_started_at === null || $record->wo_work_ended_at === null
                        ? null
                        : $record->wo_work_started_at->format('M d, Y h:i A').static::forReader(' to ', ' hanggang ').$record->wo_work_ended_at->format('M d, Y h:i A').' ('.$record->workDurationLabel().')')
                    ->placeholder('-'),
                TextEntry::make('wo_completion_remarks')->label(static::forReader('Remarks / Testing', 'Komento'))->placeholder('-'),
                static::correctionsSection(),
                ...static::photoEntries('wo_completion_attachments', static::forReader('Photos', 'Mga Photo')),
            ]);
    }

    /**
     * What the manager changed when approving: one row per answer, the technician's words beside the corrected ones.
     * On a narrow screen each row stacks, with a label on every value.
     */
    private static function correctionsSection(): Section
    {
        // A long answer keeps its own lines, and each failure code gets one.
        $lines = fn (?string $value): array => array_values(array_filter(explode("\n", (string) $value), filled(...)));

        return Section::make(static::forReader('Corrected by Manager', 'Itinama ng Manager'))
            ->icon('heroicon-o-pencil-square')
            ->description(fn (WorkOrder $record): ?string => filled($record->wo_completion_corrections)
                ? "{$record->wo_completion_corrections['by_name']}. ".static::forReader('Reason', 'Dahilan').": {$record->wo_completion_corrections['reason']}"
                : null)
            ->compact()
            ->inlineLabel(false)
            ->columnSpanFull()
            ->visible(fn (WorkOrder $record): bool => filled($record->wo_completion_corrections))
            ->schema([
                RepeatableEntry::make('correction_rows')
                    ->hiddenLabel()
                    ->state(fn (WorkOrder $record): array => array_map(fn (array $change): array => [
                        'field' => static::answerForReader($change['field']),
                        'from' => array_map(static::answerForReader(...), $lines($change['from'])),
                        'to' => array_map(static::answerForReader(...), $lines($change['to'])),
                    ], $record->wo_completion_corrections['changes'] ?? []))
                    ->table([
                        TableColumn::make(static::forReader('Field', 'Tanong'))->width('26%'),
                        TableColumn::make(static::forReader("Technician's Answer", 'Sagot ng Technician')),
                        TableColumn::make(static::forReader("Manager's Correction", 'Pagtama ng Manager')),
                    ])
                    ->schema([
                        TextEntry::make('field')
                            ->hiddenLabel()
                            ->weight(FontWeight::Medium),
                        TextEntry::make('from')
                            ->label(static::forReader("Technician's Answer", 'Sagot ng Technician'))
                            ->color('danger')
                            ->listWithLineBreaks()
                            ->placeholder('-'),
                        TextEntry::make('to')
                            ->label(static::forReader("Manager's Correction", 'Pagtama ng Manager'))
                            ->color('success')
                            ->listWithLineBreaks()
                            ->placeholder('-'),
                    ]),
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
                ->label(static::forReader('Download', 'I-download'))
                ->html()
                ->visible(fn (Model $record): bool => filled($record->{$name}))
                ->state(fn (Model $record): string => collect($record->{$name})
                    ->values()
                    ->map(function (string $file, int $index) use ($disk): string {
                        // The same link for the whole hour, so a refreshing page does not load the file again.
                        $url = e(Storage::disk($disk)->temporaryUrl($file, now()->addMinutes(30)->endOfHour()));
                        $fileName = e(preg_replace('/^[0-9a-f]{12}-/', '', basename($file)));

                        return "<a href='{$url}' download='{$fileName}' style='text-decoration: underline'>".static::forReader('Download photo', 'I-download ang photo').' '.($index + 1).'</a>';
                    })
                    ->implode('<br>')),
        ];
    }
}
