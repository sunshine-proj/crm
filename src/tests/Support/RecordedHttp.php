<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The test HTTP client: tests queue recorded responses and read the requests that were sent. No test reaches the
 * network; a request without a queued response fails loudly.
 */
final class RecordedHttp
{
    /** @var list<MockResponse|\Closure> */
    public static array $queue = [];
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    public static array $sent = [];

    public static function reset(): void
    {
        self::$queue = [];
        self::$sent = [];
    }

    public static function respond(int $status, array|string $body = '', array $headers = []): void
    {
        self::$queue[] = new MockResponse(is_array($body) ? json_encode($body, \JSON_THROW_ON_ERROR) : $body, ['http_code' => $status, 'response_headers' => $headers + ['content-type' => 'application/json']]);
    }

    /** @param array<string, mixed> $options */
    public function __invoke(string $method, string $url, array $options = []): ResponseInterface
    {
        self::$sent[] = ['method' => $method, 'url' => $url, 'options' => $options];
        $next = array_shift(self::$queue) ?? throw new \LogicException(sprintf('No recorded response queued for %s %s.', $method, $url));

        return $next instanceof \Closure ? $next($method, $url, $options) : $next;
    }
}
