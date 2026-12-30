<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Domain;

use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;

/**
 * The state of one page in one language
 */
#[Flow\Proxy(false)]
final readonly class PageReport
{
    /**
     * @param list<Node> $ancestors the documents above, the site first
     * @param Decision|null $review the last one
     * @param PageSettings $own what is set on this page
     * @param PageSettings $inherited what it gets from above, the interval is never NULL
     * @param list<Issue> $issues without the ignored ones
     */
    public function __construct(
        public Node $document,
        public array $ancestors,
        public DimensionSpacePoint $dimension,
        public ?\DateTimeImmutable $lastChange,
        public ?Decision $review,
        public PageSettings $own,
        public PageSettings $inherited,
        public bool $isReviewDue,
        public array $issues,
        public bool $isEditable,
    ) {
    }

    public function settings(): PageSettings
    {
        return $this->own->over($this->inherited);
    }

    /**
     * @return array<string,int> number of findings by finding value, only those that occur
     */
    public function counts(): array
    {
        $counts = $this->isReviewDue ? [Finding::ReviewDue->value => 1] : [];
        foreach ($this->issues as $issue) {
            $counts[$issue->finding->value] = ($counts[$issue->finding->value] ?? 0) + 1;
        }
        return $counts;
    }
}
