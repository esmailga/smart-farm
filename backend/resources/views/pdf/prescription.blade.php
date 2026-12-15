<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<style>
    body { font-family: dejavusans; font-size: 10.5pt; color: #1c1917; }
    h1 { font-size: 17pt; margin: 0 0 2pt 0; color: #166534; }
    h2 { font-size: 11.5pt; margin: 14pt 0 5pt 0; color: #166534; border-bottom: 0.6pt solid #d6d3d1; padding-bottom: 2pt; }
    .muted { color: #57534e; font-size: 9pt; }
    table { width: 100%; border-collapse: collapse; }
    .facts td { padding: 3pt 0; vertical-align: top; }
    .facts td.k { color: #57534e; width: 28%; }
    .lines th { background: #f0fdf4; color: #166534; font-weight: bold; font-size: 9pt; padding: 5pt; border: 0.6pt solid #d6d3d1; text-align: {{ $rtl ? 'right' : 'left' }}; }
    .lines td { padding: 5pt; border: 0.6pt solid #d6d3d1; vertical-align: top; }
    .warn { background: #fef3c7; border: 0.8pt solid #f59e0b; padding: 7pt; margin-top: 10pt; }
    .sign { margin-top: 18pt; border-top: 0.8pt solid #1c1917; padding-top: 6pt; }
    .ltr { direction: ltr; }
</style>
</head>
<body>
    <table>
        <tr>
            <td>
                <h1>{{ __('web.prescription_pdf.title') }}</h1>
                <div class="muted">{{ $organization }} · {{ $farm }}</div>
            </td>
            <td style="text-align: {{ $rtl ? 'left' : 'right' }}; vertical-align: top;">
                <div style="font-size: 13pt; font-weight: bold;" dir="ltr">{{ $reference }}</div>
                <div class="muted">{{ $status }}</div>
            </td>
        </tr>
    </table>

    <h2>{{ __('web.prescription_pdf.case') }}</h2>
    <table class="facts">
        <tr><td class="k">{{ __('fields.place') }}</td><td>{{ $place }}</td></tr>
        <tr><td class="k">{{ __('fields.crop') }}</td><td>{{ $crop }}</td></tr>
        <tr><td class="k">{{ __('fields.diagnosis') }}</td><td>{{ $diagnosis }}</td></tr>
    </table>

    <h2>{{ __('fields.prescription_lines') }}</h2>
    <table class="lines">
        <thead>
            <tr>
                <th>{{ __('fields.product_or_practice') }}</th>
                <th>{{ __('fields.active_ingredient') }}</th>
                <th>{{ __('fields.dose') }}</th>
                <th>{{ __('fields.treatment_method') }}</th>
                <th>{{ __('web.prescription_pdf.phi') }}</th>
                <th>{{ __('web.prescription_pdf.rei') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td><b>{{ $line->name }}</b>@if ($line->notes)<br><span class="muted">{{ $line->notes }}</span>@endif</td>
                    <td>{{ $line->active_ingredient ?? '—' }}</td>
                    <td>{{ $line->doseLabel() ?? '—' }}</td>
                    <td>{{ $line->method?->getLabel() ?? '—' }}</td>
                    <td>{{ $line->phi_days !== null ? __('web.prescription_pdf.days', ['count' => $line->phi_days]) : '—' }}</td>
                    <td>{{ $line->rei_hours !== null ? __('web.prescription_pdf.hours', ['count' => $line->rei_hours]) : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>{{ __('fields.schedule') }}</h2>
    <div>{{ implode(' · ', $schedule) }}</div>
    <div class="muted" style="margin-top: 3pt;">{{ __('web.prescription_pdf.follow_up', ['days' => $follow_up_days]) }}</div>

    @if ($instructions)
        <h2>{{ __('fields.instructions') }}</h2>
        <div>{!! nl2br(e($instructions)) !!}</div>
    @endif

    <div class="warn">
        <b>{{ __('web.prescription_pdf.safety') }}</b><br>
        @if ($phi_days)
            {{ __('web.prescription_pdf.phi_rule', ['days' => $phi_days]) }}<br>
        @endif
        @if ($rei_hours)
            {{ __('web.prescription_pdf.rei_rule', ['hours' => $rei_hours]) }}<br>
        @endif
        {{ __('web.prescription_pdf.label_rule') }}
        @if ($safety_notes)
            <br>{!! nl2br(e($safety_notes)) !!}
        @endif
    </div>

    <div class="sign">
        {{ __('web.prescription_pdf.signed', ['name' => $signed_name, 'time' => $signed_at]) }}
    </div>
</body>
</html>
