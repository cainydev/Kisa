@php
    use Illuminate\Support\Carbon;
    $kg = fn ($g) => number_format($g / 1000, 1, ',', '.').' kg';
    $signedKg = fn ($g) => ($g > 0 ? '+' : ($g < 0 ? '−' : '')).$kg(abs($g));
    $period = ($dateFrom || $dateTo)
        ? (($dateFrom ? Carbon::parse($dateFrom)->format('d.m.Y') : '…').' – '.($dateTo ? Carbon::parse($dateTo)->format('d.m.Y') : '…'))
        : 'Gesamter Zeitraum';
@endphp
<x-print.layout
    title="Mengenflussrechnung"
    docType="Warenstrombilanz"
    :period="$period"
    :business="$business"
    :printedAt="$printedAt"
>
    {{-- Totals panel --}}
    <table class="kv" style="margin:14px 0 6px;">
        <tr>
            <td class="k">Rohstoffe</td>
            <td>{{ number_format($totals['items'], 0, ',', '.') }}</td>
            <td class="k">Anfangsbestand</td>
            <td>{{ $kg($totals['opening']) }}</td>
            <td class="k">Zugänge</td>
            <td>{{ $kg($totals['receipts']) }}</td>
            <td class="k">Verbrauch</td>
            <td>{{ $kg($totals['consumption']) }}</td>
        </tr>
        <tr>
            <td class="k">Verluste</td>
            <td>{{ $kg($totals['losses']) }}</td>
            <td class="k">Korrekturen</td>
            <td>{{ $signedKg($totals['adjustments']) }}</td>
            <td class="k">Endbestand</td>
            <td>{{ $kg($totals['closing']) }}</td>
            <td class="k">Auffällig</td>
            <td>{!! $totals['implausible'] > 0 ? '<span class="bad">'.$totals['implausible'].'</span>' : '<span class="ok">0</span>' !!}</td>
        </tr>
    </table>

    @if ($totals['implausible'] > 0)
        <div class="callout warn">
            <div class="title">{{ $totals['implausible'] }} Rohstoff(e) mit Mengendifferenz</div>
            <div style="color:#8a2019;">Verbrauch und Verluste übersteigen Anfangsbestand und Zugänge, oder Bestand entstand nur durch Korrekturen.</div>
        </div>
    @else
        <div class="callout ok-box">Alle Rohstoffe mengenmäßig plausibel.</div>
    @endif

    <div class="section-title">Warenstrombilanz je Rohstoff</div>
    <table>
        <thead>
            <tr>
                <th>Rohstoff</th>
                <th class="num">Anfangsbestand</th>
                <th class="num">Zugänge</th>
                <th class="num">Verbrauch</th>
                <th class="num">Verluste</th>
                <th class="num">Korrekturen</th>
                <th class="num">Endbestand</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>
                        @if (! $row['plausible']) <span class="bad">!</span> @endif
                        {{ $row['item'] }}
                        @foreach ($row['anomalies'] as $anomaly)
                            <div class="muted bad" style="font-size:9px;">{{ $anomaly }}</div>
                        @endforeach
                    </td>
                    <td class="num">{{ $kg($row['opening']) }}</td>
                    <td class="num">{{ $kg($row['receipts']) }}</td>
                    <td class="num">{{ $kg($row['consumption']) }}</td>
                    <td class="num">{{ $kg($row['losses']) }}</td>
                    <td class="num">{{ $signedKg($row['adjustments']) }}</td>
                    <td class="num {{ $row['plausible'] ? 'ok' : 'bad' }}">{{ $kg($row['closing']) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">Keine Bewegungen im gewählten Zeitraum.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="signatures avoid-break">
        <div class="field">
            <div class="line"></div>
            <div class="lbl">Geprüft am / durch (Datum, Name)</div>
        </div>
        <div class="field">
            <div class="line"></div>
            <div class="lbl">Unterschrift</div>
        </div>
    </div>
</x-print.layout>
