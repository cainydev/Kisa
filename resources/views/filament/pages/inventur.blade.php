@php
    use App\Domain\Stock\Enums\LotStatus;
    use Illuminate\Support\Js;
    use Illuminate\Support\Number;

    $containerRows = $this->containerRows;
    $packagingRows = $this->packagingRows;
    $expected = collect($containerRows)->pluck('expected', 'key')->merge(collect($packagingRows)->pluck('expected', 'key'));
    $quantity = fn (float $value, string $unit): string => Number::format($value, maxPrecision: $unit === 'g' ? 1 : 0, locale: 'de').' '.$unit;
@endphp

<x-filament-panels::page>
    <div
        wire:key="inventur-{{ $this->generation }}"
        class="flex flex-col gap-6"
        x-data="{
            tab: 'containers',
            material: '',
            supplier: '',
            search: '',
            onlyChanged: false,
            showEmpty: false,
            expected: @js($expected),
            parse(value) {
                if (value === null || value === undefined) return null
                let text = String(value).replace(/\s/g, '')
                if (text === '') return null
                if (text.includes(',')) text = text.replace(/\./g, '').replace(',', '.')
                if (! /^\d+(\.\d+)?$/.test(text)) return NaN
                return Number(text)
            },
            counted(key) { return this.parse(this.$wire.counts[key]) },
            isCounted(key) { const counted = this.counted(key); return counted !== null && ! Number.isNaN(counted) },
            diff(key) { return this.isCounted(key) ? Math.round((this.counted(key) - this.expected[key]) * 1000) / 1000 : null },
            changes(key) { return this.isCounted(key) && (this.diff(key) !== 0 || (key.startsWith('c') && this.counted(key) === 0)) },
            unit(key) { return key.startsWith('p') ? 'Stk.' : 'g' },
            format(value, key, signed = false) {
                const text = new Intl.NumberFormat('de-DE', { maximumFractionDigits: this.unit(key) === 'g' ? 1 : 0 }).format(Math.abs(value))
                const sign = value > 0 ? (signed ? '+' : '') : (value < 0 ? '−' : '')
                return sign + text + ' ' + this.unit(key)
            },
            tone(key) {
                const counted = this.counted(key)
                if (counted === null) return 'untouched'
                if (Number.isNaN(counted)) return 'invalid'
                if (key.startsWith('c') && counted === 0) return 'close'
                const diff = this.diff(key)
                return diff === 0 ? 'equal' : (diff > 0 ? 'plus' : 'minus')
            },
            label(key) {
                switch (this.tone(key)) {
                    case 'invalid': return 'Ungültig'
                    case 'close': return this.format(-this.expected[key], key, true) + ' (wird geschlossen)'
                    case 'equal': return '✓ 0 ' + this.unit(key)
                    case 'plus':
                    case 'minus': return this.format(this.diff(key), key, true)
                    default: return '—'
                }
            },
            confirm(key) {
                this.$wire.$set('counts.' + key, String(this.expected[key]).replace('.', ','), false)
                this.$nextTick(() => this.focusNext(this.$root.querySelector('[data-count-input=' + key + ']')))
            },
            stats(prefix) {
                const keys = Object.keys(this.expected).filter((key) => key.startsWith(prefix))
                const counted = keys.filter((key) => this.isCounted(key))
                const changed = counted.filter((key) => this.changes(key))
                const delta = changed.reduce((sum, key) => sum + this.diff(key), 0)
                return { total: keys.length, counted: counted.length, changed: changed.length, delta: Math.round(delta * 1000) / 1000 }
            },
            get anyEntered() { return Object.keys(this.expected).some((key) => this.counted(key) !== null) },
            visible(key, materialId, supplierId, haystack) {
                if (this.material !== '' && String(materialId) !== this.material) return false
                if (this.supplier !== '' && String(supplierId) !== this.supplier) return false
                if (this.search !== '' && ! haystack.includes(this.search.toLowerCase().trim())) return false
                if (this.onlyChanged && ! this.changes(key)) return false
                if (! this.showEmpty && key.startsWith('c') && this.expected[key] === 0 && this.counted(key) === null) return false
                return true
            },
            focusNext(input) {
                const inputs = [...this.$root.querySelectorAll('[data-count-input]')].filter((el) => el.offsetParent !== null)
                const next = inputs[inputs.indexOf(input) + 1]
                if (next) { next.focus(); next.select() } else { input?.blur() }
            },
        }"
    >
        <x-filament::tabs class="w-full">
            <x-filament::tabs.item alpine-active="tab === 'containers'" x-on:click="tab = 'containers'" icon="heroicon-m-shopping-bag" :badge="count($containerRows)">
                Gebinde
            </x-filament::tabs.item>
            <x-filament::tabs.item alpine-active="tab === 'packaging'" x-on:click="tab = 'packaging'" icon="heroicon-m-archive-box" :badge="count($packagingRows)">
                Verpackung
            </x-filament::tabs.item>
        </x-filament::tabs>

        @foreach (['containers' => ['rows' => $containerRows, 'unit' => 'g', 'prefix' => 'c'], 'packaging' => ['rows' => $packagingRows, 'unit' => 'Stk.', 'prefix' => 'p']] as $tab => $list)
            <x-filament::section
                x-show="tab === '{{ $tab }}'"
                x-cloak
                class="[&_.fi-section-content]:p-0 overflow-clip"
            >
                <div @class([
                    'grid items-center gap-3 border-b border-gray-200 px-4 py-4 sm:px-6 dark:border-white/10',
                    'md:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.5fr)_auto]' => $tab === 'containers',
                    'md:grid-cols-[minmax(0,1fr)_auto]' => $tab !== 'containers',
                ])>
                    @if ($tab === 'containers')
                        <x-filament::input.wrapper>
                            <x-filament::input.select x-model="material" aria-label="Rohstoff">
                                <option value="">Alle Rohstoffe</option>
                                @foreach ($this->materialOptions() as $option)
                                    <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>

                        <x-filament::input.wrapper>
                            <x-filament::input.select x-model="supplier" aria-label="Lieferant">
                                <option value="">Alle Lieferanten</option>
                                @foreach ($this->supplierOptions() as $option)
                                    <option value="{{ $option['id'] }}">{{ $option['name'] }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    @endif

                    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                        <x-filament::input
                            type="search"
                            x-model.debounce.150ms="search"
                            :placeholder="$tab === 'containers' ? 'Charge, Rohstoff, Spezifikation' : 'Artikel suchen'"
                            aria-label="Suche"
                        />
                    </x-filament::input.wrapper>

                    <div class="flex flex-wrap items-center gap-x-6 gap-y-2 md:justify-end">
                        <label class="inline-flex items-center gap-x-2 whitespace-nowrap text-sm font-medium text-gray-950 dark:text-white">
                            <x-filament::input.checkbox x-model="onlyChanged" />
                            Nur geänderte
                        </label>

                        @if ($tab === 'containers')
                            <label class="inline-flex items-center gap-x-2 whitespace-nowrap text-sm font-medium text-gray-950 dark:text-white">
                                <x-filament::input.checkbox x-model="showEmpty" />
                                Auch 0 g anzeigen
                            </label>
                        @endif
                    </div>
                </div>

                @if ($list['rows'] === [])
                    <x-filament::empty-state
                        :contained="false"
                        :icon="$tab === 'containers' ? 'heroicon-o-shopping-bag' : 'heroicon-o-archive-box'"
                    >
                        <x-slot name="heading">
                            {{ $tab === 'containers' ? 'Keine offenen Gebinde' : 'Noch keine Verpackungsartikel' }}
                        </x-slot>
                        @if ($tab === 'packaging')
                            <x-slot name="description">
                                Verpackung wird unter Rohstoffe › Verpackung angelegt.
                            </x-slot>
                        @endif
                    </x-filament::empty-state>
                @else
                    <div class="overflow-x-auto">
                        <x-table>
                            <x-table.head>
                                <x-table.th class="fi-growable">{{ $tab === 'containers' ? 'Rohstoff' : 'Artikel' }}</x-table.th>
                                @if ($tab === 'containers')
                                    <x-table.th>Charge</x-table.th>
                                    <x-table.th>MHD</x-table.th>
                                @endif
                                <x-table.th class="fi-align-end">Soll</x-table.th>
                                <x-table.th>Gezählt</x-table.th>
                                <x-table.th class="fi-align-end">Differenz</x-table.th>
                                <x-table.th class="w-px"><span class="sr-only">Bestätigen</span></x-table.th>
                            </x-table.head>

                            <x-table.body>
                                @foreach ($list['rows'] as $row)
                                    @php
                                        $key = $row['key'];
                                        $haystack = mb_strtolower(($row['charge'] ?? '').' '.$row['item'].' '.$row['specification']);
                                        $jsKey = Js::from($key);
                                        $visible = 'visible('.Js::from($key).', '.Js::from($row['item_id'] ?? null).', '.Js::from($row['supplier_id'] ?? null).', '.Js::from($haystack).')';
                                    @endphp
                                    <x-table.tr
                                        wire:key="count-{{ $key }}"
                                        x-show="{{ $visible }}"
                                    >
                                        <x-table.td class="align-middle">
                                            <div class="grid min-w-40 gap-y-0.5 px-3 py-3">
                                                <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $row['item'] }}</span>
                                                @if (filled($row['specification']))
                                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $row['specification'] }}</span>
                                                @endif
                                            </div>
                                        </x-table.td>

                                        @if ($tab === 'containers')
                                            <x-table.td class="align-middle">
                                                <div class="flex flex-wrap items-center gap-1.5 px-3 py-3">
                                                    <x-filament::badge icon="heroicon-s-hashtag" color="gray" class="tabular-nums">
                                                        {{ $row['charge'] }}
                                                    </x-filament::badge>
                                                    @if ($row['lot_status'] instanceof LotStatus && $row['lot_status'] !== LotStatus::Unrestricted)
                                                        <x-filament::badge :color="$row['lot_status']->color()">
                                                            {{ $row['lot_status']->label() }}
                                                        </x-filament::badge>
                                                    @endif
                                                </div>
                                            </x-table.td>
                                            <x-table.td class="align-middle">
                                                <div class="px-3 py-3">
                                                    @if (filled($row['bestbefore']))
                                                        <x-filament::badge :color="$row['expired'] ? 'danger' : 'gray'" icon="heroicon-s-calendar" class="tabular-nums">
                                                            {{ $row['bestbefore'] }}
                                                        </x-filament::badge>
                                                    @endif
                                                </div>
                                            </x-table.td>
                                        @endif

                                        <x-table.td class="align-middle">
                                            <div class="whitespace-nowrap px-3 py-3 text-end text-sm tabular-nums text-gray-950 dark:text-white">
                                                {{ $quantity($row['expected'], $list['unit']) }}
                                            </div>
                                        </x-table.td>

                                        <x-table.td class="align-middle">
                                            <div class="w-40 px-3 py-3">
                                                <x-filament::input.wrapper :suffix="$list['unit']">
                                                    <x-filament::input
                                                        type="text"
                                                        inputmode="decimal"
                                                        autocomplete="off"
                                                        placeholder="—"
                                                        class="text-end tabular-nums"
                                                        wire:model="counts.{{ $key }}"
                                                        data-count-input="{{ $key }}"
                                                        aria-label="Gezählt: {{ $row['item'] }}"
                                                        x-on:focus="$el.select()"
                                                        x-on:keydown.enter.prevent="focusNext($el)"
                                                    />
                                                </x-filament::input.wrapper>
                                            </div>
                                        </x-table.td>

                                        <x-table.td class="align-middle">
                                            <div class="flex min-w-44 justify-end px-3 py-3 tabular-nums">
                                                <x-filament::badge color="gray" x-show="tone({{ $jsKey }}) === 'untouched'">—</x-filament::badge>
                                                <x-filament::badge color="success" x-show="['plus', 'equal'].includes(tone({{ $jsKey }}))" x-cloak>
                                                    <span x-text="label({{ $jsKey }})"></span>
                                                </x-filament::badge>
                                                <x-filament::badge color="warning" x-show="tone({{ $jsKey }}) === 'minus'" x-cloak>
                                                    <span x-text="label({{ $jsKey }})"></span>
                                                </x-filament::badge>
                                                <x-filament::badge color="danger" x-show="['close', 'invalid'].includes(tone({{ $jsKey }}))" x-cloak>
                                                    <span x-text="label({{ $jsKey }})"></span>
                                                </x-filament::badge>
                                            </div>
                                        </x-table.td>

                                        <x-table.td class="align-middle">
                                            <div class="flex items-center px-2 py-3">
                                                <x-filament::icon-button
                                                    icon="heroicon-m-check"
                                                    color="gray"
                                                    label="Sollbestand bestätigen"
                                                    tooltip="Sollbestand bestätigen"
                                                    x-show="tone({{ $jsKey }}) !== 'equal'"
                                                    x-on:click="confirm({{ $jsKey }})"
                                                />
                                                <x-filament::icon-button
                                                    icon="heroicon-m-check"
                                                    color="success"
                                                    label="Sollbestand bestätigt"
                                                    tooltip="Sollbestand bestätigt"
                                                    x-show="tone({{ $jsKey }}) === 'equal'"
                                                    x-cloak
                                                    x-on:click="confirm({{ $jsKey }})"
                                                />
                                            </div>
                                        </x-table.td>
                                    </x-table.tr>
                                @endforeach
                            </x-table.body>
                        </x-table>
                    </div>
                @endif

                <x-slot:footer>
                    <div class="flex flex-wrap items-center justify-between gap-3" x-data="{ get s() { return stats('{{ $list['prefix'] }}') } }">
                        <p class="text-sm tabular-nums text-gray-500 dark:text-gray-400">
                            <span x-text="s.counted"></span> von <span x-text="s.total"></span> gezählt
                            · <span x-text="s.changed"></span> <span x-text="s.changed === 1 ? 'Anpassung' : 'Anpassungen'"></span>
                            · Differenz gesamt:
                            <span class="font-medium text-gray-950 dark:text-white" x-text="s.delta === 0 ? '±0 {{ $list['unit'] }}' : format(s.delta, '{{ $list['prefix'] }}', true)"></span>
                        </p>

                        <x-filament::button
                            color="gray"
                            size="sm"
                            icon="heroicon-m-arrow-uturn-left"
                            wire:click="clearCounts"
                            x-show="anyEntered"
                            x-cloak
                        >
                            Eingaben zurücksetzen
                        </x-filament::button>
                    </div>
                </x-slot:footer>
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
