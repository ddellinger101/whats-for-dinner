<?php

namespace App\Http\Controllers;

use App\Enums\GroceryAisle;
use App\Enums\GroceryItemStatus;
use App\Jobs\SettleGroceryPurchase;
use App\Models\GroceryListItem;
use App\Models\Ingredient;
use App\Models\InventoryFlag;
use App\Models\RepeaterItem;
use App\Services\GroceryListBuilder;
use App\Services\InventoryService;
use App\Support\AisleGuesser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Spec 5, Grocery List.
 */
class GroceryController extends Controller
{
    public function __construct(
        private readonly GroceryListBuilder $grocery = new GroceryListBuilder,
        private readonly AisleGuesser $aisles = new AisleGuesser,
        private readonly InventoryService $inventory = new InventoryService,
    ) {}

    public function index(): View
    {
        // Spec 4.6: repeaters surface on their own schedule, so opening the list
        // is the natural moment to pull in anything that has come due.
        $this->grocery->syncDueRepeaters();

        $items = GroceryListItem::query()
            ->with('sources.mealComponent.recipe', 'sources.mealComponent.simpleItem', 'ingredient')
            ->get()
            // Purchased lines stay in place, crossed off, rather than moving to
            // a separate list: the shop is walked aisle by aisle, and an item
            // jumping out of its section mid-shop loses your place.
            ->sortBy([
                fn (GroceryListItem $a, GroceryListItem $b) => ($a->status === GroceryItemStatus::Purchased ? 1 : 0)
                    <=> ($b->status === GroceryItemStatus::Purchased ? 1 : 0),
                fn (GroceryListItem $a, GroceryListItem $b) => strcasecmp($a->item_name, $b->item_name),
            ]);

        $grouped = $items->groupBy(fn (GroceryListItem $item) => ($item->aisle ?? GroceryAisle::Other)->value);

        return view('grocery.index', [
            // Ordered by how a shop is walked; empty sections drop out here
            // rather than being hidden in the view.
            'aisles' => collect(GroceryAisle::inShoppingOrder())
                ->map(fn (GroceryAisle $aisle) => [
                    'aisle' => $aisle,
                    'items' => $grouped->get($aisle->value, collect()),
                ])
                ->filter(fn (array $section) => $section['items']->isNotEmpty())
                ->values(),
            'neededCount' => $items->where('status', GroceryItemStatus::Needed)->count(),
            'purchasedCount' => $items->where('status', GroceryItemStatus::Purchased)->count(),
            'allAisles' => GroceryAisle::inShoppingOrder(),
            'suggestions' => $this->autofillNames(),
        ]);
    }

