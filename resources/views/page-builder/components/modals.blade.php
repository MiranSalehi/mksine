@if($showTemplatePanel)
    <x-filament::modal id="template-picker-modal" :heading="__('mksine::page_builder.choose_template')" width="4xl" role="dialog" aria-modal="true">
        <div class="relative">
            @include('mksine::page-builder.partials.template-picker-content', ['templatesByCategory' => $templatesByCategory])
        </div>
        <x-slot:footer>
            <x-filament::button color="gray" wire:click="closeTemplatePanel">
                {{ __('mksine::page_builder.cancel') }}
            </x-filament::button>
        </x-slot:footer>
    </x-filament::modal>
@endif

@if($showComponentPanel)
    @php $pickerItems = $this->components[$componentPickerTab] ?? []; @endphp
    <x-filament::modal
        id="component-picker-modal"
        :heading="__('mksine::page_builder.add_component')"
        width="5xl"
        role="dialog"
        aria-modal="true"
    >
        <div class="relative space-y-4" x-data="{ q: '' }">
            <div>
                <label for="mksine-component-search" class="sr-only">{{ __('mksine::page_builder.search_components') }}</label>
                <input
                    id="mksine-component-search"
                    type="search"
                    x-model="q"
                    autofocus
                    placeholder="{{ __('mksine::page_builder.search_components') }}"
                    @keydown.enter.prevent
                    class="w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-900 outline-none placeholder:text-gray-400 focus-visible:ring-2 focus-visible:ring-primary-500 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100"
                >
            </div>
            {{-- Category tabs --}}
            <div
                class="flex rounded-lg bg-gray-100 p-1 dark:bg-gray-800/60"
                role="tablist"
                aria-label="{{ __('mksine::page_builder.components') }}"
            >
                <div class="-mx-0.5 flex w-full max-w-full gap-1 overflow-x-auto px-0.5 pb-0.5 sm:flex-wrap sm:overflow-visible">
                    @foreach($this->categoryDisplayMeta as $category => $meta)
                        @if(empty($this->components[$category] ?? []))
                            @continue
                        @endif
                        <button
                            type="button"
                            role="tab"
                            id="component-tab-{{ $category }}"
                            wire:click='setComponentPickerTab(@json($category))'
                            wire:loading.attr="disabled"
                            wire:target='setComponentPickerTab(@json($category))'
                            wire:key="component-picker-tabbtn-{{ $category }}"
                            aria-label="{{ $meta['name'] ?? $category }}"
                            @if($componentPickerTab === $category) aria-selected="true" @else aria-selected="false" @endif
                            class="relative inline-flex min-h-8 shrink-0 items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold outline-none transition-all duration-200 focus-visible:ring-2 focus-visible:ring-primary-500 active:scale-[0.98] motion-reduce:active:scale-100
                                {{ $componentPickerTab === $category
                                    ? 'bg-white text-gray-900 shadow-sm dark:bg-gray-700 dark:text-gray-50'
                                    : 'text-gray-500 hover:bg-white/60 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-gray-700/60 dark:hover:text-gray-200' }}"
                        >
                            <span
                                class="inline-flex items-center gap-1.5"
                                wire:loading.delay.short.remove
                                wire:target='setComponentPickerTab(@json($category))'
                            >
                                @if(!empty($meta['icon']))
                                    <x-filament::icon :icon="$meta['icon']" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                @endif
                                <span class="whitespace-nowrap">{{ $meta['name'] ?? $category }}</span>
                            </span>
                            <span
                                class="pointer-events-none absolute inset-0 hidden items-center justify-center rounded-md bg-inherit"
                                wire:loading.delay.short.flex
                                wire:target='setComponentPickerTab(@json($category))'
                            >
                                <x-filament::loading-indicator class="h-4 w-4 shrink-0" />
                            </span>
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- Components grid --}}
            <div
                wire:key="component-picker-panel-{{ $componentPickerTab }}"
                class="mksine-component-picker-panel min-h-[12rem] rounded-xl border border-gray-200/80 bg-gray-50/50 p-3.5 dark:border-white/[0.06] dark:bg-gray-900/30"
                :class="q.trim() === '' ? '' : 'is-searching'"
                role="tabpanel"
                tabindex="0"
                aria-labelledby="component-tab-{{ $componentPickerTab }}"
            >
                @if(empty($pickerItems))
                    <div class="flex flex-col items-center justify-center gap-2 py-16 text-center" :hidden="q.trim() !== ''">
                        <x-filament::icon icon="heroicon-o-squares-2x2" class="h-9 w-9 text-gray-300 dark:text-gray-600" aria-hidden="true" />
                        <p class="text-sm text-gray-400 dark:text-gray-500">{{ __('mksine::page_builder.no_components_in_category') }}</p>
                    </div>
                @endif
                <p class="mksine-picker-miss py-16 text-center text-sm text-gray-400 dark:text-gray-500">{{ __('mksine::page_builder.no_components_match') }}</p>
                <div class="max-h-[min(28rem,calc(100vh-14rem))] overflow-y-auto overflow-x-hidden pr-1 [scrollbar-gutter:stable]">
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach($this->components as $category => $categoryItems)
                            @foreach($categoryItems as $info)
                                @php
                                    $addBlockTarget = "addBlock('{$info['type']}', ".($insertAtPosition ?? 'null').', '.($insertInParent ? "'{$insertInParent}'" : 'null').', '.($insertInColumn !== null ? $insertInColumn : 'null').')';
                                    $haystack = mb_strtolower(trim(($info['name'] ?? '').' '.($info['description'] ?? '').' '.($info['type'] ?? '')));
                                @endphp
                                <button
                                    type="button"
                                    data-mksine-picker-card
                                    wire:click="{{ $addBlockTarget }}"
                                    wire:loading.attr="disabled"
                                    wire:target="{{ $addBlockTarget }}"
                                    wire:key="component-picker-card-{{ $category }}-{{ $info['type'] }}"
                                    @if($category !== $componentPickerTab) hidden @endif
                                    :hidden="(q.trim() === '' && @js($category) !== @js($componentPickerTab)) || (q.trim() !== '' && !@js($haystack).includes(q.trim().toLowerCase()))"
                                    class="group relative flex min-w-0 items-start gap-3 rounded-xl border border-gray-200/80 bg-white p-3.5 text-start shadow-[0_1px_2px_0_color-mix(in_oklab,black_4%,transparent)] transition-all duration-150 hover:border-primary-200 hover:shadow-[0_4px_12px_0_color-mix(in_oklab,var(--primary-600)_10%,transparent)] focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:border-white/[0.07] dark:bg-gray-900 dark:shadow-none dark:hover:border-primary-500/30 dark:focus-visible:ring-primary-400"
                                >
                                    <div class="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-500 transition-colors group-hover:bg-primary-50 group-hover:text-primary-600 dark:bg-white/[0.06] dark:text-gray-400 dark:group-hover:bg-primary-500/10 dark:group-hover:text-primary-400">
                                        <span wire:loading.class="opacity-0" wire:target="{{ $addBlockTarget }}">
                                            <x-filament::icon :icon="$info['icon']" class="h-5 w-5" aria-hidden="true" />
                                        </span>
                                        <span
                                            class="pointer-events-none absolute inset-0 hidden items-center justify-center"
                                            wire:loading.flex
                                            wire:target="{{ $addBlockTarget }}"
                                        >
                                            <x-filament::loading-indicator class="h-5 w-5 text-primary-600 dark:text-primary-400" />
                                        </span>
                                    </div>
                                    <div class="min-w-0 flex-1 pt-0.5">
                                        <span class="block text-[13px] font-semibold text-gray-900 dark:text-gray-100">{{ $info['name'] }}</span>
                                        @if(!empty($info['description']))
                                            <span class="mt-0.5 block text-[11px] leading-relaxed text-gray-400 line-clamp-2 dark:text-gray-500">{{ $info['description'] }}</span>
                                        @endif
                                    </div>
                                </button>
                            @endforeach
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
        <x-slot:footer>
            <x-filament::button color="gray" wire:click="closeComponentPanel">
                {{ __('mksine::page_builder.cancel') }}
            </x-filament::button>
        </x-slot:footer>
    </x-filament::modal>
@endif
