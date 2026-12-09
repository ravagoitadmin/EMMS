<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>

@php
    $rows = [
        'Unit' => trim(($report->asset?->eqm_prc_code ? $report->asset->eqm_prc_code.' — ' : '').($report->asset?->eqm_name ?? '')),
        'Lessee' => $report->lessee_name,
        'Operator / driver' => $report->operator_name,
        'Date pulled out' => $report->pulled_out_at?->format('M d, Y h:i A'),
        'Date arrived at yard' => $report->arrived_at?->format('M d, Y h:i A'),
        'Yard' => $report->yard_name,
        'Problem during operation' => $report->problem_during_operation,
        'Problem during travel' => $report->problem_during_travel,
        'Damages' => $report->damages,
        'Reported by' => $report->reported_by_name,
    ];
@endphp

<body style="margin:0;padding:0;background-color:#f4f4f5;font-family:Arial,sans-serif;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f5;padding:40px 0;">
        <tr>
            <td align="center">
                <table width="600" cellpadding="0" cellspacing="0"
                    style="width:600px;max-width:100%;background-color:#ffffff;border-radius:8px;overflow:hidden;">
                    <tr>
                        <td style="background-color:#d97706;padding:24px 32px;">
                            <h1 style="margin:0;color:#ffffff;font-size:18px;font-weight:700;">Equipment arrival report</h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px 32px;">
                            <p style="margin:0 0 20px;font-size:14px;color:#374151;line-height:1.6;">
                                A unit came back to the yard. Please make a work order for it, or say that none is needed.
                            </p>

                            <table width="100%" cellpadding="0" cellspacing="0"
                                style="background-color:#f9fafb;border:1px solid #e5e7eb;margin-bottom:20px;">
                                @foreach ($rows as $label => $value)
                                    @if (filled($value))
                                        <tr>
                                            <td style="padding:10px 14px;font-size:13px;color:#6b7280;width:40%;border-bottom:1px solid #e5e7eb;vertical-align:top;">{{ $label }}</td>
                                            <td style="padding:10px 14px;font-size:13px;color:#111827;font-weight:600;border-bottom:1px solid #e5e7eb;white-space:pre-line;">{{ $value }}</td>
                                        </tr>
                                    @endif
                                @endforeach
                            </table>

                            <p style="margin:0 0 20px;">
                                <a href="{{ $url }}"
                                    style="display:inline-block;background-color:#d97706;color:#ffffff;text-decoration:none;padding:10px 20px;border-radius:6px;font-size:14px;font-weight:700;">Open the report</a>
                            </p>

                            <p style="margin:0;font-size:12px;color:#9ca3af;">Sent by EMS to the managers of the maintenance departments.</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>

</html>
