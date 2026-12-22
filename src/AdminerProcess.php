<?php

declare(strict_types=1);

namespace AdminerBridge\AdminerBridge;

use AdminerBridge\AdminerBridge\Http\ProcessResponse;
use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Runs one Adminer request in a fresh PHP process.
 *
 * Adminer declares global functions, classes, and constants, writes its own
 * output, and calls exit(), so it can only run once per PHP process. A
 * long-lived worker (Laravel Octane) serves many requests from one process:
 * the first Adminer page that does not exit leaves its declarations behind,
 * and the next Adminer request dies with "Cannot redeclare function".
 *
 * This starts PHP's built-in web server on a random loopback port with
 * adminer-process.php as its router, forwards the request to it, and passes
 * the child's response back through Laravel. The built-in server rather than
 * the plain CLI, because the CLI SAPI drops every header() call (there,
 * headers_list() is always empty), and Adminer's status codes, redirects, and
 * cookies all travel as headers.
 *
 * Nothing from the request reaches the command line or the environment: the
 * command is fixed, the request goes over the loopback socket, and what the
 * child needs to rebuild this request (client address, scheme, the cookies
 * Laravel already decrypted) goes over its stdin, read once.
 */
final class AdminerProcess
{
    /**
     * Server variables the child takes over from this request, so Adminer
     * and Laravel see the same client, host, scheme, and script as inline.
     * The built-in server sets its own (127.0.0.1, its random port).
     */
    private const array SERVER_VARIABLES = [
        'REMOTE_ADDR',
        'REMOTE_PORT',
        'SERVER_ADDR',
        'SERVER_NAME',
        'SERVER_PORT',
        'SERVER_PROTOCOL',
        'REQUEST_SCHEME',
        'HTTPS',
        'DOCUMENT_ROOT',
        'SCRIPT_NAME',
        'SCRIPT_FILENAME',
        'PHP_SELF',
    ];

    /**
     * Hop-by-hop headers, the ones rebuilt for the child, and the pseudo
     * headers Symfony derives from PHP_AUTH_* (Authorization itself is
     * forwarded).
     */
    private const array REQUEST_HEADERS_NOT_FORWARDED = [
        'connection',
        'keep-alive',
        'proxy-connection',
        'transfer-encoding',
        'te',
        'trailer',
        'upgrade',
        'expect',
        'content-length',
        'php-auth-user',
        'php-auth-pw',
        'php-auth-digest',
    ];

    private const array RESPONSE_HEADERS_NOT_FORWARDED = [
        'connection',
        'keep-alive',
        'transfer-encoding',
        'content-length',
        'date',
        'host',
        'x-powered-by',
    ];

    private const string TOKEN_HEADER = 'X-Adminer-Bridge-Token';

    private const int MAX_HEADER_BYTES = 65536;

    private const int SPOOL_MEMORY_BYTES = 2 * 1024 * 1024;

    private const int OUTPUT_BUFFER_BYTES = 4096;

    private const int STOP_GRACE_MICROSECONDS = 2_000_000;

    /**
     * How far PHP's time limit is lifted beyond the timeout, to stop the
     * child and answer after the deadline.
     */
    private const int TIME_LIMIT_MARGIN_SECONDS = 10;

    private const int DEFAULT_MAX_RESPONSE_BYTES = 64 * 1024 * 1024;

    private const int DEFAULT_MAX_CONCURRENT = 2;

    private const string SLOT_LOCK_PREFIX = 'adminer-bridge:process-slot:';

    /**
     * How long a slot outlives the timeout, so a worker that dies without
     * reaching its finally block (killed, out of memory) frees it anyway.
     */
    private const int SLOT_TTL_MARGIN_SECONDS = 30;

    private const int BUSY_RETRY_AFTER_SECONDS = 5;

