<?php

namespace App\Services\Scanning;

use App\Enums\GroceryItemStatus;
use App\Models\GroceryListItem;
use App\Models\Ingredient;
use App\Models\InventoryFlag;
use App\Models\Product;
use App\Services\IngredientResolver;
use Illuminate\Support\Str;

/**
 * Guesses which ingredient a newly scanned product counts toward.
 *
 * "Kraft Shredded Low-Moisture Part-Skim Mozzarella Cheese" has to become the
 * household's "shredded mozzarella", and only the household can say so for
 * certain — so this offers a short list to tap rather than deciding. What is
 * on the grocery list right now ranks highest, since that is almost always
 * what was just picked up.
 */
class ProductMatcher
{
    /** Words on a label that say nothing about what is in the package. */
    private const NOISE = [
        'a', 'an', 'and', 'the', 'of', 'with', 'in', 'for', 'to', 'by', 'or',
        'organic', 'natural', 'all', 'original', 'classic', 'premium', 'select',
        'brand', 'style', 'family', 'size', 'value', 'pack', 'great', 'quality',
        'fresh', 'real', 'pure', 'simply', 'homestyle', 'traditional', 'authentic',
        'gourmet', 'deluxe', 'extra', 'new', 'favorite', 'signature', 'kitchen',
        'oz', 'lb', 'g', 'kg', 'ml', 'l', 'ct', 'count', 'fl', 'net', 'wt',
    ];

    private const LIMIT = 5;

    public function __construct(
        private readonly IngredientResolver $resolver = new IngredientResolver,
    ) {}

    /**
     * @return list<array{ingredient_id: string|null, name: string, on_list: bool, in_pantry: bool}>
     */
    public function suggest(Product $product): array
    {
        $productTokens = $this->tokens($product->name, $product->brand);

        $onList = GroceryListItem::query()
            ->where('status', GroceryItemStatus::Needed->value)
            ->get(['item_name', 'ingredient_id']);

        $listedIds = $onList->pluck('ingredient_id')->filter()->flip();
        $pantryIds = InventoryFlag::query()->inStock()->pluck('ingredient_id')->flip();

        $scored = [];

        foreach (Ingredient::query()->get(['id', 'name']) as $ingredient) {
            $score = $this->score($productTokens, $this->tokens($ingredient->name));

            if ($score === null) {
                continue;
            }

            $listed = $listedIds->has($ingredient->id);
            $stocked = $pantryIds->has($ingredient->id);

            $scored[$ingredient->id] = [
                'ingredient_id' => $ingredient->id,
                'name' => $ingredient->name,
                'on_list' => $listed,
                'in_pantry' => $stocked,
                'score' => $score + ($listed ? 0.3 : 0) + ($stocked ? 0.15 : 0),
            ];
        }

        // Hand-typed list lines carry no ingredient yet. Linking to one
        // creates or finds the ingredient by its name.
        foreach ($onList->whereNull('ingredient_id') as $line) {
            $score = $this->score($productTokens, $this->tokens($line->item_name));
            $key = 'line:'.mb_strtolower($line->item_name);

            if ($score === null || isset($scored[$key])) {
                continue;
            }

            $scored[$key] = [
                'ingredient_id' => null,
                'name' => $line->item_name,
                'on_list' => true,
                'in_pantry' => false,
                'score' => $score + 0.3,
            ];
        }

        // What the recipe side would call it, if it already knows the name.
        if ($exact = $this->resolver->find($product->name)) {
            $scored[$exact->id] = [
                'ingredient_id' => $exact->id,
                'name' => $exact->name,
                'on_list' => $listedIds->has($exact->id),
                'in_pantry' => $pantryIds->has($exact->id),
                'score' => 3.0,
            ];
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']));

        return array_map(
            fn (array $s) => array_diff_key($s, ['score' => true]),
            array_slice(array_values(array_filter($scored, fn ($s) => $s['score'] >= 0.4)), 0, self::LIMIT),
        );
    }

    /**
     * How well an ingredient's name is covered by the label. Every word of the
     * ingredient appearing on the label matters most: "mozzarella" is a strong
     * match for a long mozzarella label, while "cheese" alone is a weak one.
     *
     * @param  list<string>  $label
     * @param  list<string>  $ingredient
     */
    private function score(array $label, array $ingredient): ?float
    {
        if ($label === [] || $ingredient === []) {
            return null;
        }

        $matched = count(array_intersect($ingredient, $label));

        if ($matched === 0) {
            return null;
        }

        $coverage = $matched / count($ingredient);
        $precision = $matched / count($label);

        return $coverage * 0.7 + $precision * 0.3 + ($coverage === 1.0 ? 0.2 : 0.0);
    }

    /** @return list<string> */
    private function tokens(string $text, ?string $brand = null): array
    {
        $brandWords = $brand ? $this->words($brand) : [];

        $words = array_filter(
            $this->words($text),
            fn (string $w) => strlen($w) > 1 && ! in_array($w, self::NOISE, true) && ! in_array($w, $brandWords, true),
        );

        return array_values(array_unique(array_map(fn ($w) => Str::singular($w), $words)));
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        $text = mb_strtolower(Str::ascii($text));

        return preg_split('/[^a-z]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
