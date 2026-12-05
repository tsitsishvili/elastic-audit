{{--
    A native <select> that Alpine upgrades to a styled listbox (resources/js/select.js). Attributes other than `class`
    go to the native control, which stays in the form: without JavaScript it is the control the visitor uses.
    Its own listeners are spelled x-on: so a caller's @change or @focus is a different attribute, not a duplicate.

    searchable: show a search box above the options. Use it for lists that come from data and can grow.
    size:       'md' (default) or 'sm' for the compact selects in table footers and panel headers.
--}}
@props(['searchable' => false, 'size' => 'md'])
@php
    $height = $size === 'sm' ? 'h-8 text-xs' : 'h-10';
@endphp
<div x-data="eaSelect({{ $searchable ? 'true' : 'false' }})" x-id="['ea-listbox']"
     @click.outside="close()"
     {{ $attributes->only('class')->merge(['class' => 'ea-select relative inline-block align-middle']) }}>
    <select x-ref="native" {{ $attributes->except('class') }}
            x-on:change="sync()" x-on:focus="ready && $refs.trigger.focus()"
            :class="ready && 'sr-only'" :tabindex="ready ? -1 : null" :aria-hidden="ready ? 'true' : null"
            class="ea-input {{ $height }} w-full">{{ $slot }}</select>

    <button type="button" x-ref="trigger" x-show="ready" x-cloak
            @click="toggle()" @keydown.down.prevent="open || show()" @keydown.up.prevent="open || show()"
            aria-haspopup="listbox" :aria-expanded="open.toString()" :aria-controls="listId"
            :aria-label="label ? label + ': ' + selectedLabel : selectedLabel"
            class="ea-input {{ $height }} flex w-full items-center justify-between gap-2 text-left">
        <span class="truncate" x-text="selectedLabel" :class="value === '' && 'text-slate-500 dark:text-slate-400'"></span>
        <svg class="h-4 w-4 shrink-0 text-slate-400 transition-transform dark:text-slate-500" :class="open && 'rotate-180'"
             viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m5.5 7.75 4.5 4.5 4.5-4.5"/>
        </svg>
    </button>

    {{--
        preventDefault on click: inside a wrapping <label>, a click would otherwise re-activate the native control.
        Hidden with a class, not x-show: x-show reveals on a timer, after the point where show() moves focus inside.
    --}}
    <div x-ref="popover" x-cloak :class="{ hidden: ! open }" :style="position"
         @keydown="onKey($event)" @click.prevent @mousedown="$event.target !== $refs.search && $event.preventDefault()"
         class="ea-popover fixed z-50 max-w-[min(26rem,calc(100vw-1rem))] overflow-hidden">
        <div x-show="searchable" class="border-b border-slate-200 p-2 dark:border-slate-700">
            <input x-ref="search" type="text" x-model="query" placeholder="Search…" autocomplete="off" spellcheck="false"
                   role="combobox" aria-autocomplete="list" aria-expanded="true" :aria-controls="listId"
                   :aria-activedescendant="activeId" :aria-label="'Search ' + label"
                   class="ea-input h-9 w-full">
        </div>
        <ul x-ref="list" role="listbox" :id="listId" tabindex="-1" :aria-label="label" :aria-activedescendant="activeId"
            class="max-h-64 overflow-y-auto overscroll-contain p-1 outline-none">
            <template x-for="(item, index) in filtered" :key="item.value">
                <li role="option" :id="listId + '-' + index" :aria-selected="(item.value === value).toString()"
                    :aria-disabled="item.disabled ? 'true' : null" :data-active="index === active ? '' : null"
                    @click="choose(item)" @mousemove="active = index"
                    class="ea-option">
                    <span class="truncate" x-text="item.label"></span>
                    <svg x-show="item.value === value" class="h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m4.5 10.5 3.5 3.5 7.5-8"/>
                    </svg>
                </li>
            </template>
            <li x-show="filtered.length === 0" class="px-3 py-2 text-sm text-slate-500 dark:text-slate-400">No matches</li>
        </ul>
    </div>
</div>
