<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    @include('emails.partials.responsive-styles')
</head>

<body style="margin:0;padding:0;background-color:#f4f4f5;font-family:Arial,sans-serif;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f5;padding:8px 0;">
        <tr>
            <td align="center">
                <table width="100%" cellpadding="0" cellspacing="0" class="email-container"
                    style="width:100%;max-width:600px;background-color:#ffffff;border-radius:8px;overflow:hidden;">
                    <tr>
                        <td class="email-header" style="background-color:#d97706;padding:24px 32px;">
                            <h1 style="margin:0;color:#ffffff;font-size:18px;font-weight:700;">{{ $title }}</h1>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-body" style="padding:28px 32px;">
                            <p style="margin:0 0 20px;font-size:14px;color:#374151;line-height:1.6;">
                                {{ $intro }}
                            </p>

                            <table width="100%" cellpadding="0" cellspacing="0" class="detail-table"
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

                            @isset($note)
                                <p style="margin:0;font-size:14px;color:#374151;line-height:1.6;">
                                    {{ $note }}<br>
                                    <a href="{{ $url }}" style="color:#d97706;font-weight:700;word-break:break-all;">{{ $url }}</a>
                                </p>
                            @else
                                <p style="margin:0 0 20px;">
                                    <a href="{{ $url }}" class="cta-button"
                                        style="display:inline-block;background-color:#d97706;color:#ffffff;text-decoration:none;padding:10px 20px;border-radius:6px;font-size:14px;font-weight:700;">{{ $button }}</a>
                                </p>

                                <p style="margin:0;font-size:12px;color:#9ca3af;">{{ $footer }}</p>
                            @endisset
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>

</html>
