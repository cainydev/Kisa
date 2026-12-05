{{-- What a container holds: wasted, used elsewhere, drawn by this mix, and
     still free. Exact-pixel water-filling keeps every visible label unclipped
     and every animation frame mathematically locked to 100% track width. --}}
@props([
    'total',
    'trashed' => 0,
    'used' => 0,
    'draw' => 0,
    'free' => 0,
    'reactiveSource' => null,
])

@php
    $locale = str_replace('_', '-', app()->getLocale());
    $formatGrams = static function (float $value) use ($locale): string {
        if ($value <= 0.0005) {
            return '';
        }

        $rounded = round($value, 1);
        $display = $rounded < 0.1 ? 0.1 : $rounded;
        $isWhole = abs($display - round($display)) < 0.05;

        return \Illuminate\Support\Number::format(
            $isWhole ? round($display) : $display,
            maxPrecision: $isWhole ? 0 : 1,
            locale: $locale,
        ).' g';
    };

    $initial = [
        (float) max(0, $trashed),
        (float) max(0, $used),
        (float) max(0, $draw),
        (float) max(0, $free),
    ];
    $totalValue = max((float) $total, array_sum($initial), 1.0);

    $segments = [
        ['key' => 'trashed', 'value' => $initial[0], 'color' => 'danger', 'icon' => 'heroicon-s-trash'],
        ['key' => 'used', 'value' => $initial[1], 'color' => 'warning', 'icon' => 'heroicon-s-x-mark'],
        ['key' => 'draw', 'value' => $initial[2], 'color' => 'info', 'icon' => 'heroicon-s-arrow-down-tray'],
        ['key' => 'free', 'value' => $initial[3], 'color' => 'success', 'icon' => 'heroicon-s-check'],
    ];

    $shown = collect($segments)->keys()->filter(fn (int $index): bool => $segments[$index]['value'] > 0.0005);
    $first = $shown->first();
    $last = $shown->last();
@endphp

