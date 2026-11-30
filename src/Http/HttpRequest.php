<?php

declare(strict_types=1);

namespace DropControl\Woo\Http;

final class HttpRequest
{
    /**
     * @param list<string> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers = [],
        public readonly ?string $body = null,
        public readonly int $timeoutSeconds = 10,
    ) {
    }

    /**
     * @param list<string> $headers
     */
    public static function get(string $url, array $headers = [], int $timeoutSeconds = 10): self
    {
        return new self('GET', $url, $headers, null, $timeoutSeconds);
    }

    /**
     * @param list<string> $headers
     */
    public static function postJson(string $url, array $headers = [], ?string $json = null, int $timeoutSeconds = 10): self
    {
        $headers[] = 'Content-Type: application/json';

        return new self('POST', $url, $headers, $json, $timeoutSeconds);
    }
}
