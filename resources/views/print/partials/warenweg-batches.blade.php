{{-- Posted batches with the containers each drew from, for the Warenweg print. --}}
@php
    $g = fn ($v) => $v >= 1000 ? number_format($v / 1000, 2, ',', '.').' kg' : number_format($v, 0, ',', '.').' g';
    $ok = fn (bool $v) => $v ? '<span class="ok">✓</span>' : '<span class="bad">✗</span>';
@endphp
<div class="section-title">Ansätze ({{ $batches->count() }})</div>
@forelse ($batches as $batch)
    <div class="avoid-break" style="margin-bottom:10px;">
        <table class="kv" style="margin-bottom:2px;">
            <tr>
                <td class="k">Produkt</td><td>{{ $batch['product'] ?? '—' }}</td>
                <td class="k">Charge</td><td class="mono">{{ $batch['charge'] ?? '—' }}</td>
                <td class="k">Datum</td><td>{{ $batch['date']?->format('d.m.Y') ?? '—' }}</td>
            </tr>
            <tr>
                <td class="k">Varianten</td>
                <td colspan="3">{{ collect($batch['outputs'])->map(fn ($o) => $o['count'].' × '.$o['size'].' g')->implode(', ') }}</td>
                <td class="k">Stück</td><td>{{ $batch['count'] }}</td>
            </tr>
        </table>
        @if (! empty($batch['containers']))
            <table style="margin-bottom:6px;">
                <thead><tr><th>Rohstoff</th><th>Gebinde-ID</th><th>Charge</th><th>Lieferant</th><th>Kontr.-Nr.</th><th>MHD</th><th class="num">Entnommen</th><th>Freigabe</th></tr></thead>
                <tbody>
                    @foreach ($batch['containers'] as $container)
                        <tr>
                            <td>{{ $container['material'] }} @if (! $container['bio']) <span class="bad">(konv.)</span> @endif</td>
                            <td class="mono">{{ $container['container_id'] }}</td>
                            <td class="mono">{{ $container['charge'] }}</td>
                            <td>{{ $container['supplier'] ?? '—' }}</td>
                            <td>{!! $container['oeko_code'] ? e($container['oeko_code']) : '<span class="bad">fehlt</span>' !!}</td>
                            <td>{!! $container['expired'] ? '<span class="bad">'.e($container['bestbefore']?->format('d.m.Y')).'</span>' : e($container['bestbefore']?->format('d.m.Y') ?? '—') !!}</td>
                            <td class="num">{{ $g($container['grams']) }}</td>
                            <td>{!! $ok($container['released'] && $container['certificate']) !!}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
@empty
    <p class="muted">Keine gebuchten Ansätze im Zeitraum.</p>
@endforelse
