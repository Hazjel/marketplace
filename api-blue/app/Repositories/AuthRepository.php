<?php

namespace App\Repositories;

use App\Interfaces\AuthRepositoryInterface;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\AccountDeletionService;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AuthRepository implements AuthRepositoryInterface
{
    public function __construct(private AccountDeletionService $accountDeletionService) {}

    public function register(array $data)
    {
        DB::beginTransaction();

        try {
            $user = new User;

            if (isset($data['profile_picture'])) {
                $user->profile_picture = $data['profile_picture']->store('assets/user', 'public');
            }

            $user->name = $data['name'];

            // Auto-generate username
            $slug = Str::slug($data['name']);
            $count = 1;
            while (User::where('username', $slug)->exists()) {
                $slug = Str::slug($data['name']).'-'.$count;
                $count++;
            }
            $user->username = $slug;

            $user->email = $data['email'];
            $user->password = bcrypt($data['password']);
            $user->save();

            // Role store hanya lewat alur register-store (butuh email verified)
            $user->assignRole('buyer');

            // Always create buyer profile
            $user->buyer()->create([
                'phone_number' => $data['phone_number'] ?? null,
            ]);

            $user->token = $user->createToken('auth_token')->plainTextToken;

            DB::commit();

            return $user;
        } catch (Exception $e) {
            DB::rollBack();

            throw new Exception($e->getMessage());
        }
    }

    public function login(array $data)
    {
        // Kunci per pasangan (email, IP), bukan per email: lima tebakan salah
        // dari satu alamat tidak boleh mengunci pemilik akun yang masuk dari
        // alamat lain dengan password yang benar.
        $pairHash = self::loginPairHash($data['email'] ?? '');
        $lockKey = 'login_locked_'.$pairHash;
        $attemptsKey = 'login_attempts_'.$pairHash;

        // Lockout per-IP: ambang lebih longgar (20x) supaya NAT bersama tidak
        // gampang kena, tapi brute force lintas-akun dari satu IP tetap tertahan.
        $ip = self::clientNetwork();
        $ipLockKey = 'login_ip_locked_'.md5($ip);
        $ipAttemptsKey = 'login_ip_attempts_'.md5($ip);

        if (Cache::get($lockKey) || Cache::get($ipLockKey)) {
            throw new Exception('Akun dikunci sementara karena terlalu banyak percobaan login gagal.', 429);
        }

        DB::beginTransaction();

        try {
            if (! Auth::guard('web')->attempt($data)) {
                $attempts = (int) Cache::get($attemptsKey, 0) + 1;
                Cache::put($attemptsKey, $attempts, now()->addMinutes(15));
                if ($attempts >= 5) {
                    Cache::put($lockKey, true, now()->addMinutes(15));
                }

                $ipAttempts = (int) Cache::get($ipAttemptsKey, 0) + 1;
                Cache::put($ipAttemptsKey, $ipAttempts, now()->addMinutes(15));
                if ($ipAttempts >= 20) {
                    Cache::put($ipLockKey, true, now()->addMinutes(15));
                }

                throw new Exception('Email atau password salah.', 401);
            }

            self::clearLoginLock($data['email']);

            $user = Auth::user();
            $user->token = $user->createToken('auth_token')->plainTextToken;
            $user->permissions = $user->roles->flatMap->permissions->pluck('name');

            DB::commit();

            return $user;
        } catch (Exception $e) {
            DB::rollBack();

            throw new Exception($e->getMessage(), $e->getCode());
        }
    }

    /**
     * Hapus hitungan gagal + kunci login pasangan (email, IP pemanggil). Dipanggil saat
     * login sukses: hitungan dari alamat lain tidak ikut terhapus.
     */
    public static function clearLoginLock(string $email): void
    {
        $hash = self::loginPairHash($email);
        Cache::forget('login_attempts_'.$hash);
        Cache::forget('login_locked_'.$hash);
    }

    /**
     * Batalkan hitungan gagal + kunci login email ini dari SEMUA alamat. Dipanggil
     * setelah reset password: pemilik yang salah ketik di laptop lalu mereset lewat
     * ponsel (IP lain) tidak perlu menunggu kunci di laptopnya habis.
     *
     * Caranya menaikkan "generasi" email, yang ikut membentuk kunci tiap pasangan,
     * sehingga semua pasangan lama tidak terbaca lagi dan kedaluwarsa sendiri.
     * Generasi disimpan tanpa kedaluwarsa: kalau ia kedaluwarsa, kunci yang dibuat
     * SESUDAH reset ikut batal sebelum waktunya.
     */
    public static function voidLoginLocks(string $email): void
    {
        $key = self::loginGenerationKey($email);
        Cache::forever($key, (int) Cache::get($key, 0) + 1);
    }

    private static function loginPairHash(string $email): string
    {
        return md5(strtolower($email).'|'.self::clientNetwork().'|'.Cache::get(self::loginGenerationKey($email), 0));
    }

    /**
     * Klien sebagaimana dihitung oleh kunci login: alamat IPv4 apa adanya, sedangkan
     * alamat IPv6 dihitung per prefiks /64. Satu pelanggan IPv6 menguasai seluruh
     * /64-nya, jadi kalau dihitung per alamat ia cukup berganti alamat untuk
     * mendapat jatah tebakan baru.
     */
    private static function clientNetwork(): string
    {
        $ip = request()->ip() ?? 'unknown';
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($ip) : false;

        if ($packed === false) {
            return $ip;
        }

        // IPv4 yang ditulis sebagai IPv6 (::ffff:203.0.113.9) tetap satu alamat
        // IPv4, bukan anggota satu /64 bersama semua alamat IPv4 lain.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    private static function loginGenerationKey(string $email): string
    {
        return 'login_generation_'.md5(strtolower($email));
    }

    public function updateProfile(array $data)
    {
        DB::beginTransaction();

        try {
            if (! Auth::check()) {
                throw new Exception('Unauthorized', 401);
            }

            $user = Auth::user();

            $user->name = $data['name'];

            // Handle Profile Picture Upload
            if (isset($data['profile_picture']) && $data['profile_picture'] instanceof UploadedFile) {
                // Delete old image if exists and is not a default/google image (optional check)
                if ($user->profile_picture && Storage::disk('public')->exists($user->profile_picture)) {
                    Storage::disk('public')->delete($user->profile_picture);
                }

                $path = $data['profile_picture']->store('assets/user', 'public');
                $user->profile_picture = $path;
            }

            if (isset($data['password']) && ! empty($data['password'])) {
                $user->password = bcrypt($data['password']);

                // Ganti password = sesi di perangkat lain berakhir; sesi yang dipakai sekarang tetap.
                $current = PersonalAccessToken::findToken((string) request()->bearerToken());
                $user->tokens()
                    ->when($current, fn ($q) => $q->whereKeyNot($current->getKey()))
                    ->delete();
            }

            $user->save();

            // Update Phone Number — user bisa dual-role (buyer + store sekaligus,
            // sejak dukung mode ganda ala Shopee), jadi update SEMUA profil yang ada.
            if (isset($data['phone_number'])) {
                if ($user->hasRole('buyer')) {
                    $user->buyer()->updateOrCreate(
                        ['user_id' => $user->id],
                        ['phone_number' => $data['phone_number']]
                    );
                }
                if ($user->hasRole('store')) {
                    $user->store()->updateOrCreate(
                        ['user_id' => $user->id],
                        ['phone' => $data['phone_number']]
                    );
                }
            }

            DB::commit();

            return $user;
        } catch (Exception $e) {
            DB::rollBack();

            throw new Exception($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    public function updateSettings(array $data)
    {
        DB::beginTransaction();

        try {
            if (! Auth::check()) {
                throw new Exception('Unauthorized', 401);
            }

            $user = Auth::user();

            // Merge dengan nilai lama (atau default) + batasi hanya key yang dikenal,
            // supaya request parsial tidak menghapus preferensi lain.
            if (isset($data['notification_prefs'])) {
                $current = $user->notification_prefs ?? User::DEFAULT_NOTIFICATION_PREFS;
                $user->notification_prefs = array_intersect_key(
                    array_merge($current, $data['notification_prefs']),
                    User::DEFAULT_NOTIFICATION_PREFS
                );
            }

            if (isset($data['privacy_prefs'])) {
                $current = $user->privacy_prefs ?? User::DEFAULT_PRIVACY_PREFS;
                // Stored as booleans: the "boolean" rule also lets 0, 1, "0"
                // and "1" through, and a stored 0 is not the false that the
                // readers of these settings (API and clients) compare with.
                $user->privacy_prefs = array_map('boolval', array_intersect_key(
                    array_merge($current, $data['privacy_prefs']),
                    User::DEFAULT_PRIVACY_PREFS
                ));
            }

            $user->save();

            DB::commit();

            return $user;
        } catch (Exception $e) {
            DB::rollBack();

            throw new Exception($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    public function me()
    {
        DB::beginTransaction();

        try {
            if (! Auth::check()) {
                throw new Exception('Unauthorized');
            }

            $user = Auth::user();
            $user->load(['buyer', 'store']);
            $user->permissions = $user->roles->flatMap->permissions->pluck('name');

            DB::commit();

            return $user;
        } catch (Exception $e) {
            DB::rollBack();

            throw new Exception($e->getMessage());
        }
    }

    /**
     * Hapus akun milik user yang sedang login.
     *
     * Ini SOFT delete (User pakai trait SoftDeletes) -- baris user hanya
     * ditandai deleted_at, jadi FK cascade dari stores/buyers ke products,
     * transactions, store_balance_histories, dan withdrawals tidak pernah
     * terpicu. Query normal (login, Auth::user(), resolusi token Sanctum)
     * otomatis menyembunyikan baris ini lewat global scope bawaan Eloquent,
     * jadi akun langsung tidak bisa dipakai begitu transaksi ini commit.
     *
     * Toko ditandai is_active=false alih-alih ikut dihapus: produk dan
     * riwayat transaksinya tetap utuh untuk kebutuhan akuntansi/audit,
     * tapi berhenti tampil dan tidak bisa dibeli lagi (lihat filter
     * is_active di StoreRepository/ProductRepository, dan guard di
     * TransactionRepository::resolveStoreId untuk cart yang sudah telanjur
     * berisi produknya).
     *
     * Anonimisasi PII (nama/email) sengaja belum dilakukan di sini --
     * itu tahap lanjutan yang perlu dipisah dari histori transaksi (mis.
     * alamat pengiriman yang sudah tersimpan di transaksi lama tidak boleh
     * ikut tersentuh hanya karena akun pembelinya dihapus).
     */
    public function deleteAccount(): User
    {
        if (! Auth::check()) {
            throw new Exception('Unauthorized');
        }

        // Logika hapus akun (revoke token, nonaktifkan toko, soft-delete)
        // hidup di satu tempat -- dipakai sama persis oleh admin lewat
        // UserRepository::delete(), supaya keduanya tidak diam-diam
        // berbeda perilaku.
        return $this->accountDeletionService->delete(Auth::user());
    }

    public function logout()
    {
        DB::beginTransaction();

        try {
            if (! Auth::check()) {
                throw new Exception('Unauthorized');
            }

            $user = Auth::user();

            $user->tokens()->delete();

            DB::commit();

            return $user;
        } catch (Exception $e) {
            DB::rollBack();

            throw new Exception($e->getMessage());
        }
    }
}
