<?php

namespace App\Jobs;

use App\Events\MessageSent;
use App\Interfaces\ChatAssistantInterface;
use App\Models\Message;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Panggil chat-service (Ollama) buat generate balasan otomatis toko yang
 * mengaktifkan "Asisten AI", lalu simpan sebagai Message biasa (sender_id =
 * user pemilik toko) supaya tampil di UI chat existing tanpa perubahan FE besar.
 * Dijalankan async (bukan sinkron di ChatController::sendMessage) karena
 * panggilan ke Ollama bisa makan beberapa detik -- jangan sampai nge-block
 * response buyer yang baru saja kirim pesan.
 */
class GenerateAiChatReplyJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $backoff = 5;

    // Inference Ollama (qwen3:1.7b, CPU-only) bisa makan puluhan detik --
    // job timeout & HTTP client timeout harus lebih longgar dari itu.
    public int $timeout = 120;

    // One pending reply per buyer and store: a buyer who floods the chat
    // queues one Ollama call, not one per message. Messages sent while that
    // reply is pending get no reply of their own. The lock goes when the job
    // ends; after 5 minutes (both tries and the backoff fit in) it expires
    // by itself, so a job lost with its worker cannot mute the assistant.
    public int $uniqueFor = 300;

    public function __construct(
        private readonly string $storeId,
        private readonly string $buyerId,
        private readonly string $buyerMessage
    ) {}

    public function uniqueId(): string
    {
        return $this->storeId.':'.$this->buyerId;
    }

    public function handle(ChatAssistantInterface $chatAssistant): void
    {
        $store = Store::with('user')->find($this->storeId);

        if (! $store || ! $store->ai_assistant_enabled || ! $store->user) {
            return;
        }

        $products = Product::where('store_id', $this->storeId)
            ->where('stock', '>', 0)
            ->latest()
            ->limit(30)
            ->get(['name', 'price', 'stock'])
            ->map(fn ($p) => [
                'name' => $p->name,
                'price' => (float) $p->price,
                'stock' => $p->stock,
            ])
            ->values()
            ->all();

        // Gagal senyap -- jangan kirim pesan generik palsu, biarkan seller
        // yang balas manual kalau AI assistant lagi bermasalah.
        $reply = $chatAssistant->reply($store->name, $products, $this->buyerMessage);

        if (! $reply) {
            Log::warning('GenerateAiChatReplyJob: tidak ada reply dari chat assistant', [
                'store_id' => $this->storeId,
            ]);

            return;
        }

        $message = Message::create([
            'sender_id' => $store->user->id,
            'receiver_id' => $this->buyerId,
            'message' => $reply,
            'is_ai_reply' => true,
        ]);

        broadcast(new MessageSent($message))->toOthers();
    }
}
