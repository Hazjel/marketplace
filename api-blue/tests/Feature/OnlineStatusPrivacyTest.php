<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Models\Message;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Security review 2026-12-10, F9: the privacy setting "show online status"
 * was stored and never read, so a user who turned it off was still shown as
 * online or "last seen" to everyone. Hidden means: no last_seen_at wherever
 * another user sees this one, and no membership of the presence channel that
 * clients show as "Online".
 */
class OnlineStatusPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    private User $owner;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->buyer = User::factory()->create(['last_seen_at' => now()->subMinute()]);
        $this->buyer->assignRole('buyer');

        $this->owner = User::factory()->create(['last_seen_at' => now()->subMinute()]);
        $this->owner->assignRole('store');
        $this->store = Store::factory()->create(['user_id' => $this->owner->id]);

        Message::create(['sender_id' => $this->buyer->id, 'receiver_id' => $this->owner->id, 'message' => 'halo']);
        Message::create(['sender_id' => $this->owner->id, 'receiver_id' => $this->buyer->id, 'message' => 'ya?']);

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

    // Through the real settings endpoint, as the privacy page does.
    private function hideOnlineStatusOf(User $user): void
    {
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/profile/settings', ['privacy_prefs' => ['show_online_status' => false]])
            ->assertOk()
            ->assertJsonPath('data.privacy_prefs.show_online_status', false);
    }

    private function joinPresence(User $user): TestResponse
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'presence-online',
        ]);
    }

    /** @return array<string, mixed> every last_seen_at of the owner that the buyer is given */
    private function lastSeenOfOwnerAsSeenByBuyer(): array
    {
        $as = fn () => $this->actingAs($this->buyer, 'sanctum');

        return [
            'chat/user' => $as()->getJson('/api/chat/user/'.$this->owner->id)->assertOk()->json('data.last_seen_at'),
            'chat/contacts' => $as()->getJson('/api/chat/contacts')->assertOk()->json('data.0.last_seen_at'),
            'chat/{user} receiver' => $as()->getJson('/api/chat/'.$this->owner->id)->assertOk()->json('data.0.receiver.last_seen_at'),
            'chat/{user} sender' => $as()->getJson('/api/chat/'.$this->owner->id)->assertOk()->json('data.1.sender.last_seen_at'),
            'store' => $as()->getJson('/api/store/'.$this->store->id)->assertOk()->json('data.user.last_seen_at'),
        ];
    }

    public function test_last_seen_is_shown_while_the_setting_is_on(): void
    {
        foreach ($this->lastSeenOfOwnerAsSeenByBuyer() as $where => $lastSeen) {
            $this->assertNotNull($lastSeen, $where);
        }
    }

    public function test_last_seen_is_hidden_everywhere_once_the_setting_is_off(): void
    {
        $this->hideOnlineStatusOf($this->owner);

        foreach ($this->lastSeenOfOwnerAsSeenByBuyer() as $where => $lastSeen) {
            $this->assertNull($lastSeen, $where);
        }
    }

    private function assertOwnerIsShown(): void
    {
        foreach ($this->lastSeenOfOwnerAsSeenByBuyer() as $where => $lastSeen) {
            $this->assertNotNull($lastSeen, $where);
        }
        $this->joinPresence($this->owner)->assertOk();
    }

    private function assertOwnerIsHidden(): void
    {
        foreach ($this->lastSeenOfOwnerAsSeenByBuyer() as $where => $lastSeen) {
            $this->assertNull($lastSeen, $where);
        }
        $this->joinPresence($this->owner)->assertStatus(403);
    }

    private function saveOnlineStatusOfOwner(mixed $value): TestResponse
    {
        return $this->actingAs($this->owner, 'sanctum')
            ->putJson('/api/profile/settings', ['privacy_prefs' => ['show_online_status' => $value]])
            ->assertOk();
    }

    /**
     * Every "off" the settings endpoint accepts (its rule is "boolean").
     *
     * @return array<string, array{mixed}>
     */
    public static function offValues(): array
    {
        return ['false' => [false], 'integer 0' => [0], 'string "0"' => ['0']];
    }

    #[DataProvider('offValues')]
    public function test_every_accepted_off_value_hides_the_status_and_is_stored_as_false(mixed $off): void
    {
        $this->saveOnlineStatusOfOwner($off)->assertJsonPath('data.privacy_prefs.show_online_status', false);

        $this->assertFalse($this->owner->fresh()->privacy_prefs['show_online_status']);
        $this->assertOwnerIsHidden();
    }

    /** @return array<string, array{mixed}> */
    public static function onValues(): array
    {
        return ['true' => [true], 'integer 1' => [1], 'string "1"' => ['1']];
    }

    #[DataProvider('onValues')]
    public function test_every_accepted_on_value_shows_the_status_and_is_stored_as_true(mixed $on): void
    {
        $this->hideOnlineStatusOf($this->owner);

        $this->saveOnlineStatusOfOwner($on)->assertJsonPath('data.privacy_prefs.show_online_status', true);

        $this->assertTrue($this->owner->fresh()->privacy_prefs['show_online_status']);
        $this->assertOwnerIsShown();
    }

    /** @return array<string, array{mixed}> */
    public static function storedOffValues(): array
    {
        return ['integer 0' => [0], 'string "0"' => ['0']];
    }

    // A row saved before the endpoint stored booleans.
    #[DataProvider('storedOffValues')]
    public function test_an_off_value_already_stored_as_a_number_or_string_hides_the_status(mixed $stored): void
    {
        $this->owner->forceFill(['privacy_prefs' => ['show_online_status' => $stored]])->save();

        $this->assertSame($stored, $this->owner->fresh()->privacy_prefs['show_online_status']);
        $this->assertOwnerIsHidden();
    }

    /** @return array<string, array{array<string, bool>|null}> */
    public static function unsetPrefs(): array
    {
        return [
            'never saved (null)' => [null],
            'saved without this key' => [['profile_visible' => false]],
        ];
    }

    // Most users never open the privacy page: they are shown, not hidden.
    #[DataProvider('unsetPrefs')]
    public function test_a_user_who_never_chose_shows_their_status_and_may_join_presence(?array $prefs): void
    {
        $this->owner->forceFill(['privacy_prefs' => $prefs])->save();

        $this->assertSame($prefs, $this->owner->fresh()->privacy_prefs);
        $this->assertOwnerIsShown();
    }

    public function test_a_hidden_sender_has_no_last_seen_in_the_send_response_and_the_broadcast(): void
    {
        $this->hideOnlineStatusOf($this->buyer);
        Event::fake([MessageSent::class]);

        $response = $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/chat/send', ['receiver_id' => $this->owner->id, 'message' => 'halo lagi'])
            ->assertStatus(201);

        $this->assertSame($this->buyer->id, $response->json('data.sender.id'));
        $this->assertNull($response->json('data.sender.last_seen_at'));
        Event::assertDispatched(MessageSent::class, function (MessageSent $event) {
            $payload = json_decode((string) json_encode($event->broadcastWith()), true);
            $this->assertSame($this->buyer->id, $payload['message']['sender']['id']);
            $this->assertNull($payload['message']['sender']['last_seen_at']);

            return true;
        });
    }

    public function test_hiding_it_from_others_does_not_hide_it_from_oneself(): void
    {
        $this->hideOnlineStatusOf($this->owner);

        $this->actingAs($this->owner, 'sanctum')->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.privacy_prefs.show_online_status', false);
        $this->assertNotNull($this->actingAs($this->owner, 'sanctum')->getJson('/api/me')->json('data.last_seen_at'));
    }

    public function test_a_user_who_shows_their_status_joins_the_presence_channel(): void
    {
        $response = $this->joinPresence($this->owner)->assertOk();

        $member = json_decode($response->json('channel_data'), true);
        $this->assertSame($this->owner->id, $member['user_id']);
        $this->assertSame(['id', 'name', 'avatar', 'last_seen_at'], array_keys($member['user_info']));
        $this->assertNotNull($member['user_info']['last_seen_at']);
    }

    public function test_a_user_who_hides_their_status_is_not_let_into_the_presence_channel(): void
    {
        $this->hideOnlineStatusOf($this->owner);

        $this->joinPresence($this->owner)->assertStatus(403);
        // Only that user: everyone else still joins.
        $this->joinPresence($this->buyer)->assertOk();
    }

    public function test_turning_the_setting_back_on_lets_the_user_in_again(): void
    {
        $this->hideOnlineStatusOf($this->owner);
        $this->joinPresence($this->owner)->assertStatus(403);

        $this->actingAs($this->owner, 'sanctum')
            ->putJson('/api/profile/settings', ['privacy_prefs' => ['show_online_status' => true]])
            ->assertOk();

        $this->joinPresence($this->owner)->assertOk();
    }
}
