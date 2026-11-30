<?php

declare(strict_types=1);

namespace DropControl\Woo\Http;

final class HttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly ?string $error = null,
    ) {
    }

    public static function networkError(string $error): self
    {
        return new self(0, '', $error);
    }

    public function isNetworkError(): bool
    {
        return $this->status === 0;
    }

    /**
     * @return array<mixed>|null
     */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }
}
