<?php

namespace Tests\Feature;

use App\Enums\IngredientCategory;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductLookup\OpenFoodFactsMapper;
use App\Services\ProductLookup\UsdaMapper;
use Database\Seeders\HouseholdSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Looking a barcode up: the local cache, then Open Food Facts, then USDA, then
 * the household's own typing.
 */
class ProductLookupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HouseholdSeeder::class);
        $this->user = User::factory()->create();
        config(['services.usda.key' => 'test-usda-key', 'services.openfoodfacts.contact' => 'someone@example.com']);
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/products/{$name}.json")), true);
    }

    private function lookup(string $barcode)
    {
        return $this->actingAs($this->user)->getJson(route('products.lookup', ['barcode' => $barcode]));
    }

    // ------------------------------------------------------------- mappers

    public function test_the_open_food_facts_mapper_reads_a_real_response(): void
    {
        $mapped = (new OpenFoodFactsMapper)->map($this->fixture('off-found'));

        $this->assertSame('Simply Asia', $mapped['brand']);
        $this->assertSame(155.0, $mapped['package_quantity']);
        $this->assertSame('g', $mapped['package_unit']);
        $this->assertSame(52.0, $mapped['serving_quantity']);
        $this->assertSame('g', $mapped['serving_unit']);
        $this->assertEquals(71.15, $mapped['nutrition']['per_100']['carbs']);
        $this->assertEquals(37, $mapped['nutrition']['per_serving']['carbs']);
        $this->assertEquals(200, $mapped['nutrition']['per_serving']['kcal']);
        // Grams in the response, milligrams on a label.
        $this->assertEquals(288, $mapped['nutrition']['per_100']['sodium']);
        $this->assertStringContainsString('openfoodfacts', $mapped['image_url']);
    }

    public function test_a_miss_is_read_from_the_body_not_the_status_code(): void
    {
        $this->assertNull((new OpenFoodFactsMapper)->map($this->fixture('off-missing')));
        $this->assertNull((new OpenFoodFactsMapper)->map(['status' => 0, 'product' => ['product_name' => 'x']]));
    }

    public function test_per_serving_values_are_worked_out_when_missing(): void
    {
        $mapped = (new OpenFoodFactsMapper)->map([
            'status' => 1,
            'code' => '1',
            'product' => [
                'product_name' => 'Oats',
                'quantity' => '2 x 500 g',
                'serving_quantity' => 40,
                'nutriments' => ['carbohydrates_100g' => 60, 'energy-kcal_100g' => 370],
            ],
        ]);

        $this->assertSame(1000.0, $mapped['package_quantity']);
        $this->assertEquals(24, $mapped['nutrition']['per_serving']['carbs']);
        $this->assertEquals(148, $mapped['nutrition']['per_serving']['kcal']);
    }

    public function test_the_usda_mapper_only_accepts_a_matching_gtin(): void
    {
        $response = $this->fixture('usda-search');
        $mapped = (new UsdaMapper)->map($response, '0737628064502');

        $this->assertSame('Simply Asia', $mapped['brand']);
        $this->assertSame(5.5, $mapped['package_quantity']);
        $this->assertSame('oz', $mapped['package_unit']);
        $this->assertSame(52.0, $mapped['serving_quantity']);
        $this->assertEquals(71.2, $mapped['nutrition']['per_100']['carbs']);
        $this->assertEquals(37.02, $mapped['nutrition']['per_serving']['carbs']);
        $this->assertEquals(288, $mapped['nutrition']['per_100']['sodium']);
        $this->assertStringStartsWith('Thai Peanut Noodle Kit', $mapped['name']);

        // The search is full text: a result for another code is not this one.
        $this->assertNull((new UsdaMapper)->map($response, '4006381333931'));
    }

    // ------------------------------------------------------------ endpoint

    public function test_a_known_product_is_fetched_once_and_then_served_locally(): void
    {
        Http::fake(['world.openfoodfacts.org/*' => Http::response($this->fixture('off-found'))]);

        $this->lookup('737628064502')
            ->assertOk()
            ->assertJson(['found' => true, 'cached' => false, 'product' => ['barcode' => '0737628064502', 'package_label' => '155 g']]);

        $this->lookup('0737628064502')->assertOk()->assertJson(['cached' => true]);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains($r->header('User-Agent')[0], 'someone@example.com'));
        $this->assertSame(1, Product::count());
    }

    public function test_usda_is_asked_when_open_food_facts_has_nothing(): void
    {
        Http::fake([
            'world.openfoodfacts.org/*' => Http::response($this->fixture('off-missing'), 404),
            'api.nal.usda.gov/*' => Http::response($this->fixture('usda-search')),
        ]);

        $this->lookup('737628064502')->assertOk()->assertJson(['product' => ['source' => 'usda']]);
    }

    public function test_usda_is_asked_when_open_food_facts_is_down(): void
    {
        Http::fake([
            'world.openfoodfacts.org/*' => Http::response('busy', 503),
            'api.nal.usda.gov/*' => Http::response($this->fixture('usda-search')),
        ]);

        $this->lookup('737628064502')->assertOk()->assertJson(['product' => ['source' => 'usda']]);
    }

    public function test_the_usda_key_never_reaches_the_browser(): void
    {
        Http::fake([
            'world.openfoodfacts.org/*' => Http::response($this->fixture('off-missing'), 404),
            'api.nal.usda.gov/*' => Http::response($this->fixture('usda-search')),
        ]);

        $response = $this->lookup('737628064502');

        $this->assertStringNotContainsString('test-usda-key', $response->getContent());
        Http::assertSent(fn (Request $r) => ! str_contains($r->url(), 'nal.usda.gov') || $r['api_key'] === 'test-usda-key');
    }

    public function test_an_unknown_barcode_asks_for_the_manual_form_and_is_not_refetched(): void
    {
        Http::fake([
            'world.openfoodfacts.org/*' => Http::response($this->fixture('off-missing'), 404),
            'api.nal.usda.gov/*' => Http::response(['foods' => []]),
        ]);

        $this->lookup('4006381333931')->assertNotFound()->assertJson(['found' => false, 'barcode' => '4006381333931']);
        $count = count(Http::recorded());

        $this->lookup('4006381333931')->assertNotFound();
        $this->assertCount($count, Http::recorded());
    }

    public function test_an_outage_is_not_remembered_as_a_miss(): void
    {
        Http::fakeSequence('world.openfoodfacts.org/*')
            ->push('busy', 503)
            ->push($this->fixture('off-found'));
        Http::fake(['api.nal.usda.gov/*' => Http::response(['foods' => []])]);

        $this->lookup('737628064502')->assertNotFound();
        $this->lookup('737628064502')->assertOk();
    }

    public function test_a_misread_is_refused_before_anything_is_fetched(): void
    {
        Http::fake();

        $this->lookup('737628064503')->assertStatus(400);
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------- by hand

    public function test_a_product_entered_by_hand_is_found_next_time_without_a_lookup(): void
    {
        Http::fake();

        $this->actingAs($this->user)->postJson(route('products.store'), [
            'barcode' => '4006381333931',
            'name' => 'Store brand oats',
            'package_quantity' => 42,
            'package_unit' => 'oz',
            'serving_quantity' => 40,
            'serving_unit' => 'g',
            'nutrition' => ['kcal' => 150, 'carbs' => 27],
            'ingredient_name' => 'rolled oats',
        ])->assertCreated()->assertJson(['product' => [
            'source' => 'manual',
            'package_label' => '42 oz',
            'ingredient' => ['name' => 'rolled oats'],
            'per_serving' => ['carbs' => 27],
        ]]);

        $this->lookup('4006381333931')->assertOk()->assertJson(['cached' => true]);
        Http::assertNothingSent();
        $this->assertEquals(67.5, Product::find('4006381333931')->per100('carbs'));
    }

    public function test_a_correction_changes_only_what_was_sent(): void
    {
        $product = Product::create([
            'barcode' => '0737628064502', 'name' => 'Noodles', 'brand' => 'Simply Asia',
            'package_quantity' => 155, 'package_unit' => 'g', 'source' => 'openfoodfacts',
        ]);
        $ingredient = Ingredient::create(['name' => 'rice noodles', 'category' => IngredientCategory::PantryDry, 'shelf_life_days' => 365]);

        $this->actingAs($this->user)
            ->patchJson(route('products.update', $product), ['package_quantity' => 8, 'package_unit' => 'oz', 'ingredient_id' => $ingredient->id])
            ->assertOk()
            ->assertJson(['product' => ['package_label' => '8 oz', 'brand' => 'Simply Asia', 'ingredient' => ['name' => 'rice noodles']]]);
    }
}
