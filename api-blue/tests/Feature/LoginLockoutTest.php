<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Security review 2026-12-10, F3: five wrong passwords locked the account
 * for 15 minutes from every address, so anyone who knew an email (an admin's,
 * a competing store's) could keep its owner out. The lock is per (email, IP).
 */
class LoginLockoutTest extends TestCase
{
    use RefreshDatabase;

    private const ATTACKER_IP = '203.0.113.9';

    private const OWNER_IP = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        User::factory()->create([
            'email' => 'pemilik@gmail.com',
            'password' => bcrypt('Password123'),
        ])->assignRole('buyer');
    }

    private function login(string $ip, string $password, string $email = 'pemilik@gmail.com'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/login', ['email' => $email, 'password' => $password]);
    }

    private function fiveWrongPasswordsFrom(string $ip): void
    {
        foreach (range(1, 5) as $n) {
            $this->login($ip, 'salah-'.$n)->assertStatus(401);
        }
    }

    public function test_five_wrong_passwords_from_one_ip_do_not_lock_the_owner_out_elsewhere(): void
    {
        $this->fiveWrongPasswordsFrom(self::ATTACKER_IP);

        $this->login(self::OWNER_IP, 'Password123')
            ->assertStatus(200)
            ->assertJsonPath('data.email', 'pemilik@gmail.com');
    }

    public function test_the_guessing_ip_itself_stays_locked_even_with_the_right_password(): void
    {
        $this->fiveWrongPasswordsFrom(self::ATTACKER_IP);

        // The sixth request of the minute would be refused by the route
        // throttle; a minute later only the lock can refuse it.
        $this->travel(61)->seconds();

        $this->login(self::ATTACKER_IP, 'Password123')
            ->assertStatus(429)
            ->assertJsonPath('message', 'Akun dikunci sementara karena terlalu banyak percobaan login gagal.');
    }

    public function test_the_lock_ends_after_fifteen_minutes(): void
    {
        $this->fiveWrongPasswordsFrom(self::ATTACKER_IP);

        $this->travel(16)->minutes();

        $this->login(self::ATTACKER_IP, 'Password123')->assertStatus(200);
    }

    public function test_wrong_passwords_are_counted_per_ip(): void
    {
        foreach (range(1, 4) as $n) {
            $this->login(self::ATTACKER_IP, 'salah-'.$n)->assertStatus(401);
        }

        // The owner's own typo is their first miss, not the fifth.
        $this->login(self::OWNER_IP, 'Pasword123')->assertStatus(401);
        $this->login(self::OWNER_IP, 'Password123')->assertStatus(200);
    }

    public function test_a_successful_login_clears_the_count_of_its_own_ip_only(): void
    {
        foreach (range(1, 4) as $n) {
            $this->login(self::ATTACKER_IP, 'salah-'.$n)->assertStatus(401);
        }
        $this->login(self::OWNER_IP, 'Password123')->assertStatus(200);
        // A real request starts without the user the previous one logged in.
        Auth::forgetGuards();

        // Still the attacker's fifth miss: the owner's login did not reset it.
        $this->login(self::ATTACKER_IP, 'salah-5')->assertStatus(401);
        $this->travel(61)->seconds();
        $this->login(self::ATTACKER_IP, 'Password123')->assertStatus(429);
    }

    private function resetPasswordFrom(string $ip, string $email, string $newPassword): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/password/reset', [
            'token' => Password::createToken(User::where('email', $email)->firstOrFail()),
            'email' => $email,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertOk();
    }

    public function test_a_password_reset_from_another_ip_ends_the_lock_on_every_ip(): void
    {
        // The owner mistypes five times on the laptop, then resets the
        // password from the phone, on another network.
        $this->fiveWrongPasswordsFrom(self::ATTACKER_IP);
        $this->travel(61)->seconds();
        $this->login(self::ATTACKER_IP, 'Password123')->assertStatus(429);

        $this->resetPasswordFrom(self::OWNER_IP, 'pemilik@gmail.com', 'Password456');

        // Back on the laptop: no 15 minutes of waiting.
        $this->login(self::ATTACKER_IP, 'Password456')->assertStatus(200);
    }

    public function test_a_password_reset_also_clears_the_misses_counted_so_far(): void
    {
        foreach (range(1, 4) as $n) {
            $this->login(self::ATTACKER_IP, 'salah-'.$n)->assertStatus(401);
        }

        $this->resetPasswordFrom(self::OWNER_IP, 'pemilik@gmail.com', 'Password456');

        // One more miss is the first of a new count, not the fifth.
        $this->login(self::ATTACKER_IP, 'Password123')->assertStatus(401);
        $this->travel(61)->seconds();
        $this->login(self::ATTACKER_IP, 'Password456')->assertStatus(200);
    }

    public function test_a_password_reset_leaves_the_locks_of_other_accounts_alone(): void
    {
        User::factory()->create(['email' => 'lain@gmail.com', 'password' => bcrypt('Password123')]);
        foreach (range(1, 5) as $n) {
            $this->login(self::ATTACKER_IP, 'salah-'.$n, 'lain@gmail.com')->assertStatus(401);
        }
        $this->travel(61)->seconds();

        $this->resetPasswordFrom(self::OWNER_IP, 'pemilik@gmail.com', 'Password456');

        $this->login(self::ATTACKER_IP, 'Password123', 'lain@gmail.com')->assertStatus(429);
    }

    public function test_ipv6_addresses_of_one_64_prefix_share_the_five_guesses(): void
    {
        // One IPv6 customer owns a whole /64 and can use a new address for
        // every request.
        foreach (range(1, 5) as $n) {
            $this->login("2001:db8:1:2::{$n}", 'salah-'.$n)->assertStatus(401);
        }

        $this->login('2001:db8:1:2:aaaa:bbbb:cccc:dddd', 'Password123')->assertStatus(429);
    }

    public function test_another_ipv6_64_prefix_has_its_own_five_guesses(): void
    {
        foreach (range(1, 5) as $n) {
            $this->login("2001:db8:1:2::{$n}", 'salah-'.$n)->assertStatus(401);
        }

        // The neighbouring /64: another customer.
        $this->login('2001:db8:1:3::1', 'Password123')->assertStatus(200);
    }

    public function test_ipv6_addresses_of_one_64_prefix_share_the_twenty_misses_across_accounts(): void
    {
        foreach (range(1, 20) as $n) {
            $this->login("2001:db8:1:2::{$n}", 'salah', "korban{$n}@gmail.com")->assertStatus(401);
        }

        $this->login('2001:db8:1:2::ffff', 'Password123')->assertStatus(429);
        $this->login('2001:db8:1:3::ffff', 'Password123')->assertStatus(200);
    }

    public function test_neighbouring_ipv4_addresses_do_not_share_guesses(): void
    {
        $this->fiveWrongPasswordsFrom('203.0.113.9');

        $this->login('203.0.113.10', 'Password123')->assertStatus(200);
    }

    public function test_an_ipv4_address_written_as_ipv6_is_still_one_address(): void
    {
        $this->fiveWrongPasswordsFrom('::ffff:203.0.113.9');

        // Mapped IPv4 addresses all sit in one /64; they are not one client.
        $this->login('::ffff:203.0.113.10', 'Password123')->assertStatus(200);
        Auth::forgetGuards();
        // And the mapped form is the same client as the plain form.
        $this->travel(61)->seconds();
        $this->login('203.0.113.9', 'Password123')->assertStatus(429);
    }

    public function test_one_ip_guessing_across_accounts_is_still_locked_after_twenty_misses(): void
    {
        foreach (range(1, 20) as $n) {
            $this->login(self::ATTACKER_IP, 'salah', "korban{$n}@gmail.com")->assertStatus(401);
            if ($n % 5 === 0) {
                $this->travel(61)->seconds();
            }
        }

        // An account this IP never tried, with the right password.
        $this->login(self::ATTACKER_IP, 'Password123')->assertStatus(429);
        $this->login(self::OWNER_IP, 'Password123')->assertStatus(200);
    }
}
