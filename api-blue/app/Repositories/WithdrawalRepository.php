<?php

namespace App\Repositories;

use App\Interfaces\WithdrawalRepositoryInterface;
use App\Models\StoreBalance;
use App\Models\StoreBalanceHistory;
use App\Models\Withdrawal;
use Brick\Math\BigDecimal;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class WithdrawalRepository implements WithdrawalRepositoryInterface
{
    public function getAll(?string $search, ?int $limit, bool $execute)
    {
        $query = Withdrawal::with(['storeBalance.store'])->where(function ($query) use ($search) {
            if ($search) {
                $query->search($search);
            }
        });

        if (auth()->check() && auth()->user()->hasRole('store')) {
            $query->whereHas('storeBalance', function ($query) {
                $query->whereHas('store', function ($query) {
                    $query->where('id', auth()->user()->store->id ?? null);
                });
            });
        }

        $query->orderBy('created_at', 'desc');

        if ($limit) {
            $query->take($limit);
        }

        if ($execute) {
            return $query->get();
        }

        return $query;
    }

    public function getAllPaginated(?string $search, ?int $rowPerPage)
    {
        $query = $this->getAll($search, null, false);

        return $query->paginate($rowPerPage);
    }

    public function getById(string $id)
    {
        $query = Withdrawal::where('id', $id);

        return $query->first();
    }

    /**
     * Midtrans sandbox payments are test money (security review F2): while
     * the sandbox is on, no balance may leave as a bank transfer. Read per
     * request, so switching Midtrans to production needs no code change.
     */
    private function refuseInDemoMode(): void
    {
        if (! config('midtrans.isProduction')) {
            throw new Exception('Penarikan dana tidak tersedia: Blukios sedang dalam mode demo (pembayaran uji).', 422);
        }
    }

    public function create(array $data)
    {
        $this->refuseInDemoMode();

        DB::beginTransaction();

        try {
            // Validasi: hanya bisa tarik dari saldo tersedia (balance), bukan pending_balance
            $storeBalance = StoreBalance::where('id', $data['store_balance_id'])->lockForUpdate()->first();

            if (! $storeBalance) {
                throw new Exception('Store Balance tidak ditemukan');
            }

            if ($storeBalance->balance < $data['amount']) {
                throw new Exception(
                    'Saldo tersedia tidak mencukupi. '.
                    'Saldo tersedia: Rp '.number_format($storeBalance->balance, 0, ',', '.').'. '.
                    ($storeBalance->pending_balance > 0
                        ? 'Rp '.number_format($storeBalance->pending_balance, 0, ',', '.').' masih ditahan (escrow) dan belum bisa ditarik.'
                        : '')
                );
            }

            // Income released by a completed order may be withdrawn only
            // after the hold, so a fake order (incident 2026-12-10) can be
            // undone before its money leaves. Read under the balance lock
            // above: EscrowRepository::release() takes the same lock before
            // it writes its 'released' row.
            $holdDays = (int) config('marketplace.withdrawal_hold_days');
            $recent = $storeBalance->storeBalanceHistories()
                ->where('type', StoreBalanceHistory::TYPE_RELEASED)
                ->where('created_at', '>', now()->subDays($holdDays))
                ->get(['amount', 'created_at']);
            $held = BigDecimal::sum(BigDecimal::zero(), ...$recent->pluck('amount'));
            $withdrawable = BigDecimal::max(BigDecimal::zero(), BigDecimal::of((string) $storeBalance->balance)->minus($held));

            if ($withdrawable->isLessThan((string) $data['amount'])) {
                throw new Exception(sprintf(
                    'Rp %s dari pesanan yang baru selesai masih ditahan %d hari dan baru bisa ditarik seluruhnya pada %s WIB. Saldo yang bisa ditarik sekarang: Rp %s.',
                    number_format($held->toFloat(), 0, ',', '.'),
                    $holdDays,
                    $recent->max('created_at')->copy()->addDays($holdDays)->format('d/m/Y H:i'),
                    number_format($withdrawable->toFloat(), 0, ',', '.')
                ), 422);
            }

            $withdrawal = new Withdrawal;
            $withdrawal->store_balance_id = $data['store_balance_id'];
            $withdrawal->amount = $data['amount'];
            $withdrawal->bank_account_name = $data['bank_account_name'];
            $withdrawal->bank_account_number = $data['bank_account_number'];
            $withdrawal->bank_name = $data['bank_name'];
            $withdrawal->status = 'pending';

            $withdrawal->save();

            $storeBalanceRepository = new StoreBalanceRepository;
            $storeBalanceRepository->debit($withdrawal->store_balance_id, $withdrawal->amount);

            $storeBalanceHistoryRepository = new StoreBalanceHistoryRepository;
            $storeBalanceHistoryRepository->create([
                'store_balance_id' => $withdrawal->store_balance_id,
                'type' => 'withdrawal',
                'reference_id' => $withdrawal->id,
                'reference_type' => Withdrawal::class,
                'amount' => -$data['amount'],
                'remarks' => "Permintaan penarikan dana ke {$withdrawal->bank_name} - {$withdrawal->bank_account_number}",
            ]);

            DB::commit();

            return $withdrawal;
        } catch (Exception $e) {
            DB::rollBack();
            throw new Exception($e->getMessage(), (int) $e->getCode());
        }
    }

    public function approve(string $id, UploadedFile $proof)
    {
        // Also here: a withdrawal requested before the mode changed (or
        // before this rule) must not be paid out. reject() stays open.
        $this->refuseInDemoMode();

        DB::beginTransaction();

        try {
            // Locked like reject(): a rejected withdrawal was already credited
            // back, approving it too would pay the seller twice.
            $withdrawal = Withdrawal::lockForUpdate()->find($id);

            if (! $withdrawal) {
                throw new Exception('Withdrawal not found', 404);
            }

            if ($withdrawal->status !== 'pending') {
                throw new Exception('Hanya penarikan berstatus pending yang bisa disetujui.', 422);
            }

            $withdrawal->status = 'approved';
            $withdrawal->proof = $proof->store('assets/withdrawal', 'public');

            $withdrawal->save();

            // Note: Money was already deducted at creation (WithdrawalRepository::create)
            // We do NOT create another history entry here to avoid double deduction.

            DB::commit();

            return $withdrawal;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function reject(string $id, ?string $reason = null)
    {
        DB::beginTransaction();

        try {
            $withdrawal = Withdrawal::lockForUpdate()->find($id);

            if (! $withdrawal) {
                throw new Exception('Withdrawal not found', 404);
            }

            if ($withdrawal->status !== 'pending') {
                throw new Exception('Hanya penarikan berstatus pending yang bisa ditolak.', 422);
            }

            $withdrawal->status = 'rejected';
            $withdrawal->save();

            // Saldo didebit saat request dibuat — kembalikan ke saldo tersedia
            $storeBalanceRepository = new StoreBalanceRepository;
            $storeBalanceRepository->credit($withdrawal->store_balance_id, $withdrawal->amount);

            $storeBalanceHistoryRepository = new StoreBalanceHistoryRepository;
            $storeBalanceHistoryRepository->create([
                'store_balance_id' => $withdrawal->store_balance_id,
                'type' => 'withdrawal_rejected',
                'reference_id' => $withdrawal->id,
                'reference_type' => Withdrawal::class,
                'amount' => $withdrawal->amount,
                'remarks' => 'Penarikan ditolak'.($reason ? ": {$reason}" : '').' — dana dikembalikan ke saldo.',
            ]);

            DB::commit();

            return $withdrawal;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
}
