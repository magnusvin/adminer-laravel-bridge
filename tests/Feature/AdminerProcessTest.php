<?php

declare(strict_types=1);

use AdminerBridge\AdminerBridge\Http\AlreadySentResponse;
use AdminerBridge\AdminerBridge\Http\ProcessResponse;
use Illuminate\Cache\ApcStore;
use Illuminate\Cache\ApcWrapper;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/**
 * Process mode runs each Adminer request in a real child process (PHP's
 * built-in web server), so these tests start real processes: the child boots
 * tests/Fixtures/bootstrap.php, which reads the config the test wrote to
 * ADMINER_BRIDGE_TEST_CONFIG. Logging in uses SQLite through
 * sqlite-bootstrap.php, an Adminer that accepts any password.
 */
beforeEach(function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Process mode is not supported on Windows.');
    }

    $this->workingDirectory = sys_get_temp_dir().'/adminer-bridge-test-'.bin2hex(random_bytes(8));
    mkdir($this->workingDirectory.'/sessions', 0700, true);

    $this->database = $this->workingDirectory.'/test.sqlite';
    (new PDO('sqlite:'.$this->database))->exec('CREATE TABLE fruit (name TEXT)');

    useChildConfig($this->workingDirectory, [
        'session.driver' => 'file',
        'session.files' => $this->workingDirectory.'/sessions',
        'adminer-bridge.session_driver' => 'file',
        'adminer-bridge.isolation.bootstrap' => processFixture('sqlite-bootstrap.php'),
        'adminer-bridge.isolation.timeout' => 30,
    ]);

    config(['adminer-bridge.isolation.mode' => 'process']);
});

afterEach(function (): void {
    putenv('ADMINER_BRIDGE_TEST_CONFIG');

    if (! isset($this->workingDirectory)) {
        return;
    }

    // A child whose parent died before stopping it still listens, and holds
    // on to the output of the processes it inherited it from.
    $children = $this->workingDirectory.'/children';

    foreach (is_file($children) ? (array) file($children, FILE_IGNORE_NEW_LINES) : [] as $pid) {
        proc_close(proc_open(['kill', '-9', $pid], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes));
    }

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->workingDirectory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }

    rmdir($this->workingDirectory);
});

it('serves Adminer request after request from one long-lived process', function (): void {
    $sessionId = seedAdminerLogin($this->database);

    $result = runWorker(databaseUri($this->database), "adminer_sid={$sessionId}", 3, 'octane');

    expect($result['exit'])->toBe(0, $result['output'])
        ->and($result['responses'])->toHaveCount(3);

    foreach ($result['responses'] as $response) {
        expect($response['status'])->toBe(200)
            ->and($response['response'])->toBe(ProcessResponse::class)
            ->and($response['title'])->toStartWith('Database: ');
    }
});

it('waits for the process past PHP\'s own time limit, up to the timeout', function (): void {
    // Octane gives every request a time limit, which FrankenPHP and ZTS
    // builds count in wall-clock time. Reached while the worker waited for
    // the child, it ended the worker with a fatal error that skipped the
    // clean-up. Whether the limit counts the wait depends on the platform,
    // so the test reads the limit itself where the wait ends: the timeout
    // is logged in a catch block, before the finally block puts the limit
    // back.
    config([
        'adminer-bridge.isolation.bootstrap' => processFixture('slow-bootstrap.php'),
        'adminer-bridge.isolation.timeout' => 1,
    ]);

    $limits = [];

    Log::listen(function (MessageLogged $event) use (&$limits): void {
        if (str_starts_with($event->message, 'Adminer process failed')) {
            $limits[] = ini_get('max_execution_time');
        }
    });

    set_time_limit(7);

    try {
        $response = adminerRequest('GET', '/adminer/');
        $after = ini_get('max_execution_time');
    } finally {
        set_time_limit(0);
    }

    $response->assertStatus(504);

    // The timeout plus 10 seconds while it waited, 7 again afterwards.
    expect($limits)->toBe(['11'])
        ->and($after)->toBe('7');
});

it('puts PHP\'s own time limit back afterwards, since a worker keeps it for its next request', function (): void {
    set_time_limit(7);

    try {
        adminerRequest('GET', '/adminer/')->assertOk();

        expect(ini_get('max_execution_time'))->toBe('7');
    } finally {
        set_time_limit(0);
    }
});

