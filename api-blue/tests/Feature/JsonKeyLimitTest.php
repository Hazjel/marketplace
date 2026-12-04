<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Laravel caps the cumulative size of the input keys that TrimStrings and
 * ConvertEmptyStringsToNull walk through (20 MB, a fixed property of
 * TransformsRequest), answering 413 before the route runs. Each nesting level
 * counts its full dotted path, so a body of a few hundred KB can exceed it.
 * The login below carries valid credentials: if the cap is lost, the request
 * logs in.
 */
class JsonKeyLimitTest extends TestCase
{
    use RefreshDatabase;

    private const CREDENTIALS = ['email' => 'limit@blukios.com', 'password' => 'Password123'];

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->create(['password' => bcrypt('Password123')] + self::CREDENTIALS);
    }

    /**
     * $depth objects nested under 1,000-byte keys: about 1 KB of body and
     * $depth KB of counted key path per level.
     *
     * @return array<string, mixed>
     */
    private static function nested(int $depth): array
    {
        $body = ['x' => 'x'];
        for ($level = 0; $level < $depth; $level++) {
            $body = [str_repeat('k', 1000) => $body];
        }

        return $body;
    }

    public function test_login_with_json_keys_over_the_limit_gets_413_and_does_nothing(): void
    {
        // Production error shape (bootstrap/app.php fallback renderer).
        config(['app.debug' => false]);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        // 250 levels: a 251 KB body, about 31 MB of key paths.
        $response = $this->postJson('/api/login', self::CREDENTIALS + ['extra' => self::nested(250)]);

        $response->assertStatus(413)
            ->assertExactJson(['success' => false, 'message' => 'Permintaan tidak dapat diproses']);
        // No user lookup, no token: the request stopped before the controller.
        $this->assertSame([], $queries);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_login_with_json_keys_under_the_limit_still_works(): void
    {
        // 100 levels: a 100 KB body, about 5 MB of key paths.
        $this->postJson('/api/login', self::CREDENTIALS + ['extra' => self::nested(100)])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
