<?php

declare(strict_types=1);

namespace AdminerBridge\AdminerBridge\Http;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The response an Adminer child process produced, passed back through Laravel.
 *
 * The body was spooled to a temporary stream while the child ran, so it is
 * streamed out from there rather than held in a string.
 *
 * The cookies stay out of the header bag on purpose. Adminer's own cookies
 * (its session id, the permanent-login key, its settings) are read raw from
 * $_COOKIE on the next request, exactly as the browser sends them, and the
 * cookie-session cookies were already encrypted in the child. Anything in the
 * header bag passes EncryptCookies on the way out, which would encrypt them
 * again and leave Adminer unable to read its own session - so they are sent
 * verbatim here instead, the way Adminer's header() calls send them when it
 * runs inline.
 */
final class ProcessResponse extends StreamedResponse
{
    private bool $cookiesSent = false;

    /**
     * @param  resource  $body  a readable stream holding the whole body
     * @param  array<string, list<string>>  $headers
     * @param  list<string>  $cookies  raw Set-Cookie values
     */
    public function __construct(mixed $body, int $status, array $headers, private readonly array $cookies)
    {
        parent::__construct(static function () use ($body): void {
            rewind($body);
            fpassthru($body);
            fclose($body);
        }, $status, $headers);
    }

    /**
     * The raw Set-Cookie values the child sent, in order.
     *
     * @return list<string>
     */
    public function rawCookies(): array
    {
        return $this->cookies;
    }

    public function sendHeaders(?int $statusCode = null): static
    {
        $canSend = ! $this->cookiesSent && ! headers_sent();

        parent::sendHeaders($statusCode);

        if ($canSend) {
            foreach ($this->cookies as $cookie) {
                header('Set-Cookie: '.$cookie, false);
            }

            $this->cookiesSent = true;
        }

        return $this;
    }
}
