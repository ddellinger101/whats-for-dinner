@extends('layouts.app')

@section('title', 'Scanned products')
@section('heading', 'Scanned products')

@section('content')
    <p class="px-1 text-sm text-ink-600">
        Each barcode is looked up once and remembered. Fix a wrong size or link here.
    </p>

    @if ($products->isEmpty())
        <p class="mt-4 rounded-xl border border-dashed border-ink-200 px-4 py-8 text-center text-sm text-ink-600">
            Nothing scanned yet. Try &ldquo;Scan while shopping&rdquo; on the grocery list.
        </p>
    @else
        <ul class="mt-4 divide-y divide-ink-100 rounded-2xl border border-ink-200 bg-white shadow-sm">
            @foreach ($products as $product)
                <li>
                    <a href="{{ route('products.edit', $product) }}"
                       class="flex items-center gap-3 px-3 py-3 transition first:rounded-t-2xl last:rounded-b-2xl hover:bg-ink-50">
                        @if ($product->image_url)
                            <img src="{{ $product->image_url }}" alt="" loading="lazy"
                                 class="size-12 shrink-0 rounded-lg border border-ink-100 object-contain">
                        @else
                            <span class="grid size-12 shrink-0 place-items-center rounded-lg bg-ink-100 text-xs text-ink-400">
                                {{ $product->package_unit === 'count' ? 'ct' : ($product->package_unit ?? '?') }}
                            </span>
                        @endif
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-semibold text-ink-900">{{ $product->name }}</span>
                            <span class="block truncate text-xs text-ink-500">
                                {{ collect([$product->brand, $product->packageLabel()])->filter()->implode(' · ') }}
                            </span>
                            <span class="block truncate text-xs {{ $product->ingredient ? 'text-brand-700' : 'text-leaf-600' }}">
                                {{ $product->ingredient ? 'Counts as '.$product->ingredient->name : 'Not linked yet' }}
                                @if (($carbs = $product->perServing('carbs')) !== null)
                                    <span class="text-ink-400">&middot; {{ \App\Models\Product::formatAmount($carbs) }} g carbs/serving</span>
                                @endif
                            </span>
                        </span>
                        <span class="text-ink-400" aria-hidden="true">&rsaquo;</span>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif
@endsection