it('still requires Adminer into the running process in inline mode', function (): void {
    useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.mode' => 'inline']);
    $sessionId = seedAdminerLogin($this->database);

    $result = runWorker(databaseUri($this->database), "adminer_sid={$sessionId}", 2, 'octane');

    expect($result['responses'])->toHaveCount(1)
        ->and($result['responses'][0]['response'])->toBe(AlreadySentResponse::class)
        ->and($result['responses'][0]['title'])->toStartWith('Database: ')
        ->and($result['exit'])->not->toBe(0)
        ->and($result['output'])->toMatch('/Cannot redeclare (function )?Adminer\\\\/');
});

it('serves the login page with its own headers and cookies', function (): void {
    $response = adminerRequest('GET', '/adminer/');

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=utf-8')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->baseResponse)->toBeInstanceOf(ProcessResponse::class)
        ->and($response->streamedContent())->toContain('<title>Login - Adminer')
        ->and(cookieJar([], $response))->toHaveKeys(['adminer_sid', 'adminer_key']);
});

it('logs in with a posted form and keeps the session in Laravel\'s session handler between processes', function (): void {
    $page = adminerRequest('GET', '/adminer/');
    $cookies = cookieJar([], $page);

    $login = adminerRequest('POST', '/adminer/', [
        'token' => formToken($page),
        'auth' => ['driver' => 'sqlite', 'server' => '', 'username' => '', 'password' => 'secret', 'db' => $this->database],
    ], $cookies);

    $login->assertStatus(303);
    $cookies = cookieJar($cookies, $login);

    // Adminer regenerated its session id on login and stored the password
    // through Laravel's file handler, under the new id.
    expect($cookies['adminer_sid'])->not->toBe(cookieJar([], $page)['adminer_sid'])
        ->and((string) file_get_contents($this->workingDirectory.'/sessions/'.$cookies['adminer_sid']))->toContain('pwds|');

    $database = adminerRequest('GET', '/adminer/'.$login->headers->get('Location'), [], $cookies);

    $database->assertOk();
    expect($database->streamedContent())->toContain('<title>Database: ')
        ->toContain('fruit');
});

it('reports a failed login as Adminer does', function (): void {
    $response = adminerRequest('GET', '/adminer/?sqlite=&username=nobody&db='.urlencode($this->database));

    $response->assertForbidden();
    expect($response->streamedContent())->toContain('<title>Login - Adminer');
});

it('forwards a multipart upload with its fields and files', function (): void {
    $cookies = ['adminer_sid' => seedAdminerLogin($this->database)];
    $uri = databaseUri($this->database).'&import=';

    $page = adminerRequest('GET', $uri, [], $cookies);
    $page->assertOk();

    $file = UploadedFile::fake()->createWithContent('fruit.sql', "INSERT INTO fruit VALUES ('apple');\n");

    $import = adminerRequest('POST', $uri, [
        'token' => formToken($page),
        'error_stops' => '1',
    ], $cookies, ['sql_file' => [$file]], ['CONTENT_TYPE' => 'multipart/form-data; boundary=client']);

    $import->assertOk();

    expect($import->streamedContent())->toContain('Query executed OK')
        ->and((new PDO('sqlite:'.$this->database))->query('SELECT name FROM fruit')->fetchColumn())->toBe('apple');
});

it('forwards the client headers to Adminer', function (): void {
    $response = adminerRequest('GET', '/adminer/', server: ['HTTP_X_FORWARDED_PREFIX' => '/behind-a-proxy']);

    expect($response->baseResponse->rawCookies())
        ->not->toBeEmpty()
        ->each->toContain('path=/behind-a-proxy/adminer/');
});

it('drops a header value that would add a header of its own to the forwarded request', function (): void {
    useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.bootstrap' => processFixture('recording-bootstrap.php')]);

    $response = adminerRequest('GET', '/adminer/', server: [
        'HTTP_X_EVIL' => "a\r\nX-Injected: 1",
        'HTTP_X_HARMLESS' => 'kept',
    ]);

    $response->assertOk();

    $recorded = recordedRequest($this->workingDirectory);

    expect($recorded)->toHaveKey('HTTP_X_HARMLESS', 'kept')
        ->not->toHaveKey('HTTP_X_INJECTED')
        ->and((string) ($recorded['HTTP_X_EVIL'] ?? ''))->not->toContain('Injected');
});

