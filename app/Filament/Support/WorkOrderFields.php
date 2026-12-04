<?php

namespace App\Filament\Support;

use App\Models\WorkOrder;
use App\Models\WorkOrderLogUpdate;
use App\Support\Media\UpdateAttachments;
use Closure;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use finfo;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Fields shared by every screen that creates or lists work orders.
 */
class WorkOrderFields
{
    /**
     * When the work was actually requested. Empty by default, which means the moment it is submitted; a work order
     * entered later (at night, on a weekend or holiday nobody could reach EMS) can be set to any earlier date and
     * time, never a future one. The moment it is entered is still kept separately.
     */
    public static function requestedAt(): DateTimePicker
    {
        return DateTimePicker::make('wo_requested_dt')
            ->label('Requested Date & Time')
            ->helperText('Only when entering it late: when the request was actually made. Leave empty to use the time you submit.')
            ->maxDate(fn (): string => now()->endOfMinute()->format('Y-m-d H:i:s'))
            ->seconds(false)
            // The browser's own picker: the time is typed in directly.
            ->native()
            ->visibleOn('create');
    }

    /** The note of a work order update; limited, as an emailed reply is (see GmailWorkOrderReplySyncService). */
    public static function updateNote(): Textarea
    {
        return Textarea::make('wolu_update_note')
            ->label('Update Note')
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
    public static function updateAttachments(): FileUpload
    {
        return FileUpload::make('wolu_attachments')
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
}