    public function __construct(
        private readonly Application $app,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Forward the request to a fresh Adminer process and return its response.
     *
     * Every failure on the bridge's side (PHP not starting, a timeout, a
     * response that is too large or malformed) becomes a fixed 502/504 text
     * for the client and a log entry with the details for the operator.
     *
     * Each process holds one of isolation.max_concurrent slots for as long as
     * it runs. With every slot taken the request is answered with 503 at
     * once, without starting PHP, so a burst of slow requests (a login to a
     * server that does not answer, a long query) cannot fill the server with
     * child processes that each boot the application.
     */
    public function handle(Request $request): Response
    {
        $limit = $this->maxConcurrent();
        $slot = null;

        if ($limit !== null) {
            try {
                $slot = $this->acquireSlot($limit);
            } catch (Throwable $exception) {
                return $this->failed($exception, null);
            }

            if ($slot === null) {
                return $this->busy($limit);
            }
        }

        try {
            return $this->forward($request);
        } finally {
            $this->releaseSlot($slot);
        }
    }

    /**
     * Start the child, send it the request, and read its response back.
     */
    private function forward(Request $request): Response
    {
        $deadline = microtime(true) + $this->timeout();
        $output = tmpfile();
        $outputReader = null;
        $process = null;
        $socket = null;
        $timeLimit = null;

        try {
            if ($output === false) {
                throw new RuntimeException('Could not create a file for the Adminer process output.', 502);
            }

            $outputPath = stream_get_meta_data($output)['uri'] ?? null;
            $outputReader = is_string($outputPath) ? fopen($outputPath, 'rb') : false;

            if (! is_string($outputPath) || $outputReader === false) {
                throw new RuntimeException('Could not read the Adminer process output.', 502);
            }

            $token = bin2hex(random_bytes(32));
            $timeLimit = $this->liftTimeLimit();
            $process = $this->start($outputPath, $this->context($request, $token));
            $port = $this->waitForPort($process, $outputReader, $deadline);
            $socket = $this->connect($port, $deadline);

            $this->sendRequest($socket, $request, $token, $deadline);

            return $this->readResponse($socket, $deadline);
        } catch (Throwable $exception) {
            return $this->failed($exception, $outputReader);
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }

            if (is_resource($process)) {
                $this->stop($process);
            }

            if (is_resource($outputReader)) {
                fclose($outputReader);
            }

            if (is_resource($output)) {
                fclose($output);
            }

            if ($timeLimit !== null) {
                set_time_limit($timeLimit);
            }
        }
    }

    /**
     * The child side, called from adminer-process.php for the one request the
     * parent forwarded: rebuild the parent's request in this fresh process,
     * boot the application, and let Adminer run exactly as it does inline.
     *
     * @param  array<array-key, mixed>  $context
     */
    public static function serveChild(array $context): void
    {
        // The built-in server leaves the environment out of $_SERVER and
        // $_ENV, where the CLI and PHP-FPM put it, and env() reads only those
        // two once putenv support is off. What the request set wins.
        foreach (getenv() as $name => $value) {
            $_SERVER[$name] ??= $value;
            $_ENV[$name] ??= $value;
        }

        $server = is_array($context['server'] ?? null) ? $context['server'] : [];

        foreach (self::SERVER_VARIABLES as $name) {
            unset($_SERVER[$name]);

            if (isset($server[$name]) && is_scalar($server[$name])) {
                $_SERVER[$name] = (string) $server[$name];
            }
        }

        // Inherited from the worker's environment; this process is not one.
        unset($_SERVER['LARAVEL_OCTANE'], $_ENV['LARAVEL_OCTANE']);
        putenv('LARAVEL_OCTANE');

        $bootstrap = $context['bootstrap'] ?? null;

        if (! is_string($bootstrap)) {
            throw new RuntimeException('The Adminer process was started without a bootstrap file.');
        }

        $app = require $bootstrap;

        if (! $app instanceof Application) {
            throw new RuntimeException("{$bootstrap} did not return an application.");
        }

        $request = Request::capture();
        $request->cookies->replace(is_array($context['cookies'] ?? null) ? $context['cookies'] : []);

        $trustedProxies = $context['trusted_proxies'] ?? [];
        $trustedHeaders = $context['trusted_headers'] ?? null;

        if (is_array($trustedProxies) && $trustedProxies !== [] && is_int($trustedHeaders) && $trustedHeaders >= 0 && $trustedHeaders <= 63) {
            Request::setTrustedProxies(array_values(array_filter($trustedProxies, is_string(...))), $trustedHeaders);
        }

        $app->instance('request', $request);
        Facade::clearResolvedInstance('request');

        $app->make(Kernel::class)->bootstrap();

        /**
         * StartSession hands the request to a handler that needs it (the
         * cookie driver reads its payload from the request's cookies), and
         * StartSession does not run here.
         */
        $app->make('session')
            ->driver(config('adminer-bridge.session_driver'))
            ->setRequestOnHandler($request);

        /**
         * The CLI SAPI, the built-in server included, forces output_buffering
         * off, where PHP-FPM normally runs with php.ini-production's 4096
         * bytes. Without a buffer Adminer opens its own gzip one, and the
         * first echo sends the headers; with one, it behaves as under PHP-FPM.
         */
        ob_start(null, self::OUTPUT_BUFFER_BYTES);

        $app->make(AdminerBridge::class)->serve();
    }

    /**
     * @return array<string, mixed>
     */
    private function context(Request $request, string $token): array
    {
        $server = [];

        foreach (self::SERVER_VARIABLES as $name) {
            $value = $request->server->get($name);

            if (is_scalar($value)) {
                $server[$name] = (string) $value;
            }
        }

        $bootstrap = config('adminer-bridge.isolation.bootstrap');

        return [
            'token' => $token,
            'autoload' => dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php',
            'bootstrap' => is_string($bootstrap) && $bootstrap !== '' ? $bootstrap : $this->app->bootstrapPath('app.php'),
            'server' => $server,
            'cookies' => $request->cookies->all(),
            'trusted_proxies' => Request::getTrustedProxies(),
            'trusted_headers' => Request::getTrustedHeaderSet(),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return resource
     */
    private function start(string $outputPath, array $context): mixed
    {
        $command = [
            ...$this->phpCommand(),
            ...$this->iniOverrides(),
            '-S',
            '127.0.0.1:0',
            '-t',
            $this->app->publicPath(),
            __DIR__.'/adminer-process.php',
        ];

        $pipes = [];
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['file', $outputPath, 'a'],
            2 => ['file', $outputPath, 'a'],
        ], $pipes, $this->app->basePath(), $this->environment());

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start PHP for the Adminer process.', 502);
        }

        /**
         * The child reads its stdin only once the request arrives, after this
         * returns, so the context has to fit the pipe's buffer: a blocking
         * write of more would wait forever. It holds a handful of short
         * values and the cookies, so only a pathological Cookie header
         * comes near.
         */
        $context = json_encode($context, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        stream_set_blocking($pipes[0], false);
        $written = fwrite($pipes[0], $context);
        fclose($pipes[0]);

        if ($written !== strlen($context)) {
            proc_terminate($process, 9);
            proc_close($process);

            throw new RuntimeException('The request context did not fit the Adminer process\'s stdin.', 502);
        }

        return $process;
    }

    /**
     * The built-in server announces the port it bound once it listens, so
     * binding port 0 and reading that line has no window in which another
     * process could take the port.
     *
     * @param  resource  $process
     * @param  resource  $outputReader
     */
    private function waitForPort(mixed $process, mixed $outputReader, float $deadline): int
    {
        $output = '';

        while (true) {
            // Seeking clears the end-of-file flag, so text the child appended
            // since the last read is picked up.
            fseek($outputReader, strlen($output));
            $output .= (string) stream_get_contents($outputReader);

            if (preg_match('~Development Server \(http://127\.0\.0\.1:(\d+)\) started~', $output, $match) === 1) {
                return (int) $match[1];
            }

            if (! $this->isRunning($process)) {
                throw new RuntimeException('The Adminer process exited before it was listening.', 502);
            }

            $this->remaining($deadline);

            usleep(5_000);
        }
    }

    /**
     * @return resource
     */
    private function connect(int $port, float $deadline): mixed
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errorCode, $errorMessage, $this->remaining($deadline));

        if ($socket === false) {
            throw new RuntimeException("Could not connect to the Adminer process: {$errorMessage}", 502);
        }

        return $socket;
    }

    /**
     * @param  resource  $socket
     */
    private function sendRequest(mixed $socket, Request $request, string $token, float $deadline): void
    {
        $uri = (string) ($request->server->get('REQUEST_URI') ?: $request->getRequestUri());

        if (preg_match('~^/[^\x00-\x20\x7f]*$~', $uri) !== 1) {
            throw new RuntimeException('The request URI cannot be forwarded.', 400);
        }

        [$contentType, $parts] = $this->body($request);

        $length = 0;

        foreach ($parts as $part) {
            $length += is_string($part) ? strlen($part) : (int) $part->getSize();
        }

        $skip = self::REQUEST_HEADERS_NOT_FORWARDED;

        if ($contentType !== null) {
            $skip[] = 'content-type';
        }

        $head = "{$request->getMethod()} {$uri} HTTP/1.1\r\n";

        foreach ($request->headers->all() as $name => $values) {
            if (in_array($name, $skip, true) || strcasecmp($name, self::TOKEN_HEADER) === 0) {
                continue;
            }

            foreach ($values as $value) {
                if ($value !== null && preg_match('~[\r\n\0]~', $value) !== 1) {
                    $head .= "{$name}: {$value}\r\n";
                }
            }
        }

        if ($contentType !== null) {
            $head .= "content-type: {$contentType}\r\n";
        }

        if ($parts !== [] || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $head .= "content-length: {$length}\r\n";
        }

        $head .= self::TOKEN_HEADER.": {$token}\r\nconnection: close\r\n\r\n";

        $this->write($socket, $head, $deadline);

        foreach ($parts as $part) {
            if (is_string($part)) {
                $this->write($socket, $part, $deadline);

                continue;
            }

            $file = fopen($part->getPathname(), 'rb');

            if ($file === false) {
                throw new RuntimeException('Could not read an uploaded file.', 502);
            }

            try {
                while (! feof($file)) {
                    $this->write($socket, (string) fread($file, 65536), $deadline);
                }
            } finally {
                fclose($file);
            }
        }
    }

    /**
     * The body to forward and, when it has to be rebuilt, its new content
     * type.
     *
     * Adminer reads $_POST and $_FILES as PHP parsed them, so the child must
     * get the same input. A url-encoded body is forwarded byte for byte. A
     * multipart body is gone after PHP parsed it, so it is rebuilt - from
     * $_POST where the server populated it, not from the request's input bag,
     * which middleware such as TrimStrings and ConvertEmptyStringsToNull has
     * already changed (a trimmed value would be written back to the database
     * by Adminer's edit form). Servers that leave $_POST empty (Swoole,
     * RoadRunner, tests) fall back to the input bag.
     *
     * @return array{0: ?string, 1: list<string|UploadedFile>}
     */
    private function body(Request $request): array
    {
        $contentType = strtolower((string) $request->headers->get('content-type'));
        $content = $request->getContent();

        if ($content !== '' && ! str_starts_with($contentType, 'multipart/form-data')) {
            return [null, [$content]];
        }

        $fields = $_POST !== [] || $_FILES !== [] ? $_POST : $request->request->all();
        $files = $request->files->all();

        if ($files === [] && ! str_starts_with($contentType, 'multipart/form-data')) {
            return $fields === []
                ? [null, []]
                : ['application/x-www-form-urlencoded', [http_build_query($this->withoutNulls($fields), '', '&')]];
        }

        $boundary = '----AdminerBridge'.bin2hex(random_bytes(16));
        $parts = [];

        foreach ($this->flatten($fields) as $name => $value) {
            $value = is_string($value) ? $value : '';

            $parts[] = "--{$boundary}\r\ncontent-disposition: form-data; name=\"{$this->quote($name)}\"\r\n\r\n{$value}\r\n";
        }

        foreach ($this->flatten($files) as $name => $file) {
            $valid = $file instanceof UploadedFile && $file->isValid();
            $filename = $valid ? $file->getClientOriginalName() : '';
            $type = $valid ? ($file->getClientMimeType() ?: 'application/octet-stream') : 'application/octet-stream';

            $parts[] = "--{$boundary}\r\ncontent-disposition: form-data; name=\"{$this->quote($name)}\"; filename=\"{$this->quote($filename)}\"\r\ncontent-type: {$type}\r\n\r\n";

            if ($valid) {
                $parts[] = $file;
            }

            $parts[] = "\r\n";
        }

        $parts[] = "--{$boundary}--\r\n";

        return ["multipart/form-data; boundary={$boundary}", $parts];
    }

    /**
     * @param  resource  $socket
     */
    private function readResponse(mixed $socket, float $deadline): Response
    {
        $head = '';

        while (! str_contains($head, "\r\n\r\n")) {
            $chunk = $this->read($socket, $deadline);

            if ($chunk === null) {
                throw new RuntimeException('The Adminer process closed the connection without a response.', 502);
            }

            $head .= $chunk;

            if (strlen($head) > self::MAX_HEADER_BYTES) {
                throw new RuntimeException('The Adminer process sent too many headers.', 502);
            }
        }

        [$head, $rest] = explode("\r\n\r\n", $head, 2);
        $lines = explode("\r\n", $head);

        if (preg_match('~^HTTP/1\.[01] (\d{3})~', (string) array_shift($lines), $match) !== 1) {
            throw new RuntimeException('The Adminer process sent a malformed status line.', 502);
        }

        $headers = [];
        $cookies = [];

        foreach ($lines as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $name = trim($name);
            $value = trim($value);

            if (strcasecmp($name, 'Set-Cookie') === 0) {
                $cookies[] = $value;
            } elseif (! in_array(strtolower($name), self::RESPONSE_HEADERS_NOT_FORWARDED, true)) {
                $headers[$name][] = $value;
            }
        }

        $body = $this->spool($socket, $rest, $deadline);
        $headers['Content-Length'] = [(string) ftell($body)];

        return new ProcessResponse($body, (int) $match[1], $headers, $cookies);
    }

    /**
     * @param  resource  $socket
     * @return resource
     */
    private function spool(mixed $socket, string $start, float $deadline): mixed
    {
        $limit = $this->maxResponseBytes();
        $body = fopen('php://temp/maxmemory:'.self::SPOOL_MEMORY_BYTES, 'w+b');

        if ($body === false) {
            throw new RuntimeException('Could not create a buffer for the Adminer response.', 502);
        }

        try {
            $size = 0;
            $chunk = $start;

            do {
                $size += strlen($chunk);

                if ($size > $limit) {
                    throw new RuntimeException("The Adminer response is larger than {$limit} bytes.", 502);
                }

                fwrite($body, $chunk);
            } while (($chunk = $this->read($socket, $deadline)) !== null);
        } catch (Throwable $exception) {
            fclose($body);

            throw $exception;
        }

        return $body;
    }

    /**
     * The next chunk from the child, or null once it closed the connection.
     *
     * @param  resource  $socket
     */
    private function read(mixed $socket, float $deadline): ?string
    {
        $remaining = $this->remaining($deadline);

        stream_set_timeout($socket, (int) $remaining, (int) (fmod($remaining, 1) * 1_000_000));

        $chunk = fread($socket, 65536);

        if (stream_get_meta_data($socket)['timed_out']) {
            throw new RuntimeException('The Adminer process did not respond in time.', 504);
        }

        if ($chunk === false || ($chunk === '' && feof($socket))) {
            return null;
        }

        return $chunk;
    }

    /**
     * @param  resource  $socket
     */
    private function write(mixed $socket, string $data, float $deadline): void
    {
        while ($data !== '') {
            $remaining = $this->remaining($deadline);

            stream_set_timeout($socket, (int) $remaining, (int) (fmod($remaining, 1) * 1_000_000));

            $written = fwrite($socket, $data);

            if (stream_get_meta_data($socket)['timed_out']) {
                throw new RuntimeException('The Adminer process did not read the request in time.', 504);
            }

            if ($written === false || $written === 0) {
                throw new RuntimeException('The Adminer process stopped reading the request.', 502);
            }

            $data = substr($data, $written);
        }
    }

    private function remaining(float $deadline): float
    {
        $remaining = $deadline - microtime(true);

        if ($remaining <= 0) {
            throw new RuntimeException('The Adminer process did not respond in time.', 504);
        }

        return $remaining;
    }

    /**
     * SIGTERM first, so the built-in server can close its socket; SIGKILL
     * if it is still there after the grace period. proc_close() reaps it, so
     * no zombie is left behind in the worker.
     *
     * @param  resource  $process
     */
    private function stop(mixed $process): void
    {
        if ($this->isRunning($process)) {
            proc_terminate($process, 15);

            for ($waited = 0; $waited < self::STOP_GRACE_MICROSECONDS && $this->isRunning($process); $waited += 10_000) {
                usleep(10_000);
            }

            if ($this->isRunning($process)) {
                proc_terminate($process, 9);
            }
        }

        proc_close($process);
    }

    /**
     * @param  resource  $process
     *
     * @phpstan-impure
     */
    private function isRunning(mixed $process): bool
    {
        return proc_get_status($process)['running'];
    }

    /**
     * @param  resource|false|null  $outputReader  false or null when it was never opened
     */
    private function failed(Throwable $exception, mixed $outputReader): Response
    {
        $status = in_array($exception->getCode(), [400, 502, 504], true) ? (int) $exception->getCode() : 502;
        $output = '';

        if (is_resource($outputReader)) {
            rewind($outputReader);
            $output = (string) stream_get_contents($outputReader);
        }

        $this->logger->error('Adminer process failed: '.$exception->getMessage(), [
            'exception' => $exception,
            'output' => substr($output, -4096),
        ]);

        $message = match ($status) {
            400 => 'Bad request.',
            504 => 'Adminer did not respond in time.',
            default => 'Adminer could not handle the request.',
        };

        return new Response($message, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * The CLI reads its own php.ini, whose limits are usually far below the
     * ones the web server was given; carry the running PHP's limits over so
     * an import or upload that works inline works in the process too.
     *
     * @return list<string>
     */
    private function iniOverrides(): array
    {
        $overrides = [];

        foreach (['memory_limit', 'post_max_size', 'upload_max_filesize', 'max_input_vars'] as $name) {
            $value = ini_get($name);

            if (is_string($value) && $value !== '') {
                array_push($overrides, '-d', $name.'='.$value);
            }
        }

        return $overrides;
    }

    /**
     * The worker's environment, without the variable that would make the
     * built-in server fork workers the bridge could not stop.
     *
     * @return array<string, string>
     */
    private function environment(): array
    {
        $environment = getenv();
        unset($environment['PHP_CLI_SERVER_WORKERS']);

        return $environment;
    }

    /**
     * Take the first free slot: one atomic lock per slot in the default cache
     * store, held without waiting. null when every slot is taken.
     *
     * The lock lives in the cache store, not in this process, so it counts
     * every worker that shares the store (file on one server, database or
     * redis across several). The child never takes one: it runs serve(), not
     * handle().
     */
    private function acquireSlot(int $limit): ?Lock
    {
        $store = $this->app->make(CacheFactory::class)->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The default cache store does not support locks, which adminer-bridge.isolation.max_concurrent needs; use one that does, or set it to 0.', 502);
        }

        $seconds = (int) ceil($this->timeout()) + self::SLOT_TTL_MARGIN_SECONDS;

        for ($slot = 1; $slot <= $limit; $slot++) {
            $lock = $store->lock(self::SLOT_LOCK_PREFIX.$slot, $seconds);

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /**
     * A slot that cannot be released now expires with its lock.
     */
    private function releaseSlot(?Lock $slot): void
    {
        if ($slot === null) {
            return;
        }

        try {
            $slot->release();
        } catch (Throwable $exception) {
            $this->logger->error('Could not release an Adminer process slot: '.$exception->getMessage(), [
                'exception' => $exception,
            ]);
        }
    }

    private function busy(int $limit): Response
    {
        $this->logger->warning("Adminer process limit reached: {$limit} already running.");

        return new Response('Adminer is busy, try again shortly.', 503, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Retry-After' => (string) self::BUSY_RETRY_AFTER_SECONDS,
        ]);
    }

    /**
     * How many processes may run at once, or null for no limit (0 or null).
     */
    private function maxConcurrent(): ?int
    {
        $limit = config('adminer-bridge.isolation.max_concurrent', self::DEFAULT_MAX_CONCURRENT);

        if ($limit === null || (is_numeric($limit) && (int) $limit <= 0)) {
            return null;
        }

        return is_numeric($limit) ? (int) $limit : self::DEFAULT_MAX_CONCURRENT;
    }

    /**
     * Lift PHP's own time limit to cover the wait on the child, and return
     * the limit to put back afterwards (null when it was not changed).
     *
     * Octane sets max_execution_time for every request, and FrankenPHP
     * counts it in wall-clock time, while this request mostly waits on the
     * child. When that limit ran out first, the fatal error skipped every
     * finally block: the child was left running, and the request never got
     * its 504. isolation.timeout bounds the wait instead, and the old limit
     * is put back, since a worker keeps it for its next request.
     */
    private function liftTimeLimit(): ?int
    {
        $limit = (int) ini_get('max_execution_time');
        $needed = (int) ceil($this->timeout()) + self::TIME_LIMIT_MARGIN_SECONDS;

        if ($limit <= 0 || $limit >= $needed) {
            return null;
        }

        set_time_limit($needed);

        return $limit;
    }

    /**
     * @return list<string>
     */
    private function phpCommand(): array
    {
        return self::phpCommandFor(config('adminer-bridge.isolation.php'), PHP_SAPI, PHP_BINARY, PHP_BINDIR);
    }

    /**
     * The command that starts PHP for the child: the configured one, or one
     * detected from the running PHP's SAPI, binary, and binary directory.
     *
     * Only a PHP of the worker's own build is picked, never a `php` looked
     * up in PATH, which may be another version with other extensions.
     *
     * @internal Takes the runtime as arguments so the choice can be tested
     *           for runtimes other than the one running the tests.
     *
     * @param  mixed  $configured  adminer-bridge.isolation.php
     * @param  string  $self  the running executable, as the kernel names it
     * @return list<string>
     */
    public static function phpCommandFor(mixed $configured, string $sapi, string $binary, string $binaryDirectory, string $self = '/proc/self/exe'): array
    {
        if (is_string($configured) && $configured !== '') {
            return [$configured];
        }

        if (is_array($configured) && $configured !== []) {
            return array_values(array_map(strval(...), array_filter($configured, is_string(...))));
        }

        // PHP_BINARY is empty under FrankenPHP and the PHP-FPM binary under
        // PHP-FPM, so it only names a CLI when this is the CLI.
        if ($sapi === 'cli' && is_executable($binary)) {
            return [$binary];
        }

        // The official FrankenPHP images ship a real `php` of the same build
        // next to it; there, the FrankenPHP binary's own `php-cli` command
        // cannot start the built-in web server.
        $php = $binaryDirectory.DIRECTORY_SEPARATOR.'php';

        if (is_executable($php)) {
            return [$php];
        }

        // A static FrankenPHP binary has no `php` beside it (its PHP_BINDIR
        // is /bin), but its embedded CLI can start the built-in web server:
        // the child is then the worker's own binary, with the same PHP
        // version and extensions.
        if ($sapi === 'frankenphp' && is_executable($self)) {
            return [$self, 'php-cli'];
        }

        throw new RuntimeException($sapi === 'frankenphp'
            ? "Could not find a PHP CLI for the Adminer process: {$php} is not executable, and neither is {$self} to run FrankenPHP's php-cli; set adminer-bridge.isolation.php."
            : "Could not find a PHP CLI for the Adminer process: {$php} is not executable; set adminer-bridge.isolation.php.", 502);
    }

    private function timeout(): float
    {
        $timeout = config('adminer-bridge.isolation.timeout', 300);

        return is_numeric($timeout) && $timeout > 0 ? (float) $timeout : 300.0;
    }

    private function maxResponseBytes(): int
    {
        $limit = config('adminer-bridge.isolation.max_response_bytes', self::DEFAULT_MAX_RESPONSE_BYTES);

        return is_numeric($limit) && $limit > 0 ? (int) $limit : self::DEFAULT_MAX_RESPONSE_BYTES;
    }

    /**
     * Flatten nested form values to the field names a browser would send
     * (`fields[a][0]`), so PHP in the child parses them back to the same
     * structure.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, string|UploadedFile|null>
     */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : "{$prefix}[{$key}]";

            if (is_array($value)) {
                $flat += $this->flatten($value, $name);
            } elseif ($value instanceof UploadedFile || $value === null) {
                $flat[$name] = $value;
            } elseif (is_scalar($value)) {
                $flat[$name] = (string) $value;
            }
        }

        return $flat;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function withoutNulls(array $values): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_array($value) => $this->withoutNulls($value),
            $value === null => '',
            default => $value,
        }, $values);
    }

    /**
     * Escape a field or file name the way browsers do in a multipart header.
     */
    private function quote(string $value): string
    {
        return str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $value);
    }
}
