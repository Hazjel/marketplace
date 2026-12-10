<?php

// One sign-up in its own PHP process, for RegisterBurstConcurrencyTest:
// prints "pid:<PostgreSQL backend pid>", then the HTTP status of the answer.

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// The sign-up counter has to be the same one in every process, as with Redis
// in production; the suite's array cache lives and dies with one process.
putenv('CACHE_STORE=database');
$_ENV['CACHE_STORE'] = $_SERVER['CACHE_STORE'] = 'database';

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$name = $argv[1] ?? '';
$ip = $argv[2] ?? '';

try {
    echo 'pid:'.DB::selectOne('select pg_backend_pid() as pid')->pid.PHP_EOL;

    $request = Request::create(
        '/api/register',
        'POST',
        ['name' => $name, 'email' => $name.'@gmail.com', 'password' => 'Password123'],
        [],
        [],
        ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => $ip],
    );
    echo $app->make(HttpKernel::class)->handle($request)->getStatusCode().PHP_EOL;
} catch (Throwable $e) {
    echo '500 '.$e->getMessage().PHP_EOL;
}
