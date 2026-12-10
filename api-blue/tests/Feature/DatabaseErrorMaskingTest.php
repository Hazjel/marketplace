<?php

namespace Tests\Feature;

use App\Interfaces\PaymentGatewayInterface;
use App\Interfaces\ShippingGatewayInterface;
use App\Models\Address;
use App\Models\Buyer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakePaymentGateway;
use Tests\Support\FakeShippingGateway;
use Tests\TestCase;

/**
 * Security review 2026-12-10, F6: a 300 character postal code made checkout
 * and the address form answer 500 with the database's own message: the SQL
 * statement, the host and the database name. The request rules now stop such
 * a value, and whatever the database still refuses stays out of the response.
 */
class DatabaseErrorMaskingTest extends TestCase
{
    use RefreshDatabase;

    private User $buyerUser;

    private User $sellerUser;

    private Store $store;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->buyerUser = User::factory()->create();
        $this->buyerUser->assignRole('buyer');
        Buyer::factory()->create(['user_id' => $this->buyerUser->id]);

        $this->sellerUser = User::factory()->create();
        $this->sellerUser->assignRole('store');
        $this->store = Store::factory()->create(['user_id' => $this->sellerUser->id]);

        $category = ProductCategory::create(['name' => 'Umum', 'slug' => 'umum-f6', 'description' => 'Umum']);
        $this->product = Product::create([
            'store_id' => $this->store->id,
            'product_category_id' => $category->id,
            'name' => 'Barang Uji',
            'slug' => 'barang-uji-f6',
            'description' => 'Deskripsi',
            'condition' => 'new',
            'price' => 100000,
            'weight' => 1,
            'stock' => 10,
        ]);