it('starts the child with the running PHP\'s limits, not the CLI\'s', function (): void {
    useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.bootstrap' => processFixture('recording-bootstrap.php')]);

    // The worker's limit differs from whatever the CLI's php.ini gives.
    $limits = ['memory_limit', 'post_max_size', 'upload_max_filesize', 'max_input_vars'];
    $original = ini_get('memory_limit');
    ini_set('memory_limit', '321M');

    try {
        adminerRequest('GET', '/adminer/')->assertOk();
    } finally {
        ini_set('memory_limit', (string) $original);
    }

    $ini = recordedRuntime($this->workingDirectory)['ini'];

    expect($ini['memory_limit'])->toBe('321M')
        ->and($ini['post_max_size'])->toBe(ini_get('post_max_size'))
        ->and($ini['upload_max_filesize'])->toBe(ini_get('upload_max_filesize'))
        ->and($ini['max_input_vars'])->toBe(ini_get('max_input_vars'))
        ->and(array_keys($ini))->toBe($limits);
});

it('keeps PHP_CLI_SERVER_WORKERS from the child, which would fork workers the bridge cannot stop', function (): void {
    useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.bootstrap' => processFixture('recording-bootstrap.php')]);
    putenv('PHP_CLI_SERVER_WORKERS=3');

    try {
        adminerRequest('GET', '/adminer/')->assertOk();
    } finally {
        putenv('PHP_CLI_SERVER_WORKERS');
    }

    $runtime = recordedRuntime($this->workingDirectory);

    expect($runtime['workers'])->toBeFalse();
});

it('passes the rest of the worker\'s environment on to the child', function (): void {
    useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.bootstrap' => processFixture('recording-bootstrap.php')]);
    putenv('ADMINER_BRIDGE_TEST_MARKER=passed-on');

    try {
        adminerRequest('GET', '/adminer/')->assertOk();
    } finally {
        putenv('ADMINER_BRIDGE_TEST_MARKER');
    }

    expect(recordedRuntime($this->workingDirectory)['marker'])->toBe('passed-on');
});

it('refuses a request URI that would break the forwarded request line', function (): void {
    useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.bootstrap' => processFixture('recording-bootstrap.php')]);

    // The path still matches the route; what follows would end the request
    // line and add a header of its own.
    $request = Request::create('http://localhost/adminer/');
    $request->server->set('REQUEST_URI', "/adminer/?x=a HTTP/1.1\r\nX-Injected: 1\r\nX-Padding: ");

    $response = handleAdminerRequest($request);

    $response->assertStatus(400);
    expect($response->getContent())->toBe('Bad request.')
        ->and($this->workingDirectory.'/request.json')->not->toBeFile();
});

it('keeps the session in the cookie session driver, decrypted by the parent and written by the child', function (): void {
    useChildConfig($this->workingDirectory, [
        'session.driver' => 'cookie',
        'adminer-bridge.session_driver' => 'cookie',
        'adminer-bridge.route.middleware' => [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class],
    ]);

    // An Adminer session holding only its CSRF secret, in the encrypted
    // cookie the cookie driver keeps it in.
    $sessionId = bin2hex(random_bytes(16));
    $secret = bin2hex(random_bytes(16));
    $cookies = [
        'adminer_sid' => $sessionId,
        "{$sessionId}-adminer" => encryptedSessionCookie("{$sessionId}-adminer", 'token|'.serialize($secret)),
    ];

    // The login only passes the CSRF check if the child read that secret
    // (the form token is Adminer's get_token() for it).
    $salt = bin2hex(random_bytes(16));
    $login = adminerRequest('POST', '/adminer/', [
        'token' => bin2hex($salt ^ $secret).':'.$salt,
        'auth' => ['driver' => 'sqlite', 'server' => '', 'username' => '', 'password' => 'secret', 'db' => $this->database],
    ], $cookies);

    $login->assertStatus(303);

    // Adminer exits on the redirect, so serve()'s shutdown function queued
    // the new session's cookie - encrypted - before any output.
    $cookies = cookieJar($cookies, $login);
    $newSessionCookie = $cookies['adminer_sid'].'-adminer';

    expect($cookies['adminer_sid'])->not->toBe($sessionId)
        ->and($cookies)->toHaveKey($newSessionCookie)
        ->and(app('encrypter')->decrypt(urldecode($cookies[$newSessionCookie]), false))
        ->toStartWith(CookieValuePrefix::create($newSessionCookie, app('encrypter')->getKey()));
});

