<?php

namespace Tests\Feature;

use App\Interfaces\BuyerBalanceRepositoryInterface;
use App\Interfaces\PaymentGatewayInterface;
use App\Interfaces\ShippingGatewayInterface;
use App\Models\Buyer;
use App\Models\BuyerBalanceHistory;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Store;
use App\Models\StoreBalance;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Withdrawal;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeShippingGateway;
use Tests\TestCase;

/**
 * Security review F2: on the Midtrans sandbox a "payment" costs nothing, so
 * while midtrans.isProduction is off no store balance may be withdrawn and no
 * Saldo Blukios may pay an order. Refunds into Saldo and everything else keep
 * working, and the public health check tells clients the mode.
 *
 * One order = 100.000 + 15.000 shipping + 1.000 fee = 116.000.
 */
class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    private const WITHDRAWAL_REFUSED = 'Penarikan dana tidak tersedia: Blukios sedang dalam mode demo (pembayaran uji).';

    private const SALDO_REFUSED = 'Saldo Blukios tidak bisa dipakai: Blukios sedang dalam mode demo (pembayaran uji).';

    public int $snapCalls = 0;

    /** Shipping quotes asked of the gateway: a refused checkout must not get that far. */
    public int $quotes = 0;

    private User $seller;

    private StoreBalance $storeBalance;

    private Product $product;

    private User $buyerUser;

    private Buyer $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
        Storage::fake('public');

        $this->app->instance(PaymentGatewayInterface::class, new class($this) implements PaymentGatewayInterface
        {
            public function __construct(private DemoModeTest $test) {}

            public function getSnapToken(Transaction $transaction): ?string
            {
                $this->test->snapCalls++;

                return 'snap-token';
            }

            // A virtual-account payment: Midtrans cannot refund it, so the
            // refund goes to Saldo Blukios.
            public function refund(Transaction $transaction, string $reason): string
            {
                return self::REFUND_MANUAL;
            }

            public function expirePayment(string $orderId): void {}
        });
        $this->app->instance(ShippingGatewayInterface::class, new class($this) extends FakeShippingGateway
        {
            public function __construct(private DemoModeTest $test)
            {
                parent::__construct();
            }

            public function calculateCosts(int $originId, int $destinationId, int $weightGrams, ?string $destinationCityName = null): array
            {
                $this->test->quotes++;

                return parent::calculateCosts($originId, $destinationId, $weightGrams, $destinationCityName);
            }
        });

        $this->seller = User::factory()->create();
        $this->seller->assignRole('store');
        $store = Store::factory()->create(['user_id' => $this->seller->id]);
        $this->storeBalance = StoreBalance::create(['store_id' => $store->id, 'balance' => 500_000, 'pending_balance' => 0]);

        $category = ProductCategory::create(['name' => 'Umum', 'slug' => 'umum', 'description' => 'x']);
        $this->product = Product::create([
            'store_id' => $store->id,
            'product_category_id' => $category->id,
            'name' => 'Gadget',
            'slug' => 'gadget',
            'description' => 'x',
            'condition' => 'new',
            'price' => 100_000,
            'weight' => 1,
            'stock' => 5,
        ]);

        $this->buyerUser = User::factory()->create();
        $this->buyerUser->assignRole('buyer');
        $this->buyer = Buyer::factory()->create(['user_id' => $this->buyerUser->id]);
    }

    private function sandbox(): void
    {
        config(['midtrans.isProduction' => false]);
    }

    private function production(): void
    {
        config(['midtrans.isProduction' => true]);
    }

    private function withdraw(): TestResponse
    {
        return $this->actingAs($this->seller)->postJson('/api/withdrawal', [
            'store_balance_id' => $this->storeBalance->id,
            'amount' => 100_000,
            'bank_name' => 'bni',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'Penjual',
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    private function approve(string $id): TestResponse
    {
        return $this->actingAs($this->admin())->post("/api/withdrawal/{$id}/approve", [
            'proof' => UploadedFile::fake()->image('bukti.png'),
        ], ['Accept' => 'application/json']);
    }

    /** @param  array<string, mixed>  $extra */
    private function buy(string $uri, array $extra = []): TestResponse
    {
        $order = [
            'shipping' => 'JNE',
            'shipping_type' => 'REG',
            'products' => [['product_id' => $this->product->id, 'qty' => 1]],
        ];

        return $this->actingAs($this->buyerUser, 'sanctum')
            ->withHeaders(['X-Idempotency-Key' => (string) Str::uuid()])
            ->postJson($uri, ['address_id' => 1, 'address' => 'Jl. Uji', 'city' => 'Jakarta', 'postal_code' => '12345']
                + ($uri === '/api/transaction' ? $order : ['orders' => [$order]])
                + $extra);
    }

    private function giveSaldo(int $amount): void
    {
        app(BuyerBalanceRepositoryInterface::class)->credit($this->buyer->id, (string) $amount, BuyerBalanceHistory::TYPE_REFUND, 'seed:'.$amount);
    }

    private function saldo(): int
    {
        return (int) $this->buyer->fresh()->balance;
    }

    public function test_sandbox_refuses_a_withdrawal_request(): void
    {
        $this->sandbox();

        $this->withdraw()->assertStatus(422)->assertJsonPath('message', self::WITHDRAWAL_REFUSED);

        $this->assertSame(0, Withdrawal::count());
        $this->assertEquals(500_000, $this->storeBalance->fresh()->balance);
    }

    public function test_sandbox_refuses_approving_a_withdrawal_but_rejecting_still_returns_the_money(): void
    {
        // Requested while payments were real (or before this rule existed).
        $this->production();
        $id = $this->withdraw()->assertCreated()->json('data.id');
        $this->assertEquals(400_000, $this->storeBalance->fresh()->balance);

        $this->sandbox();

        $this->approve($id)->assertStatus(422)->assertJsonPath('message', self::WITHDRAWAL_REFUSED);
        $withdrawal = Withdrawal::findOrFail($id);
        $this->assertSame('pending', $withdrawal->status);
        $this->assertNull($withdrawal->proof);

        $this->actingAs($this->admin())->postJson("/api/withdrawal/{$id}/reject")->assertOk();
        $this->assertSame('rejected', Withdrawal::findOrFail($id)->status);
        $this->assertEquals(500_000, $this->storeBalance->fresh()->balance);
    }

    public function test_production_requests_and_approves_a_withdrawal_as_before(): void
    {
        $this->production();

        $id = $this->withdraw()->assertCreated()->json('data.id');
        $this->approve($id)->assertOk();

        $this->assertSame('approved', Withdrawal::findOrFail($id)->status);
        $this->assertEquals(400_000, $this->storeBalance->fresh()->balance);
    }

    public function test_sandbox_refuses_paying_with_saldo_on_both_checkout_routes(): void
    {
        $this->sandbox();
        $this->giveSaldo(200_000);

        foreach (['/api/transaction', '/api/transaction/checkout'] as $uri) {
            $this->buy($uri, ['use_balance' => true])
                ->assertStatus(422)
                ->assertJsonPath('message', self::SALDO_REFUSED);
        }

        $this->assertSame(0, Transaction::count(), 'tidak boleh ada pesanan');
        $this->assertSame(0, $this->snapCalls, 'Midtrans tidak boleh dipanggil');
        $this->assertSame(0, $this->quotes, 'ongkir tidak boleh dihitung');
        $this->assertSame(5, $this->product->fresh()->stock);
        $this->assertSame(200_000, $this->saldo());
        $this->assertSame(0, BuyerBalanceHistory::where('type', BuyerBalanceHistory::TYPE_PAYMENT)->count());
    }

    public function test_sandbox_checkout_without_saldo_still_works(): void
    {
        $this->sandbox();
        $this->giveSaldo(200_000);

        $this->buy('/api/transaction')->assertStatus(201);
        $this->buy('/api/transaction/checkout', ['use_balance' => false])->assertStatus(201);

        $this->assertSame(2, Transaction::count());
        $this->assertSame(2, $this->snapCalls);
        $this->assertSame(200_000, $this->saldo());
    }

    /** Review probe F2b: a sandbox payment refunded into Saldo, then spent at a store. */
    public function test_sandbox_refund_still_lands_in_saldo_but_cannot_be_spent(): void
    {
        $this->sandbox();

        $code = $this->buy('/api/transaction')->assertStatus(201)->json('data.code');
        $this->postJson('/api/midtrans-callback', [
            'order_id' => $code,
            'status_code' => '200',
            'gross_amount' => '116000.00',
            'signature_key' => hash('sha512', $code.'200'.'116000.00'.config('midtrans.serverKey')),
            'transaction_status' => 'settlement',
            'payment_type' => 'bank_transfer',
        ])->assertOk();
        $order = Transaction::where('code', $code)->firstOrFail();
        $this->assertSame('paid', $order->payment_status);

        $this->actingAs($this->seller)->postJson("/api/transaction/{$order->id}/cancel", ['reason' => 'Stok habis di gudang'])
            ->assertOk()
            ->assertJsonPath('data.refund_method', 'balance');
        $this->assertSame(116_000, $this->saldo());

        $this->buy('/api/transaction/checkout', ['use_balance' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', self::SALDO_REFUSED);

        $this->assertSame(1, Transaction::count());
        $this->assertSame(116_000, $this->saldo());
    }

    public function test_production_pays_with_saldo_as_before(): void
    {
        $this->production();
        $this->giveSaldo(200_000);

        $this->buy('/api/transaction/checkout', ['use_balance' => true])->assertStatus(201);

        $this->assertSame('paid', Transaction::firstOrFail()->payment_status);
        $this->assertSame(0, $this->snapCalls);
        $this->assertSame(84_000, $this->saldo());
    }

    public function test_health_reports_the_payment_mode_and_no_key(): void
    {
        $this->sandbox();
        $response = $this->getJson('/api/health')->assertOk()->assertJsonPath('payment_mode', 'sandbox');
        $this->assertStringNotContainsString((string) config('midtrans.serverKey'), $response->getContent());

        $this->production();
        $this->getJson('/api/health')->assertOk()->assertJsonPath('payment_mode', 'production');
    }
}
