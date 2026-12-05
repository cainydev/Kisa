{{-- The Master doesn't talk, he acts. --}}

@php
    use App\Domain\Stock\Support\Thousandths;
    use Filament\Support\Enums\IconPosition;
    use Filament\Support\Icons\Heroicon;
@endphp

{{-- Picks and weighed values flip in the browser on frame 0 so the row, weight
     input, and amount bar animate together; the server snapshot reconciles
     once in-flight requests settle. --}}
<div class="flex flex-col gap-6"
     x-data="{
         itemId: null,
         editable: false,
         required: 0,
         containers: {},
         draws: {},
         pending: 0,

         init() {
             this.syncSnapshot(this.$wire.pickerSnapshot, true);
             this.$watch('JSON.stringify($wire.pickerSnapshot)', () => {
                 this.syncSnapshot(this.$wire.pickerSnapshot, false);
             });
         },

         syncSnapshot(snap, force) {
             if (!snap) {
                 return;
             }

             const switched = snap.itemId !== this.itemId;
             if (switched) {
                 this.pending = 0;
             }

             this.itemId = snap.itemId;
             this.editable = Boolean(snap.editable);
             this.required = Number(snap.required ?? 0);
             this.containers = Object.assign({}, snap.containers ?? {});

             if (force || switched || this.pending === 0) {
                 const nextDraws = Object.assign({}, snap.draws ?? {});
                 if (!this.sameMap(this.draws, nextDraws)) {
                     this.draws = nextDraws;
                 }
             }
         },

         sameMap(a, b) {
             const keysA = Object.keys(a);
             const keysB = Object.keys(b);
             if (keysA.length !== keysB.length) {
                 return false;
             }
             return keysA.every((k) => Number(a[k]) === Number(b[k]));
         },

         picked(id) {
             return this.draws[String(id)] !== undefined;
         },

         pick(id) {
             if (!this.editable) {
                 return;
             }

             const key = String(id);
             const next = { ...this.draws };

             if (next[key] !== undefined) {
                 delete next[key];
             } else {
                 const allocated = Object.values(next).reduce((sum, val) => sum + Number(val), 0);
                 let remaining = this.required - allocated;

                 if (remaining <= 0) {
                     for (const existing of Object.keys(next)) {
                         delete next[existing];
                     }
                     remaining = this.required;
                 }

                 const available = Number(this.containers[key]?.availableT ?? 0);
                 const take = Math.min(available, remaining);

                 if (take <= 0) {
                     this.$wire.toggle(id);
                     return;
                 }

                 next[key] = take;
             }

             this.draws = next;
             this.$wire.pickedIds = Object.keys(next).map(Number);
             this.pending++;

             this.$wire.toggle(id).finally(() => {
                 this.pending = Math.max(0, this.pending - 1);
                 if (this.pending === 0) {
                     this.syncSnapshot(this.$wire.pickerSnapshot, true);
                 }
             });
         },

         weigh(id, raw, inputEl = null) {
             if (!this.editable) {
                 return;
             }

             const key = String(id);
             if (this.draws[key] === undefined) {
                 return;
             }

             const cleaned = String(raw ?? '').trim();
             const parsed = Number.parseFloat(cleaned.replace(',', '.'));
             if (cleaned === '' || !Number.isFinite(parsed) || parsed <= 0) {
                 if (inputEl) {
                     inputEl.value = this.inputFor(id);
                 }
                 return;
             }

             this.draws = { ...this.draws, [key]: Math.round(parsed * 1000) };

             this.pending++;
             this.$wire.weigh(id, cleaned).finally(() => {
                 this.pending = Math.max(0, this.pending - 1);
                 if (this.pending === 0) {
                     this.syncSnapshot(this.$wire.pickerSnapshot, true);
                 }
             });
         },

         inputFor(id) {
             const thousandths = this.draws[String(id)];
             if (thousandths === undefined) {
                 return '';
             }
             const value = Math.round(Number(thousandths)) / 1000;
             return String(value).replace('.', ',');
         },

         barData(id) {
             const container = this.containers[String(id)];
             if (!container) {
                 return null;
             }
             const thousandths = this.draws[String(id)];
             const draw = this.editable && thousandths !== undefined
                 ? Math.min(Number(container.available), Number(thousandths) / 1000)
                 : 0;

             return {
                 total: Number(container.total),
                 trashed: Number(container.trashed),
                 used: Number(container.used),
                 draw,
                 free: Math.max(0, Number(container.available) - draw),
             };
         },
     }">
    @if ($this->lines->isEmpty())
        <x-filament::section>
            <x-filament::section.heading>Produkt ohne Rezept</x-filament::section.heading>
            <x-filament::section.description>Nichts zu tun hier.</x-filament::section.description>
        </x-filament::section>
    @else
        <x-filament::section class="[&_.fi-section-content]:p-0 overflow-clip">
            <livewire:simple-wizard wire:model.live="itemId"
                                    wire:key="wizard-{{ $batchId }}"
                                    :steps="$this->steps"
                                    :completed-steps="$this->completedSteps"/>

            {{-- Picks show instantly; only a slow material switch fades the table. --}}
            <div class="overflow-x-auto transition-opacity duration-200"
                 wire:loading.delay.class="opacity-50"
                 wire:target="itemId, nextMaterial, previousMaterial">
                <x-table>
                    <x-table.body>
                        @forelse ($this->containers as $row)
                            @php
                                $container = $row['container'];
                                $allocation = $this->allocations->get($container->id);
                                $bar = $this->barFor($row);
                                $mhdExpired = $container->bestbefore->isPast();
                                $mhdTooltip = ($mhdExpired ? 'MHD abgelaufen: ' : 'MHD: ').$container->bestbefore->format('d.m.Y');
                            @endphp
                            <x-table.tr
                                wire:key="container-{{ $itemId }}-{{ $container->id }}-{{ $this->isEditable() ? 'edit' : 'view' }}"
                                :x-on:click="$this->isEditable() ? 'pick('.$container->id.')' : null"
                                x-bind:class="picked({{ $container->id }}) && 'is-picked'"
                                @class([
                                    'kisa-picker-row transition-colors duration-150',
                                    'cursor-pointer select-none hover:bg-gray-50/80 dark:hover:bg-white/[0.03]' => $this->isEditable(),
                                ])>
                                <x-table.td class="align-middle">
                                    <div class="fi-ta-text flex items-center px-3 py-3.5 min-w-max">
                                        <input type="checkbox"
                                               class="fi-checkbox-input pointer-events-none"
                                               tabindex="-1"
                                               aria-label="Gebinde {{ $container->charge }} auswählen"
                                               x-bind:checked="picked({{ $container->id }})"
                                               @checked($allocation !== null)>
                                    </div>
                                </x-table.td>
                                <x-table.td class="align-middle">
                                    <div class="fi-ta-text grid min-w-36 gap-y-0.5 px-3 py-3.5 whitespace-nowrap">
                                        <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $container->item?->name }}</span>
                                        @if (filled($container->specification))
                                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ $container->specification }}</span>
                                        @endif
                                    </div>
                                </x-table.td>
                                <x-table.td class="align-middle">
                                    <div class="fi-ta-text flex items-center px-2 py-3.5 min-w-max">
                                        <x-filament::badge :tooltip="$mhdTooltip"
                                                           :color="$mhdExpired ? 'danger' : 'gray'">
                                            <x-filament::icon icon="heroicon-s-calendar" class="size-4"
                                                              :color="$mhdExpired ? 'danger' : 'gray'"/>
                                        </x-filament::badge>
                                    </div>
                                </x-table.td>
                                <x-table.td class="align-middle">
                                    <div class="fi-ta-text flex items-center px-2 py-3.5 min-w-max">
                                        <x-filament::badge icon="heroicon-s-hashtag" class="tabular-nums">
                                            {{ $container->charge }}
                                        </x-filament::badge>
                                    </div>
                                </x-table.td>
                                <x-table.td class="w-full min-w-[18rem] px-3 py-3.5 align-middle">
                                    <x-container-amount-bar :total="$bar['total']"
                                                            :trashed="$bar['trashed']"
                                                            :used="$bar['used']"
                                                            :draw="$bar['draw']"
                                                            :free="$bar['free']"
                                                            :reactive-source="'barData('.$container->id.')'"/>
                                </x-table.td>
                                <x-table.td class="align-middle">
                                    {{-- Always present, so picking never shifts the table; muted until picked. --}}
                                    <div class="w-40 px-3 py-3.5" x-on:click="picked({{ $container->id }}) && $event.stopPropagation()">
                                        @if ($this->isEditable())
                                            <x-filament::input.wrapper suffix="g"
                                                                       :disabled="$allocation === null"
                                                                       x-bind:class="! picked({{ $container->id }}) && 'opacity-45'"
                                                                       class="transition-opacity duration-150">
                                                <x-filament::input
                                                    type="text"
                                                    inputmode="decimal"
                                                    placeholder="0"
                                                    class="tabular-nums"
                                                    :value="$allocation ? $this->inputValue($allocation) : ''"
                                                    :disabled="$allocation === null"
                                                    x-bind:disabled="! picked({{ $container->id }})"
                                                    x-effect="if ($el !== document.activeElement) { $el.value = inputFor({{ $container->id }}); }"
                                                    x-on:focus="$el.select()"
                                                    x-on:keydown.enter="$el.blur()"
                                                    x-on:keydown.escape="$el.value = inputFor({{ $container->id }}); $el.blur()"
                                                    x-on:change="weigh({{ $container->id }}, $event.target.value, $event.target)"/>
                                            </x-filament::input.wrapper>
                                        @elseif ($allocation !== null)
                                            <x-filament::badge color="success" class="tabular-nums">
                                                {{ $this->grams(Thousandths::parse($allocation->getRawOriginal('actual_quantity'))) }}
                                            </x-filament::badge>
                                        @endif
                                    </div>
                                </x-table.td>
                                <x-table.td class="align-middle">
                                    <div class="flex items-center px-2 py-3.5" x-on:click.stop>
                                        <x-filament::icon-button
                                            tag="a"
                                            icon="heroicon-s-arrow-top-right-on-square"
                                            color="gray"
                                            tooltip="Gebinde öffnen"
                                            :href="route('filament.admin.resources.containers.edit', $container->id)"/>
                                    </div>
                                </x-table.td>
                            </x-table.tr>
                        @empty
                            <x-table.tr>
                                <x-table.td colspan="7">
                                    <p class="px-4 py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                                        Kein freigegebenes Gebinde mit Bestand vorhanden.
                                    </p>
                                </x-table.td>
                            </x-table.tr>
                        @endforelse
                    </x-table.body>
                </x-table>
            </div>

            <x-slot:footer>
                <div class="flex items-center justify-between gap-3">
                    <x-filament::button
                        color="gray"
                        size="sm"
                        wire:click="previousMaterial"
                        :icon="Heroicon::ChevronLeft"
                        @class(['invisible' => $this->isFirstMaterial()])>
                        <span class="hidden sm:inline">Zurück</span>
                    </x-filament::button>

                    <x-container-amount-bar-legend :with-draw="$this->isEditable()"/>

                    <x-filament::button
                        :color="$this->isEditable() && $this->isCurrentMaterialCompleted() ? 'primary' : 'gray'"
                        size="sm"
                        wire:click="nextMaterial"
                        :icon="Heroicon::ChevronRight"
                        :icon-position="IconPosition::After"
                        @class(['invisible' => $this->isLastMaterial()])>
                        <span class="hidden sm:inline">Weiter</span>
                    </x-filament::button>
                </div>
            </x-slot:footer>
        </x-filament::section>
    @endif
</div>