    /**
     * Everything ever put on the list, plus every known ingredient, so typing
     * three letters finds what was bought last week without retyping it.
     *
     * @return list<string>
     */
    private function autofillNames(): array
    {
        return GroceryListItem::query()
            // Includes cleared lines, which is the point: last week's shopping
            // is exactly what you want to retype least.
            ->withTrashed()
            ->distinct()
            ->orderBy('item_name')
            ->pluck('item_name')
            ->merge(Ingredient::orderBy('name')->pluck('name'))
            ->merge(RepeaterItem::orderBy('item_name')->pluck('item_name'))
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->unique(fn ($name) => mb_strtolower($name))
            ->sort(fn ($a, $b) => strcasecmp($a, $b))
            ->values()
            ->all();
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'item_name' => ['required', 'string', 'max:120'],
            'quantity' => ['nullable', 'numeric', 'min:0'],
            'unit' => ['nullable', 'string', 'max:20'],
            'aisle' => ['nullable', 'string', 'in:'.implode(',', array_column(GroceryAisle::cases(), 'value'))],
        ]);

        $item = $this->grocery->addManual(
            trim($validated['item_name']),
            $validated['quantity'] ?? null,
            $validated['unit'] ?? null,
            null,
            filled($validated['aisle'] ?? null) ? GroceryAisle::from($validated['aisle']) : null,
        );

        if ($request->wantsJson()) {
            return $this->rowResponse($item);
        }

        return back()->with('status', 'Added to the list.');
    }

    /**
     * Change how much of something is being bought.
     *
     * The plan needs two chicken breasts; the shop sells eight. What the week
     * asked for is kept, so the surplus reads as a deliberate buy rather than a
     * miscalculation — and once it is ticked off, the whole eight goes into the
     * pantry while the meals still only consume two. The remainder then ages
     * into "use these up" on its own, which is the point.
     */
    public function updateQuantity(Request $request, GroceryListItem $item): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'unit' => ['nullable', 'string', 'max:20'],
        ]);

        $before = $item->quantity === null ? null : (float) $item->quantity;
        $after = $validated['quantity'] === null || $validated['quantity'] === ''
            ? null
            : (float) $validated['quantity'];

        $item->update([
            'quantity' => $after,
            'unit' => $validated['unit'] ?? $item->unit,
        ]);

        // Editing something already ticked off means the pantry was stocked
        // from the old figure, so it is corrected by the difference rather than
        // being left quietly wrong.
        if ($item->status === GroceryItemStatus::Purchased && $item->ingredient_id) {
            $this->inventory->adjustBy($item->ingredient, ($after ?? 0) - ($before ?? 0), $item->unit);
        }

        if ($request->wantsJson()) {
            return $this->rowResponse($item);
        }

        return back()->with('status', 'Quantity updated.');
    }

    /**
     * Correcting an item's aisle also teaches the guesser, since it looks at
     * what the same name was last filed under.
     */
    public function setAisle(Request $request, GroceryListItem $item): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'aisle' => ['required', 'string', 'in:'.implode(',', array_column(GroceryAisle::cases(), 'value'))],
        ]);

        $item->update(['aisle' => GroceryAisle::from($validated['aisle'])]);

        if ($request->wantsJson()) {
            return $this->rowResponse($item);
        }

        return back()->with('status', "{$item->item_name} moved to {$item->aisle->label()}.");
    }

    /**
     * Ticking something off does one thing here: records the tick.
     *
     * Stocking the pantry is the app's one reliable observation that shopping
     * came into the house, but it means resolving a name to an ingredient and
     * writing a stock row, and doing that inside the request is what made this
     * slow to use in a shop. It is queued instead, half a minute out, so a
     * mistapped item that is untapped again never reaches the pantry at all.
     */
    public function toggle(Request $request, GroceryListItem $item): RedirectResponse|JsonResponse
    {
        $nowPurchased = $item->status === GroceryItemStatus::Needed;

        $item->update([
            'status' => $nowPurchased ? GroceryItemStatus::Purchased : GroceryItemStatus::Needed,
        ]);

        if ($nowPurchased) {
            SettleGroceryPurchase::dispatch($item->id)
                ->delay(now()->addSeconds(SettleGroceryPurchase::DELAY_SECONDS));
        }

        // The page does not reload for a tick. It sends back the row as it now
        // stands, since a bought row drops the aisle options from its menu.
        if ($request->wantsJson()) {
            return $this->rowResponse($item, ['purchased' => $nowPurchased]);
        }

        return back();
    }

    public function destroy(Request $request, GroceryListItem $item): RedirectResponse|JsonResponse
    {
        $item->delete();

        if ($request->wantsJson()) {
            return response()->json($this->counts());
        }

        return back()->with('status', 'Removed.');
    }

    /**
     * Spec 5: toggle an ingredient's "have stock" flag straight from the list.
     * Flagging it also takes it off this list, which is the point of the flag.
     */
    public function markStocked(Request $request, GroceryListItem $item): RedirectResponse|JsonResponse
    {
        if (! $item->ingredient_id) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Only recipe ingredients can be marked as in stock.'], 422);
            }

            return back()->withErrors(['item' => 'Only recipe ingredients can be marked as in stock.']);
        }

        InventoryFlag::updateOrCreate(
            ['ingredient_id' => $item->ingredient_id],
            ['has_stock' => true, 'last_updated' => now()],
        );

        $name = $item->item_name;
        $item->delete();

        if ($request->wantsJson()) {
            return response()->json($this->counts());
        }

        return back()->with('status', "{$name} marked as already in stock.");
    }

    public function clearPurchased(Request $request): RedirectResponse|JsonResponse
    {
        $count = GroceryListItem::where('status', GroceryItemStatus::Purchased->value)->delete();

        if ($request->wantsJson()) {
            return response()->json($this->counts());
        }

        return back()->with('status', "Cleared {$count} purchased ".str('item')->plural($count).'.');
    }

    /**
     * What the list screen needs after changing one row without reloading:
     * the row redrawn by the same partial the page uses, so nothing about it
     * has to be reproduced in the script, and the aisle it is filed under.
     *
     * @param  array<string, mixed>  $extra
     */
    private function rowResponse(GroceryListItem $item, array $extra = []): JsonResponse
    {
        $item->refresh()->load('sources.mealComponent.recipe', 'sources.mealComponent.simpleItem', 'ingredient');

        return response()->json([
            'id' => $item->id,
            'aisle' => ($item->aisle ?? GroceryAisle::Other)->value,
            'html' => view('grocery._row', [
                'item' => $item,
                'allAisles' => GroceryAisle::inShoppingOrder(),
            ])->render(),
            ...$this->counts(),
            ...$extra,
        ]);
    }

    /**
     * @return array{needed: int, inCart: int}
     */
    private function counts(): array
    {
        return [
            'needed' => GroceryListItem::needed()->count(),
            'inCart' => GroceryListItem::where('status', GroceryItemStatus::Purchased->value)->count(),
        ];
    }
}
