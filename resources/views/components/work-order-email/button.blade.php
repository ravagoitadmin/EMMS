@props(['color' => '#2563eb', 'url'])

{{-- Full-width, tall button: easy to tap on a phone. --}}
<table width="100%" cellpadding="0" cellspacing="0" role="presentation">
    <tr>
        <td align="center" style="border-radius:6px;background-color:{{ $color }};">
            <a href="{{ $url }}"
                style="display:block;padding:16px 20px;color:#ffffff;font-size:16px;font-weight:700;text-decoration:none;text-align:center;border-radius:6px;">
                {{ $slot }}
            </a>
        </td>
    </tr>
</table>
