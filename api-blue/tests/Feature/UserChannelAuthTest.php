<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Security review 2026-12-10: the private channel App.Models.User.{id}
 * compared the two ids as integers. Ids are UUIDs, and (int) of a UUID is
 * its leading digits only ("019b..." is 19), which nearly all users share,
 * so every user was authorized for every other user's channel.
 */
class UserChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Channel callbacks are registered on the broadcaster of the moment,
        // and the suite's "null" broadcaster never runs them. Reverb's does,
        // without a server: authorizing a channel only signs a string.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
        ]);
        require base_path('routes/channels.php');
    }

    private function subscribe(User $as, string $channel): TestResponse
    {
        return $this->actingAs($as, 'sanctum')->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channel,
        ]);
    }

    public function test_a_user_cannot_subscribe_to_another_users_channel(): void
    {
        // Two ordinary sign-ups: their UUIDv7 ids start with the same digits.
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->assertSame((int) $user->id, (int) $other->id);

        $this->subscribe($user, 'private-App.Models.User.'.$other->id)->assertStatus(403);
    }

    public function test_ids_with_the_same_leading_digits_are_still_different_users(): void
    {
        $user = User::factory()->create(['id' => '11111111-aaaa-7aaa-8aaa-aaaaaaaaaaaa']);
        $other = User::factory()->create(['id' => '11111111-bbbb-7bbb-8bbb-bbbbbbbbbbbb']);

        $this->subscribe($user, 'private-App.Models.User.'.$other->id)->assertStatus(403);
        $this->subscribe($other, 'private-App.Models.User.'.$user->id)->assertStatus(403);
    }

    public function test_a_user_can_subscribe_to_their_own_channel(): void
    {
        $user = User::factory()->create();

        $this->subscribe($user, 'private-App.Models.User.'.$user->id)
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_the_chat_channel_is_only_for_its_own_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->subscribe($user, 'private-chat.'.$other->id)->assertStatus(403);
        $this->subscribe($user, 'private-chat.'.$user->id)->assertOk();
    }
}
