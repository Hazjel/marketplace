<?php

namespace Tests\Feature;

use App\Models\Buyer;
use App\Models\DeviceToken;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

/**
 * Security review F1: registering needs no proof of the mailbox, so an
 * attacker could register the victim's address first and keep a session, a
 * password and a push device on the account the victim later enters with
 * "Masuk dengan Google". A Google login into an account whose email was never
 * verified now ends all three. Verified accounts are left alone.
 */
class GoogleLoginTakeoverTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'korban@example.test';

    private const ATTACKER_PASSWORD = 'Penyerang123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    /** A request as a real client would send it: no user left over from the previous request. */
    private function client(?string $token = null): static
    {
        app('auth')->forgetGuards();
        $this->flushHeaders();

        return $token === null ? $this : $this->withToken($token);
    }

    /** The attacker registers the victim's address and keeps the token; returns [user id, token]. */
    private function attackerPreRegisters(): array
    {
        $response = $this->client()->postJson('/api/register', [
            'name' => 'Bukan Korban',
            'email' => self::EMAIL,
            'password' => self::ATTACKER_PASSWORD,
        ])->assertOk();
        $token = $response->json('data.token');

        $this->client($token)->postJson('/api/device-token', ['token' => 'fcm-penyerang', 'platform' => 'android'])->assertSuccessful();
        $this->client($token)->getJson('/api/me')->assertOk();
        $this->assertNull(User::findOrFail($response->json('data.id'))->email_verified_at);

        return [$response->json('data.id'), $token];
    }

    /** The victim signs in with Google; returns the Sanctum token their app ends up with. */
    private function victimSignsInWithGoogle(string $platform): string
    {
        $state = Str::random(40);
        $nonce = Str::random(40);
        Cache::put('google.oauth.state.'.$state, ['platform' => $platform, 'nonce' => hash('sha256', $nonce)], now()->addMinutes(10));

        $googleUser = Mockery::mock();
        $googleUser->shouldReceive('getEmail')->andReturn(self::EMAIL);
        $googleUser->shouldReceive('getName')->andReturn('Korban Asli');
        $googleUser->shouldReceive('getAvatar')->andReturn(null);
        $provider = Mockery::mock();
        $provider->shouldReceive('stateless')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($googleUser);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $location = $this->client()->withUnencryptedCookie('google_oauth_nonce', $nonce)
            ->get('/api/auth/google/callback?state='.$state.'&code=abc')
            ->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        if ($platform === 'mobile') {
            // The deep link the app opens with its token.
            $this->assertStringStartsWith('mobileblue://callback?', $location);

            return $query['token'];
        }

        return $this->client()->withUnencryptedCookie('google_oauth_nonce', $nonce)
            ->postJson('/api/auth/google/exchange', ['code' => $query['code'] ?? ''])
            ->assertOk()->json('data.token');
    }

    private function loginWithPassword(string $password): TestResponse
    {
        return $this->client()->postJson('/api/login', ['email' => self::EMAIL, 'password' => $password]);
    }

    private function assertAttackerIsOut(string $userId, string $attackerToken, string $victimToken): void
    {
        $this->client($attackerToken)->getJson('/api/me')->assertStatus(401);
        $this->loginWithPassword(self::ATTACKER_PASSWORD)->assertStatus(401);
        $this->assertSame(0, DeviceToken::where('user_id', $userId)->count(), 'push device of the attacker');

        $this->client($victimToken)->getJson('/api/me')->assertOk()->assertJsonPath('data.id', $userId);
        $this->assertNotNull(User::findOrFail($userId)->email_verified_at);
    }

    public function test_google_login_into_a_pre_registered_unverified_account_locks_the_attacker_out(): void
    {
        [$userId, $attackerToken] = $this->attackerPreRegisters();

        $victimToken = $this->victimSignsInWithGoogle('web');

        $this->assertAttackerIsOut($userId, $attackerToken, $victimToken);
    }

    public function test_mobile_deep_link_still_receives_a_working_token_for_such_an_account(): void
    {
        [$userId, $attackerToken] = $this->attackerPreRegisters();

        $victimToken = $this->victimSignsInWithGoogle('mobile');

        $this->assertAttackerIsOut($userId, $attackerToken, $victimToken);
    }

    public function test_google_login_into_a_verified_account_leaves_sessions_password_and_devices_alone(): void
    {
        $user = User::factory()->create(['email' => self::EMAIL, 'password' => bcrypt('Pemilik123')]);
        $user->assignRole('buyer');
        Buyer::factory()->create(['user_id' => $user->id]);
        $this->assertNotNull($user->email_verified_at, 'fixture: the factory verifies the email');
        $verifiedAt = $user->fresh()->email_verified_at;
        $laptop = $user->createToken('laptop')->plainTextToken;
        DeviceToken::create(['user_id' => $user->id, 'token' => 'fcm-pemilik', 'platform' => 'android']);
        $hash = $user->fresh()->password;

        $googleToken = $this->victimSignsInWithGoogle('web');

        $this->client($googleToken)->getJson('/api/me')->assertOk()->assertJsonPath('data.id', $user->id);
        $this->client($laptop)->getJson('/api/me')->assertOk();
        $this->loginWithPassword('Pemilik123')->assertOk();
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertTrue($verifiedAt->equalTo($user->fresh()->email_verified_at));
        $this->assertSame(1, DeviceToken::where('user_id', $user->id)->count());
    }

    /**
     * The way back in: a 30-second SSO code (seller <-> buyer app) minted
     * with the attacker's session just before the victim signs in.
     */
    public function test_sso_code_minted_before_the_google_login_is_refused_afterwards(): void
    {
        [$userId, $attackerToken] = $this->attackerPreRegisters();
        $code = $this->client($attackerToken)->postJson('/api/auth/sso/initiate')->assertOk()->json('data.exchange_token');

        $victimToken = $this->victimSignsInWithGoogle('web');

        $this->client()->postJson('/api/auth/sso/exchange', ['exchange_token' => $code])
            ->assertStatus(401)
            ->assertJsonMissingPath('data.token');
        $this->assertSame(1, User::findOrFail($userId)->tokens()->count(), 'only the session of the Google login');
        $this->assertAttackerIsOut($userId, $attackerToken, $victimToken);
    }

    public function test_sso_code_of_a_live_session_still_exchanges_once(): void
    {
        $user = User::factory()->create();
        $user->assignRole('buyer');
        $session = $user->createToken('auth_token')->plainTextToken;
        $code = $this->client($session)->postJson('/api/auth/sso/initiate')->assertOk()->json('data.exchange_token');

        $ssoToken = $this->client()->postJson('/api/auth/sso/exchange', ['exchange_token' => $code])
            ->assertOk()->json('data.token');

        $this->client($ssoToken)->getJson('/api/me')->assertOk()->assertJsonPath('data.id', $user->id);
        $this->client($session)->getJson('/api/me')->assertOk();
        $this->client()->postJson('/api/auth/sso/exchange', ['exchange_token' => $code])->assertStatus(401);
    }

    public function test_sso_code_dies_with_the_session_that_minted_it(): void
    {
        $user = User::factory()->create();
        $user->assignRole('buyer');
        $session = $user->createToken('auth_token')->plainTextToken;
        $code = $this->client($session)->postJson('/api/auth/sso/initiate')->assertOk()->json('data.exchange_token');

        $this->client($session)->postJson('/api/logout')->assertOk();

        $this->client()->postJson('/api/auth/sso/exchange', ['exchange_token' => $code])->assertStatus(401);
        $this->assertSame(0, $user->tokens()->count());
    }
}