it('refuses a disallowed driver before starting a process', function (): void {
    config(['adminer-bridge.drivers' => ['server']]);

    adminerRequest('GET', '/adminer/?sqlite=')->assertForbidden();
});

it('answers 504 and stops the child when it takes too long', function (): void {
    config([
        'adminer-bridge.isolation.bootstrap' => processFixture('slow-bootstrap.php'),
        'adminer-bridge.isolation.timeout' => 1,
    ]);
    Log::spy();

    $started = microtime(true);
    $response = adminerRequest('GET', '/adminer/');

    $response->assertStatus(504);
    expect(microtime(true) - $started)->toBeLessThan(4.0)
        ->and($response->getContent())->toBe('Adminer did not respond in time.');

    Log::shouldHaveReceived('error')->once();
});

it('answers 502 when the response is larger than the limit', function (): void {
    config(['adminer-bridge.isolation.max_response_bytes' => 1024]);

    $response = adminerRequest('GET', '/adminer/');

    $response->assertStatus(502);
    expect($response->getContent())->toBe('Adminer could not handle the request.');
});

it('answers 502 without details when PHP never starts listening', function (): void {
    config(['adminer-bridge.isolation.php' => [PHP_BINARY, processFixture('not-a-server.php')]]);
    Log::spy();

    $response = adminerRequest('GET', '/adminer/');

    $response->assertStatus(502);
    expect($response->getContent())->toBe('Adminer could not handle the request.');

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message, array $context): bool => str_contains($context['output'], 'a detail from the failed start'),
    )->once();
});

it('keeps an exception in the child out of the response', function (): void {
    config(['adminer-bridge.isolation.bootstrap' => processFixture('failing-bootstrap.php')]);

    $response = adminerRequest('GET', '/adminer/');

    $response->assertStatus(500);
    expect($response->streamedContent())->not->toContain('must not reach the client');
});

it('answers 503 at once while every process slot is taken, and frees the slots afterwards', function (string $store, ?int $limit, int $running): void {
    useSharedLocks($this->workingDirectory, $store);

    if ($limit !== null) {
        useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.max_concurrent' => $limit]);
    }

    $held = holdRequests($this->workingDirectory, $running);

    try {
        $started = microtime(true);
        $busy = adminerRequest('GET', '/adminer/');
        $elapsed = microtime(true) - $started;
    } finally {
        $statuses = releaseHeldRequests($this->workingDirectory, $held);
    }

    $busy->assertStatus(503)
        ->assertHeader('Retry-After', '5');

    expect($busy->getContent())->toBe('Adminer is busy, try again shortly.')
        ->and($elapsed)->toBeLessThan(1.0)
        ->and($statuses)->toBe(array_fill(0, $running, 200));

    // Every slot is free again: as many requests can hold one as before.
    $held = holdRequests($this->workingDirectory, $running);

    expect(releaseHeldRequests($this->workingDirectory, $held))->toBe(array_fill(0, $running, 200));
})->with([
    'one slot in the file store' => ['file', 1, 1],
    'one slot in the database store' => ['database', 1, 1],
    'the default two slots' => ['file', null, 2],
]);

it('frees the slot when the process fails', function (array $failure, int $status): void {
    useSharedLocks($this->workingDirectory, 'file');
    useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.max_concurrent' => 1, ...$failure]);

    adminerRequest('GET', '/adminer/')->assertStatus($status);

    useChildConfig($this->workingDirectory, [
        'adminer-bridge.isolation.php' => null,
        'adminer-bridge.isolation.bootstrap' => processFixture('sqlite-bootstrap.php'),
        'adminer-bridge.isolation.timeout' => 30,
        'adminer-bridge.isolation.max_response_bytes' => 64 * 1024 * 1024,
    ]);

    adminerRequest('GET', '/adminer/')->assertOk();
})->with([
    'PHP never listens' => [['adminer-bridge.isolation.php' => [PHP_BINARY, processFixture('not-a-server.php')]], 502],
    'a timeout' => [['adminer-bridge.isolation.bootstrap' => processFixture('slow-bootstrap.php'), 'adminer-bridge.isolation.timeout' => 1], 504],
    'a response that is too large' => [['adminer-bridge.isolation.max_response_bytes' => 1024], 502],
]);

