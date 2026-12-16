<?php

namespace App\Mail;

use App\Models\MaintenanceInspection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

/**
 * Tells a technician or verifier that an inspection is waiting for them, with the AppSheet link to do it.
 */
class InspectionActionRequiredMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public MaintenanceInspection $inspection, public string $url) {}

    /**
     * Emails whoever the inspection is now waiting on. Nothing is sent while APPSHEET_APP_URL is empty.
     */
    public static function queueFor(MaintenanceInspection $inspection): void
    {
        $url = config('services.appsheet.app_url');
        $emails = match ($inspection->status_code) {
            MaintenanceInspection::CODE_PENDING_TECH => $inspection->technicianEmails(),
            MaintenanceInspection::CODE_PENDING_VERIFIER => $inspection->verifierEmails(),
            default => [],
        };

        foreach (filled($url) ? $emails : [] as $email) {
            Mail::to($email)->queue((new self($inspection, $url))->afterCommit());
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Inspection {$this->inspection->inspection_no}: please {$this->task()} the inspection");
    }

    public function content(): Content
    {
        $inspection = $this->inspection;

        return new Content(view: 'emails.partials.details-card', with: [
            'title' => 'Inspection waiting for you',
            'intro' => "Please {$this->task()} this inspection.",
            'rows' => [
                'Inspection no.' => $inspection->inspection_no,
                'Unit' => trim(($inspection->equipment_prc_code ? $inspection->equipment_prc_code.' — ' : '').$inspection->equipment_name),
                'Checklist' => $inspection->checklist_name,
                'Department' => $inspection->department_name,
                'Requested by' => $inspection->requested_by,
                'Note' => $inspection->asset_admin_manager_note,
            ],
            'note' => "To {$this->task()} the inspection, click this link:",
        ]);
    }

    private function task(): string
    {
        return $this->inspection->status_code === MaintenanceInspection::CODE_PENDING_VERIFIER ? 'verify' : 'do';
    }
}
