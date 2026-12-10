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
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeShippingGateway;
use Tests\TestCase;

/**
 * Security review F5: the 50 kg cap of the incident fix is per product unit,
 * so quantity still bought tonnes of shipping (40 x 50 kg was quoted as 2 t),
 * and shipping is paid to the seller. One order, i.e. everything bought from
 * one store in a checkout, now weighs at most Product::MAX_WEIGHT_KG.
 */
class OrderWeightCapTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = 'Berat total satu pesanan maksimal 50 kg per toko. Kurangi jumlah barang atau pisahkan menjadi beberapa pesanan.';

    public int $snapCalls = 0;

    /** @var list<int> grams the shipping gateway was asked to quote */
    public array $quotedGrams = [];

    private User $buyer;

    private ProductCategory $category;

    private Store $storeA;

    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->app->instance(PaymentGatewayInterface::class, new class($this) implements PaymentGatewayInterface
        {
            public function __construct(private OrderWeightCapTest $test) {}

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
        $this->app->instance(ShippingGatewayInterface::class, new class($this) extends FakeShippingGateway
        {
            public function __construct(private OrderWeightCapTest $test)
            {
                parent::__construct();
            }

            public function calculateCosts(int $originId, int $destinationId, int $weightGrams, ?string $destinationCityName = null): array
            {
                $this->test->quotedGrams[] = $weightGrams;

                return parent::calculateCosts($originId, $destinationId, $weightGrams, $destinationCityName);
            }
        });

        $this->category = ProductCategory::create(['name' => 'Umum', 'slug' => 'umum', 'description' => 'x']);
        $this->storeA = $this->store();
        $this->storeB = $this->store();

        $this->buyer = User::factory()->create();
        $this->buyer->assignRole('buyer');
        Buyer::factory()->create(['user_id' => $this->buyer->id]);
    }

    private function store(): Store
    {
        $seller = User::factory()->create();
        $seller->assignRole('store');

        return Store::factory()->create(['user_id' => $seller->id]);
    }

    private function product(Store $store, float $kg): Product
    {
        $name = 'Barang '.Str::random(6);

        return Product::create([
            'store_id' => $store->id,
            'product_category_id' => $this->category->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => 'x',
            'condition' => 'new',
            'price' => 1000,
            'weight' => $kg,
            'stock' => 100,
        ]);
    }

    /** @param  list<array{0: Product, 1: int}>  $items  [product, qty] of one store */
    private function order(array $items): array
    {
        return [
            'shipping' => 'JNE',
            'shipping_type' => 'REG',
            'products' => array_map(fn (array $item) => ['product_id' => $item[0]->id, 'qty' => $item[1]], $items),
        ];
    }

    private function buy(string $uri, array $payload): TestResponse
    {
        return $this->actingAs($this->buyer, 'sanctum')
            ->withHeaders(['X-Idempotency-Key' => (string) Str::uuid()])
            ->postJson($uri, ['address_id' => 1, 'address' => 'Jl. Uji', 'city' => 'Jakarta', 'postal_code' => '12345'] + $payload);
    }

    private function assertRefused(TestResponse $response, string $message = self::REFUSED): void
    {
        $response->assertStatus(422)->assertJsonPath('message', $message);

        $this->assertSame(0, Transaction::count(), 'tidak boleh ada pesanan');
        $this->assertSame(0, $this->snapCalls, 'Midtrans tidak boleh dipanggil');
        $this->assertSame([], $this->quotedGrams, 'ongkir tidak boleh dihitung');
        $this->assertSame(0, Product::where('stock', '<', 100)->count(), 'stok tidak boleh berubah');
    }

    public function test_two_units_of_30_kg_in_one_order_are_refused(): void
    {
        $this->assertRefused($this->buy('/api/transaction', $this->order([[$this->product($this->storeA, 30), 2]])));
    }

    public function test_two_units_of_20_kg_in_one_order_are_accepted(): void
    {
        $this->buy('/api/transaction', $this->order([[$this->product($this->storeA, 20), 2]]))->assertStatus(201);

        $this->assertSame(1, Transaction::count());
        $this->assertSame([40_000], $this->quotedGrams);
    }

    public function test_the_weight_is_summed_over_every_product_of_the_order(): void
    {
        $this->assertRefused($this->buy('/api/transaction', $this->order([
            [$this->product($this->storeA, 30), 1],
            [$this->product($this->storeA, 20.1), 1],
        ])));
    }

    public function test_exactly_50_kg_is_still_accepted(): void
    {
        $this->buy('/api/transaction', $this->order([
            [$this->product($this->storeA, 12.5), 2],
            [$this->product($this->storeA, 25), 1],
        ]))->assertStatus(201);

        $this->assertSame([50_000], $this->quotedGrams);
    }

    public function test_multi_store_checkout_refuses_the_whole_cart_when_one_store_order_is_too_heavy(): void
    {
        // The heavy order last: the light one must not be created first.
        $this->assertRefused($this->buy('/api/transaction/checkout', ['orders' => [
            $this->order([[$this->product($this->storeA, 20), 2]]),
            $this->order([[$this->product($this->storeB, 30), 2]]),
        ]]));
    }

    public function test_multi_store_checkout_caps_each_store_order_not_the_cart(): void
    {
        // 40 kg + 40 kg: two parcels from two stores.
        $this->buy('/api/transaction/checkout', ['orders' => [
            $this->order([[$this->product($this->storeA, 20), 2]]),
            $this->order([[$this->product($this->storeB, 20), 2]]),
        ]])->assertStatus(201);

        $this->assertSame(2, Transaction::count());
        $this->assertSame(1, $this->snapCalls);
        $this->assertSame([40_000, 40_000], $this->quotedGrams);
    }

    public function test_multi_store_checkout_refuses_two_orders_for_the_same_store(): void
    {
        // 2 x 15 kg twice: each entry is under the cap, the store would ship
        // 60 kg. Two different products, so only comparing stores catches it.
        $this->assertRefused($this->buy('/api/transaction/checkout', ['orders' => [
            $this->order([[$this->product($this->storeA, 15), 2]]),
            $this->order([[$this->product($this->storeA, 15), 2]]),
        ]]), 'Satu checkout hanya boleh berisi satu pesanan per toko. Gabungkan barang dari toko yang sama.');
    }
}
