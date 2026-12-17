@props(['workOrder', 'rows' => [], 'callout' => null])

@php
    $name = fn ($user) => trim(($user?->user_fname ?? '') . ' ' . ($user?->user_lname ?? '')) ?: null;
    $created = $workOrder->wo_created_dt ?? $workOrder->wo_created_at ?? $workOrder->created_at ?? null;

    $lines = array_merge(
        [
            'Work Order No.' => $workOrder->wo_no,
            'Equipment' => $workOrder->equipment?->eqm_name,
            'Problem Reported' => $workOrder->wo_req_desc,
            'Problem Details' => $workOrder->wo_desc,
            'Priority' => $workOrder->priority?->prio_name,
            'Submitted By' => $name($workOrder->createdBy),
            'Date Submitted' => $created ? \Illuminate\Support\Carbon::parse($created)->format('M d, Y h:i A') : null,
            'Assigned Technicians' => $workOrder->workers?->map(fn ($worker) => $name($worker))->filter()->implode(', ') ?: null,
        ],
        $rows,
    );

    $tones = [
        'danger' => ['#fef2f2', '#fecaca'],
        'info' => ['#eff6ff', '#bfdbfe'],
    ];
@endphp

{{-- One column on every screen size: the label sits above its value, so nothing is squeezed on a phone. --}}
<table width="100%" cellpadding="0" cellspacing="0" role="presentation"
    style="background-color:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;margin-bottom:24px;">
    <tr>
        <td style="padding:10px 16px;background-color:#f3f4f6;font-size:12px;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:0.05em;">
            Work Order Details
        </td>
    </tr>
    @foreach ($lines as $label => $value)
        @continue(blank($value))
        <tr>
            <td class="wo-cell" style="padding:12px 16px;border-top:1px solid #e5e7eb;">
                <div style="font-size:12px;font-weight:700;color:#6b7280;margin-bottom:3px;">{{ $label }}</div>
                <div style="font-size:15px;color:#111827;line-height:1.5;word-break:break-word;">{!! nl2br(e($value)) !!}</div>
            </td>
        </tr>
    @endforeach
    @if ($callout && filled($callout['text'] ?? null))
        @php [$background, $border] = $tones[$callout['tone'] ?? 'info']; @endphp
        <tr>
            <td class="wo-cell" style="padding:12px 16px;border-top:1px solid #e5e7eb;">
                <div style="font-size:12px;font-weight:700;color:#6b7280;margin-bottom:6px;">{{ $callout['label'] }}</div>
                <div style="font-size:15px;color:#111827;line-height:1.5;background-color:{{ $background }};border:1px solid {{ $border }};border-radius:4px;padding:10px 12px;word-break:break-word;">{!! nl2br(e($callout['text'])) !!}</div>
            </td>
        </tr>
    @endif
</table>
