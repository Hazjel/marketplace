<?php

namespace Tests\Feature;

use App\Interfaces\ChatAssistantInterface;
use App\Jobs\GenerateAiChatReplyJob;
use App\Models\Message;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Security review 2026-12-10, F7: chat/send had no rate limit and no length
 * limit, and every message to a store with the AI assistant queued an Ollama
 * job: 150 messages of 20 kB were all accepted and queued 150 jobs.
 */
class ChatFloodTest extends TestCase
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

        $this->buyer = $this->buyer();
        [$this->owner, $this->store] = $this->aiStore();
    }

    private function buyer(): User
    {
        $buyer = User::factory()->create();
        $buyer->assignRole('buyer');

        return $buyer;
    }

    /** @return array{User, Store} */
    private function aiStore(): array
    {
        $owner = User::factory()->create();
        $owner->assignRole('store');
        $store = Store::factory()->create(['user_id' => $owner->id, 'ai_assistant_enabled' => true]);

        return [$owner, $store];
    }

    private function send(User $from, User $to, string $text = 'halo'): TestResponse
    {
        return $this->actingAs($from, 'sanctum')->postJson('/api/chat/send', [
            'receiver_id' => $to->id,
            'message' => $text,
        ]);
    }

    private function assistantAnswers(): void
    {
        $this->app->instance(ChatAssistantInterface::class, new class implements ChatAssistantInterface
        {
            public function reply(string $storeName, array $products, string $buyerMessage): ?string
            {
                return 'Balasan untuk: '.$buyerMessage;
            }
        });
    }

    public function test_the_thirty_first_message_of_a_minute_is_refused(): void
    {
        Queue::fake();

        foreach (range(1, 30) as $n) {
            $this->send($this->buyer, $this->owner, 'pesan '.$n)->assertStatus(201);
        }

        $this->send($this->buyer, $this->owner, 'pesan 31')->assertStatus(429);
        $this->assertSame(30, Message::where('sender_id', $this->buyer->id)->count());

        $this->travel(61)->seconds();

        $this->send($this->buyer, $this->owner, 'pesan 31')->assertStatus(201);
    }

    public function test_the_limit_is_per_user(): void
    {
        Queue::fake();
        foreach (range(1, 30) as $n) {
            $this->send($this->buyer, $this->owner)->assertStatus(201);
        }
        $this->send($this->buyer, $this->owner)->assertStatus(429);

        $this->send($this->buyer(), $this->owner)->assertStatus(201);
    }

    public function test_chat_messages_do_not_use_up_the_limit_of_other_actions(): void
    {
        Queue::fake();
        foreach (range(1, 12) as $n) {
            $this->send($this->buyer, $this->owner)->assertStatus(201);
        }

        // throttle:10,1, like checkout: after 12 chat messages in the same
        // minute it still reaches the controller (which knows no such order).
        $this->actingAs($this->buyer, 'sanctum')
            ->postJson('/api/transaction/'.Str::uuid7().'/cancel-unpaid')
            ->assertStatus(404);
    }

    public function test_other_actions_do_not_use_up_the_chat_limit(): void
    {
        Queue::fake();
        foreach (range(1, 10) as $n) {
            $this->actingAs($this->buyer, 'sanctum')
                ->postJson('/api/transaction/'.Str::uuid7().'/cancel-unpaid')
                ->assertStatus(404);
        }

        foreach (range(1, 30) as $n) {
            $this->send($this->buyer, $this->owner)->assertStatus(201);
        }
        $this->send($this->buyer, $this->owner)->assertStatus(429);
    }

    public function test_a_message_longer_than_2000_characters_is_refused(): void
    {
        Queue::fake();

        $this->send($this->buyer, $this->owner, str_repeat('a', 2001))
            ->assertStatus(422)
            ->assertJsonValidationErrors('message');
        $this->assertSame(0, Message::count());

        $this->send($this->buyer, $this->owner, str_repeat('a', 2000))->assertStatus(201);
    }

    public function test_one_buyer_queues_one_ai_reply_per_store_at_a_time(): void
    {
        Queue::fake();

        foreach (range(1, 3) as $n) {
            $this->send($this->buyer, $this->owner, 'pesan '.$n)->assertStatus(201);
        }

        // Every message is stored; only the first one queued the assistant.
        $this->assertSame(3, Message::where('sender_id', $this->buyer->id)->count());
        Queue::assertPushed(GenerateAiChatReplyJob::class, 1);
    }

    public function test_other_buyers_and_other_stores_still_get_their_own_reply(): void
    {
        Queue::fake();
        [$otherOwner] = $this->aiStore();

        $this->send($this->buyer, $this->owner)->assertStatus(201);
        $this->send($this->buyer, $this->owner)->assertStatus(201);
        $this->send($this->buyer(), $this->owner)->assertStatus(201);
        $this->send($this->buyer, $otherOwner)->assertStatus(201);

        Queue::assertPushed(GenerateAiChatReplyJob::class, 3);
    }

    public function test_the_next_message_is_answered_again_once_the_reply_was_sent(): void
    {
        // The sync queue runs the job inside the request, as a worker would
        // later; each finished job frees the pair for the next message.
        $this->assistantAnswers();

        $this->send($this->buyer, $this->owner, 'pertama')->assertStatus(201);
        $this->send($this->buyer, $this->owner, 'kedua')->assertStatus(201);

        $this->assertSame(
            ['Balasan untuk: pertama', 'Balasan untuk: kedua'],
            Message::where('is_ai_reply', true)->orderBy('id')->pluck('message')->all(),
        );
    }

    public function test_a_reply_that_never_ran_stops_blocking_after_five_minutes(): void
    {
        Queue::fake();

        $this->send($this->buyer, $this->owner)->assertStatus(201);
        $this->travel(299)->seconds();
        $this->send($this->buyer, $this->owner)->assertStatus(201);
        Queue::assertPushed(GenerateAiChatReplyJob::class, 1);

        $this->travel(2)->seconds();
        $this->send($this->buyer, $this->owner)->assertStatus(201);
        Queue::assertPushed(GenerateAiChatReplyJob::class, 2);
    }
}
