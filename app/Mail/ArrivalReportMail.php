<?php

namespace App\Mail;

use App\Models\ArrivalReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ArrivalReportMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public ArrivalReport $report, public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New equipment arrival report: '.($this->report->asset?->eqm_name ?? 'a unit'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.arrival-reports.created');
    }
}
