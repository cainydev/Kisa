@php
    use Illuminate\Support\Carbon;
    $period = ($dateFrom || $dateTo)
        ? (($dateFrom ? Carbon::parse($dateFrom)->format('d.m.Y') : '…').' – '.($dateTo ? Carbon::parse($dateTo)->format('d.m.Y') : '…'))
        : 'Gesamter Zeitraum';

    $docType = match ($mode) {
        'product' => 'Produktspezifikation & Rückverfolgung',
        'delivery' => 'Wareneingang',
        'supplier' => 'Lieferantenübersicht',
        'item' => 'Rohstoff-Übersicht',
        'batch' => 'Abfüllprotokoll',
        default => 'Rückverfolgungsnachweis',
    };
    $g = fn ($v) => $v >= 1000 ? number_format($v / 1000, 2, ',', '.').' kg' : number_format($v, 0, ',', '.').' g';
    $pct = fn ($p) => rtrim(rtrim(number_format($p, 1, ',', '.'), '0'), ',').' %';
    $ok = fn (bool $v) => $v ? '<span class="ok">✓</span>' : '<span class="bad">✗</span>';
@endphp
<x-print.layout
    title="Warenweg / Rückverfolgung"
    :docType="$docType"
    :subject="$subjectType.': '.$subjectLabel"
    :period="$period"
    :business="$business"
    :printedAt="$printedAt"