<div
    @if ($reactiveSource)
        wire:ignore
        x-effect="applyValues({{ $reactiveSource }})"
    @endif
    x-data="{
        locale: @js($locale),
        values: @js($initial),
        display: @js($initial),
        active: @js(array_map(fn (float $v): bool => $v > 0.0005, $initial)),
        widths: [0, 0, 0, 0],
        gaps: [0, 0, 0, 0],
        radii: [
            { l: @js($first === 0 ? '0.375rem' : '0.1875rem'), r: @js($last === 0 ? '0.375rem' : '0.1875rem') },
            { l: @js($first === 1 ? '0.375rem' : '0.1875rem'), r: @js($last === 1 ? '0.375rem' : '0.1875rem') },
            { l: @js($first === 2 ? '0.375rem' : '0.1875rem'), r: @js($last === 2 ? '0.375rem' : '0.1875rem') },
            { l: @js($first === 3 ? '0.375rem' : '0.1875rem'), r: @js($last === 3 ? '0.375rem' : '0.1875rem') },
        ],
        trackWidth: 0,
        ready: false,
        animated: false,
        resizing: false,
        observer: null,
        fmtInt: null,
        fmtDec: null,

        init() {
            this.fmtInt = new Intl.NumberFormat(this.locale, { maximumFractionDigits: 0 });
            this.fmtDec = new Intl.NumberFormat(this.locale, { maximumFractionDigits: 1 });

            this.trackWidth = this.$el.clientWidth;
            if (this.trackWidth > 0) {
                this.ready = true;
                this.layout();
            }

            this.$nextTick(() => {
                this.trackWidth = this.$el.clientWidth;
                if (this.trackWidth > 0) {
                    this.ready = true;
                    this.layout();
                }
                requestAnimationFrame(() => {
                    requestAnimationFrame(() => {
                        this.animated = true;
                    });
                });
            });

            if (typeof ResizeObserver !== 'undefined') {
                this.observer = new ResizeObserver((entries) => {
                    const width = entries[0]?.contentRect?.width ?? this.$el.clientWidth;
                    if (width <= 0 || Math.abs(width - this.trackWidth) < 1) {
                        return;
                    }
                    this.resizing = true;
                    this.trackWidth = width;
                    this.ready = true;
                    this.layout();
                    requestAnimationFrame(() => {
                        this.resizing = false;
                    });
                });
                this.observer.observe(this.$el);
            }
        },

        destroy() {
            this.observer?.disconnect();
        },

        applyValues(source) {
            if (!source) {
                return;
            }
            const next = [
                Math.max(0, Number(source.trashed ?? 0)),
                Math.max(0, Number(source.used ?? 0)),
                Math.max(0, Number(source.draw ?? 0)),
                Math.max(0, Number(source.free ?? 0)),
            ];
            const changed = next.some((v, i) => Math.abs(v - this.values[i]) > 0.0005);
            if (!changed) {
                return;
            }
            this.values = next;
            this.active = next.map((v) => v > 0.0005);
            this.display = next.map((v, i) => (v > 0.0005 ? v : this.display[i]));
            this.$nextTick(() => {
                this.trackWidth = this.$el.clientWidth || this.trackWidth;
                if (this.trackWidth > 0) {
                    this.ready = true;
                    this.layout();
                }
            });
        },

        label(index) {
            const value = this.display[index];
            if (!Number.isFinite(value) || value <= 0.0005) {
                return '';
            }
            const rounded = Math.round(value * 10) / 10;
            const shown = rounded < 0.1 ? 0.1 : rounded;
            const isWhole = Math.abs(shown - Math.round(shown)) < 0.05;
            return (isWhole ? this.fmtInt.format(Math.round(shown)) : this.fmtDec.format(shown)) + ' g';
        },

        layout() {
            const totalPx = Math.floor(this.trackWidth);
            if (totalPx <= 0) {
                return;
            }

            const activeIdx = [0, 1, 2, 3].filter((i) => this.active[i]);
            if (activeIdx.length === 0) {
                this.widths = [0, 0, 0, 0];
                this.gaps = [0, 0, 0, 0];
                return;
            }

            const gap = 4;
            const totalGap = Math.max(0, activeIdx.length - 1) * gap;
            const usable = Math.max(0, totalPx - totalGap);

            const floors = [0, 0, 0, 0];
            for (const i of activeIdx) {
                const ref = this.$refs['content_' + i];
                const measured = ref ? Math.ceil(ref.offsetWidth) + 2 : 64;
                floors[i] = Math.max(measured, 44);
            }

            const sumFloors = activeIdx.reduce((sum, i) => sum + floors[i], 0);
            const nextWidths = [0, 0, 0, 0];

            if (sumFloors >= usable) {
                let assigned = 0;
                activeIdx.forEach((i, pos) => {
                    if (pos === activeIdx.length - 1) {
                        nextWidths[i] = Math.max(0, usable - assigned);
                    } else {
                        const w = Math.floor((floors[i] / sumFloors) * usable);
                        nextWidths[i] = w;
                        assigned += w;
                    }
                });
            } else {
                let remainingPx = usable;
                let remainingVal = activeIdx.reduce((sum, i) => sum + this.values[i], 0) || 1;
                const locked = new Set();

                let changed = true;
                while (changed) {
                    changed = false;
                    for (const i of activeIdx) {
                        if (locked.has(i)) {
                            continue;
                        }
                        const share = (this.values[i] / remainingVal) * remainingPx;
                        if (share < floors[i]) {
                            nextWidths[i] = floors[i];
                            locked.add(i);
                            remainingPx -= floors[i];
                            remainingVal -= this.values[i];
                            changed = true;
                        }
                    }
                }

                const unlocked = activeIdx.filter((i) => !locked.has(i));
                let assigned = 0;
                unlocked.forEach((i, pos) => {
                    if (pos === unlocked.length - 1) {
                        nextWidths[i] = Math.max(0, remainingPx - assigned);
                    } else {
                        const w = Math.round((this.values[i] / remainingVal) * remainingPx);
                        nextWidths[i] = w;
                        assigned += w;
                    }
                });
            }

            const first = activeIdx[0];
            const last = activeIdx[activeIdx.length - 1];
            const nextGaps = [0, 0, 0, 0];
            const nextRadii = this.radii.map((r) => ({ ...r }));

            for (const i of activeIdx) {
                nextGaps[i] = i === first ? 0 : gap;
                nextRadii[i] = {
                    l: i === first ? '0.375rem' : '0.1875rem',
                    r: i === last ? '0.375rem' : '0.1875rem',
                };
            }

            this.widths = nextWidths;
            this.gaps = nextGaps;
            this.radii = nextRadii;
        },

        segStyle(i) {
            if (!this.ready) {
                return null;
            }
            return {
                flex: '0 0 auto',
                minWidth: '0px',
                width: this.widths[i] + 'px',
                marginLeft: this.gaps[i] + 'px',
            };
        },

        pillStyle(i) {
            return {
                borderTopLeftRadius: this.radii[i].l,
                borderBottomLeftRadius: this.radii[i].l,
                borderTopRightRadius: this.radii[i].r,
                borderBottomRightRadius: this.radii[i].r,
                opacity: this.active[i] ? 1 : 0,
            };
        },
    }"
    x-bind:class="{ 'cab-ready': ready, 'cab-animated': animated, 'cab-resizing': resizing }"
    {{ $attributes->class('cab-track') }}
>
    @foreach ($segments as $index => $segment)
        @php
            $visible = $segment['value'] > 0.0005;
            $ssrFlex = $visible ? max(round(($segment['value'] / $totalValue) * 1000), 1).' 1 0%' : '0 0 0px';
            $ssrMinW = $visible ? 'max-content' : '0px';
            $ssrGap = ($visible && $index !== $first) ? '4px' : '0px';
        @endphp
        <div
            class="cab-seg"
            style="flex: {{ $ssrFlex }}; min-width: {{ $ssrMinW }}; margin-left: {{ $ssrGap }};"
            x-bind:style="segStyle({{ $index }})"
        >
            <x-filament::badge
                :color="$segment['color']"
                class="cab-pill"
                x-bind:class="active[{{ $index }}] ? 'is-active' : 'is-inactive'"
                x-bind:style="pillStyle({{ $index }})"
            >
                <span
                    class="cab-content"
                    x-ref="content_{{ $index }}"
                    x-bind:class="active[{{ $index }}] ? 'is-active' : 'is-inactive'"
                >
                    <x-filament::icon :icon="$segment['icon']" class="size-3.5 shrink-0"/>
                    <span class="tabular-nums" x-text="label({{ $index }})">{{ $formatGrams($segment['value']) }}</span>
                </span>
            </x-filament::badge>
        </div>
    @endforeach

    <div
        x-show="ready && !active.some(Boolean)"
        x-cloak
        class="flex h-full w-full items-center justify-center rounded-md bg-gray-100 text-xs font-medium text-gray-500 ring-1 ring-inset ring-gray-600/10 dark:bg-white/5 dark:text-gray-400 dark:ring-white/10"
    >
        0 g
    </div>
</div>
