@extends('layouts.app')

@section('title', $product->name)
@section('heading', 'Edit product')

@section('content')
    @php
        $field = 'min-h-tap w-full rounded-xl border border-ink-200 bg-white px-3 text-base outline-none focus:border-brand-500 focus:ring-2 focus:ring-brand-200';
        $num = fn ($v) => $v === null ? '' : \App\Models\Product::formatAmount((float) $v);
    @endphp

    @if ($errors->any())
        <p class="mb-3 rounded-xl bg-red-50 px-4 py-3 text-sm font-medium text-red-700">{{ $errors->first() }}</p>
    @endif

    <div class="flex items-center gap-3">
        @if ($product->image_url)
            <img src="{{ $product->image_url }}" alt="" class="size-16 shrink-0 rounded-lg border border-ink-100 object-contain">
        @endif
        <div class="min-w-0 text-xs text-ink-500">
            <p>Barcode {{ $product->barcode }}</p>
            <p>From {{ ['openfoodfacts' => 'Open Food Facts', 'usda' => 'USDA FoodData Central', 'manual' => 'your own entry'][$product->source] ?? $product->source }}</p>
        </div>
    </div>

    <form method="POST" action="{{ route('products.update', $product) }}" class="mt-4 space-y-4">
        @csrf
        @method('PATCH')

        <label class="block">
            <span class="text-xs font-medium text-ink-600">Name</span>
            <input type="text" name="name" required maxlength="255" value="{{ old('name', $product->name) }}" class="{{ $field }}">
        </label>

        <label class="block">
            <span class="text-xs font-medium text-ink-600">Brand</span>
            <input type="text" name="brand" maxlength="255" value="{{ old('brand', $product->brand) }}" class="{{ $field }}">
        </label>

        <div class="grid grid-cols-2 gap-2">
            <label class="block">
                <span class="text-xs font-medium text-ink-600">Package size</span>
                <input type="text" name="package_quantity" inputmode="decimal"
                       value="{{ old('package_quantity', $num($product->package_quantity)) }}" class="{{ $field }}">
            </label>
            <label class="block">
                <span class="text-xs font-medium text-ink-600">Unit</span>
                <select name="package_unit" class="{{ $field }}">
                    <option value="">&mdash;</option>
                    @foreach ($units as $unit)
                        <option value="{{ $unit }}" @selected(old('package_unit', $product->package_unit) === $unit)>{{ $unit }}</option>
                    @endforeach
                </select>
            </label>
        </div>

        <label class="block">
            <span class="text-xs font-medium text-ink-600">Counts as</span>
            <input type="text" name="ingredient_name" maxlength="120" list="product-ingredient-names" autocapitalize="none"
                   value="{{ old('ingredient_name', $product->ingredient?->name) }}" class="{{ $field }}">
            <span class="mt-0.5 block text-xs text-ink-400">The pantry ingredient scans of this barcode add to.</span>
        </label>
        <datalist id="product-ingredient-names">
            @foreach ($ingredientNames as $name)
                <option value="{{ $name }}"></option>
            @endforeach
        </datalist>

        <fieldset class="rounded-2xl border border-ink-200 bg-white p-4">
            <legend class="px-1 text-sm font-semibold text-ink-900">Nutrition per serving</legend>

            <div class="grid grid-cols-2 gap-2">
                <label class="block">
                    <span class="text-xs font-medium text-ink-600">Serving, as printed</span>
                    <input type="text" name="serving_size_text" maxlength="255" placeholder="1/4 cup (28 g)"
                           value="{{ old('serving_size_text', $product->serving_size_text) }}" class="{{ $field }}">
                </label>
                <label class="block">
                    <span class="text-xs font-medium text-ink-600">Serving weight</span>
                    <div class="flex gap-1">
                        <input type="text" name="serving_quantity" inputmode="decimal"
                               value="{{ old('serving_quantity', $num($product->serving_quantity)) }}" class="{{ $field }}">
                        <select name="serving_unit" class="{{ $field }} w-20">
                            @foreach (['g', 'ml'] as $unit)
                                <option value="{{ $unit }}" @selected(old('serving_unit', $product->serving_unit ?? 'g') === $unit)>{{ $unit }}</option>
                            @endforeach
                        </select>
                    </div>
                </label>
            </div>

            <div class="mt-2 grid grid-cols-3 gap-2">
                @foreach (['kcal' => 'Calories', 'carbs' => 'Carbs (g)', 'protein' => 'Protein (g)', 'fat' => 'Fat (g)', 'fiber' => 'Fiber (g)', 'sugar' => 'Sugar (g)'] as $key => $label)
                    <label class="block">
                        <span class="text-xs font-medium text-ink-600">{{ $label }}</span>
                        <input type="text" name="nutrition[{{ $key }}]" inputmode="decimal"
                               value="{{ old("nutrition.$key", $num($product->perServing($key))) }}" class="{{ $field }}">
                    </label>
                @endforeach
            </div>
            <p class="mt-2 text-xs text-ink-400">Carbs here feed the carb estimates on recipes and meals.</p>
        </fieldset>

        <button type="submit"
                class="min-h-tap w-full rounded-xl bg-brand-600 px-5 font-semibold text-white shadow-sm transition hover:bg-brand-700">
            Save
        </button>
    </form>

    <a href="{{ route('products.index') }}" class="mt-4 block text-center text-sm font-medium text-ink-500">Back to scanned products</a>
@endsection