>
    {{-- Compliance flags always at the top --}}
    @if (! empty($flags))
        <div class="callout warn">
            <div class="title">{{ count($flags) }} Auffälligkeit(en) festgestellt</div>
            <ul>
                @foreach ($flags as $flag)
                    <li>{{ $flag }}</li>
                @endforeach
            </ul>
        </div>
    @else
        <div class="callout ok-box">Keine Auffälligkeiten — alle geprüften Punkte erfüllt.</div>
    @endif

    @switch($mode)

        {{-- ============ Gebinde / Charge ============ --}}
        @case('container')
            @forelse ($rows as $row)
                <div class="avoid-break" style="margin-bottom:20px;">
                    <div class="section-title">
                        {{ $row['material'] }} · Charge {{ $row['charge'] }}
                        <span class="muted">· Gebinde-ID {{ $row['container_id'] }}</span>
                        @if (! $row['bio']) <span class="bad">· KONVENTIONELL</span> @endif
                        @if ($row['emptied']) <span class="muted">· geleert/verworfen</span> @endif
                    </div>

                    <table class="kv" style="margin-bottom:10px;">
                        <tr>
                            <td class="k">Lieferant</td><td>{{ $row['supplier'] ?? '—' }}</td>
                            <td class="k">Lieferdatum</td><td>{{ $row['delivery_date']?->format('d.m.Y') ?? '—' }}</td>
                        </tr>
                        <tr>
                            <td class="k">Kontrollstelle</td><td>{{ $row['inspector'] ?? '—' }}</td>
                            <td class="k">Kontrollstellen-Nr.</td><td>{!! $row['oeko_code'] ? e($row['oeko_code']) : '<span class="bad">fehlt</span>' !!}</td>
                        </tr>
                        <tr>
                            <td class="k">Spezifikation</td><td>{{ $row['specification'] }} · {{ $row['size'] }}</td>
                            <td class="k">Freigabe</td><td>{!! $row['released'] ? '<span class="ok">freigegeben</span>' : '<span class="bad">nicht freigegeben</span>' !!}</td>
                        </tr>
                        <tr>
                            <td class="k">MHD</td><td>{{ $row['bestbefore']?->format('d.m.Y') ?? '—' }}</td>
                            <td class="k">Dokumente</td>
                            <td>@foreach ($row['documents'] as $doc => $present)<span class="{{ $present ? 'ok' : 'bad' }}">{{ $present ? '✓' : '✗' }} {{ $doc }}</span>@if (! $loop->last) &nbsp;&nbsp; @endif @endforeach</td>
                        </tr>
                    </table>

                    <div class="mini-title">Mengenbilanz Gebinde</div>
                    <table style="margin-bottom:10px;">
                        <thead>
                            <tr><th class="num">Eingang</th><th class="num">Verbraucht</th><th class="num">Verlust</th><th class="num">Restbestand</th></tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="num">{{ $g($row['balance']['total']) }}</td>
                                <td class="num">{{ $g($row['balance']['used']) }}</td>
                                <td class="num">{{ $g($row['balance']['trashed']) }}</td>
                                <td class="num" style="font-weight:700;">{{ $g($row['balance']['free']) }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <x-print.checklist :checks="$row['checks']" />

                    @if ($row['usage']->isNotEmpty())
                        <div class="mini-title">Verwendung</div>
                        <table>
                            <thead>
                                <tr>
                                    <th>Produkt</th>
                                    <th>Charge</th>
                                    <th>Datum</th>
                                    <th class="num">Stück</th>
                                    <th class="num">Anteil</th>
                                    <th class="num">Entnommen</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($row['usage'] as $use)
                                    <tr>
                                        <td>{{ $use['product'] }}@if ($use['sizes']) <span class="muted">· {{ $use['sizes'] }} g</span>@endif</td>
                                        <td class="mono">{{ $use['charge'] }}</td>
                                        <td>{{ $use['date']?->format('d.m.Y') ?? '—' }}</td>
                                        <td class="num">{{ $use['count'] }}</td>
                                        <td class="num">{{ $pct($use['percentage']) }}</td>
                                        <td class="num">{{ $g($use['grams']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="sum-row">
                                    <td colspan="3">Summe</td>
                                    <td class="num">{{ $row['usage']->sum('count') }}</td>
                                    <td class="num"></td>
                                    <td class="num">{{ $g($row['usage']->sum('grams')) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    @else
                        <div class="muted" style="font-style:italic; margin-top:6px;">Noch nicht in einem Ansatz verwendet.</div>
                    @endif
                </div>
            @empty
                <p class="muted">Keine Daten für diese Auswahl.</p>
            @endforelse
            @break

        {{-- ============ Lieferung ============ --}}
        @case('delivery')
            @if ($header)
                <table class="kv" style="margin:14px 0 6px;">
                    <tr>
                        <td class="k">Lieferant</td><td>{{ $header['supplier'] ?? '—' }}</td>
                        <td class="k">Lieferdatum</td><td>{{ $header['delivery_date']?->format('d.m.Y') ?? '—' }}</td>
                    </tr>
                    <tr>
                        <td class="k">Kontrollstelle</td><td>{{ $header['inspector'] ?? '—' }}</td>
                        <td class="k">Kontrollstellen-Nr.</td><td>{!! $header['oeko_code'] ? e($header['oeko_code']) : '<span class="bad">fehlt</span>' !!}</td>
                    </tr>
                    <tr>
                        <td class="k">Freigabe</td><td>{!! $header['released'] ? '<span class="ok">freigegeben</span>' : '<span class="bad">nicht freigegeben</span>' !!}</td>
                        <td class="k">Dokumente</td>
                        <td>@foreach ($header['documents'] as $doc => $present)<span class="{{ $present ? 'ok' : 'bad' }}">{{ $present ? '✓' : '✗' }} {{ $doc }}</span>@if (! $loop->last) &nbsp;&nbsp; @endif @endforeach</td>
                    </tr>
                </table>

                <x-print.checklist :checks="$checks" />
            @endif

            <div class="section-title">Gelieferte Gebinde ({{ $containers->count() }})</div>
            <table>
                <thead><tr><th>Rohstoff</th><th>Charge</th><th>Spezifikation</th><th class="num">Menge</th><th>MHD</th></tr></thead>
                <tbody>
                    @foreach ($containers as $container)
                        <tr>
                            <td>{{ $container['material'] }} @if (! $container['bio']) <span class="bad">(konv.)</span> @endif</td>
                            <td class="mono">{{ $container['charge'] }}</td>
                            <td>{{ $container['specification'] }}</td>
                            <td class="num">{{ $container['size'] }}</td>
                            <td>{{ $container['bestbefore']?->format('d.m.Y') ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @break

        {{-- ============ Lieferant ============ --}}
        @case('supplier')
            <div class="section-title">Lieferungen ({{ $deliveries->count() }})</div>
            <table>
                <thead><tr><th>Lieferdatum</th><th>Kontr.-Nr.</th><th class="num">Gebinde</th><th>Freigabe</th><th>Zertifikat</th></tr></thead>
                <tbody>
                    @forelse ($deliveries as $delivery)
                        <tr>
                            <td>{{ $delivery['delivery_date']?->format('d.m.Y') ?? '—' }}</td>
                            <td>{!! $delivery['oeko_code'] ? e($delivery['oeko_code']) : '<span class="bad">fehlt</span>' !!}</td>
                            <td class="num">{{ $delivery['containers'] }}</td>
                            <td>{!! $ok($delivery['released']) !!}</td>
                            <td>{!! $ok($delivery['certificate']) !!}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="muted">Keine Lieferungen im Zeitraum.</td></tr>
                    @endforelse
                </tbody>
            </table>
            @break

        {{-- ============ Rohstoff ============ --}}
        @case('item')
            <table class="kv" style="margin:14px 0 6px;">
                <tr>
                    <td class="k">Rohstoff</td><td>{{ $subjectLabel }}</td>
                    <td class="k">Aktueller Bestand</td><td>{{ $stock }}</td>
                </tr>
                <tr>
                    <td class="k">Gebinde</td><td>{{ $containers->count() }}</td>
                    <td class="k">In Produkten</td><td>{{ $products->count() }}</td>
                </tr>
            </table>

            <div class="section-title">Gebinde dieses Rohstoffs</div>
            <table>
                <thead><tr><th>Charge</th><th>Lieferant</th><th>Kontr.-Nr.</th><th>Lieferdatum</th><th class="num">Menge</th><th>Freigabe</th></tr></thead>
                <tbody>
                    @forelse ($containers as $container)
                        <tr>
                            <td class="mono">{{ $container['charge'] }}</td>
                            <td>{{ $container['supplier'] ?? '—' }}</td>
                            <td>{!! $container['oeko_code'] ? e($container['oeko_code']) : '<span class="bad">fehlt</span>' !!}</td>
                            <td>{{ $container['delivery_date']?->format('d.m.Y') ?? '—' }}</td>
                            <td class="num">{{ $container['size'] }}</td>
                            <td>{!! $ok($container['released']) !!}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="muted">Keine Gebinde im Zeitraum.</td></tr>
                    @endforelse
                </tbody>
            </table>

            <div class="section-title">Verwendet in Produkten</div>
            <table>
                <thead><tr><th>Produkt</th></tr></thead>
                <tbody>
                    @forelse ($products as $p)
                        <tr><td>{{ $p['product'] }}</td></tr>
                    @empty
                        <tr><td class="muted">Noch nicht verwendet.</td></tr>
                    @endforelse
                </tbody>
            </table>
            @break

        {{-- ============ Produkt / Variante ============ --}}
        @case('product')
            <table class="kv" style="margin:14px 0 6px;">
                <tr>
                    <td class="k">Produkt</td><td>{{ $subjectLabel }}</td>
                    <td class="k">Typ</td><td>{{ $compound ? 'Mischung' : 'Einzelrohstoff' }}</td>
                </tr>
            </table>

            @if ($recipe->isNotEmpty())
                <div class="section-title">Rezeptur</div>
                <table>
                    <thead><tr><th>Rohstoff</th><th class="num">Anteil</th></tr></thead>
                    <tbody>
                        @foreach ($recipe as $line)
                            <tr><td>{{ $line['material'] }}</td><td class="num">{{ $pct($line['percentage']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @if ($variants->isNotEmpty())
                <div class="section-title">Varianten</div>
                <table>
                    <thead><tr><th class="num">Größe</th><th>SKU</th><th class="num">Ansätze</th></tr></thead>
                    <tbody>
                        @foreach ($variants as $v)
                            <tr><td class="num">{{ $v['size'] }} g</td><td>{{ $v['sku'] ?: '—' }}</td><td class="num">{{ $v['batches'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @include('print.partials.warenweg-batches', ['batches' => $batches])
            @break

        {{-- ============ Ansatz / Abfüllung ============ --}}
        @case('batch')
            @include('print.partials.warenweg-batches', ['batches' => $batches])
            @break

    @endswitch

    {{-- Physical-check signature --}}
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
