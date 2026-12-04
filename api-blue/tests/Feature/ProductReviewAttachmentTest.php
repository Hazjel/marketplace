<?php

namespace Tests\Feature;

use App\Models\Buyer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductReview;
use App\Models\ProductReviewAttachment;
use App\Models\Store;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Closure;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * POST /api/product-review validates the merged input (text fields + files)
 * but stores what is in the file bag. The two must agree: a multipart text
 * field that shares the attachment's name must never let an unvalidated file
 * through.
 */
class ProductReviewAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    /** @var array{transaction_id: string, product_id: string, rating: int, review: string} */
    private array $fields;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
        Storage::fake('public');

        $seller = User::factory()->create();
        $seller->assignRole('store');
        $store = Store::factory()->create(['user_id' => $seller->id]);
        $category = ProductCategory::create([
            'name' => 'Review Category',
            'slug' => 'review-category',
            'description' => 'review',
        ]);
        $product = Product::factory()->create([
            'store_id' => $store->id,
            'product_category_id' => $category->id,
            'has_variants' => false,
        ]);

        $this->buyer = User::factory()->create();
        $this->buyer->assignRole('buyer');
        $transaction = Transaction::create([
            'code' => 'REVIEW_ATTACH_001',
            'buyer_id' => Buyer::factory()->create(['user_id' => $this->buyer->id])->id,
            'store_id' => $store->id,
            'address_id' => 1,
            'address' => 'Jl. Ulasan 1',
            'city' => 'Jakarta',
            'postal_code' => '12345',
            'shipping' => 'JNE',
            'shipping_type' => 'REG',
            'shipping_cost' => 10000,
            'tax' => 0,
            'grand_total' => 110000,
            'payment_status' => 'paid',
            'delivery_status' => 'completed',
        ]);
        TransactionDetail::create([
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'qty' => 1,
            'subtotal' => 100000,
        ]);

        $this->fields = [
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'rating' => 5,
            'review' => 'Barang sesuai deskripsi',
        ];
    }

    /**
     * call() rebuilds the file list from the text fields and would drop a
     * file whose name is also a text array. submit() passes text fields and
     * files apart, as a multipart body does, so nothing is extracted here.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function extractFilesFromDataArray(&$data)
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $text
     * @param  array<string, mixed>  $files
     */
    private function submit(array $text, array $files): TestResponse
    {
        return $this->actingAs($this->buyer)->call(
            'POST',
            '/api/product-review',
            $text + $this->fields,
            [],
            $files,
            ['HTTP_ACCEPT' => 'application/json'],
        );
    }

    public function test_a_jpg_attachment_is_stored_with_the_review(): void
    {
        $this->submit([], ['attachments' => [UploadedFile::fake()->image('foto.jpg')]])
            ->assertCreated()
            ->assertJsonCount(1, 'data.attachments');

        $review = ProductReview::firstOrFail();
        $this->assertSame($this->buyer->id, $review->user_id);
        $attachment = ProductReviewAttachment::firstOrFail();
        $this->assertSame($review->id, $attachment->product_review_id);
        $this->assertSame('image', $attachment->file_type);
        $this->assertStringStartsWith('storage/reviews/', $attachment->file_path);
        Storage::disk('public')->assertExists(substr($attachment->file_path, strlen('storage/')));
        $this->assertCount(1, Storage::disk('public')->allFiles('reviews'));
    }

    /** @return array<string, array{array<string, mixed>, Closure(): UploadedFile}> */
    public static function rejectedUploads(): array
    {
        $jpg = fn () => UploadedFile::fake()->image('foto.jpg');
        $oversizeJpg = fn () => UploadedFile::fake()->image('besar.jpg')->size(10241);

        return [
            'pdf attachment' => [[], fn () => UploadedFile::fake()->create('nota.pdf', 10, 'application/pdf')],
            'oversize jpg' => [[], $oversizeJpg],
            // The text value is what gets validated; the file must not be stored.
            'text field attachments[0] beside a jpg' => [['attachments' => ['teks']], $jpg],
            // A plain text field hides the whole file list from `attachments.*`.
            'text field attachments beside an oversize jpg' => [['attachments' => 'teks'], $oversizeJpg],
        ];
    }

    /**
     * @param  array<string, mixed>  $text
     * @param  Closure(): UploadedFile  $file
     */
    #[DataProvider('rejectedUploads')]
    public function test_a_rejected_upload_creates_no_review_and_stores_no_file(array $text, Closure $file): void
    {
        $this->submit($text, ['attachments' => [$file()]])->assertStatus(422);

        $this->assertSame(0, ProductReview::count());
        $this->assertSame(0, ProductReviewAttachment::count());
        $this->assertSame([], Storage::disk('public')->allFiles('reviews'));
    }
}
