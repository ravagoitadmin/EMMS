<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        body {
            margin: 0;
            padding: 0;
            -webkit-text-size-adjust: 100%;
            -ms-text-size-adjust: 100%;
        }

        @media only screen and (max-width: 600px) {
            .email-container {
                width: 100% !important;
            }

            .email-header,
            .email-body,
            .email-footer {
                padding-left: 20px !important;
                padding-right: 20px !important;
            }
        }
    </style>
</head>

@php
    $authorName = trim(($author?->user_fname ?? '') . ' ' . ($author?->user_lname ?? '')) ?: ($update->wolu_sender_email ?: 'Someone');
    $postedAt = $update->wolu_dt ? \Illuminate\Support\Carbon::parse($update->wolu_dt)->format('M d, Y h:i A') : null;
    $fileCount = count(array_filter((array) ($update->wolu_attachments ?? [])));
@endphp

<body style="margin:0;padding:0;background-color:#f4f4f5;font-family:Arial,sans-serif;">

    <p style="margin:0;padding:12px 0 0;font-size:12px;color:#9ca3af;text-align:center;">
        Reply above this line to add your update:
        <br>
        {{ config('work_orders.reply_marker') }}
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f5;padding:24px 0 40px;">
        <tr>
            <td align="center">
                <table width="600" cellpadding="0" cellspacing="0" class="email-container"
                    style="width:600px;max-width:600px;background-color:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,0.08);">

                    <!-- Header -->
                    <tr>
                        <td class="email-header" style="background-color:#0ea5e9;padding:24px 40px;">
                            <h1 style="margin:0;color:#ffffff;font-size:20px;font-weight:700;">💬 Work Order Update</h1>
                            <p style="margin:6px 0 0;color:#e0f2fe;font-size:13px;">
                                {{ collect([$workOrder->wo_no, $workOrder->equipment?->eqm_name])->filter()->implode(' · ') }}
                            </p>
                        </td>
                    </tr>

                    <!-- Body -->
                    <tr>
                        <td class="email-body" style="padding:28px 40px;">
                            <p style="margin:0 0 16px;font-size:14px;color:#6b7280;line-height:1.6;">
                                <strong style="color:#111827;">{{ $authorName }}</strong> added an update{{ $postedAt ? " on {$postedAt}" : '' }}:
                            </p>

                            <div
                                style="margin:0 0 20px;padding:16px;background-color:#f9fafb;border-left:4px solid #0ea5e9;border-radius:4px;font-size:14px;color:#111827;line-height:1.6;">
                                {!! nl2br(e($update->wolu_update_note)) !!}
                            </div>

                            @if ($fileCount > 0)
                                <p style="margin:0 0 20px;font-size:13px;color:#6b7280;">
                                    📎 {{ $fileCount }} {{ \Illuminate\Support\Str::plural('photo', $fileCount) }} attached to this update.
                                    @if ($leftOutAttachments > 0)
                                        {{ $leftOutAttachments }} {{ $leftOutAttachments === 1 ? 'is' : 'are' }} too large to send by email; open the work order in EMS to see {{ $leftOutAttachments === 1 ? 'it' : 'them' }}.
                                    @endif
                                </p>
                            @endif

                            <table width="100%" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td align="center" style="border-radius:6px;background-color:#0ea5e9;">
                                        <a href="{{ url('/work-orders/' . $workOrder->wo_id) }}"
                                            style="display:inline-block;padding:12px 28px;color:#ffffff;font-size:14px;font-weight:600;text-decoration:none;border-radius:6px;">
                                            View Work Order →
                                        </a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td class="email-footer"
                            style="background-color:#f9fafb;border-top:1px solid #e5e7eb;padding:20px 40px;text-align:center;">
                            <p style="margin:0;font-size:12px;color:#9ca3af;">
                                Reply or Reply All to this email to add your own update to the work order.
                            </p>
                            <p style="margin:6px 0 0;font-size:12px;color:#d1d5db;">
                                © {{ date('Y') }} {{ config('app.name') }}. All rights reserved.
                            </p>
                        </td>
                    </tr>

                </table>
            </td>
        </tr>
    </table>

</body>

</html>
