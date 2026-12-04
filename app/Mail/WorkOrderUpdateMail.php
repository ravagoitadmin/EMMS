<?php

namespace App\Mail;

use App\Mail\Concerns\HasWorkOrderReplyTo;
use App\Models\WorkOrder;
use App\Models\WorkOrderLogUpdate;
use App\Services\WorkOrders\WorkOrderThread;
use App\Support\Media\UpdateAttachments;
use finfo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * An update of a work order, sent into the work order's email thread (see WorkOrderThread). Replying to it adds an
 * update to the work order, as replying to the assignment email does.
 */
class WorkOrderUpdateMail extends Mailable
{
    use HasWorkOrderReplyTo, Queueable, SerializesModels;

    public WorkOrder $workOrder;

    public function __construct(public WorkOrderLogUpdate $update)
    {
        $this->workOrder = $update->workOrder;
    }

    public function envelope(): Envelope
    {
        $replyToAddress = $this->buildReplyToAddress();

        return new Envelope(
            subject: "Re: [WO:{$this->workOrder->wo_no}] Action Required",
            replyTo: $replyToAddress ? [new Address($replyToAddress, config('app.name'))] : [],
        );
    }

    public function headers(): Headers
    {
        $root = WorkOrderThread::rootMessageId($this->workOrder);

        return new Headers(
            messageId: WorkOrderThread::updateMessageId($this->update),
            references: [$root],
            text: ['In-Reply-To' => "<{$root}>"],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.work-orders.update',
            with: [
                'author' => $this->update->by,
                'leftOutAttachments' => count($this->storedAttachments()) - count($this->attachedPaths()),
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return array_map(
            fn (string $path): Attachment => Attachment::fromStorageDisk($this->disk(), $path),
            $this->attachedPaths(),
        );
    }

    /**
     * The update's files that are sent with the email, in order: only photos that really are what
     * their name says, no bigger than UpdateAttachments::MAX_FILE_BYTES, and together within
     * UpdateAttachments::MAX_EMAIL_BYTES. Checked again here, whatever the upload allowed, since the files leave EMS.
     *
     * @return list<string>
     */
    private function attachedPaths(): array
    {
        $storage = Storage::disk($this->disk());
        $total = 0;
        $paths = [];

        foreach ($this->storedAttachments() as $path) {
            if (! $storage->exists($path)) {
                continue;
            }

            $size = $storage->size($path);

            if ($size > UpdateAttachments::MAX_FILE_BYTES
                || $total + $size > UpdateAttachments::MAX_EMAIL_BYTES
                || ! UpdateAttachments::isAccepted($path, $this->contentMimeType($storage, $path))) {
                continue;
            }

            $total += $size;
            $paths[] = $path;
        }

        return $paths;
    }

    /** What the file really is, read from its first bytes rather than guessed from its name. */
    private function contentMimeType(Filesystem $storage, string $path): string
    {
        $stream = $storage->readStream($path);

        if (! is_resource($stream)) {
            return '';
        }

        try {
            return (string) (new finfo(FILEINFO_MIME_TYPE))->buffer((string) fread($stream, 64 * 1024));
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return list<string>
     */
    private function storedAttachments(): array
    {
        return array_values(array_filter(
            (array) ($this->update->wolu_attachments ?? []),
            fn (mixed $path): bool => is_string($path) && trim($path) !== '',
        ));
    }

    /** Email replies keep their files on the local disk; files added in EMS are on the upload disk. */
    private function disk(): string
    {
        return $this->update->wolu_source === 'gmail'
            ? 'local'
            : config('filament.default_filesystem_disk', config('filesystems.default'));
    }
}