it('puts no limit on the processes when max_concurrent is 0 or null', function (?int $limit): void {
    useSharedLocks($this->workingDirectory, 'file');
    useChildConfig($this->workingDirectory, ['adminer-bridge.isolation.max_concurrent' => $limit]);

    // More than the default two slots.
    $held = holdRequests($this->workingDirectory, 2);

    try {
        $response = adminerRequest('GET', '/adminer/');
    } finally {
        $statuses = releaseHeldRequests($this->workingDirectory, $held);
    }

    $response->assertOk();
    expect($statuses)->toBe([200, 200]);
})->with(['0' => [0], 'null' => [null]]);

it('answers 502 when the cache store cannot hold the process slots', function (): void {
    // The APC store has no locks; it is never read or written here.
    Cache::extend('without-locks', fn (): Repository => Cache::repository(new ApcStore(new ApcWrapper)));
    config(['cache.stores.without-locks' => ['driver' => 'without-locks'], 'cache.default' => 'without-locks']);
    Log::spy();

    $response = adminerRequest('GET', '/adminer/');

    $response->assertStatus(502);
    expect($response->getContent())->toBe('Adminer could not handle the request.');

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message): bool => str_contains($message, 'does not support locks'),
    )->once();
});

it('refuses a request to the child without the token, and serves only one', function (): void {
    $log = $this->workingDirectory.'/server.log';
    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', dirname(__DIR__, 2).'/src/adminer-process.php'], [
        0 => ['pipe', 'r'],
        1 => ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ], $pipes);

    // An autoloader that does not exist shows the application never boots.
    fwrite($pipes[0], json_encode(['token' => 'expected', 'autoload' => '/nonexistent/autoload.php'], JSON_THROW_ON_ERROR));
    fclose($pipes[0]);

    try {
        $port = null;

        for ($attempt = 0; $attempt < 500 && $port === null; $attempt++) {
            usleep(10_000);

            if (preg_match('~:(\d+)\) started~', (string) @file_get_contents($log), $match) === 1) {
                $port = (int) $match[1];
            }
        }

        $statusFor = function (string $token) use ($port): string {
            $context = stream_context_create(['http' => ['header' => ["X-Adminer-Bridge-Token: {$token}"], 'ignore_errors' => true]]);
            $stream = fopen("http://127.0.0.1:{$port}/adminer/", 'r', false, $context);
            $status = $stream === false ? '' : (string) (stream_get_meta_data($stream)['wrapper_data'][0] ?? '');

            if ($stream !== false) {
                fclose($stream);
            }

            return $status;
        };

        expect($statusFor('wrong'))->toContain(' 403')
            ->and($statusFor('expected'))->toContain(' 403')
            ->and((string) file_get_contents($log))->not->toContain('nonexistent');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});

/**
 * Write config for the child processes (they inherit the environment, not
 * the test's in-memory config) and apply the same config here.
 *
 * @param  array<string, mixed>  $config
 */
function useChildConfig(string $workingDirectory, array $config): void
{
    $file = $workingDirectory.'/config.json';
    $current = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];

    file_put_contents($file, json_encode([...$current, ...$config], JSON_THROW_ON_ERROR));
    putenv('ADMINER_BRIDGE_TEST_CONFIG='.$file);

    config($config);
}

function processFixture(string $name): string
{
    return dirname(__DIR__).'/Fixtures/'.$name;
}

function databaseUri(string $database): string
{
    return '/adminer/?sqlite=&username=&db='.urlencode($database);
}

/**
 * Send a request to the Adminer route with the exact URI given (the testing
 * helpers trim the trailing slash Adminer's directory URL needs) and with the
 * cookies both in the cookie bag and in the raw Cookie header, as PHP has
 * them for a browser request.
 *
 * @param  array<string, mixed>  $parameters
 * @param  array<string, string>  $cookies
 * @param  array<string, mixed>  $files
 * @param  array<string, string>  $server
 */
