<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * A review, or an ignored finding
 */
#[Flow\Proxy(false)]
final readonly class Decision
{
    public function __construct(
        public string $causeHash,
        public string $userId,
        public \DateTimeImmutable $decidedAt,
    ) {
    }
}
