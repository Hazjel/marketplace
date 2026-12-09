<?php

namespace Tests\Feature;

use App\Interfaces\EscrowRepositoryInterface;
use App\Models\Buyer;
use App\Models\Store;
use App\Models\StoreBalance;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Withdrawal;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Income released by a completed order is withdrawable only
 * marketplace.withdrawal_hold_days after the release. Incident 2026-12-10:
 * a self-bought order was completed and Rp950.900 requested within minutes.
 */
class WithdrawalHoldTest extends TestCase
{
    use RefreshDatabase;

    /** What the incident order paid the seller: Rp1.000 goods - 10% fee + Rp1.000.000 shipping. */
    private const RELEASED = 1_000_900;

    private User $seller;

    private Store $store;

    private StoreBalance $balance;

    /** Older, freely withdrawable balance the store had before the release. */
    private int $balanceBefore = 0;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->seller = User::factory()->create();
        $this->seller->assignRole('store');
        $this->store = Store::factory()->create(['user_id' => $this->seller->id]);
        $this->balance = StoreBalance::create(['store_id' => $this->store->id, 'balance' => 0, 'pending_balance' => 0]);
    }

    /** A paid order goes through the real escrow: credited on payment, released on completion. */
    private function releaseOrderIncome(string $code = 'BLK-HOLD-1'): void
    {
        $buyerUser = User::factory()->create();
        $transaction = Transaction::create([
            'code' => $code,
            'buyer_id' => Buyer::factory()->create(['user_id' => $buyerUser->id])->id,
            'store_id' => $this->store->id,
            'address_id' => 1,
            'address' => 'Jl. Pembeli',
            'city' => 'Jakarta',
            'postal_code' => '12345',
            'shipping' => 'JNE',
            'shipping_type' => 'CTC',
            'shipping_cost' => 1_000_000,
            'tax' => 0,
            'service_fee' => 1000,
            'grand_total' => 1_002_000,
            'payment_status' => 'paid',
            'delivery_status' => 'completed',
        ]);

        $escrow = app(EscrowRepositoryInterface::class);
        $escrow->credit($transaction);
        $escrow->release($transaction);

        $this->assertEquals(self::RELEASED, StoreBalance::findOrFail($this->balance->id)->balance - $this->balanceBefore, 'fixture: escrow released the income');
    }

    private function withdraw(int $amount): TestResponse
    {
        return $this->actingAs($this->seller)->postJson('/api/withdrawal', [
            'store_balance_id' => $this->balance->id,
            'amount' => $amount,
            'bank_name' => 'bni',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'Penjual',
        ]);
    }

    public function test_income_released_less_than_the_hold_ago_cannot_be_withdrawn(): void
    {
        $this->travelTo('2026-12-10 03:00:00');
        $this->releaseOrderIncome();

        // One minute before the three days are over.
        $this->travelTo('2026-12-13 02:59:00');

        $this->withdraw(50_000)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Rp 1.000.900 dari pesanan yang baru selesai masih ditahan 3 hari dan baru bisa ditarik seluruhnya pada 13/12/2026 03:00 WIB. Saldo yang bisa ditarik sekarang: Rp 0.');

        $this->assertSame(0, Withdrawal::count());
        $this->assertEquals(self::RELEASED, $this->balance->fresh()->balance);
    }

    public function test_released_income_can_be_withdrawn_once_the_hold_is_over(): void
    {
        $this->travelTo('2026-12-10 03:00:00');
        $this->releaseOrderIncome();

        $this->travelTo('2026-12-13 03:00:00');

        $this->withdraw(self::RELEASED)->assertCreated();

        $this->assertEquals(0, $this->balance->fresh()->balance);
    }

    public function test_only_the_held_part_of_the_balance_is_blocked(): void
    {
        $this->balance->update(['balance' => 500_000]);
        $this->balanceBefore = 500_000;
        $this->releaseOrderIncome();

        // Rp1 more than the older income.
        $this->withdraw(500_001)->assertStatus(422);
        $this->withdraw(500_000)->assertCreated();
        $this->withdraw(50_000)->assertStatus(422);

        $this->assertSame(1, Withdrawal::count());
        $this->assertEquals(self::RELEASED, $this->balance->fresh()->balance);
    }

    public function test_rejected_withdrawal_still_credits_back_and_is_not_held(): void
    {
        $this->balance->update(['balance' => 500_000]);
        $this->balanceBefore = 500_000;
        $this->releaseOrderIncome();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $id = $this->withdraw(500_000)->assertCreated()->json('data.id');
        $this->actingAs($admin)->postJson("/api/withdrawal/{$id}/reject")->assertOk();

        $this->assertSame('rejected', Withdrawal::findOrFail($id)->status);
        $this->assertEquals(500_000 + self::RELEASED, $this->balance->fresh()->balance);

        // The money that came back is the older income again, not held income.
        $this->withdraw(500_000)->assertCreated();
    }

    public function test_hold_of_zero_days_turns_the_rule_off(): void
    {
        config(['marketplace.withdrawal_hold_days' => 0]);
        $this->releaseOrderIncome();

        $this->withdraw(self::RELEASED)->assertCreated();
    }
}
