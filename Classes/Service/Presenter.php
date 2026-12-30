<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Service;

use Kiltau\ContentAudit\Domain\Finding;
use Kiltau\ContentAudit\Domain\Issue;
use Kiltau\ContentAudit\Domain\PageReport;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\Model\UserId;
use Neos\Neos\Domain\Service\UserService;

/**
 * Turns reports into what the Fusion components show
 */
#[Flow\Scope('singleton')]
class Presenter
{
    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\Inject]
    protected UserService $userService;

    /**
     * The list as a tree: the given pages, and the pages above them for context
     *
     * @param list<PageReport> $pages in the order of the node tree
     * @return list<array<string,mixed>>
     */
    public function tree(ContentRepository $contentRepository, array $pages, bool $showLanguage): array
    {
        // a page listed for itself is not repeated as the context of the pages below it
        $listed = [];
        foreach ($pages as $page) {
            $listed[$page->dimension->hash . $page->document->aggregateId->value] = true;
        }
        $rows = [];
        foreach ($pages as $page) {
            foreach ($page->ancestors as $depth => $ancestor) {
                $key = $page->dimension->hash . $ancestor->aggregateId->value;
                if (!isset($listed[$key])) {
                    $listed[$key] = true;
                    $rows[] = [
                        'isContext' => true,
                        'depth' => $depth,
                        'label' => $this->labels->node($ancestor),
                        'icon' => $this->icon($contentRepository, $ancestor),
                    ];
                }
            }
            $rows[] = [
                ...$this->page($contentRepository, $page),
                'language' => $showLanguage ? $this->labels->language($contentRepository, $page->dimension) : null,
            ];
        }
        return $rows;
    }

    /**
     * A row of the list
     *
     * @return array<string,mixed>
     */
    public function page(ContentRepository $contentRepository, PageReport $page): array
    {
        $documentId = $page->document->aggregateId->value;
        $counts = [];
        $findings = $page->counts();
        foreach (Finding::cases() as $finding) {
            if (isset($findings[$finding->value])) {
                $counts[] = ['finding' => $finding->value, 'count' => $findings[$finding->value]];
            }
        }
        return [
            'isContext' => false,
            'id' => substr(md5($documentId . $page->dimension->hash), 0, 12),
            'depth' => count($page->ancestors),
            'label' => $this->labels->node($page->document),
            'icon' => $this->icon($contentRepository, $page->document),
            'language' => null,
            'counts' => $counts,
            'nodeAddress' => $this->nodeAddress($contentRepository, $page),
            'detailsArguments' => ['document' => $documentId, 'dimension' => $page->dimension->hash],
        ];
    }

    /**
     * An opened page
     *
     * @return array<string,mixed>
     */
    public function details(ContentRepository $contentRepository, PageReport $page): array
    {
        $arguments = ['document' => $page->document->aggregateId->value, 'dimension' => $page->dimension->hash];
        $settings = $page->settings();
        return [
            'lastChange' => self::date($page->lastChange),
            'lastReview' => self::date($page->review?->decidedAt),
            'reviewer' => $page->review === null ? null : $this->userName($page->review->userId),
            'isReviewDue' => $page->isReviewDue,
            'owner' => $settings->ownerUserId === null ? null : $this->userName($settings->ownerUserId),
            'isOwnerInherited' => $page->own->ownerUserId === null,
            'interval' => $settings->intervalMonths,
            'isIntervalInherited' => $page->own->intervalMonths === null,
            'issues' => array_map(fn (Issue $issue) => $this->issue($contentRepository, $page, $issue), $page->issues),
            'reviewArguments' => $page->isEditable ? $arguments : null,
            'form' => !$page->isEditable ? null : [
                'arguments' => $arguments,
                'owner' => $page->own->ownerUserId ?? '',
                'interval' => $page->own->intervalMonths,
                'inheritedOwner' => $page->inherited->ownerUserId === null ? null : $this->userName($page->inherited->ownerUserId),
                'inheritedInterval' => $page->inherited->intervalMonths,
                'users' => $this->users(),
            ],
        ];
    }

    /**
     * @return array<string,string> names of the backend users by id
     */
    public function users(): array
    {
        $users = [];
        foreach ($this->userService->getUsers() as $user) {
            $users[$user->getId()->value] = $user->getLabel();
        }
        asort($users, SORT_NATURAL | SORT_FLAG_CASE);
        return $users;
    }

    public function userName(string $userId): string
    {
        return $this->userService->findUserById(UserId::fromString($userId))?->getLabel()
            ?? $this->labels->translate('user.unknown');
    }

    /**
     * @return array<string,mixed>
     */
    private function issue(ContentRepository $contentRepository, PageReport $page, Issue $issue): array
    {
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($issue->node->nodeTypeName);
        $isPage = $issue->node->aggregateId->equals($page->document->aggregateId);
        $label = $this->labels->node($issue->node);
        $typeLabel = $this->labels->nodeType($nodeType);
        return [
            'finding' => $issue->finding->value,
            'icon' => $this->icon($contentRepository, $issue->node),
            'label' => $label,
            // the icon stands for the page itself
            'typeLabel' => $isPage || $typeLabel === $label ? '' : $typeLabel,
            'property' => $issue->property === null ? '' : $this->labels->property($nodeType, $issue->property),
            // a finding of the page itself is covered by the button in its row
            'editorArguments' => $isPage ? null : [
                'node' => $this->nodeAddress($contentRepository, $page),
                'block' => $issue->node->aggregateId->value,
            ],
            'ignoreArguments' => !$issue->isEditable ? null : [
                'document' => $page->document->aggregateId->value,
                'dimension' => $page->dimension->hash,
                'node' => $issue->node->aggregateId->value,
                'key' => $issue->key,
                'cause' => $issue->causeHash,
            ],
        ];
    }

    /**
     * The editor can only be opened on a page
     */
    private function nodeAddress(ContentRepository $contentRepository, PageReport $page): string
    {
        return NodeAddress::create(
            $contentRepository->id,
            WorkspaceName::forLive(),
            $page->dimension,
            $page->document->aggregateId,
        )->toJson();
    }

    private static function date(?\DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
    }

    private function icon(ContentRepository $contentRepository, Node $node): string
    {
        return $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)?->getConfiguration('ui.icon') ?? 'square';
    }
}
