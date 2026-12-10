<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * Security review 2026-12-10, F8: "forgot password" answered 422 "Email tidak
 * terdaftar" for an unknown address and 200 for a registered one, so anyone
 * could test which addresses have an account. Every request for a well-formed
 * address now gets the same answer.
 */
class ForgotPasswordEnumerationTest extends TestCase
{
    use RefreshDatabase;

    private const NEUTRAL = [
        'success' => true,
        'message' => 'Jika email tersebut terdaftar, link reset password sudah dikirim. Silakan cek inbox atau folder spam.',
        'data' => null,
    ];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['email' => 'terdaftar@gmail.com']);
    }

    private function forgot(string $email): TestResponse
    {
        return $this->postJson('/api/password/forgot', ['email' => $email]);
    }

    public function test_an_unknown_email_gets_the_same_answer_as_a_registered_one(): void
    {
        Notification::fake();

        $known = $this->forgot('terdaftar@gmail.com');
        $unknown = $this->forgot('tidak-ada@gmail.com');

        $known->assertStatus(200)->assertExactJson(self::NEUTRAL);
        $unknown->assertStatus(200)->assertExactJson(self::NEUTRAL);
    }

    public function test_only_a_registered_email_is_sent_a_reset_link(): void
    {
        Notification::fake();

        $this->forgot('tidak-ada@gmail.com');
        Notification::assertNothingSent();

        $this->forgot('terdaftar@gmail.com');
        Notification::assertSentToTimes($this->user, ResetPasswordNotification::class, 1);
    }

    public function test_asking_again_too_soon_gets_the_same_answer_and_no_second_mail(): void
    {
        Notification::fake();

        $this->forgot('terdaftar@gmail.com')->assertStatus(200);
        // The broker sends one link per address per minute.
        $this->forgot('terdaftar@gmail.com')->assertStatus(200)->assertExactJson(self::NEUTRAL);

        Notification::assertSentToTimes($this->user, ResetPasswordNotification::class, 1);
    }

    public function test_a_failing_mailer_gets_the_same_answer_and_is_reported(): void
    {
        Exceptions::fake();
        $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('smtp down'));

        $this->forgot('terdaftar@gmail.com')->assertStatus(200)->assertExactJson(self::NEUTRAL);

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'smtp down');
    }

    public function test_a_malformed_email_is_still_a_validation_error(): void
    {
        $this->forgot('bukan-email')->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/password/forgot', [])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_reset_with_a_wrong_token_answers_the_same_for_unknown_and_registered_emails(): void
    {
        $reset = fn (string $email) => $this->postJson('/api/password/reset', [
            'token' => 'bukan-token',
            'email' => $email,
            'password' => 'Password456',
            'password_confirmation' => 'Password456',
        ]);

        $known = $reset('terdaftar@gmail.com');
        $unknown = $reset('tidak-ada@gmail.com');

        $known->assertStatus(422);
        $unknown->assertStatus(422);
        $this->assertSame($known->json(), $unknown->json());
    }
}
