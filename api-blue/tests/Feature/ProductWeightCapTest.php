<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Weight is in kg and sets the shipping cost, which is paid to the seller.
 * Incident 2026-12-10: a 100 kg product priced Rp1.000 shipped for
 * Rp1.000.000. Create and update refuse more than Product::MAX_WEIGHT_KG.
 */
class ProductWeightCapTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private Store $store;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->seller = User::factory()->create();
        $this->seller->assignRole('store');
        $this->store = Store::factory()->create(['user_id' => $this->seller->id]);

        $parent = ProductCategory::create(['name' => 'P', 'slug' => 'p-weight', 'description' => 'P']);
        $this->category = ProductCategory::create([
            'name' => 'C', 'slug' => 'c-weight', 'description' => 'C', 'parent_id' => $parent->id,
        ]);
    }

    private function create(float|int $weight): TestResponse
    {
        return $this->actingAs($this->seller, 'sanctum')->postJson('/api/product', [
            'store_id' => $this->store->id,
            'product_category_id' => $this->category->id,
            'name' => 'Produk',
            'description' => 'desc',
            'condition' => 'new',
            'price' => 1000,
            'stock' => 5,
            'weight' => $weight,
            'product_images' => [
                ['image' => UploadedFile::fake()->image('p.jpg'), 'is_thumbnail' => true],
            ],
        ]);
    }

    /** A row from before the cap, heavier than it allows. */
    private function existing(): Product
    {
        return Product::create([
            'store_id' => $this->store->id,
            'product_category_id' => $this->category->id,
            'name' => 'P', 'slug' => 'p-weight-cap',
            'description' => 'd', 'condition' => 'new',
            'price' => 1000, 'weight' => 100, 'stock' => 5,
        ]);
    }

    private function update(Product $product, float|int $weight): TestResponse
    {
        return $this->actingAs($this->seller, 'sanctum')->putJson("/api/product/{$product->id}", [
            'store_id' => $this->store->id,
            'product_category_id' => $this->category->id,
            'name' => 'P', 'description' => 'd', 'condition' => 'new',
            'price' => 1000, 'weight' => $weight, 'stock' => 5,
        ]);
    }

    public function test_weight_above_the_cap_is_rejected_on_create(): void
    {
        $this->create(Product::MAX_WEIGHT_KG + 0.01)
            ->assertStatus(422)
            ->assertJsonPath('errors.weight.0', 'Berat maksimal 50 kg (isi dalam kilogram, mis. 0.5 untuk 500 gram).');

        $this->assertSame(0, Product::count());
    }

    public function test_the_incident_weight_is_rejected_on_create(): void
    {
        $this->create(100)->assertStatus(422)->assertJsonValidationErrors('weight');
    }

    public function test_weight_at_the_cap_is_accepted_on_create(): void
    {
        $this->create(Product::MAX_WEIGHT_KG)->assertStatus(201);

        $this->assertEquals(50, Product::firstOrFail()->weight);
    }

    public function test_weight_above_the_cap_is_rejected_on_update(): void
    {
        $product = $this->existing();

        $this->update($product, Product::MAX_WEIGHT_KG + 0.01)
            ->assertStatus(422)
            ->assertJsonValidationErrors('weight');

        $this->assertEquals(100, $product->fresh()->weight, 'baris lama tidak diubah');
    }

    public function test_weight_at_the_cap_is_accepted_on_update(): void
    {
        $product = $this->existing();

        $this->update($product, Product::MAX_WEIGHT_KG)->assertStatus(200);

        $this->assertEquals(50, $product->fresh()->weight);
    }
}