        $this->app->bind(ShippingGatewayInterface::class, fn () => new FakeShippingGateway);
        $this->app->bind(PaymentGatewayInterface::class, fn () => new FakePaymentGateway);
    }

    /**
     * From here on the database refuses every write to $table, with the
     * message PostgreSQL gives for a value that is too long for its column.
     */
    private function databaseRefusesWritesTo(string $table): void
    {
        DB::connection()->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use ($table) {
            if (preg_match('/^(insert into|update|delete from) "'.$table.'"/', $sql) === 1) {
                throw new QueryException(
                    (string) $connection->getName(),
                    $sql,
                    $bindings,
                    new PDOException('SQLSTATE[22001]: String data, right truncated: 7 ERROR:  value too long for type character varying(255)'),
                );
            }
        });
    }

    private function assertMasked(TestResponse $response): void
    {
        $response->assertStatus(500)->assertJsonPath('message', 'Terjadi kesalahan pada server.');

        foreach (['SQLSTATE', 'insert into', 'update "', 'delete from', 'Connection:', 'character varying'] as $leak) {
            $this->assertStringNotContainsString($leak, $response->getContent());
        }
    }

    /** @param  array<string, mixed>  $overrides */
    private function singleStoreCheckout(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->buyerUser, 'sanctum')
            ->withHeaders(['X-Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/transaction', array_merge([
                'address_id' => 1,
                'address' => 'Jl. Uji',
                'city' => 'Jakarta',
                'postal_code' => '12345',
                'shipping' => 'JNE',
                'shipping_type' => 'REG',
                'products' => [['product_id' => $this->product->id, 'qty' => 1]],
            ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $orderOverrides
     */
    private function multiStoreCheckout(array $overrides = [], array $orderOverrides = []): TestResponse
    {
        return $this->actingAs($this->buyerUser, 'sanctum')
            ->withHeaders(['X-Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/transaction/checkout', array_merge([
                'address_id' => 1,
                'address' => 'Jl. Uji',
                'city' => 'Jakarta',
                'postal_code' => '12345',
                'orders' => [array_merge([
                    'shipping' => 'JNE',
                    'shipping_type' => 'REG',
                    'products' => [['product_id' => $this->product->id, 'qty' => 1]],
                ], $orderOverrides)],
            ], $overrides));
    }

    /** @return array<string, mixed> */
    private function addressPayload(): array
    {
        return [
            'label' => 'Rumah',
            'recipient_name' => 'Pembeli',
            'phone' => '081234567890',
            'address' => 'Jl. Uji No. 1',
            'city' => 'Jakarta',
            'city_id' => '17',
            'postal_code' => '12345',
        ];
    }

    private function paidOrder(): Transaction
    {
        $order = $this->unpaidOrder();
        $order->forceFill(['payment_status' => 'paid'])->save();

        return $order;
    }

    private function unpaidOrder(): Transaction
    {
        return Transaction::create([
            'code' => 'F6-'.Str::random(8),
            'buyer_id' => $this->buyerUser->buyer->id,
            'store_id' => $this->store->id,
            'address_id' => 1,
            'address' => 'Jl. Uji',
            'city' => 'Jakarta',
            'postal_code' => '12345',
            'shipping' => 'JNE',
            'shipping_type' => 'REG',
            'shipping_cost' => 15000,
            'tax' => 0,
            'grand_total' => 115000,
            'payment_status' => 'unpaid',
            'delivery_status' => 'pending',
        ]);
    }

    public function test_a_database_error_at_checkout_is_not_shown_to_the_buyer(): void
    {
        $this->databaseRefusesWritesTo('transactions');

        $this->assertMasked($this->singleStoreCheckout());
        $this->assertMasked($this->multiStoreCheckout());

        $this->assertSame(0, Transaction::count());
        $this->assertSame(10, $this->product->fresh()->stock);
    }

    public function test_a_database_error_while_shipping_an_order_is_not_shown_to_the_seller(): void
    {
        $order = $this->paidOrder();
        $this->databaseRefusesWritesTo('transactions');

        $response = $this->actingAs($this->sellerUser, 'sanctum')
            ->putJson('/api/transaction/'.$order->id, ['delivery_status' => 'processing']);

        $this->assertMasked($response);
        $this->assertSame('pending', $order->fresh()->delivery_status);
    }

    public function test_a_database_error_while_deleting_an_order_is_not_shown_to_the_seller(): void
    {
        $order = $this->unpaidOrder();
        $this->databaseRefusesWritesTo('transactions');

        $response = $this->actingAs($this->sellerUser, 'sanctum')
            ->deleteJson('/api/transaction/'.$order->id);

        $this->assertMasked($response);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_a_database_error_while_saving_an_address_is_not_shown_to_the_buyer(): void
    {
        $address = Address::create([...$this->addressPayload(), 'user_id' => $this->buyerUser->id]);
        $this->databaseRefusesWritesTo('addresses');

        $this->assertMasked($this->actingAs($this->buyerUser, 'sanctum')
            ->postJson('/api/address', $this->addressPayload()));
        $this->assertMasked($this->actingAs($this->buyerUser, 'sanctum')
            ->putJson('/api/address/'.$address->id, [...$this->addressPayload(), 'label' => 'Kantor']));

        $this->assertSame(1, Address::count());
        $this->assertSame('Rumah', $address->fresh()->label);
    }

    public function test_a_refusal_with_its_own_message_still_reaches_the_client(): void
    {
        $order = $this->unpaidOrder();

        $this->actingAs($this->sellerUser, 'sanctum')
            ->putJson('/api/transaction/'.$order->id, ['delivery_status' => 'processing'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pesanan belum dibayar');
    }

    /** @return array<string, array{string, int}> */
    public static function checkoutStringFields(): array
    {
        return [
            'address' => ['address', 1000],
            'city' => ['city', 255],
            'postal_code' => ['postal_code', 255],
            'shipping' => ['shipping', 255],
            'shipping_type' => ['shipping_type', 255],
        ];
    }

    #[DataProvider('checkoutStringFields')]
    public function test_checkout_refuses_a_string_longer_than_its_column(string $field, int $max): void
    {
        $tooLong = [$field => str_repeat('a', $max + 1)];
        $perOrder = in_array($field, ['shipping', 'shipping_type'], true);

        $this->singleStoreCheckout($tooLong)
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);
        $this->multiStoreCheckout($perOrder ? [] : $tooLong, $perOrder ? $tooLong : [])
            ->assertStatus(422)
            ->assertJsonValidationErrors($perOrder ? 'orders.0.'.$field : $field);

        $this->assertSame(0, Transaction::count());
    }

    public function test_checkout_refuses_an_overlong_variant_id_and_voucher_code(): void
    {
        $long = str_repeat('a', 256);

        $this->singleStoreCheckout([
            'voucher_code' => $long,
            'products' => [['product_id' => $this->product->id, 'qty' => 1, 'variant_id' => $long]],
        ])->assertStatus(422)->assertJsonValidationErrors(['voucher_code', 'products.0.variant_id']);

        $this->multiStoreCheckout([], [
            'voucher_code' => $long,
            'products' => [['product_id' => $this->product->id, 'qty' => 1, 'variant_id' => $long]],
        ])->assertStatus(422)->assertJsonValidationErrors(['orders.0.voucher_code', 'orders.0.products.0.variant_id']);
    }

    public function test_checkout_accepts_the_longest_allowed_strings(): void
    {
        $this->singleStoreCheckout([
            'address' => str_repeat('a', 1000),
            'city' => str_repeat('b', 255),
            'postal_code' => str_repeat('1', 255),
        ])->assertStatus(201);
    }

    /** @return array<string, array{string, int}> */
    public static function addressStringFields(): array
    {
        return [
            'label' => ['label', 255],
            'recipient_name' => ['recipient_name', 255],
            'phone' => ['phone', 255],
            'address' => ['address', 1000],
            'city' => ['city', 255],
            'city_id' => ['city_id', 255],
            'postal_code' => ['postal_code', 255],
        ];
    }

    #[DataProvider('addressStringFields')]
    public function test_address_refuses_a_string_longer_than_its_column(string $field, int $max): void
    {
        $address = Address::create([...$this->addressPayload(), 'user_id' => $this->buyerUser->id]);
        $payload = [...$this->addressPayload(), $field => str_repeat('a', $max + 1)];

        $this->actingAs($this->buyerUser, 'sanctum')
            ->postJson('/api/address', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);
        $this->actingAs($this->buyerUser, 'sanctum')
            ->putJson('/api/address/'.$address->id, $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);

        $this->assertSame(1, Address::count());
        $this->assertSame($this->addressPayload()[$field], $address->fresh()->{$field});
    }

    public function test_address_accepts_the_longest_allowed_strings(): void
    {
        $payload = [...$this->addressPayload(), 'address' => str_repeat('a', 1000), 'label' => str_repeat('b', 255)];

        $this->actingAs($this->buyerUser, 'sanctum')
            ->postJson('/api/address', $payload)
            ->assertOk()
            ->assertJsonPath('data.label', $payload['label']);
    }
}
