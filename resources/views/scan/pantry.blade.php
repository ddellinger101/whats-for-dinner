@extends('layouts.app')

@section('title', 'Scan to use')
@section('heading', 'Scan to use')

@section('content')
    @php
        $scanConfig = [
            'units' => \App\Http\Controllers\ProductController::PACKAGE_UNITS,
            'urls' => [
                'lookup' => route('products.lookup'),
                'store' => route('products.store'),
                'product' => route('products.update', ['product' => '__BARCODE__']),
                'use' => route('pantry.scan.use'),
                'undo' => route('pantry.events.undo', ['event' => '__EVENT__']),
            ],
        ];
    @endphp
    <script type="application/json" id="scan-config">@json($scanConfig)</script>

    <div data-pantry-scan>
        <p class="mb-3 text-sm text-ink-600">
            Scan something as you finish it or open it, to keep the pantry right for planning.
        </p>

        @include('scan._scanner')

        <section class="mt-5">
            <h2 class="px-1 text-xs font-semibold uppercase tracking-wide text-ink-400">Just now</h2>
            <p data-recent-empty class="mt-1.5 rounded-xl border border-dashed border-ink-200 px-4 py-6 text-center text-sm text-ink-500">
                Nothing scanned yet.
            </p>
            <ul data-recent class="mt-1.5 divide-y divide-ink-100 rounded-2xl border border-ink-200 bg-white shadow-sm empty:hidden"></ul>
        </section>

        <a href="{{ route('pantry') }}" class="mt-6 block text-center text-sm font-medium text-brand-700">Back to the pantry</a>
    </div>
@endsection

@push('scripts')
    @vite('resources/js/scan/pantry.js')
@endpush
