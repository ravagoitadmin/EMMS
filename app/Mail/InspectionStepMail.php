<?php

namespace App\Mail;

use App\Models\MaintenanceInspection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells someone that an inspection needs them, or that it moved on (approved, returned, completed, rejected, cancelled).
 * The button opens the inspection in EMS.
 */
class InspectionStepMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public MaintenanceInspection $inspection,
        public string $url,
        public string $heading,
        public string $intro,
        public ?string $remarks = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Inspection {$this->inspection->inspection_no}: {$this->heading}");
    }

    public function content(): Content
    {
        $inspection = $this->inspection;

        return new Content(view: 'emails.partials.details-card', with: [
            'title' => $this->heading,
            'intro' => $this->intro,
            'rows' => [
                'Inspection no.' => $inspection->inspection_no,
                'Unit' => trim(($inspection->equipment_prc_code ? $inspection->equipment_prc_code.' — ' : '').$inspection->equipment_name),
                'Checklist' => $inspection->checklist_name,
                'Department' => $inspection->department_name,
                'Requested by' => $inspection->requested_by,
                'Note' => $inspection->asset_admin_manager_note,
                'Remarks' => $this->remarks,
            ],
            'button' => 'Open the inspection',
            'footer' => 'The button opens the inspection in EMS. Sign in if asked.',
        ]);
    }
}
