<?php

namespace App\Services\Scanning;

use App\Models\MealComponent;
use App\Models\Product;
use App\Models\Recipe;
use App\Support\PackageSize;
use App\Support\UnitConversion;
use Illuminate\Support\Collection;

/**
 * Carb estimates for recipes and meals, from the products scanned for their
 * ingredients.
 *
 * Every figure here is an estimate and says how much of the recipe it covers.
 * An ingredient counts only when a scanned product is linked to it and the
 * recipe's amount can be turned into grams honestly: weight is weight, volume
 * becomes weight only through the label's own serving ("1/4 cup (28 g)"), and
 * "1 can" is one package. Anything else is left out and named, because a carb
 * total that silently skips the pasta is worse than none.
 */
class NutritionCalculator
{
    /** Units that mean one whole package of the product. */
    private const PACKAGE_UNITS = ['can', 'jar', 'package', 'bottle', 'bag', 'box', 'carton', 'tub', 'container', 'block', 'pack'];

    /** @var array<string, Product|null> */
    private array $products = [];

    /**
     * Load the products for many ingredients at once, for screens that show a
     * week of meals.
     *
     * @param  iterable<string>  $ingredientIds
     */
    public function prime(iterable $ingredientIds): void
    {
        $ids = collect($ingredientIds)->filter()->unique()->reject(fn ($id) => array_key_exists($id, $this->products));

        if ($ids->isEmpty()) {
            return;
        }

        // The most recently corrected product wins when several are linked
        // to one ingredient; one with no carb figure never does.
        $found = Product::query()
            ->whereIn('ingredient_id', $ids)
            ->orderByDesc('updated_at')
            ->get()
            ->filter(fn (Product $p) => $p->per100('carbs') !== null)
            ->unique('ingredient_id')
            ->keyBy('ingredient_id');

        foreach ($ids as $id) {
            $this->products[$id] = $found->get($id);
        }
    }

    /**
     * Per serving of the recipe.
     *
     * @return array{carbs: float, kcal: float|null, counted: int, total: int, missing: list<string>}
     */
    public function forRecipe(Recipe $recipe): array
    {
        $recipe->loadMissing('ingredients');
        $this->prime($recipe->ingredients->pluck('id'));

        $carbs = 0.0;
        $kcal = 0.0;
        $kcalKnown = true;
        $counted = 0;
        $total = 0;
        $missing = [];

        foreach ($recipe->ingredients as $ingredient) {
            $quantity = $ingredient->pivot->quantity_per_serving;

            // "Salt to taste" has no amount to estimate from, and no carbs
            // worth counting either. It is neither counted nor missed.
            if ($quantity === null) {
                continue;
            }

            $total++;
            $product = $this->products[$ingredient->id] ?? null;
            $amount = $product ? $this->amountFor($product, (float) $quantity, $ingredient->pivot->unit) : null;

            if ($amount === null) {
                $missing[] = $ingredient->name;

                continue;
            }

            $counted++;
            $carbs += $amount * $product->per100('carbs') / 100;

            $perKcal = $product->per100('kcal');
            $perKcal === null ? $kcalKnown = false : $kcal += $amount * $perKcal / 100;
        }

        return [
            'carbs' => round($carbs, 1),
            'kcal' => $kcalKnown && $counted ? round($kcal) : null,
            'counted' => $counted,
            'total' => $total,
            'missing' => $missing,
        ];
    }

    /**
     * Per person for a planned meal: one serving of each recipe in it. Simple
     * items carry no amounts, so they count as not covered.
     *
     * @param  Collection<int, MealComponent>  $components
     * @return array{carbs: float, counted: int, total: int}|null
     */
    public function forMeal(Collection $components): ?array
    {
        if ($components->isEmpty()) {
            return null;
        }

        $this->prime($components->pluck('recipe')->filter()->flatMap(fn (Recipe $r) => $r->ingredients->pluck('id')));

        $carbs = 0.0;
        $counted = 0;
        $total = 0;

        foreach ($components as $component) {
            if (! $component->recipe) {
                $total++;

                continue;
            }

            $recipe = $this->forRecipe($component->recipe);
            $carbs += $recipe['carbs'];
            $counted += $recipe['counted'];
            $total += $recipe['total'];
        }

        return $counted === 0 ? null : ['carbs' => round($carbs, 1), 'counted' => $counted, 'total' => $total];
    }

    /**
     * How many grams (or millilitres, for a product labelled per 100 ml) a
     * recipe amount is, or null when it cannot be said without guessing.
     */
    public function amountFor(Product $product, float $quantity, ?string $unit): ?float
    {
        $unit = trim(mb_strtolower((string) $unit)) ?: null;
        $basis = $this->basis($product);
        $family = UnitConversion::family($unit);

        if ($family === 'weight') {
            // A liquid labelled per 100 ml, asked for by weight: close enough
            // to water for a carb estimate.
            return UnitConversion::convert($quantity, $unit, 'g');
        }

        if ($family === 'volume') {
            $ml = UnitConversion::convert($quantity, $unit, 'ml');

            if ($basis === 'ml') {
                return $ml;
            }

            $gramsPerMl = $this->gramsPerMl($product);

            return $gramsPerMl === null ? null : $ml * $gramsPerMl;
        }

        if ($unit !== null && in_array($unit, self::PACKAGE_UNITS, true)) {
            $package = $this->packageAmount($product, $basis);

            return $package === null ? null : $quantity * $package;
        }

        // Counted things: "2 eggs", "1 tortilla". Only when the label says
        // what one of them weighs.
        if ($unit === null) {
            $each = $this->gramsPerPiece($product);

            return $each === null ? null : $quantity * $each;
        }

        return null;
    }

    private function basis(Product $product): string
    {
        return $product->serving_unit === 'ml' || UnitConversion::family($product->package_unit) === 'volume' ? 'ml' : 'g';
    }

    private function packageAmount(Product $product, string $basis): ?float
    {
        if ($product->package_quantity === null || $product->package_unit === null) {
            return null;
        }

        return UnitConversion::convert($product->package_quantity, $product->package_unit, $basis)
            ?? UnitConversion::convert($product->package_quantity, $product->package_unit, $basis === 'g' ? 'ml' : 'g');
    }

    /** From a serving such as "1/4 cup (28 g)". */
    private function gramsPerMl(Product $product): ?float
    {
        if (! $product->serving_quantity || ! $product->serving_size_text) {
            return null;
        }

        $household = PackageSize::parse(explode('(', $product->serving_size_text)[0]);

        if (! $household || UnitConversion::family($household[1]) !== 'volume') {
            return null;
        }

        $ml = UnitConversion::convert($household[0], $household[1], 'ml');

        return $ml ? $product->serving_quantity / $ml : null;
    }

    /** From a serving such as "1 egg (50 g)" or "1 tortilla (45g)". */
    private function gramsPerPiece(Product $product): ?float
    {
        if (! $product->serving_quantity || ! $product->serving_size_text) {
            return null;
        }

        $household = trim(explode('(', $product->serving_size_text)[0]);

        if (! preg_match('/^1\s+[a-z]/i', $household) || PackageSize::parse($household)) {
            return null;
        }

        return $product->serving_quantity;
    }
}
