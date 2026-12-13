@extends('layouts.app')

@section('title', 'Scan while shopping')
@section('heading', 'Scan while shopping')

@section('content')
    @php
        $scanConfig = [
            'items' => $items,
            'units' => \App\Http\Controllers\ProductController::PACKAGE_UNITS,
            'urls' => [
                'lookup' => route('products.lookup'),
                'store' => route('products.store'),
                'product' => route('products.update', ['product' => '__BARCODE__']),
                'finish' => route('grocery.scan.finish'),
                'grocery' => route('grocery'),
                'pantry' => route('pantry'),
            ],
        ];
    @endphp
    <script type="application/json" id="scan-config">@json($scanConfig)</script>

    <div data-shopping>
        @include('scan._scanner')

        <section class="mt-5">
            <div class="flex items-baseline justify-between px-1">
                <h2 class="text-xs font-semibold uppercase tracking-wide text-ink-400">In the trolley</h2>
                <button type="button" data-discard class="text-xs font-medium text-ink-400 hover:text-red-600">Start over</button>
            </div>
            <p data-scanned-empty class="mt-1.5 rounded-xl border border-dashed border-ink-200 px-4 py-6 text-center text-sm text-ink-500">
                Scan something to start. Nothing is saved until you tap Done shopping.
            </p>
            <ul data-scanned class="mt-1.5 divide-y divide-ink-100 rounded-2xl border border-ink-200 bg-white shadow-sm empty:hidden"></ul>
        </section>

        <section class="mt-5">
            <h2 class="px-1 text-xs font-semibold uppercase tracking-wide text-ink-400">
                Still on the list &middot; <span data-remaining-count>0</span>
            </h2>
            <p class="px-1 text-xs text-ink-400">No barcode? Tick it off here.</p>
            <ul data-remaining class="mt-1.5 divide-y divide-ink-100 rounded-2xl border border-ink-200 bg-white shadow-sm empty:hidden"></ul>
        </section>

        {{-- Pinned to the bottom of the scrolling area, just above the tab
             bar, always in reach of a thumb. --}}
        <div class="sticky bottom-3 z-20 mt-6">
            <button type="button" data-done disabled
                    class="min-h-tap w-full rounded-xl bg-brand-600 px-5 font-semibold text-white shadow-lg transition
                           hover:bg-brand-700 active:scale-95 disabled:bg-ink-300 disabled:shadow-none">
                Done shopping
            </button>
        </div>
    </div>
@endsection

@push('scripts')
    @vite('resources/js/scan/shopping.js')
@endpush
