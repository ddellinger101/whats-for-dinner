<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\Product;
use App\Services\IngredientResolver;
use App\Services\ProductLookup\ProductLookup;
use App\Services\Scanning\ProductPresenter;
use App\Support\Barcode;
use App\Support\PackageSize;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Scanned products: looking one up by barcode, entering one by hand when no
 * database knows it, and correcting one afterwards.
 */
class ProductController extends Controller
{
    public const PACKAGE_UNITS = ['g', 'kg', 'oz', 'lb', 'ml', 'l', 'fl oz', 'cup', 'count'];

    public function __construct(
        private readonly ProductLookup $lookup = new ProductLookup,
        private readonly ProductPresenter $presenter = new ProductPresenter,
        private readonly IngredientResolver $resolver = new IngredientResolver,
    ) {}

    /**
     * Never cacheable: Varnish sits in front of the app and keeps 404s, and a
     * remembered "not found" would hide a product entered by hand a minute
     * later. The answer also carries what is in this household's pantry.
     */
    public function lookup(Request $request): JsonResponse
    {
        $barcode = Barcode::normalize((string) $request->query('barcode'), $request->query('format'));

        if ($barcode === null) {
            return response()->json([
                'found' => false,
                'error' => 'invalid',
                'message' => "That doesn't look like a valid barcode. Try scanning it again.",
            ], 400);
        }

        ['product' => $product, 'cached' => $cached] = $this->lookup->lookup($barcode);

        if (! $product) {
            return response()->json(['found' => false, 'barcode' => $barcode], 404)
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->json([
            'found' => true,
            'cached' => $cached,
            'product' => $this->presenter->present($product),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Entered by hand, for what neither database knows. */
    public function store(Request $request): JsonResponse
    {
        $barcode = Barcode::normalize((string) $request->input('barcode'));

        if ($barcode === null) {
            return response()->json(['message' => "That doesn't look like a valid barcode."], 422);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            ...$this->detailRules(),
        ]);

        $product = Product::updateOrCreate(
            ['barcode' => $barcode],
            [
                ...$this->details($validated, null),
                'name' => trim($validated['name']),
                'source' => Product::SOURCE_MANUAL,
                'fetched_at' => now(),
            ],
        );

        $this->link($product, $validated);
        $this->lookup->forget($barcode);

        return response()->json(['found' => true, 'product' => $this->presenter->present($product->refresh())], 201);
    }

    /** A correction: a wrong package size, or a different ingredient. */
    public function update(Request $request, Product $product): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            ...$this->detailRules(),
        ]);

        $details = $this->details($validated, $product);

        if (array_key_exists('name', $validated)) {
            $details['name'] = trim($validated['name']);
        }

        $product->update($details);
        $this->link($product, $validated);

        if ($request->wantsJson()) {
            return response()->json(['found' => true, 'product' => $this->presenter->present($product->refresh())]);
        }

        return redirect()->route('products.index')->with('status', "{$product->name} saved.");
    }

    public function index(): View
    {
        return view('products.index', [
            'products' => Product::query()->with('ingredient')->orderBy('name')->get(),
        ]);
    }

    public function edit(Product $product): View
    {
        return view('products.edit', [
            'product' => $product->load('ingredient'),
            'units' => self::PACKAGE_UNITS,
            'ingredientNames' => Ingredient::orderBy('name')->pluck('name'),
        ]);
    }

    /** @return array<string, list<mixed>> */
    private function detailRules(): array
    {
        return [
            'brand' => ['sometimes', 'nullable', 'string', 'max:255'],
            'package_quantity' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:100000'],
            'package_unit' => ['sometimes', 'nullable', Rule::in(self::PACKAGE_UNITS)],
            'serving_size_text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'serving_quantity' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:100000'],
            'serving_unit' => ['sometimes', 'nullable', Rule::in(['g', 'ml'])],
            'nutrition' => ['sometimes', 'array'],
            'nutrition.*' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'ingredient_id' => ['sometimes', 'nullable', 'string', 'exists:ingredients,id'],
            'ingredient_name' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    /**
     * Only the fields that were sent, so a correction to one thing leaves the
     * rest of a fetched product alone.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function details(array $validated, ?Product $existing): array
    {
        $out = [];

        foreach (['brand', 'serving_size_text'] as $field) {
            if (array_key_exists($field, $validated)) {
                $out[$field] = filled($validated[$field]) ? trim($validated[$field]) : null;
            }
        }

        if (array_key_exists('package_quantity', $validated) || array_key_exists('package_unit', $validated)) {
            $size = PackageSize::make(
                $validated['package_quantity'] ?? $existing?->package_quantity,
                $validated['package_unit'] ?? $existing?->package_unit,
            );
            $out['package_quantity'] = $size[0] ?? null;
            $out['package_unit'] = $size[1] ?? null;
        }

        foreach (['serving_quantity', 'serving_unit'] as $field) {
            if (array_key_exists($field, $validated)) {
                $out[$field] = filled($validated[$field]) ? $validated[$field] : null;
            }
        }

        // Typed in per serving, which is what a label shows. Only figures that
        // actually changed are recalculated: a fetched product often has good
        // per-100 values and no serving size, and re-saving the form must not
        // wipe them.
        if (array_key_exists('nutrition', $validated)) {
            $servingQuantity = array_key_exists('serving_quantity', $out) ? $out['serving_quantity'] : $existing?->serving_quantity;
            $servingQuantity = $servingQuantity ? (float) $servingQuantity : null;
            $per100 = $existing?->nutrition['per_100'] ?? [];
            $perServing = $existing?->nutrition['per_serving'] ?? [];

            foreach (Product::NUTRIENTS as $key) {
                if (! array_key_exists($key, $validated['nutrition'])) {
                    continue;
                }

                $new = $validated['nutrition'][$key];
                $new = $new === null || $new === '' ? null : (float) $new;
                $old = isset($perServing[$key]) ? (float) $perServing[$key] : null;

                if ($new === $old || ($new !== null && $old !== null && abs($new - $old) < 0.005)) {
                    continue;
                }

                $perServing[$key] = $new;
                $per100[$key] = null;
            }

            $out['nutrition'] = Product::nutritionFrom($per100, $perServing, $servingQuantity);
        }

        return $out;
    }

    /**
     * Point the product at an ingredient: one already known by id, or one
     * found or created by name — the same way a recipe line or a grocery
     * line would resolve it, so all three end up on one row.
     *
     * @param  array<string, mixed>  $validated
     */
    private function link(Product $product, array $validated): void
    {
        if (filled($validated['ingredient_id'] ?? null)) {
            $product->update(['ingredient_id' => $validated['ingredient_id']]);
        } elseif (filled($validated['ingredient_name'] ?? null)) {
            $product->update(['ingredient_id' => $this->resolver->resolve(trim($validated['ingredient_name']))->id]);
        } elseif (array_key_exists('ingredient_id', $validated)) {
            $product->update(['ingredient_id' => null]);
        }
    }
}
