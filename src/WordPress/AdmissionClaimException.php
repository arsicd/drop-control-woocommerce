<?php

declare(strict_types=1);

namespace DropControl\Woo\WordPress;

final class AdmissionClaimException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly string $tokenId,
    ) {
        parent::__construct($reason);
    }
}
