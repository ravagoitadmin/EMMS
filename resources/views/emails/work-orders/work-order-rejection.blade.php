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

        /* Default / Desktop View: Hide 1-column mobile table */
        .mobile-table {
            display: none !important;
            max-height: 0px !important;
            overflow: hidden !important;
            mso-hide: all;
        }

        .desktop-table {
            display: table !important;
        }

        /* Mobile View (<= 600px): Hide 2-column desktop table and show 1-column mobile table */
        @media only screen and (max-width: 600px) {
            .email-container {
                width: 100% !important;
            }

            .email-header,
            .email-body,
            .email-footer {
                padding-left: 8px !important;
                padding-right: 8px !important;
            }

            .wo-cell {
                padding: 10px !important;
            }

            .desktop-table {
                display: none !important;
            }

            .mobile-table {
                display: table !important;
                max-height: none !important;
                overflow: visible !important;
            }
        }
    </style>
</head>

<body style="margin:0;padding:0;background-color:#f4f4f5;font-family:Arial,sans-serif;">

    <table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f5;padding:8px 0;">
        <tr>
            <td align="center">
                <table width="100%" cellpadding="0" cellspacing="0" class="email-container"
                    style="width:100%;max-width:600px;background-color:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,0.08);">

                    <!-- Header -->
                    <tr>
                        <td class="email-header" style="background-color:{{ $recipientType === 'manager' ? '#16a34a' : '#dc2626' }};padding:30px 40px;">
                            @if ($recipientType === 'manager')
                                <h1 style="margin:0;color:#ffffff;font-size:20px;font-weight:700;">✅ Sent Back Confirmed
                                </h1>
                                <p style="margin:6px 0 0;color:#bbf7d0;font-size:13px;">You have sent the completed work
                                    back to the technicians.</p>
                            @else
                                <h1 style="margin:0;color:#ffffff;font-size:20px;font-weight:700;">❌ Completed Work
                                    Sent Back</h1>
                                <p style="margin:6px 0 0;color:#fecaca;font-size:13px;">The manager sent the completed work
                                    back to you. Please fix what was asked and submit it again.</p>
                            @endif
                        </td>
                    </tr>

                    <!-- Body -->
                    <tr>
                        <td class="email-body" style="padding:32px 40px;">
                            <p style="margin:0 0 24px;font-size:14px;color:#6b7280;line-height:1.6;">
                                @if ($recipientType === 'manager')
                                    You sent the completed work back. The assigned technicians have been told.
                                @else
                                    The completed work for the work order below was sent back by
                                    <strong style="color:#111827;">{{ $rejector->user_fname }}
                                        {{ $rejector->user_lname }}</strong>.
                                    Please read what needs to be fixed below, fix it, and submit the work again.
                                @endif
                            </p>

                            <x-work-order-email.card :work-order="$workOrder" :rows="['Sent Back By' => trim(($rejector->user_fname ?? '') . ' ' . ($rejector->user_lname ?? ''))]" :callout="['label' => 'What Needs to Be Fixed', 'text' => $reason, 'tone' => 'danger']" />

                            <x-work-order-email.button :color="($recipientType === 'manager' ? '#16a34a' : '#dc2626')" :url="(config('app.url') . ($recipientType === 'manager' ? '/work-orders/' : '/technician-work-orders/') . $workOrder->wo_id)">View Work Order →</x-work-order-email.button>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td class="email-footer" style="background-color:#f9fafb;border-top:1px solid #e5e7eb;padding:20px 40px;text-align:center;">
                            <p style="margin:0;font-size:12px;color:#9ca3af;">
                                This is a system-generated email. Please do not reply to this message.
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
