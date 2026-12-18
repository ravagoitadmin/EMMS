<?php

namespace App\Filament\Resources\MaintenanceInspections\Pages;

use App\Filament\Concerns\ShowsStatusUnderHeading;
use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Models\MaintenanceInspection;
use App\Models\MaintenanceInspectionItem;
use App\Services\Inspections\InspectionManager;
use App\Support\Media\UpdateAttachments;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Where a technician does an inspection, built for a phone: one card per task with three big buttons (Passed, Failed,
 * N/A), remarks that must be written when a task failed, photos, and two buttons that stay at the bottom of the screen:
 * Save progress and Submit.
 */
class AnswerMaintenanceInspection extends Page
{
    use InteractsWithRecord;
    use ShowsStatusUnderHeading;

    protected static string $resource = MaintenanceInspectionResource::class;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        if (! auth()->user()->can('answer', $this->record)) {
            Notification::make()->title('This inspection is not waiting for you')->warning()->send();

            $this->redirect(MaintenanceInspectionResource::getUrl('view', ['record' => $this->record]));

            return;
        }

        $this->form->fill([
            'items' => $this->record->items->mapWithKeys(fn (MaintenanceInspectionItem $item): array => [$item->id => ['result' => $item->result, 'remarks' => $item->remarks]])->all(),
            'tech_remarks' => $this->record->tech_remarks,
            'tech_attachments' => $this->record->tech_attachments ?? [],
        ]);
    }

    public function getTitle(): string
    {
        return "Do inspection {$this->record->inspection_no}";
    }

    public function getBreadcrumb(): string
    {
        return 'Do inspection';
    }

    public function form(Schema $schema): Schema
    {
        /** @var MaintenanceInspection $inspection */
        $inspection = $this->record;
        $cards = [];

        foreach ($inspection->items->groupBy(fn (MaintenanceInspectionItem $item): string => static::area($item->task)) as $area => $items) {
            $cards[] = Section::make($area === '' ? 'Tasks' : $area)
                ->compact()
                ->schema($items->map(fn (MaintenanceInspectionItem $item) => static::taskCard($item))->all());
        }

        return $schema
            ->components([
                ...static::returnedNotice($inspection),
                ...$cards,
                Section::make('Finish')
                    ->schema([
                        Textarea::make('tech_remarks')
                            ->label('Overall remarks')
                            ->rows(3)
                            ->maxLength(2000),
                        static::photos(),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('saveProgress')
                ->footer([
                    Actions::make([
                        Action::make('saveProgress')
                            ->label('Save progress')
                            ->icon('heroicon-o-bookmark')
                            ->color('gray')
                            ->size('lg')
                            ->action(fn () => $this->saveProgress()),
                        Action::make('submit')
                            ->label('Submit Answers')
                            ->icon('heroicon-o-paper-airplane')
                            ->size('lg')
                            ->requiresConfirmation()
                            ->modalHeading('Submit your answers?')
                            ->modalDescription('You cannot change the answers after you submit, unless a verifier sends it back.')
                            ->modalSubmitActionLabel('Yes, submit')
                            ->action(fn () => $this->submitInspection()),
                    ])->fullWidth()->sticky()->key('answer-actions'),
                ]),
        ]);
    }

    public function saveProgress(): void
    {
        $data = $this->form->getState();

        $this->run(function (InspectionManager $inspections) use ($data): void {
            $inspections->saveAnswers($this->record, auth()->user(), $data['items'] ?? [], $data['tech_remarks'] ?? null, $data['tech_attachments'] ?? null);

            Notification::make()->title('Progress saved')->body('You can come back and finish later.')->success()->send();
        });
    }

    public function submitInspection(): void
    {
        $data = $this->form->getState();

        $this->run(function (InspectionManager $inspections) use ($data): void {
            $inspections->submit($this->record, auth()->user(), $data['items'] ?? [], $data['tech_remarks'] ?? null, $data['tech_attachments'] ?? null);

            Notification::make()->title('Inspection submitted')->success()->send();
            $this->redirect(MaintenanceInspectionResource::getUrl('view', ['record' => $this->record]));
        });
    }

    /**
     * @param  Closure(InspectionManager): void  $step
     */
    private function run(Closure $step): void
    {
        try {
            $step(app(InspectionManager::class));
        } catch (ValidationException $exception) {
            Notification::make()->title('Not done yet')->body(collect($exception->errors())->flatten()->first())->danger()->send();
        } catch (AuthorizationException) {
            Notification::make()->title('This inspection is no longer waiting for you')->danger()->send();
            $this->redirect(MaintenanceInspectionResource::getUrl('view', ['record' => $this->record]));
        }
    }

    /** "ENGINE - Oil level" is the area ENGINE, task "Oil level". */
    public static function area(?string $task): string
    {
        return str_contains((string) $task, ' - ') ? trim(Str::before((string) $task, ' - ')) : '';
    }

    public static function taskName(?string $task): string
    {
        return str_contains((string) $task, ' - ') ? trim(Str::after((string) $task, ' - ')) : (string) $task;
    }

    private static function taskCard(MaintenanceInspectionItem $item): Group
    {
        return Group::make([
            Text::make(static::taskName($item->task))->weight('bold'),
            ToggleButtons::make('result')
                ->hiddenLabel()
                ->options(['Passed' => 'Passed', 'Failed' => 'Failed', 'N/A' => 'N/A'])
                ->colors(['Passed' => 'success', 'Failed' => 'danger', 'N/A' => 'gray'])
                ->icons(['Passed' => 'heroicon-o-check-circle', 'Failed' => 'heroicon-o-x-circle', 'N/A' => 'heroicon-o-minus-circle'])
                ->columns(3)
                ->live(),
            Textarea::make('remarks')
                ->label('Remarks')
                ->rows(2)
                ->maxLength(1000)
                ->visible(fn (Get $get): bool => filled($get('result')))
                ->required(fn (Get $get): bool => $get('result') === 'Failed')
                ->helperText(fn (Get $get): ?string => $get('result') === 'Failed' ? 'Say what is wrong.' : null),
        ])->statePath("items.{$item->id}");
    }

    /**
     * @return list<Callout>
     */
    private static function returnedNotice(MaintenanceInspection $inspection): array
    {
        if ($inspection->verifier_action !== 'Rejected') {
            return [];
        }

        return [
            Callout::make('Sent back by the verifier')
                ->description($inspection->verifier_remarks)
                ->danger(),
        ];
    }

    private static function photos(): FileUpload
    {
        return FileUpload::make('tech_attachments')
            ->label('Photos')
            ->helperText('Up to '.UpdateAttachments::description().' (JPG, PNG, WebP or GIF).')
            ->multiple()
            ->nullable()
            ->image()
            ->directory('maintenance-inspections')
            ->maxFiles(UpdateAttachments::MAX_FILES)
            ->maxSize(UpdateAttachments::MAX_FILE_KB)
            ->acceptedFileTypes(UpdateAttachments::mimeTypes())
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                if (! $value instanceof TemporaryUploadedFile) {
                    return;
                }

                $realPath = $value->getRealPath();
                $mimeType = is_string($realPath) && is_file($realPath)
                    ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($realPath)
                    : (string) $value->getMimeType();

                if (! UpdateAttachments::isAccepted($value->getClientOriginalName(), $mimeType)) {
                    $fail('Only photos are accepted (JPG, PNG, WebP or GIF).');
                }
            })
            ->preventFilePathTampering()
            ->imageEditor();
    }
}