function adminerRequest(string $method, string $uri, array $parameters = [], array $cookies = [], array $files = [], array $server = []): TestResponse
{
    if ($cookies !== []) {
        $server['HTTP_COOKIE'] = implode('; ', array_map(
            fn (string $name, string $value): string => "{$name}={$value}",
            array_keys($cookies),
            $cookies,
        ));
    }

    // PHP url-decodes cookie values when it parses the Cookie header.
    return handleAdminerRequest(Request::create('http://localhost'.$uri, $method, $parameters, array_map(urldecode(...), $cookies), $files, $server));
}

function handleAdminerRequest(Request $request): TestResponse
{
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return TestResponse::fromBaseResponse($response, $request);
}

/**
 * Apply the response's Set-Cookie values to a cookie jar.
 *
 * @param  array<string, string>  $jar
 * @return array<string, string>
 */
function cookieJar(array $jar, TestResponse $response): array
{
    $baseResponse = $response->baseResponse;

    if (! $baseResponse instanceof ProcessResponse) {
        return $jar;
    }

    foreach ($baseResponse->rawCookies() as $cookie) {
        [$pair] = explode(';', $cookie, 2);
        [$name, $value] = explode('=', $pair, 2);

        if ($value === 'deleted' || str_contains(strtolower($cookie), 'max-age=0')) {
            unset($jar[$name]);
        } else {
            $jar[$name] = $value;
        }
    }

    return $jar;
}

/**
 * A cookie as EncryptCookies writes it, holding a cookie-driver session.
 */
function encryptedSessionCookie(string $name, string $data): string
{
    $encrypter = app('encrypter');
    $payload = json_encode(['data' => $data, 'expires' => time() + 3600], JSON_THROW_ON_ERROR);

    return $encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()).$payload, false);
}

/**
 * What recording-bootstrap.php saw in the child: REQUEST_URI and HTTP_*.
 *
 * @return array<string, mixed>
 */
function recordedRequest(string $workingDirectory): array
{
    $file = $workingDirectory.'/request.json';

    expect($file)->toBeFile();

    return (array) json_decode((string) file_get_contents($file), true);
}

function formToken(TestResponse $page): string
{
    preg_match("~name='token' value='([^']+)'~", $page->streamedContent(), $match);

    return $match[1] ?? '';
}

/**
 * Store an Adminer session that is logged in to the SQLite database, the way
 * Adminer's login leaves it (a password kept without the adminer_key cookie
 * is stored as is), through the session handler the bridge uses.
 */
function seedAdminerLogin(string $database): string
{
    $sessionId = bin2hex(random_bytes(16));
    $data = 'pwds|'.serialize(['sqlite' => ['' => ['' => 'secret']]])
        .'db|'.serialize(['sqlite' => ['' => ['' => [$database => true]]]]);

    app('session')->driver('file')->getHandler()->write($sessionId, $data);

    return $sessionId;
}

/**
 * @return array{exit: int, output: string, responses: list<array{attempt: int, status: int, response: string, title: ?string}>}
 */
function runWorker(string $uri, string $cookieHeader, int $count, string $runtime): array
{
    return finishWorker(startWorker($uri, $cookieHeader, $count, $runtime));
}

/**
 * Start worker.php without waiting for it. Its output goes to files rather
 * than pipes: a child the worker leaves behind keeps the worker's output
 * open, and reading a pipe would wait for that child.
 *
 * @return array{process: resource, output: array{0: resource, 1: resource}}
 */
function startWorker(string $uri, string $cookieHeader, int $count, string $runtime): array
{
    $stdout = tmpfile();
    $stderr = tmpfile();

    $process = proc_open([PHP_BINARY, processFixture('worker.php'), $uri, $cookieHeader, (string) $count, $runtime], [
        0 => ['pipe', 'r'],
        1 => $stdout,
        2 => $stderr,
    ], $pipes);

    fclose($pipes[0]);

    return ['process' => $process, 'output' => [$stdout, $stderr]];
}

/**
 * Wait for a worker.php started by startWorker() and collect its responses.
 *
 * @param  array{process: resource, output: array{0: resource, 1: resource}}  $worker
 * @return array{exit: int, output: string, responses: list<array{attempt: int, status: int, response: string, title: ?string}>}
 */
