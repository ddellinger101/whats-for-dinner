<?php

namespace App\Services\Scanning;

use App\Enums\GroceryItemSource;
use App\Enums\GroceryItemStatus;
use App\Models\GroceryListItem;
use App\Models\InventoryFlag;
use App\Models\Product;
use App\Models\RepeaterItem;
use App\Services\IngredientResolver;
use App\Services\InventoryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes a finished shopping trip: everything scanned, and everything checked
 * off without a barcode.
 *
 * Nothing touches the list or the pantry until "Done shopping". Until then the
 * trip is a draft on the phone, which is what makes undoing a scan free — and
 * what lets one trip arrive as one request, safe to repeat if the signal drops
 * on the way out of the shop.
 */
class ShoppingSession
{
    public function __construct(
        private readonly InventoryService $inventory = new InventoryService,
        private readonly IngredientResolver $resolver = new IngredientResolver,
    ) {}

    /**
     * @param  list<array{barcode: string, packages: float|int|string, grocery_item_id?: string|null, expires_on?: string|null}>  $rows
     * @param  list<string>  $manual  list line ids checked off without scanning
     * @return array{checked_off: list<string>, unplanned: list<string>, still_needed: list<string>, notes: list<string>}
     */
    public function finish(string $sessionId, array $rows, array $manual): array
    {
        $key = "shopping-session:{$sessionId}";

        // Sent twice — a double tap, or a retry after a dropped connection —
        // the second gets the first one's answer instead of a second shop.
        if ($done = Cache::get($key)) {
            return $done;
        }

        $summary = DB::transaction(fn () => $this->write($rows, $manual));

        Cache::put($key, $summary, now()->addDay());

        return $summary;
    }

    private function write(array $rows, array $manual): array
    {
        $checkedOff = [];
        $unplanned = [];
        $notes = [];
        $claimed = [];
        $today = Carbon::today();

        foreach ($manual as $id) {
            $item = GroceryListItem::query()->needed()->find($id);

            if (! $item) {
                continue;
            }

            $item->update(['status' => GroceryItemStatus::Purchased]);
            $this->settle($item);
            $claimed[$item->id] = true;
            $checkedOff[] = $item->item_name;
        }

        foreach ($rows as $row) {
            $product = Product::with('ingredient')->find($row['barcode']);
            $packages = (float) $row['packages'];

            if (! $product || $packages <= 0) {
                continue;
            }

            if (! $product->ingredient) {
                $notes[] = "{$product->name} wasn't linked to anything in the pantry, so it was skipped.";

                continue;
            }

            $ingredient = $product->ingredient;
            $item = $this->listLineFor($row['grocery_item_id'] ?? null, $ingredient->id, $claimed);
            $flag = InventoryFlag::where('ingredient_id', $ingredient->id)->first();

            // Add in the unit the pantry already counts in, when it has an
            // amount; otherwise in the unit the list asked for.
            $target = $flag?->has_stock && $flag->quantity !== null
                ? $flag->unit
                : ($item?->unit ?? $flag?->unit ?? $ingredient->default_unit);

            $amount = ScanAmount::for($product, $packages, $target);
            $expires = filled($row['expires_on'] ?? null) ? Carbon::parse($row['expires_on'])->startOfDay() : null;
            $label = $this->label($ingredient->name, $product, $packages);

            if ($item) {
                $claimed[$item->id] = true;

                // What was actually bought replaces what the list guessed, so
                // the over-bought note on the list reads correctly afterwards.
                $item->forceFill([
                    'quantity' => $amount['quantity'] ?? $item->quantity,
                    'unit' => $amount['quantity'] !== null ? $amount['unit'] : $item->unit,
                    'status' => GroceryItemStatus::Purchased,
                    'ingredient_id' => $ingredient->id,
                    'settled_at' => now(),
                ])->save();

                if ($item->source === GroceryItemSource::Repeater) {
                    RepeaterItem::where('item_name', $item->item_name)->first()?->markPurchased($today);
                }

                $checkedOff[] = $label;
            } else {
                $unplanned[] = $label;
            }

            $this->inventory->stock(
                $ingredient,
                $amount['quantity'],
                $amount['unit'],
                $today,
                $expires,
                $product->barcode,
                amountUnknown: $amount['quantity'] === null,
                note: $item ? null : 'Unplanned buy',
            );

            if ($amount['note']) {
                $notes[] = "{$ingredient->name}: {$amount['note']}";
            }
        }

        return [
            'checked_off' => $checkedOff,
            'unplanned' => $unplanned,
            'still_needed' => GroceryListItem::query()->needed()->orderBy('item_name')->pluck('item_name')->all(),
            'notes' => $notes,
        ];
    }

    /**
     * The list line a scan ticks off: the one the phone matched, or failing
     * that any open line for the same ingredient. Each line is ticked once.
     */
    private function listLineFor(?string $id, string $ingredientId, array $claimed): ?GroceryListItem
    {
        if ($id && ! isset($claimed[$id])) {
            $item = GroceryListItem::query()->needed()->find($id);

            if ($item) {
                return $item;
            }
        }

        return GroceryListItem::query()
            ->needed()
            ->get()
            ->first(fn (GroceryListItem $item) => ! isset($claimed[$item->id])
                && ($item->ingredient_id ?? $this->resolver->find($item->item_name)?->id) === $ingredientId);
    }

    /**
     * The same work a tick does on its own, done now: the trip is over, so
     * there is no mistap left to wait for.
     */
    private function settle(GroceryListItem $item): void
    {
        $item->forceFill(['settled_at' => now()])->save();
        $this->inventory->recordPurchase($item);

        if ($item->source === GroceryItemSource::Repeater) {
            RepeaterItem::where('item_name', $item->item_name)->first()?->markPurchased(Carbon::today());
        }
    }

    private function label(string $name, Product $product, float $packages): string
    {
        $size = $product->packageLabel();
        $count = Product::formatAmount($packages);

        return match (true) {
            $size !== null && $packages != 1 => "{$name}, {$count} × {$size}",
            $size !== null => "{$name}, {$size}",
            $packages != 1 => "{$name} × {$count}",
            default => $name,
        };
    }
}
