<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Domain;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * Something a node is lacking, that can be ignored
 */
#[Flow\Proxy(false)]
final readonly class Issue
{
    /**
     * @param string $key tells the findings of a node apart, the name under which ignoring it is stored
     * @param string|null $property the image the alternative text is missing for
     */
    public function __construct(
        public Finding $finding,
        public Node $node,
        public string $key,
        public ?string $property,
        public string $causeHash,
        public bool $isEditable,
    ) {
    }
}
