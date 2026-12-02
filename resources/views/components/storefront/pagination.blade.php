{{-- Storefront pagination for Livewire lists: previous / numbered pages / next, with a compact page count on phones. --}}
@php
    $scrollTo = $scrollTo ?? 'body';
    $scrollSnippet = $scrollTo !== false
        ? "(\$el.closest('{$scrollTo}') || document.querySelector('{$scrollTo}')).scrollIntoView({ behavior: 'smooth' })"
        : '';
    $pageName = $paginator->getPageName();
    $pageControl = 'grid place-items-center min-w-11 h-11 px-3 rounded-md text-sm font-semibold tabular-nums transition-colors';
@endphp

<div>
    @if ($paginator->hasPages())
        <nav role="navigation" aria-label="Pagination Navigation" class="flex flex-wrap items-center justify-between gap-4 pt-2">
            <p class="text-[0.8125rem] text-ink-600">
                Showing <span class="font-bold text-ink-900 tabular-nums">{{ $paginator->firstItem() }}</span>
                to <span class="font-bold text-ink-900 tabular-nums">{{ $paginator->lastItem() }}</span>
                of <span class="font-bold text-ink-900 tabular-nums">{{ $paginator->total() }}</span> results
            </p>

            <div class="flex items-center gap-1">
                @if ($paginator->onFirstPage())
                    <span class="{{ $pageControl }} text-ink-300 cursor-not-allowed" aria-disabled="true" aria-label="{{ __('pagination.previous') }}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                    </span>
                @else
                    <button type="button" wire:click="previousPage('{{ $pageName }}')" x-on:click="{{ $scrollSnippet }}" wire:loading.attr="disabled" class="{{ $pageControl }} text-ink-900 hover:bg-white hover:ring-1 hover:ring-ink-300 cursor-pointer" aria-label="{{ __('pagination.previous') }}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                    </button>
                @endif

                <span class="sm:hidden px-2 text-sm font-semibold text-ink-800 tabular-nums">Page {{ $paginator->currentPage() }} of {{ $paginator->lastPage() }}</span>

                <span class="hidden sm:flex items-center gap-1">
                    @foreach ($elements as $element)
                        @if (is_string($element))
                            <span class="{{ $pageControl }} text-ink-500" aria-disabled="true">{{ $element }}</span>
                        @endif

                        @if (is_array($element))
                            @foreach ($element as $page => $url)
                                @if ($page == $paginator->currentPage())
                                    <span wire:key="paginator-{{ $pageName }}-page{{ $page }}" class="{{ $pageControl }} bg-ink-950 text-white" aria-current="page">{{ $page }}</span>
                                @else
                                    <button type="button" wire:key="paginator-{{ $pageName }}-page{{ $page }}" wire:click="gotoPage({{ $page }}, '{{ $pageName }}')" x-on:click="{{ $scrollSnippet }}" class="{{ $pageControl }} text-ink-800 hover:bg-white hover:ring-1 hover:ring-ink-300 cursor-pointer" aria-label="{{ __('Go to page :page', ['page' => $page]) }}">{{ $page }}</button>
                                @endif
                            @endforeach
                        @endif
                    @endforeach
                </span>

                @if ($paginator->hasMorePages())
                    <button type="button" wire:click="nextPage('{{ $pageName }}')" x-on:click="{{ $scrollSnippet }}" wire:loading.attr="disabled" class="{{ $pageControl }} text-ink-900 hover:bg-white hover:ring-1 hover:ring-ink-300 cursor-pointer" aria-label="{{ __('pagination.next') }}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    </button>
                @else
                    <span class="{{ $pageControl }} text-ink-300 cursor-not-allowed" aria-disabled="true" aria-label="{{ __('pagination.next') }}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                    </span>
                @endif
            </div>
        </nav>
    @endif
</div>
