@php
    $displayInfo = $this->getBlockDisplayInfo($block);
    $componentClass = $displayInfo['componentClass'];
    $supportsChildren = $displayInfo['supportsChildren'];
    $previewText = $displayInfo['previewText'];
@endphp

<div
    wire:key="block-{{ $block['id'] ?? $index }}"
    class="group relative rounded-xl border border-gray-200/80 bg-white shadow-[0_1px_3px_0_color-mix(in_oklab,black_6%,transparent),0_1px_2px_-1px_color-mix(in_oklab,black_6%,transparent)] transition-[border-color,box-shadow] duration-150 hover:border-primary-300 hover:shadow-[0_4px_12px_0_color-mix(in_oklab,black_8%,transparent)] dark:border-white/[0.07] dark:bg-gray-900 dark:shadow-none dark:hover:border-primary-500/50"
    data-block-id="{{ $block['id'] }}"
    x-data="{ copyFeedback: '', copySuccess: false }"
    @copy-done.window="if ($event.detail?.blockId === '{{ $block['id'] }}') { copyFeedback = $event.detail.message; copySuccess = $event.detail.success !== false; setTimeout(() => { copyFeedback = ''; copySuccess = false }, 2200) }"
>
    {{-- Header --}}
    <div class="flex items-center gap-2.5 px-4 py-2.5">

        {{-- Drag handle --}}
        <div
            data-sortable-handle
            class="shrink-0 cursor-grab rounded-md p-1 text-gray-300 transition-colors hover:bg-gray-100 hover:text-gray-500 active:cursor-grabbing dark:text-gray-600 dark:hover:bg-white/[0.06] dark:hover:text-gray-400"
            aria-label="Drag to reorder"
        >
            <x-filament::icon icon="heroicon-o-bars-3" class="h-4 w-4" aria-hidden="true" />
        </div>

        {{-- Icon --}}
        @if($componentClass)
            <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-400 dark:ring-primary-500/20">
                <x-filament::icon :icon="$componentClass::getIcon()" class="h-4 w-4" />
            </div>
        @endif

        {{-- Name / preview --}}
        <div class="min-w-0 flex-1">
            @if($componentClass)
                <p class="truncate text-[13px] font-semibold leading-tight text-gray-900 dark:text-gray-100">
                    {{ $componentClass::getName() }}
                </p>
                @if($previewText)
                    <p class="mt-0.5 truncate text-[11px] leading-tight text-gray-400 dark:text-gray-500">
                        {{ $previewText }}
                    </p>
                @endif
            @else
                <span class="text-[13px] text-gray-500 dark:text-gray-400">{{ $block['type'] }}</span>
            @endif
        </div>

        {{-- Actions — reveal on hover --}}
        <div class="flex shrink-0 items-center gap-0.5 opacity-0 transition-opacity duration-150 group-hover:opacity-100">
            <button
                type="button"
                wire:click="moveBlockUp('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                class="flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-700 dark:text-gray-500 dark:hover:bg-white/[0.07] dark:hover:text-gray-300"
                title="{{ __('mksine::page_builder.move_up') }}" aria-label="{{ __('mksine::page_builder.move_up') }}"
            ><x-filament::icon icon="heroicon-o-chevron-up" class="h-3.5 w-3.5" /></button>

            <button
                type="button"
                wire:click="moveBlockDown('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                class="flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-700 dark:text-gray-500 dark:hover:bg-white/[0.07] dark:hover:text-gray-300"
                title="{{ __('mksine::page_builder.move_down') }}" aria-label="{{ __('mksine::page_builder.move_down') }}"
            ><x-filament::icon icon="heroicon-o-chevron-down" class="h-3.5 w-3.5" /></button>

            <div class="mx-1 h-4 w-px bg-gray-200 dark:bg-white/[0.08]"></div>

            <button
                type="button"
                wire:click="editBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                wire:loading.attr="disabled"
                wire:target="editBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                class="relative inline-flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-700 dark:text-gray-500 dark:hover:bg-white/[0.07] dark:hover:text-gray-300"
                title="{{ __('mksine::page_builder.edit') }}" aria-label="{{ __('mksine::page_builder.edit') }}"
            >
                <span wire:loading.class="opacity-0" wire:target="editBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})">
                    <x-filament::icon icon="heroicon-o-pencil-square" class="h-3.5 w-3.5" />
                </span>
                <span
                    class="pointer-events-none absolute inset-0 hidden items-center justify-center"
                    wire:loading.flex
                    wire:target="editBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                >
                    <x-filament::loading-indicator class="h-3.5 w-3.5 shrink-0" />
                </span>
            </button>

            <button
                type="button"
                wire:click="duplicateBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                wire:loading.attr="disabled"
                wire:target="duplicateBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                class="relative inline-flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-success-600 dark:text-gray-500 dark:hover:bg-white/[0.07] dark:hover:text-success-400"
                title="{{ __('mksine::page_builder.duplicate') }}" aria-label="{{ __('mksine::page_builder.duplicate') }}"
            >
                <span wire:loading.class="opacity-0" wire:target="duplicateBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})">
                    <x-filament::icon icon="heroicon-o-document-duplicate" class="h-3.5 w-3.5" />
                </span>
                <span
                    class="pointer-events-none absolute inset-0 hidden items-center justify-center"
                    wire:loading.flex
                    wire:target="duplicateBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                >
                    <x-filament::loading-indicator class="h-3.5 w-3.5 shrink-0" />
                </span>
            </button>

            <div class="relative inline-flex">
                <button
                    type="button"
                    @click="$wire.getBlockJsonForCopy('{{ $block['id'] }}', @js($parentId), @js($columnIndex)).then(() => { const j = $wire.copyBlockJson; if (!j) { window.dispatchEvent(new CustomEvent('copy-done', { detail: { blockId: '{{ $block['id'] }}', message: '{{ __('mksine::page_builder.copy_failed') }}', success: false } })); $wire.copyBlockJson = null; return; } const doCopy = () => { const ta = document.createElement('textarea'); ta.value = j; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove(); }; if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') { navigator.clipboard.writeText(j).catch(() => { doCopy(); }); } else { doCopy(); } window.dispatchEvent(new CustomEvent('copy-done', { detail: { blockId: '{{ $block['id'] }}', message: '{{ __('mksine::page_builder.copied') }}', success: true } })); $wire.copyBlockJson = null; })"
                    class="flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-gray-100 hover:text-gray-700 dark:text-gray-500 dark:hover:bg-white/[0.07] dark:hover:text-gray-300"
                    title="{{ __('mksine::page_builder.copy_cmd') }}" aria-label="{{ __('mksine::page_builder.copy_cmd') }}"
                ><x-filament::icon icon="heroicon-o-clipboard-document" class="h-3.5 w-3.5" /></button>
                <span
                    x-show="copyFeedback"
                    x-transition:enter="transition ease-out duration-150"
                    x-transition:enter-start="opacity-0 -translate-y-1"
                    x-transition:enter-end="opacity-100 translate-y-0"
                    x-transition:leave="transition ease-in duration-100"
                    x-transition:leave-start="opacity-100"
                    x-transition:leave-end="opacity-0"
                    x-text="copyFeedback"
                    class="absolute bottom-full left-1/2 z-50 mb-2 -translate-x-1/2 whitespace-nowrap rounded-md px-2 py-1 text-[11px] font-medium shadow-lg"
                    :class="copySuccess ? 'bg-success-600 text-white' : 'bg-danger-500 text-white'"
                    style="display: none;"
                ></span>
            </div>

            <div class="mx-1 h-4 w-px bg-gray-200 dark:bg-white/[0.08]"></div>

            <button
                type="button"
                wire:click="removeBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                wire:confirm="{{ __('mksine::page_builder.delete_confirm') }}"
                wire:loading.attr="disabled"
                wire:target="removeBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                class="relative inline-flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition-colors hover:bg-danger-50 hover:text-danger-500 dark:text-gray-500 dark:hover:bg-danger-500/10 dark:hover:text-danger-400"
                title="{{ __('mksine::page_builder.delete') }}" aria-label="{{ __('mksine::page_builder.delete') }}"
            >
                <span wire:loading.class="opacity-0" wire:target="removeBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})">
                    <x-filament::icon icon="heroicon-o-trash" class="h-3.5 w-3.5" />
                </span>
                <span
                    class="pointer-events-none absolute inset-0 hidden items-center justify-center"
                    wire:loading.flex
                    wire:target="removeBlock('{{ $block['id'] }}', {{ $parentId ? "'{$parentId}'" : 'null' }}, {{ $columnIndex ?? 'null' }})"
                >
                    <x-filament::loading-indicator class="h-3.5 w-3.5 shrink-0" />
                </span>
            </button>
        </div>
    </div>

    {{-- Children (Columns / Grid) --}}
    @if($supportsChildren && isset($block['children']) && is_array($block['children']))
        <div class="border-t border-gray-100 px-3 pb-3 pt-2.5 dark:border-white/[0.05]">
            <div class="grid gap-2.5" style="grid-template-columns: repeat({{ count($block['children']) }}, minmax(0, 1fr));">
                @foreach($block['children'] as $colIndex => $column)
                    <div
                        class="min-h-[100px] space-y-2 rounded-lg border border-dashed border-primary-200 bg-primary-50/30 p-2.5 dark:border-primary-500/25 dark:bg-primary-500/[0.04]"
                        data-sortable-column
                        data-parent-id="{{ $block['id'] }}"
                        data-column-index="{{ $colIndex }}"
                    >
                        <div class="flex items-center justify-between pb-1.5">
                            <span class="text-[10px] font-semibold uppercase tracking-widest text-gray-400 dark:text-gray-500">
                                {{ $componentClass ? $componentClass::getBuilderChildRegionLabel($colIndex, count($block['children'])) : __('mksine::page_builder.column').' '.($colIndex + 1) }}
                            </span>
                            <button
                                type="button"
                                wire:click="openComponentPanel(null, '{{ $block['id'] }}', {{ $colIndex }})"
                                class="flex h-5 w-5 items-center justify-center rounded text-gray-400 transition-colors hover:bg-gray-200 hover:text-gray-700 dark:text-gray-500 dark:hover:bg-white/[0.08] dark:hover:text-gray-300"
                                title="{{ __('mksine::page_builder.add_to_column') }}"
                            ><x-filament::icon icon="heroicon-o-plus" class="h-3.5 w-3.5" /></button>
                        </div>

                        @foreach($column['items'] as $itemIndex => $item)
                            @include('mksine::page-builder.partials.block-item', [
                                'block' => $item,
                                'index' => $itemIndex,
                                'parentId' => $block['id'],
                                'columnIndex' => $colIndex,
                            ])
                        @endforeach

                        @if(empty($column['items']))
                            <div class="flex flex-col items-center justify-center gap-2 py-5 text-center">
                                <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-gray-100 dark:bg-white/[0.05]">
                                    <x-filament::icon icon="heroicon-o-inbox" class="h-5 w-5 text-gray-400 dark:text-gray-500" />
                                </div>
                                <p class="text-[11px] text-gray-400 dark:text-gray-500">{{ __('mksine::page_builder.empty_column') }}</p>
                                <button
                                    type="button"
                                    wire:click="openComponentPanel(0, '{{ $block['id'] }}', {{ $colIndex }})"
                                    class="text-[11px] font-medium text-primary-600 hover:underline dark:text-primary-400"
                                >+ {{ __('mksine::page_builder.add_component_short') }}</button>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
