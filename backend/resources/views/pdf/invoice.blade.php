<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<style>
    body { font-family: dejavusans; font-size: 10.5pt; color: #1c1917; }
    h1 { font-size: 20pt; margin: 0 0 2pt 0; color: #166534; }
    h2 { font-size: 11.5pt; margin: 14pt 0 5pt 0; color: #166534; border-bottom: 0.6pt solid #d6d3d1; padding-bottom: 2pt; }
    .muted { color: #57534e; font-size: 9pt; }
    table { width: 100%; border-collapse: collapse; }
    .facts td { padding: 3pt 0; vertical-align: top; }
    .facts td.k { color: #57534e; width: 28%; }
    .lines th { background: #f0fdf4; color: #166534; font-weight: bold; font-size: 9pt; padding: 5pt; border: 0.6pt solid #d6d3d1; text-align: {{ $rtl ? 'right' : 'left' }}; }
    .lines td { padding: 5pt; border: 0.6pt solid #d6d3d1; vertical-align: top; }
    .lines td.amount, .lines th.amount { text-align: {{ $rtl ? 'left' : 'right' }}; width: 30%; }
    .totals td { padding: 3pt 5pt; }
    .totals td.amount { text-align: {{ $rtl ? 'left' : 'right' }}; width: 30%; }
    .grand td { font-weight: bold; font-size: 12pt; border-top: 0.8pt solid #1c1917; }
    .box { background: #f5f5f4; border: 0.6pt solid #d6d3d1; padding: 7pt; margin-top: 10pt; }
</style>
</head>
<body>
    <table>
        <tr>
            <td style="width: 15mm; vertical-align: top;"><img src="{{ public_path('brand/mark.svg') }}" style="width: 11mm; height: 11mm;"></td>
            <td>
                <h1>{{ __('billing.pdf.title') }}</h1>
                <div class="muted">{{ $brand }}</div>
            </td>
            <td style="text-align: {{ $rtl ? 'left' : 'right' }}; vertical-align: top;">
                <div style="font-size: 13pt; font-weight: bold;" dir="ltr">{{ $number }}</div>
                <div class="muted">{{ $status }} · {{ $issued }}</div>
            </td>
        </tr>
    </table>

    <h2>{{ __('billing.pdf.billed_to') }}</h2>
    <table class="facts">
        <tr><td class="k">{{ __('resources.organization.singular') }}</td><td>{{ $organization }}</td></tr>
        <tr><td class="k">{{ __('fields.farm') }}</td><td>{{ $farm }}</td></tr>
        <tr><td class="k">{{ __('fields.invoice_kind') }}</td><td>{{ $kind }}</td></tr>
        <tr><td class="k">{{ __('resources.package.singular') }}</td><td>{{ $package }}</td></tr>
        <tr><td class="k">{{ __('resources.addon.plural') }}</td><td>{{ $addons }}</td></tr>
        <tr><td class="k">{{ __('fields.billing_cycle') }}</td><td>{{ $cycle }}</td></tr>
        <tr><td class="k">{{ __('fields.period') }}</td><td>{{ $period }}</td></tr>
    </table>

    <h2>{{ __('fields.invoice_lines') }}</h2>
    <table class="lines">
        <thead>
            <tr><th>{{ __('fields.description') }}</th><th class="amount">{{ __('fields.amount') }}</th></tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr><td>{{ $line['label'] }}</td><td class="amount">{{ $line['amount'] }}</td></tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals" style="margin-top: 6pt;">
        @if ($discount)
            <tr><td>{{ __('billing.subtotal') }}</td><td class="amount">{{ $subtotal }}</td></tr>
            <tr><td>{{ __('fields.discount') }}</td><td class="amount">{{ $discount }}</td></tr>
        @endif
        <tr class="grand"><td>{{ __('billing.total') }}</td><td class="amount">{{ $total }}</td></tr>
        <tr><td>{{ __('fields.amount_paid') }}</td><td class="amount">{{ $paid }}</td></tr>
        <tr><td>{{ __('billing.balance') }}</td><td class="amount">{{ $balance }}</td></tr>
    </table>

    @if ($paid_at)
        <div class="box">{{ __('billing.pdf.paid_on', ['date' => $paid_at]) }}</div>
    @elseif (filled($instructions))
        <h2>{{ __('billing.how_to_pay') }}</h2>
        <div class="box">{!! nl2br(e($instructions)) !!}</div>
        <p class="muted">{{ __('billing.pdf.reference_hint', ['number' => $number]) }}</p>
    @endif
</body>
</html>
