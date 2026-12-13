<?php

namespace Tests\Feature;

use App\Enums\GroceryItemStatus;
use App\Enums\IngredientCategory;
use App\Enums\IngredientsStatus;
use App\Enums\ProteinType;
use App\Models\GroceryListItem;
use App\Models\Ingredient;
use App\Models\InventoryFlag;
use App\Models\PantryEvent;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\User;
use App\Services\GroceryListBuilder;
use App\Services\InventoryService;
use App\Services\Scanning\NutritionCalculator;
use App\Services\Scanning\ProductMatcher;
use App\Services\Scanning\ScanAmount;
use Database\Seeders\HouseholdSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Scanning into the pantry while shopping, and out of it at home.
 */
class ScanningTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HouseholdSeeder::class);
        $this->user = User::factory()->create();
        Http::preventStrayRequests();
    }

    private function ingredient(string $name, ?string $unit = null, IngredientCategory $category = IngredientCategory::Dairy): Ingredient
    {
        return Ingredient::firstOrCreate(
            ['name' => $name],
            ['category' => $category, 'shelf_life_days' => 10, 'default_unit' => $unit],
        );
    }

    private function product(array $attributes = []): Product
    {
        return Product::create([
            'barcode' => '0737628064502',
            'name' => 'Shredded Low-Moisture Mozzarella Cheese',
            'brand' => 'Kraft',
            'package_quantity' => 16,
            'package_unit' => 'oz',
            'source' => 'openfoodfacts',
            ...$attributes,
        ]);
    }

    private function finish(array $rows, array $manual = [], string $session = 'trip-1')
    {
        return $this->actingAs($this->user)->postJson(route('grocery.scan.finish'), [
            'session_id' => $session,
            'rows' => $rows,
            'manual' => $manual,
        ]);
    }

    // -------------------------------------------------------------- amounts

    public function test_package_sizes_convert_into_the_pantry_unit(): void
    {
        $product = $this->product();

        $this->assertSame(['quantity' => 2.0, 'unit' => 'lb', 'note' => null], ScanAmount::for($product, 2, 'lb'));
        $this->assertSame(['quantity' => 32.0, 'unit' => 'oz', 'note' => null], ScanAmount::for($product, 2, null));
        // The pantry counts bags: one package is one bag.
        $this->assertSame(['quantity' => 3.0, 'unit' => 'bag', 'note' => null], ScanAmount::for($product, 3, 'bag'));
    }

    public function test_weight_is_never_turned_into_volume(): void
    {
        $amount = ScanAmount::for($this->product(), 1, 'cup');

        $this->assertNull($amount['quantity']);
        $this->assertStringContainsString('16 oz', $amount['note']);
    }

    public function test_things_sold_by_the_piece_count_pieces(): void
    {
        $eggs = $this->product(['package_quantity' => 12, 'package_unit' => 'count']);

        $this->assertSame(24.0, ScanAmount::for($eggs, 2, null)['quantity']);
    }

    // -------------------------------------------------------------- linking

    public function test_whatever_is_on_the_list_is_suggested_first(): void
    {
        $this->ingredient('cheddar cheese');
        $mozz = $this->ingredient('shredded mozzarella');
        GroceryListItem::create([
            'item_name' => 'shredded mozzarella', 'ingredient_id' => $mozz->id,
            'source' => 'manual', 'status' => GroceryItemStatus::Needed, 'added_date' => now(),
        ]);

        $suggestions = (new ProductMatcher)->suggest($this->product());

        $this->assertSame('shredded mozzarella', $suggestions[0]['name']);
        $this->assertTrue($suggestions[0]['on_list']);
    }

    public function test_a_hand_typed_list_line_is_offered_even_without_an_ingredient(): void
    {
        (new GroceryListBuilder)->addManual('Mozzarella');

        $names = array_column((new ProductMatcher)->suggest($this->product()), 'name');

        $this->assertContains('Mozzarella', $names);
    }

    public function test_the_lookup_offers_suggestions_until_it_is_linked(): void
    {
        $this->ingredient('shredded mozzarella');
        $product = $this->product();

        $this->actingAs($this->user)->getJson(route('products.lookup', ['barcode' => '737628064502']))
            ->assertOk()
            ->assertJsonPath('product.ingredient', null)
            ->assertJsonPath('product.suggestions.0.name', 'shredded mozzarella');

        $this->actingAs($this->user)->patchJson(route('products.update', $product), ['ingredient_name' => 'shredded mozzarella'])
            ->assertOk()
            ->assertJsonPath('product.ingredient.name', 'shredded mozzarella')
            ->assertJsonPath('product.suggestions', []);
    }

    // ------------------------------------------------------------- shopping

    public function test_a_scanned_product_ticks_its_line_off_and_stocks_the_pantry(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $product = $this->product(['ingredient_id' => $mozz->id]);
        $line = GroceryListItem::create([
            'item_name' => 'shredded mozzarella', 'ingredient_id' => $mozz->id, 'quantity' => 8, 'unit' => 'oz',
            'source' => 'manual', 'status' => GroceryItemStatus::Needed, 'added_date' => now(),
        ]);

        $this->finish([['barcode' => $product->barcode, 'packages' => 1, 'grocery_item_id' => $line->id]])
            ->assertOk()
            ->assertJson(['checked_off' => ['shredded mozzarella, 16 oz'], 'unplanned' => []]);

        $line->refresh();
        $this->assertSame(GroceryItemStatus::Purchased, $line->status);
        $this->assertNotNull($line->settled_at);
        $this->assertEquals(16, $line->quantity);

        $flag = InventoryFlag::where('ingredient_id', $mozz->id)->sole();
        $this->assertEquals(16, $flag->quantity);
        $this->assertSame('oz', $flag->unit);
        $this->assertSame(1, PantryEvent::where('barcode', $product->barcode)->count());
    }

    public function test_a_hand_typed_line_is_matched_by_name(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $product = $this->product(['ingredient_id' => $mozz->id]);
        $line = (new GroceryListBuilder)->addManual('Shredded mozzarella');

        $this->finish([['barcode' => $product->barcode, 'packages' => 1]])->assertOk();

        $this->assertSame(GroceryItemStatus::Purchased, $line->fresh()->status);
    }

    public function test_an_unplanned_buy_still_goes_into_the_pantry(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $product = $this->product(['ingredient_id' => $mozz->id]);
        $this->ingredient('shredded mozzarella')->inventoryFlag()->create(['quantity' => 4, 'unit' => 'oz', 'has_stock' => true]);

        $this->finish([['barcode' => $product->barcode, 'packages' => 2, 'expires_on' => '2027-01-05']])
            ->assertOk()
            ->assertJson(['checked_off' => [], 'unplanned' => ['shredded mozzarella, 2 × 16 oz']]);

        $flag = InventoryFlag::where('ingredient_id', $mozz->id)->sole();
        $this->assertEquals(36, $flag->quantity);
        // The date typed in from the package beats the shelf-life guess.
        $this->assertSame('2027-01-05', $flag->expires_on->toDateString());
    }

    public function test_items_without_barcodes_are_checked_off_in_the_same_trip(): void
    {
        $line = (new GroceryListBuilder)->addManual('Bananas', 2, 'lb');

        $this->finish([], [$line->id])
            ->assertOk()
            ->assertJson(['checked_off' => ['Bananas'], 'still_needed' => []]);

        $this->assertSame(GroceryItemStatus::Purchased, $line->fresh()->status);
    }

    public function test_sending_the_same_trip_twice_shops_once(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $product = $this->product(['ingredient_id' => $mozz->id]);

        $this->finish([['barcode' => $product->barcode, 'packages' => 1]])->assertOk();
        $this->finish([['barcode' => $product->barcode, 'packages' => 1]])->assertOk();

        $this->assertEquals(16, InventoryFlag::where('ingredient_id', $mozz->id)->sole()->quantity);
    }

    public function test_an_unconvertible_size_leaves_the_amount_unknown_and_says_so(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'cup');
        $product = $this->product(['ingredient_id' => $mozz->id]);
        $mozz->inventoryFlag()->create(['quantity' => 2, 'unit' => 'cup', 'has_stock' => true]);

        $notes = $this->finish([['barcode' => $product->barcode, 'packages' => 1]])->json('notes');

        $this->assertCount(1, $notes);
        $flag = InventoryFlag::where('ingredient_id', $mozz->id)->sole();
        $this->assertTrue($flag->has_stock);
        $this->assertNull($flag->quantity);
    }

    public function test_the_shopping_screen_renders(): void
    {
        (new GroceryListBuilder)->addManual('Bananas');

        $this->actingAs($this->user)->get(route('grocery.scan'))
            ->assertOk()
            ->assertSee('Done shopping')
            ->assertSee('Bananas');
        $this->actingAs($this->user)->get(route('pantry.scan'))->assertOk()->assertSee('Scan to use');
    }

    // ---------------------------------------------------------------- at home

    public function test_using_a_package_at_home_takes_one_package_off(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $product = $this->product(['ingredient_id' => $mozz->id]);
        $mozz->inventoryFlag()->create(['quantity' => 40, 'unit' => 'oz', 'has_stock' => true]);

        $this->actingAs($this->user)
            ->postJson(route('pantry.scan.use'), ['barcode' => $product->barcode, 'mode' => 'package'])
            ->assertOk()
            ->assertJson(['pantry' => '24 oz']);
    }

    public function test_used_some_and_all_gone(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $product = $this->product(['ingredient_id' => $mozz->id]);
        $mozz->inventoryFlag()->create(['quantity' => 10, 'unit' => 'oz', 'has_stock' => true]);

        $this->actingAs($this->user)
            ->postJson(route('pantry.scan.use'), ['barcode' => $product->barcode, 'mode' => 'some', 'amount' => 3])
            ->assertJson(['pantry' => '7 oz']);

        $this->actingAs($this->user)
            ->postJson(route('pantry.scan.use'), ['barcode' => $product->barcode, 'mode' => 'all'])
            ->assertJson(['pantry' => 'Out']);
    }

    public function test_a_use_can_be_undone_exactly(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $product = $this->product(['ingredient_id' => $mozz->id]);
        $mozz->inventoryFlag()->create(['quantity' => 10, 'unit' => 'oz', 'has_stock' => true]);

        $event = $this->actingAs($this->user)
            ->postJson(route('pantry.scan.use'), ['barcode' => $product->barcode, 'mode' => 'all'])
            ->json('event_id');

        $this->actingAs($this->user)->postJson(route('pantry.events.undo', $event))
            ->assertOk()
            ->assertJson(['pantry' => '10 oz']);

        $this->assertTrue(InventoryFlag::where('ingredient_id', $mozz->id)->sole()->has_stock);
    }

    public function test_only_the_latest_change_can_be_undone(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $inventory = new InventoryService;
        $first = $inventory->stock($mozz, 16, 'oz')->lastEvent;
        $inventory->stock($mozz, 16, 'oz');

        $this->actingAs($this->user)->postJson(route('pantry.events.undo', $first))->assertStatus(409);
        $this->assertEquals(32, InventoryFlag::where('ingredient_id', $mozz->id)->sole()->quantity);
    }

    public function test_undoing_a_first_purchase_removes_the_pantry_row(): void
    {
        $mozz = $this->ingredient('shredded mozzarella', 'oz');
        $event = (new InventoryService)->stock($mozz, 16, 'oz')->lastEvent;

        $this->actingAs($this->user)->postJson(route('pantry.events.undo', $event))->assertOk();
        $this->assertSame(0, InventoryFlag::where('ingredient_id', $mozz->id)->count());
    }

    // --------------------------------------------------------------- settings

    public function test_scanned_products_can_be_listed_and_corrected(): void
    {
        $product = $this->product([
            'nutrition' => ['per_100' => ['carbs' => 3.6, 'kcal' => 300], 'per_serving' => []],
        ]);

        $this->actingAs($this->user)->get(route('products.index'))->assertOk()->assertSee('Mozzarella');
        $this->actingAs($this->user)->get(route('products.edit', $product))->assertOk()->assertSee('16');

        // The form posts every field back. Untouched per-100 figures survive
        // a save even though the label gave no serving size.
        $this->actingAs($this->user)->patch(route('products.update', $product), [
            'name' => 'Mozzarella, shredded',
            'brand' => 'Kraft',
            'package_quantity' => '8',
            'package_unit' => 'oz',
            'ingredient_name' => 'shredded mozzarella',
            'nutrition' => ['kcal' => '', 'carbs' => '', 'protein' => '7'],
        ])->assertRedirect(route('products.index'));

        $product->refresh();
        $this->assertSame('Mozzarella, shredded', $product->name);
        $this->assertSame(8.0, $product->package_quantity);
        $this->assertSame(3.6, $product->per100('carbs'));
        $this->assertSame(7.0, $product->perServing('protein'));
        $this->assertSame('shredded mozzarella', $product->ingredient->name);
    }

    // ------------------------------------------------------------------ carbs

    private function recipe(array $ingredients): Recipe
    {
        $recipe = Recipe::create([
            'name' => 'Pasta bake', 'protein_type' => ProteinType::Vegetarian, 'base_servings' => 4,
            'ingredients_status' => IngredientsStatus::ManuallyEntered,
        ]);

        foreach ($ingredients as [$ingredient, $quantity, $unit]) {
            $recipe->ingredients()->attach($ingredient->id, [
                'id' => (string) Str::uuid(), 'quantity_per_serving' => $quantity, 'unit' => $unit,
            ]);
        }

        return $recipe->fresh();
    }

    public function test_carbs_are_estimated_and_say_what_they_cover(): void
    {
        $pasta = $this->ingredient('penne', null, IngredientCategory::PantryDry);
        $mozz = $this->ingredient('shredded mozzarella');
        $basil = $this->ingredient('basil', null, IngredientCategory::Produce);
        $salt = $this->ingredient('salt', null, IngredientCategory::PantryDry);

        Product::create([
            'barcode' => '4006381333931', 'name' => 'Penne', 'source' => 'manual', 'ingredient_id' => $pasta->id,
            'package_quantity' => 16, 'package_unit' => 'oz',
            'nutrition' => ['per_100' => ['carbs' => 75], 'per_serving' => []],
        ]);
        // "1/4 cup (28 g)": cups become grams through the label's own serving.
        $this->product([
            'ingredient_id' => $mozz->id, 'serving_size_text' => '1/4 cup (28 g)', 'serving_quantity' => 28, 'serving_unit' => 'g',
            'nutrition' => ['per_100' => ['carbs' => 3.6], 'per_serving' => []],
        ]);

        $recipe = $this->recipe([[$pasta, 100, 'g'], [$mozz, 0.5, 'cup'], [$basil, 2, 'sprig'], [$salt, null, null]]);

        $result = (new NutritionCalculator)->forRecipe($recipe);

        // 75 g from the pasta, plus 56 g of cheese at 3.6%: about 2 g.
        $this->assertEqualsWithDelta(77.0, $result['carbs'], 0.1);
        $this->assertSame(2, $result['counted']);
        // Salt has no amount, so it is neither counted nor missed.
        $this->assertSame(3, $result['total']);
        $this->assertSame(['basil'], $result['missing']);

        $this->actingAs($this->user)->get(route('recipes.show', $recipe))
            ->assertOk()
            ->assertSee('77 g carbs')
            ->assertSee('From 2 of 3 ingredients');
    }

    public function test_a_can_is_one_package(): void
    {
        $beans = $this->ingredient('black beans', null, IngredientCategory::JarredCanned);
        $product = $this->product([
            'ingredient_id' => $beans->id, 'package_quantity' => 15, 'package_unit' => 'oz',
            'nutrition' => ['per_100' => ['carbs' => 20], 'per_serving' => []],
        ]);

        $grams = (new NutritionCalculator)->amountFor($product, 0.25, 'can');

        $this->assertEqualsWithDelta(15 * 28.3495 / 4, $grams, 0.01);
    }
}
