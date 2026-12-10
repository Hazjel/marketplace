<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Incident 2026-12-10: one address created 9 accounts in a row, three of
 * them at the project's own mail domain. A client IP gets 5 sign-ups an
 * hour, and blukios.store addresses cannot sign up.
 */
class RegisterAbuseLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    private function register(string $email, string $password = 'Password123'): TestResponse
    {
        return $this->postJson('/api/register', [
            'name' => 'Pendaftar',
            'email' => $email,
            'password' => $password,
        ]);
    }

    private function registerFive(): void
    {
        foreach (range(1, 5) as $n) {
            $this->register("orang{$n}@gmail.com")->assertStatus(200);
        }

        // Past the per-minute throttle of the route group, so only the hourly
        // limit can refuse what follows.
        $this->travel(2)->minutes();
    }

    public function test_sixth_registration_from_one_ip_within_the_hour_is_refused(): void
    {
        $this->registerFive();

        $this->register('orang6@gmail.com')->assertStatus(429);

        $this->assertSame(5, User::count());
    }

    public function test_the_limit_is_per_ip_and_ends_after_the_hour(): void
    {
        $this->registerFive();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->register('kampuslain@gmail.com')->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->register('orang6@gmail.com')->assertStatus(429);

        $this->travel(59)->minutes();

        $this->register('orang6@gmail.com')->assertStatus(200);
    }

    public function test_rejected_attempts_do_not_use_up_the_limit(): void
    {
        foreach (range(1, 5) as $n) {
            $this->register("orang{$n}@gmail.com", 'lemah')->assertStatus(422);
        }
        $this->travel(2)->minutes();

        $this->register('orang@gmail.com')->assertStatus(200);
    }

    public function test_a_sign_up_arriving_while_the_fifth_is_being_created_is_refused(): void
    {
        foreach (range(1, 4) as $n) {
            $this->register("orang{$n}@gmail.com")->assertStatus(200);
        }
        $this->travel(2)->minutes();

        // The moment the fifth account is about to be written: a parallel
        // request arriving now must find the fifth place already taken.
        // Counting after the response let it through.
        $sixth = null;
        User::creating(function (User $user) use (&$sixth) {
            if ($user->email === 'orang5@gmail.com') {
                $fifthRequest = request();
                $sixth = $this->register('orang6@gmail.com');
                $this->app->instance('request', $fifthRequest);
            }
        });

        $this->register('orang5@gmail.com')->assertStatus(200);

        $this->assertNotNull($sixth);
        $sixth->assertStatus(429);
        $this->assertSame(5, User::count());
        $this->assertSame(0, User::where('email', 'orang6@gmail.com')->count());
    }

    public function test_a_sign_up_that_fails_gives_its_place_back(): void
    {
        foreach (range(1, 4) as $n) {
            $this->register("orang{$n}@gmail.com")->assertStatus(200);
        }
        $this->travel(2)->minutes();

        User::creating(function (User $user) {
            if ($user->email === 'gagal@gmail.com') {
                throw new RuntimeException('database down');
            }
        });
        $this->register('gagal@gmail.com')->assertStatus(500);
        $this->assertSame(4, User::count());

        $this->register('orang5@gmail.com')->assertStatus(200);
        $this->register('orang6@gmail.com')->assertStatus(429);
    }

    public function test_a_refused_sign_up_says_when_to_try_again(): void
    {
        $this->registerFive();

        $response = $this->register('orang6@gmail.com')->assertStatus(429);

        // Two of the sixty minutes have passed, and the seconds the test took.
        $this->assertEqualsWithDelta(58 * 60, (int) $response->headers->get('Retry-After'), 10);
    }

    /** @return array<string, array{string}> */
    public static function ownDomainEmails(): array
    {
        return [
            'blukios.store' => ['admin@blukios.store'],
            'subdomain' => ['admin@sub.blukios.store'],
            'nested subdomain' => ['admin@a.b.blukios.store'],
            'uppercase' => ['Admin@BLUKIOS.Store'],
        ];
    }

    #[DataProvider('ownDomainEmails')]
    public function test_own_domain_email_cannot_register(string $email): void
    {
        $this->register($email)
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'Email dengan domain blukios.store tidak bisa dipakai untuk mendaftar.');

        $this->assertSame(0, User::count());
    }

    /**
     * Forms the RFC allows and that hide the domain from a pattern on the
     * plain address. No real mailbox is written this way, so they are refused
     * as addresses.
     *
     * @return array<string, array{string}>
     */
    public static function disguisedOwnDomainEmails(): array
    {
        return [
            'comment' => ['admin@(staf)blukios.store'],
            'domain literal' => ['admin@[blukios.store]'],
        ];
    }

    #[DataProvider('disguisedOwnDomainEmails')]
    public function test_own_domain_email_in_a_disguised_form_cannot_register(string $email): void
    {
        $this->register($email)->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertSame(0, User::count());
    }

    /** @return array<string, array{string}> */
    public static function otherDomainEmails(): array
    {
        return [
            'gmail' => ['orang@gmail.com'],
            'domain that only ends alike' => ['orang@notblukios.store'],
            'domain that only starts alike' => ['orang@blukios.store.co'],
        ];
    }

    #[DataProvider('otherDomainEmails')]
    public function test_other_domains_can_register(string $email): void
    {
        $this->register($email)->assertStatus(200);

        $this->assertSame(1, User::where('email', $email)->count());
    }
}
