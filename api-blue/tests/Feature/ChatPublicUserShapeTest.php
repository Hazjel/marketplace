<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Interfaces\ChatAssistantInterface;
use App\Jobs\GenerateAiChatReplyJob;
use App\Models\Message;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Security review 2026-12-10, F4: the storefront hides a seller's email, but
 * one chat message to the owner returned their whole user record (email,
 * verification date, notification and privacy preferences). Every user
 * object chat hands out has the storefront's public shape.
 */
class ChatPublicUserShapeTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_KEYS = ['id', 'name', 'username', 'profile_picture', 'last_seen_at'];

    private User $buyer;

    private User $owner;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->buyer = User::factory()->create(['email' => 'pembeli-rahasia@gmail.com']);
        $this->buyer->assignRole('buyer');

        $this->owner = User::factory()->create([
            'email' => 'pemilik-rahasia@gmail.com',
            'username' => 'toko-budi',
            'last_seen_at' => now()->subMinutes(3),
            'notification_prefs' => ['promotions' => true],
            'privacy_prefs' => ['show_purchase_history' => true],
        ]);
        $this->owner->assignRole('store');
        $this->store = Store::factory()->create(['user_id' => $this->owner->id]);
    }

    /** @param  array<string, mixed>|null  $user */
    private function assertPublicUser(?array $user, User $expected): void
    {
        $this->assertNotNull($user);
        $this->assertSame(self::PUBLIC_KEYS, array_keys($user));
        $this->assertSame($expected->id, $user['id']);
        $this->assertSame($expected->name, $user['name']);
        $this->assertSame($expected->username, $user['username']);
    }

    private function assertNothingPrivateIn(string $json): void
    {
        foreach (['pemilik-rahasia@gmail.com', 'pembeli-rahasia@gmail.com', 'email', 'notification_prefs', 'privacy_prefs', 'deleted_at'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
    }

    private function buyerSends(string $text = 'halo'): TestResponse
    {
        return $this->actingAs($this->buyer, 'sanctum')->postJson('/api/chat/send', [
            'receiver_id' => $this->owner->id,
            'message' => $text,
        ]);
    }

    public function test_the_storefront_and_chat_show_the_same_owner_shape(): void
    {
        $storefront = $this->actingAs($this->buyer, 'sanctum')
            ->getJson('/api/store/'.$this->store->id)
            ->assertOk()
            ->json('data.user');

        $chat = $this->actingAs($this->buyer, 'sanctum')
            ->getJson('/api/chat/user/'.$this->owner->id)
            ->assertOk()
            ->json('data');

        $this->assertPublicUser($storefront, $this->owner);
        $this->assertSame($storefront, $chat);
    }

    public function test_sending_a_message_returns_the_sender_in_public_shape(): void
    {
        $response = $this->buyerSends()->assertStatus(201);

        $this->assertPublicUser($response->json('data.sender'), $this->buyer);
        $this->assertNothingPrivateIn($response->getContent());
    }

    public function test_messages_return_sender_and_receiver_in_public_shape(): void
    {
        $this->buyerSends('halo');
        Message::create(['sender_id' => $this->owner->id, 'receiver_id' => $this->buyer->id, 'message' => 'ya?']);

        $response = $this->actingAs($this->buyer, 'sanctum')
            ->getJson('/api/chat/'.$this->owner->id)
            ->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertPublicUser($response->json('data.0.sender'), $this->buyer);
        $this->assertPublicUser($response->json('data.0.receiver'), $this->owner);
        $this->assertPublicUser($response->json('data.1.sender'), $this->owner);
        $this->assertPublicUser($response->json('data.1.receiver'), $this->buyer);
        $this->assertNothingPrivateIn($response->getContent());
    }

    public function test_contacts_are_public_users_with_unread_count_and_last_message(): void
    {
        $this->buyerSends('halo');
        Message::create(['sender_id' => $this->owner->id, 'receiver_id' => $this->buyer->id, 'message' => 'ya?']);

        $response = $this->actingAs($this->buyer, 'sanctum')
            ->getJson('/api/chat/contacts')
            ->assertOk();

        $this->assertCount(1, $response->json('data'));
        $contact = $response->json('data.0');
        $this->assertSame([...self::PUBLIC_KEYS, 'unread_count', 'last_message'], array_keys($contact));
        $this->assertSame($this->owner->id, $contact['id']);
        $this->assertSame(1, $contact['unread_count']);
        $this->assertSame('ya?', $contact['last_message']['message']);
        $this->assertNothingPrivateIn($response->getContent());
    }

    public function test_the_broadcast_of_a_sent_message_carries_the_sender_in_public_shape(): void
    {
        Event::fake([MessageSent::class]);

        $this->buyerSends()->assertStatus(201);

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) {
            $this->assertBroadcastIsPublic($event, $this->buyer);

            return true;
        });
    }

    public function test_the_broadcast_of_an_ai_reply_carries_the_owner_in_public_shape(): void
    {
        $this->store->update(['ai_assistant_enabled' => true]);
        $this->app->instance(ChatAssistantInterface::class, new class implements ChatAssistantInterface
        {
            public function reply(string $storeName, array $products, string $buyerMessage): ?string
            {
                return 'Stok masih ada.';
            }
        });
        Event::fake([MessageSent::class]);

        (new GenerateAiChatReplyJob($this->store->id, $this->buyer->id, 'ada stok?'))
            ->handle(app(ChatAssistantInterface::class));

        Event::assertDispatched(MessageSent::class, function (MessageSent $event) {
            $this->assertBroadcastIsPublic($event, $this->owner);

            return true;
        });
    }

    // What the broadcaster sends: the event's payload, encoded as JSON.
    private function assertBroadcastIsPublic(MessageSent $event, User $sender): void
    {
        $json = json_encode($event->broadcastWith());
        $this->assertIsString($json);

        $this->assertPublicUser(json_decode($json, true)['message']['sender'] ?? null, $sender);
        $this->assertNothingPrivateIn($json);
    }
}
