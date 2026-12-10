<?php

namespace Tests\Feature;

use App\Interfaces\PaymentGatewayInterface;
use App\Interfaces\ShippingGatewayInterface;
use App\Models\Buyer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeShippingGateway;
use Tests\TestCase;

/**
 * Incident 2026-12-10: an account opened a store, bought its own product and
 * asked to withdraw the "income". A seller cannot order from their own store.
 */
class OwnStoreCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public int $snapCalls = 0;

    private User $seller;

    private Product $own;

    private Product $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->app->instance(PaymentGatewayInterface::class, new class($this) implements PaymentGatewayInterface
        {
            public function __construct(private OwnStoreCheckoutTest $test) {}

            public function getSnapToken(Transaction $transaction): ?string
            {
                $this->test->snapCalls++;

                return 'snap-token';
            }

            public function refund(Transaction $transaction, string $reason): string
            {
                return self::REFUND_DONE;
            }

            public function expirePayment(string $orderId): void {}
        });
        $this->app->bind(ShippingGatewayInterface::class, fn () => new FakeShippingGateway);

        $category = ProductCategory::create(['name' => 'Umum', 'slug' => 'umum', 'description' => 'x']);

        // Register, then "register-store": one user with both roles.
        $this->seller = $this->buyer();
        $this->seller->assignRole('store');
        $this->own = $this->product(Store::factory()->create(['user_id' => $this->seller->id]), $category, 'Barang Sendiri');

        $other = User::factory()->create();
        $other->assignRole('store');
        $this->foreign = $this->product(Store::factory()->create(['user_id' => $other->id]), $category, 'Barang Toko Lain');
    }

    private function buyer(): User
    {
        $user = User::factory()->create();
        $user->assignRole('buyer');
        Buyer::factory()->create(['user_id' => $user->id]);

        return $user;
    }

    private function product(Store $store, ProductCategory $category, string $name): Product
    {
        return Product::create([
            'store_id' => $store->id,
            'product_category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => 'x',
            'condition' => 'new',
            'price' => 1000,
            'weight' => 1,
            'stock' => 5,
        ]);
    }

    private function order(Product $product): array
    {
        return [
            'shipping' => 'JNE',
            'shipping_type' => 'REG',
            'products' => [['product_id' => $product->id, 'qty' => 1]],
        ];
    }

    private function buy(User $user, string $uri, array $payload)
    {
        return $this->actingAs($user, 'sanctum')
            ->withHeaders(['X-Idempotency-Key' => (string) Str::uuid()])
            ->postJson($uri, ['address_id' => 1, 'address' => 'Jl. Uji', 'city' => 'Jakarta', 'postal_code' => '12345'] + $payload);
    }

    private function assertNothingHappened(): void
    {
        $this->assertSame(0, Transaction::count(), 'tidak boleh ada pesanan');
        $this->assertSame(0, $this->snapCalls, 'Midtrans tidak boleh dipanggil');
        $this->assertSame(5, $this->own->fresh()->stock);
        $this->assertSame(5, $this->foreign->fresh()->stock);
    }

    public function test_seller_cannot_order_from_their_own_store(): void
    {
        $this->buy($this->seller, '/api/transaction', $this->order($this->own))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Tidak bisa membeli dari toko sendiri.');

        $this->assertNothingHappened();
    }

    public function test_own_store_anywhere_in_a_multi_store_cart_rejects_the_whole_checkout(): void
    {
        // Own store last: the other store's order must not be created first.
        $this->buy($this->seller, '/api/transaction/checkout', [
            'orders' => [$this->order($this->foreign), $this->order($this->own)],
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Tidak bisa membeli dari toko sendiri.');

        $this->assertNothingHappened();
    }

    public function test_another_buyer_can_order_from_that_store(): void
    {
        $this->buy($this->buyer(), '/api/transaction', $this->order($this->own))->assertStatus(201);

        $this->assertSame(1, Transaction::count());
        $this->assertSame(1, $this->snapCalls);
        $this->assertSame(4, $this->own->fresh()->stock);
    }

    public function test_seller_can_still_order_from_another_store(): void
    {
        $this->buy($this->seller, '/api/transaction', $this->order($this->foreign))->assertStatus(201);

        $this->assertSame(4, $this->foreign->fresh()->stock);
    }
}
