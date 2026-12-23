<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<style>
    body { font-family: dejavusans; font-size: 9.5pt; color: #1c1917; }
    h1 { font-size: 15pt; margin: 0 0 2pt 0; color: #166534; }
    .muted { color: #57534e; font-size: 9pt; }
    table.data { width: 100%; border-collapse: collapse; margin-top: 10pt; }
    .data th { background: #f0fdf4; color: #166534; font-size: 8.5pt; padding: 5pt; border: 0.6pt solid #d6d3d1; text-align: {{ $rtl ? 'right' : 'left' }}; }
    .data td { padding: 5pt; border: 0.6pt solid #d6d3d1; vertical-align: top; }
    .notes { margin-top: 10pt; }
    .notes p { margin: 0 0 4pt 0; }
</style>
</head>
<body>
    <h1>{{ $table->title }}</h1>
    <div class="muted">{{ $organization }} · {{ $farm }}</div>
    {{-- On its own line: next to Arabic names, an English date is torn apart. --}}
    <div class="muted">{{ $made }}</div>
    @if ($table->rows === [])
        <p>{{ __('web.analytics.empty') }}</p>
    @else
        <table class="data">
            <thead>
                <tr>
                    @foreach ($table->columns as $column)
                        <th>{{ $column['label'] }}@if ($column['type'] === 'money') ({{ $currency }})@endif</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($table->rows as $row)
                    <tr>
                        @foreach ($row as $i => $value)
                            <td>@if (is_string($value)){{ $value }}@else<span dir="ltr">{{ $format($value, $table->columns[$i]['type']) }}</span>@endif</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if ($table->notes !== [])
        <div class="notes muted">
            @foreach ($table->notes as $note)
                <p>{{ $note }}</p>
            @endforeach
        </div>
    @endif
</body>
</html>
