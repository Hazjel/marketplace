<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Anti-abuse review 2026-12-10: the limit of 5 sign-ups an hour per IP was
 * checked before the account was created and counted after the response, so
 * sign-ups sent in parallel all passed the check. Each sign-up here is its
 * own PHP process against the same PostgreSQL, with the counter in the
 * database cache they share.
 */
#[Group('pgsql-concurrency')]
class RegisterBurstConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private const IP = '203.0.113.50';

    /** @var list<array{0: resource, 1: array<int, resource>, 2: int}> process, pipes, backend pid */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Parallel sign-ups require PostgreSQL.');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(PermissionSeeder::class);
        $this->seed(RoleSeeder::class);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->stopWorkers();
            $tables = DB::select(
                "select tablename from pg_tables where schemaname = 'public' and tablename <> 'migrations'",
            );
            foreach ($tables as $table) {
                $name = str_replace('"', '""', $table->tablename);
                DB::statement('truncate table "'.$name.'" restart identity cascade');
            }
        }

        parent::tearDown();
    }

    public function test_a_sign_up_still_being_created_already_holds_its_place_in_the_hourly_limit(): void
    {
        foreach (range(1, 4) as $n) {
            $this->assertSame(200, $this->finish($this->signUp('orang'.$n)));
        }

        // The fifth sign-up is stopped between taking its place and writing
        // its account: this transaction holds the email it is about to insert.
        DB::beginTransaction();
        try {
            DB::table('users')->insert([
                'id' => (string) Str::uuid7(),
                'name' => 'Penahan',
                'email' => 'orang5@gmail.com',
                'password' => 'x',
            ]);
            $fifth = $this->signUp('orang5');
            $this->assertWaitingToInsertItsUser($fifth);

            // The sixth arrives, and is answered, while the fifth is still
            // waiting. Counted after the response, the fifth would not be
            // in the count yet and the sixth would get an account.
            $this->assertSame(429, $this->finish($this->signUp('orang6')));
        } finally {
            DB::rollBack();
        }

        $this->assertSame(200, $this->finish($fifth));
        $this->assertSame(
            ['orang1@gmail.com', 'orang2@gmail.com', 'orang3@gmail.com', 'orang4@gmail.com', 'orang5@gmail.com'],
            User::orderBy('email')->pluck('email')->all(),
        );
    }

    /** @return int the worker's index in $this->workers */
    private function signUp(string $name): int
    {
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Support/RegisterWorker.php'), $name, self::IP],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
        );
        $this->assertIsResource($process);
        // Registered before the handshake, so stopWorkers() sees it if that fails.
        $this->workers[] = [$process, $pipes, 0];
        $index = array_key_last($this->workers);

        $line = $this->readLine($pipes[1]);
        $this->assertMatchesRegularExpression('/^pid:\d+$/', $line);
        $this->workers[$index][2] = (int) substr($line, 4);

        return $index;
    }

    /** @return int the HTTP status the sign-up was answered with */
    private function finish(int $index): int
    {
        $line = $this->readLine($this->workers[$index][1][1]);
        $this->assertMatchesRegularExpression('/^\d{3}$/', $line, stream_get_contents($this->workers[$index][1][2]) ?: $line);

        return (int) $line;
    }

    // What proves the wait is PostgreSQL's own view, polled with a deadline:
    // the worker's backend is blocked by this connection, on its INSERT.
    private function assertWaitingToInsertItsUser(int $index): void
    {
        $waiter = $this->workers[$index][2];
        $holder = DB::selectOne('select pg_backend_pid() as pid')->pid;
        $deadline = microtime(true) + 15;
        do {
            // Inside a transaction pg_stat_activity is a snapshot of the first read.
            DB::select('select pg_stat_clear_snapshot()');
            $row = DB::selectOne(
                'select wait_event_type, query, ? = any(pg_blocking_pids(pid)) as blocked from pg_stat_activity where pid = ?',
                [$holder, $waiter],
            );
            if ($row && $row->wait_event_type === 'Lock' && $row->blocked) {
                $this->assertStringContainsString('insert into "users"', $row->query);

                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        $this->fail('the fifth sign-up never waited on its insert: '.json_encode($row));
    }

    /**
     * Non-blocking fgets with a deadline, so a worker that hangs fails the
     * test instead of hanging it.
     *
     * @param  resource  $pipe
     */
    private function readLine($pipe, int $timeoutSeconds = 30): string
    {
        stream_set_blocking($pipe, false);
        $line = '';
        $deadline = microtime(true) + $timeoutSeconds;
        while (! str_ends_with($line, "\n") && microtime(true) < $deadline) {
            $chunk = fgets($pipe);
            if ($chunk === false) {
                usleep(10000);
            } else {
                $line .= $chunk;
            }
        }
        $this->assertStringEndsWith("\n", $line, 'worker printed no full line in time: '.$line);

        return trim($line);
    }

    // No child and no backend may outlive the test into tearDown's TRUNCATE.
    private function stopWorkers(): void
    {
        foreach ($this->workers as [$process, $pipes, $pid]) {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
                DB::select('select pg_terminate_backend(pid) from pg_stat_activity where pid = ?', [$pid]);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
        $this->workers = [];
    }
}
