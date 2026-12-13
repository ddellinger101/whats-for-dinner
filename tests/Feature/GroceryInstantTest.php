<?php

namespace Tests\Feature;

use App\Enums\GroceryAisle;
use App\Enums\GroceryItemStatus;
use App\Enums\IngredientCategory;
use App\Models\GroceryListItem;
use App\Models\Ingredient;
use App\Models\User;
use App\Services\GroceryListBuilder;
use Database\Seeders\HouseholdSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Every change on the grocery list happens on screen first and is saved in the
 * background. These are the answers that background request gets back: enough
 * to redraw one row and its counts, never a redirect to the whole page.
 */
class GroceryInstantTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HouseholdSeeder::class);
        $this->user = User::factory()->create();
        Queue::fake();
    }

    private function item(string $name = 'Bananas'): GroceryListItem
    {
        return (new GroceryListBuilder)->addManual($name, 2.0, 'lb');
    }

    public function test_adding_answers_with_the_row_and_where_it_was_filed(): void
    {
        $response = $this->actingAs($this->user)
            ->postJson(route('grocery.store'), ['item_name' => 'Paper towels', 'aisle' => GroceryAisle::Bakery->value])
            ->assertOk()
            ->assertJson(['aisle' => GroceryAisle::Bakery->value, 'needed' => 1, 'inCart' => 0]);

        $item = GroceryListItem::sole();
        $this->assertSame($item->id, $response->json('id'));
        $this->assertStringContainsString('data-id="'.$item->id.'"', $response->json('html'));
        $this->assertStringContainsString('Paper towels', $response->json('html'));
    }

    public function test_adding_without_an_aisle_reports_the_one_guessed(): void
    {
        $this->actingAs($this->user)
            ->postJson(route('grocery.store'), ['item_name' => 'Something unheard of'])
            ->assertOk()
            ->assertJsonStructure(['id', 'aisle', 'html']);
    }

    public function test_a_bad_add_is_refused_rather_than_redirected(): void
    {
        $this->actingAs($this->user)
            ->postJson(route('grocery.store'), ['item_name' => ''])
            ->assertUnprocessable();
    }

    public function test_changing_the_amount_answers_with_the_redrawn_row(): void
    {
        $item = $this->item();

        $response = $this->actingAs($this->user)
            ->postJson(route('grocery.quantity', $item), ['quantity' => '5', 'unit' => 'lb'])
            ->assertOk();

        $this->assertEquals(5.0, (float) $item->fresh()->quantity);
        $this->assertStringContainsString('5 lb', $response->json('html'));
    }

    public function test_moving_aisle_answers_with_the_new_aisle(): void
    {
        $item = $this->item();

        $this->actingAs($this->user)
            ->postJson(route('grocery.aisle', $item), ['aisle' => GroceryAisle::Frozen->value])
            ->assertOk()
            ->assertJson(['aisle' => GroceryAisle::Frozen->value]);

        $this->assertSame(GroceryAisle::Frozen, $item->fresh()->aisle);
    }

    public function test_ticking_answers_with_the_bought_row(): void
    {
        $item = $this->item();

        $response = $this->actingAs($this->user)
            ->postJson(route('grocery.toggle', $item))
            ->assertOk()
            ->assertJson(['purchased' => true, 'needed' => 0, 'inCart' => 1]);

        $this->assertStringContainsString('data-bought="true"', $response->json('html'));
    }

    public function test_removing_answers_with_counts(): void
    {
        $item = $this->item();
        $this->item('Milk');

        $this->actingAs($this->user)
            ->deleteJson(route('grocery.destroy', $item))
            ->assertOk()
            ->assertExactJson(['needed' => 1, 'inCart' => 0]);

        $this->assertNull(GroceryListItem::find($item->id));
    }

    public function test_already_have_it_answers_with_counts(): void
    {
        $ingredient = Ingredient::create(['name' => 'Rice', 'category' => IngredientCategory::PantryDry, 'shelf_life_days' => 365]);
        $item = (new GroceryListBuilder)->addForIngredient($ingredient);

        $this->actingAs($this->user)
            ->postJson(route('grocery.stocked', $item))
            ->assertOk()
            ->assertExactJson(['needed' => 0, 'inCart' => 0]);
    }

    public function test_clearing_bought_answers_with_counts(): void
    {
        $this->item()->update(['status' => GroceryItemStatus::Purchased]);
        $this->item('Milk');

        $this->actingAs($this->user)
            ->postJson(route('grocery.clear'))
            ->assertOk()
            ->assertExactJson(['needed' => 1, 'inCart' => 0]);
    }

    /** The plain form posts still work, for a browser without the script. */
    public function test_without_the_script_each_action_still_redirects(): void
    {
        $item = $this->item();

        $this->actingAs($this->user)
            ->from(route('grocery'))
            ->post(route('grocery.aisle', $item), ['aisle' => GroceryAisle::Frozen->value])
            ->assertRedirect(route('grocery'));
    }

    /** The empty checkbox has a border colour of its own, not white-on-white. */
    public function test_the_list_renders_with_a_visible_empty_checkbox(): void
    {
        $this->item();

        $this->actingAs($this->user)
            ->get(route('grocery'))
            ->assertOk()
            ->assertSee('border-ink-300', false)
            ->assertSee('id="grocery-section-template"', false);
    }
}