function finishWorker(array $worker): array
{
    ['process' => $process, 'output' => [$stdout, $stderr]] = $worker;

    $exit = proc_close($process);

    rewind($stdout);
    rewind($stderr);
    $output = (string) stream_get_contents($stdout);
    $errors = (string) stream_get_contents($stderr);
    fclose($stdout);
    fclose($stderr);

    $responses = [];

    foreach (explode("\n", $output) as $line) {
        $decoded = json_decode($line, true);

        if (is_array($decoded) && isset($decoded['attempt'])) {
            $responses[] = $decoded;
        }
    }

    return ['exit' => $exit, 'output' => $output.$errors, 'responses' => $responses];
}

/**
 * Keep the process slots in a cache store the test shares with the
 * worker.php processes it starts: a file store, or a SQLite database store,
 * in the working directory.
 */
function useSharedLocks(string $workingDirectory, string $store): void
{
    if ($store === 'database') {
        $database = $workingDirectory.'/locks.sqlite';
        (new PDO('sqlite:'.$database))->exec('CREATE TABLE cache_locks (key TEXT PRIMARY KEY, owner TEXT NOT NULL, expiration INTEGER NOT NULL)');

        useChildConfig($workingDirectory, [
            'database.connections.locks' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => false],
            'cache.default' => 'database',
            'cache.stores.database.connection' => 'locks',
            'cache.stores.database.lock_connection' => 'locks',
            'cache.stores.database.lock_table' => 'cache_locks',
        ]);
    } else {
        useChildConfig($workingDirectory, [
            'cache.default' => 'file',
            'cache.stores.file.path' => $workingDirectory.'/cache',
            'cache.stores.file.lock_path' => $workingDirectory.'/cache',
        ]);
    }

    app('cache')->forgetDriver($store);
}

/**
 * Start $count Adminer requests in worker.php processes of their own, each
 * held in its child by blocking-bootstrap.php, and return once every child
 * has started, so each request holds a process slot. Requests the test sends
 * itself afterwards boot normally.
 *
 * @return list<array{process: resource, output: array{0: resource, 1: resource}}>
 */
function holdRequests(string $workingDirectory, int $count): array
{
    @unlink($workingDirectory.'/release');
    array_map(unlink(...), glob($workingDirectory.'/started-*') ?: []);

    useChildConfig($workingDirectory, ['adminer-bridge.isolation.bootstrap' => processFixture('blocking-bootstrap.php')]);

    $held = [];

    for ($started = 0; $started < $count; $started++) {
        $held[] = startWorker('/adminer/', '', 1, 'octane');
    }

    for ($waited = 0; count(glob($workingDirectory.'/started-*') ?: []) < $count && $waited < 1000; $waited++) {
        usleep(10_000);
    }

    useChildConfig($workingDirectory, ['adminer-bridge.isolation.bootstrap' => processFixture('sqlite-bootstrap.php')]);

    if (count(glob($workingDirectory.'/started-*') ?: []) < $count) {
        releaseHeldRequests($workingDirectory, $held);

        throw new RuntimeException("Fewer than {$count} held requests started a process.");
    }

    return $held;
}

/**
 * Let the requests holdRequests() started finish, and return the status
 * each was answered with.
 *
 * @param  list<array{process: resource, output: array{0: resource, 1: resource}}>  $held
 * @return list<int>
 */
function releaseHeldRequests(string $workingDirectory, array $held): array
{
    touch($workingDirectory.'/release');

    return array_map(
        fn (array $worker): int => finishWorker($worker)['responses'][0]['status'] ?? 0,
        $held,
    );
}

/**
 * What recording-bootstrap.php saw of the child's PHP: its limits and the
 * PHP_CLI_SERVER_WORKERS (false when unset).
 *
 * @return array{ini: array<string, string>, workers: string|false, marker: string|false}
 */
function recordedRuntime(string $workingDirectory): array
{
    /** @var array{ini: array<string, string>, workers: string|false, marker: string|false} */
    return json_decode((string) file_get_contents($workingDirectory.'/runtime.json'), true, flags: JSON_THROW_ON_ERROR);
}
