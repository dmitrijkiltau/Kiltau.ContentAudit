<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * Owner and review interval of a page. NULL takes the value of the pages above.
 */
#[Flow\Proxy(false)]
final readonly class PageSettings
{
    public function __construct(
        public ?string $ownerUserId = null,
        public ?int $intervalMonths = null,
    ) {
    }

    /**
     * These values, completed by the inherited ones
     */
    public function over(self $inherited): self
    {
        return new self(
            $this->ownerUserId ?? $inherited->ownerUserId,
            $this->intervalMonths ?? $inherited->intervalMonths,
        );
    }
}
