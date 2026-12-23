@include('emails.partials.details-card', [
    'title' => 'Equipment arrival report',
    'intro' => $report->needs_work_order
        ? 'A unit came back to the yard. Please make a work order for it, or say that none is needed.'
        : 'A unit came back to the yard. For your information only. No work order is needed.',
    'rows' => [
        'Unit' => trim(($report->asset?->eqm_prc_code ? $report->asset->eqm_prc_code.' — ' : '').($report->asset?->eqm_name ?? '')),
        'Lessee' => $report->lessee_name,
        'Operator / driver' => $report->operator_name,
        'Date pulled out' => $report->pulled_out_at?->format('M d, Y'),
        'Date arrived at yard' => $report->arrived_at?->format('M d, Y'),
        'Yard' => $report->yard_name,
        'Problem during operation' => $report->problem_during_operation,
        'Problem during travel' => $report->problem_during_travel,
        'Damages' => $report->damages,
        'Reported by' => $report->reported_by_name,
    ],
    'button' => 'Open the report',
    'footer' => 'Sent by EMS to the managers of the departments this report was sent to.',
])
