<?php

namespace App\Http\Controllers;

use App\Enums\GroceryAisle;
use App\Models\GroceryListItem;
use App\Models\Ingredient;
use App\Models\InventoryFlag;
use App\Models\PantryEvent;
use App\Models\Product;
use App\Services\IngredientResolver;
use App\Services\InventoryService;
use App\Services\Scanning\ScanAmount;
use App\Services\Scanning\ShoppingSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The two scanning screens: shopping (scan into the pantry and off the list)
 * and at home (scan to use something up).
 */
class ScanController extends Controller
{
    public function __construct(
        private readonly InventoryService $inventory = new InventoryService,
        private readonly IngredientResolver $resolver = new IngredientResolver,
    ) {}

    public function shopping(): View
    {
        $order = array_flip(array_map(fn (GroceryAisle $a) => $a->value, GroceryAisle::inShoppingOrder()));

        $items = GroceryListItem::query()
            ->needed()
            ->get()
            ->sortBy([
                fn ($a, $b) => ($order[($a->aisle ?? GroceryAisle::Other)->value] ?? 99) <=> ($order[($b->aisle ?? GroceryAisle::Other)->value] ?? 99),
                fn ($a, $b) => strcasecmp($a->item_name, $b->item_name),
            ])
            ->map(fn (GroceryListItem $item) => [
                'id' => $item->id,
                'name' => $item->item_name,
                // Hand-typed lines carry no ingredient; the name says which
                // one they mean, the same way it would once ticked.
                'ingredient_id' => $item->ingredient_id ?? $this->resolver->find($item->item_name)?->id,
                'amount' => $item->quantity === null ? null
                    : trim(Product::formatAmount((float) $item->quantity).' '.($item->unit ?? '')),
                'aisle' => ($item->aisle ?? GroceryAisle::Other)->label(),
            ])
            ->values();

        return view('scan.shopping', [
            'items' => $items,
            'ingredientNames' => Ingredient::orderBy('name')->pluck('name'),
        ]);
    }

    public function finishShopping(Request $request, ShoppingSession $session): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => ['required', 'string', 'max:64'],
            'rows' => ['present', 'array', 'max:500'],
            'rows.*.barcode' => ['required', 'string', 'size:13'],
            'rows.*.packages' => ['required', 'numeric', 'gt:0', 'max:999'],
            'rows.*.grocery_item_id' => ['nullable', 'string'],
            'rows.*.expires_on' => ['nullable', 'date'],
            'manual' => ['present', 'array', 'max:500'],
            'manual.*' => ['string'],
        ]);

        return response()->json($session->finish($validated['session_id'], $validated['rows'], $validated['manual']));
    }

    public function pantry(): View
    {
        return view('scan.pantry', [
            'ingredientNames' => Ingredient::orderBy('name')->pluck('name'),
        ]);
    }

    /**
     * Used at home: one package, some of it, or the lot.
     */
    public function use(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'barcode' => ['required', 'string', 'size:13'],
            'mode' => ['required', 'in:package,some,all'],
            'amount' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
        ]);

        $product = Product::with('ingredient')->find($validated['barcode']);

        if (! $product?->ingredient) {
            return response()->json(['message' => 'Link this product to an ingredient first.'], 422);
        }

        $flag = InventoryFlag::where('ingredient_id', $product->ingredient_id)->first();

        if (! $flag || ! $flag->has_stock) {
            return response()->json(['message' => "{$product->ingredient->name} isn't in the pantry."], 422);
        }

        $amount = match ($validated['mode']) {
            'package' => ScanAmount::for($product, 1, $flag->unit)['quantity'],
            'some' => isset($validated['amount']) ? (float) $validated['amount'] : null,
            'all' => null,
        };

        $flag = $this->inventory->use($product->ingredient, $amount, $validated['mode'] === 'all', $product->barcode);

        return response()->json([
            'name' => $product->ingredient->name,
            'pantry' => $flag->has_stock ? $flag->amountLabel() : 'Out',
            'event_id' => $flag->lastEvent?->id,
            // An unmeasured row stays "in stock": say so rather than imply a
            // number went down.
            'unmeasured' => $flag->has_stock && $flag->quantity === null,
        ]);
    }

    public function undo(PantryEvent $event): JsonResponse
    {
        $flag = $this->inventory->undo($event);

        if ($flag === null && $event->fresh()->undone_at === null) {
            return response()->json(['message' => 'Something else has changed it since, so this can no longer be undone.'], 409);
        }

        return response()->json([
            'pantry' => $flag?->has_stock ? $flag->amountLabel() : 'Out',
        ]);
    }
}
