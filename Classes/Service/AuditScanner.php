<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Service;

use Kiltau\ContentAudit\Domain\AuditRules;
use Kiltau\ContentAudit\Domain\Decision;
use Kiltau\ContentAudit\Domain\Finding;
use Kiltau\ContentAudit\Domain\Issue;
use Kiltau\ContentAudit\Domain\PageReport;
use Kiltau\ContentAudit\Domain\PageSettings;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSubtreeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\Subtree;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Security\Context;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Media\Domain\Model\AssetVariantInterface;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;

/**
 * Checks the pages of the live site, as far as the current user may read it
 */
#[Flow\Scope('singleton')]
class AuditScanner
{
    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    #[Flow\Inject]
    protected Context $securityContext;

    #[Flow\Inject]
    protected SiteRepository $siteRepository;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    #[Flow\Inject]
    protected Decisions $decisions;

    #[Flow\Inject]
    protected PageSettingsStore $pageSettings;

    #[Flow\InjectConfiguration(path: 'defaultReviewIntervalMonths')]
    protected int $defaultReviewIntervalMonths;

    /**
     * @var array<string,string|null> alternative text property by image property
     */
    #[Flow\InjectConfiguration(path: 'alternativeTexts')]
    protected array $alternativeTexts;

    /**
     * The languages, or whatever else the content dimensions are
     *
     * @return array<string,DimensionSpacePoint> by hash
     */
    public function dimensions(ContentRepository $contentRepository): array
    {
        $dimensions = [];
        foreach ($contentRepository->getVariationGraph()->getDimensionSpacePoints() as $dimensionSpacePoint) {
            $dimensions[$dimensionSpacePoint->hash] = $dimensionSpacePoint;
        }
        return $dimensions;
    }

    /**
     * All audited pages of the online sites, also those without findings, in the order of the node tree
     *
     * @return list<PageReport>
     */
    public function scanSites(ContentRepository $contentRepository, DimensionSpacePoint $dimension, \DateTimeImmutable $now): array
    {
        $subgraph = $this->subgraph($contentRepository, $dimension);
        $sitesRoot = $subgraph->findRootNodeByType(NodeTypeNameFactory::forSites());
        if ($sitesRoot === null) {
            return [];
        }
        $pages = [];
        foreach ($subgraph->findChildNodes($sitesRoot->aggregateId, FindChildNodesFilter::create()) as $siteNode) {
            if ($siteNode->name === null || !$this->siteRepository->findOneByNodeName($siteNode->name->value)?->isOnline()) {
                continue;
            }
            $subtree = $subgraph->findSubtree($siteNode->aggregateId, FindSubtreeFilter::create());
            if ($subtree !== null) {
                $this->collectPages($contentRepository, $subtree, [], true, $pages);
            }
        }
        return $this->check($contentRepository, $dimension, $pages, $now);
    }

    /**
     * One page, without the pages below it
     *
     * @return PageReport|null NULL if it is not audited or cannot be shown
     */
    public function scanPage(ContentRepository $contentRepository, DimensionSpacePoint $dimension, NodeAggregateId $documentId, \DateTimeImmutable $now): ?PageReport
    {
        $subgraph = $this->subgraph($contentRepository, $dimension);
        $subtree = $subgraph->findSubtree($documentId, FindSubtreeFilter::create());
        if ($subtree === null || !$this->isDocument($contentRepository, $subtree->node)) {
            return null;
        }
        $ancestors = [];
        $current = $subgraph->findParentNode($documentId);
        while ($current !== null && !$current->classification->isRoot() && $this->isDocument($contentRepository, $current)) {
            array_unshift($ancestors, $current);
            $current = $subgraph->findParentNode($current->aggregateId);
        }
        $pages = [];
        $this->collectPages($contentRepository, $subtree, $ancestors, false, $pages);
        return $this->check($contentRepository, $dimension, $pages, $now)[0] ?? null;
    }

    private function subgraph(ContentRepository $contentRepository, DimensionSpacePoint $dimension): ContentSubgraphInterface
    {
        // hidden, deleted and protected nodes are left out, together with everything below them
        $constraints = $this->authorizationService
            ->getVisibilityConstraints($contentRepository->id, $this->securityContext->getRoles())
            ->merge(NeosVisibilityConstraints::excludeDisabled());
        // denies access if the user may not read the live workspace
        return $contentRepository->getContentGraph(WorkspaceName::forLive())->getSubgraph($dimension, $constraints);
    }

    /**
     * @param list<Node> $ancestors
     * @param list<array{ancestors: list<Node>, nodes: list<Node>}> $pages the document is the first node of each page
     */
    private function collectPages(ContentRepository $contentRepository, Subtree $subtree, array $ancestors, bool $includeSubpages, array &$pages): void
    {
        $document = $subtree->node;
        $nodes = [];
        $documents = [];
        $queue = [$subtree];
        while ($queue !== []) {
            $current = array_shift($queue);
            $nodes[] = $current->node;
            $children = [];
            foreach ($current->children as $child) {
                if ($this->isDocument($contentRepository, $child->node)) {
                    $documents[] = $child;
                } elseif ($this->isAudited($contentRepository, $child->node)) {
                    $children[] = $child;
                }
            }
            // depth first keeps the elements in the order of the page
            array_unshift($queue, ...$children);
        }
        // the pages below an excluded page are audited all the same
        if ($this->isAudited($contentRepository, $document)) {
            $pages[] = ['ancestors' => $ancestors, 'nodes' => $nodes];
        }
        if (!$includeSubpages) {
            return;
        }
        foreach ($documents as $child) {
            $this->collectPages($contentRepository, $child, [...$ancestors, $document], true, $pages);
        }
    }

    /**
     * @param list<array{ancestors: list<Node>, nodes: list<Node>}> $pages
     * @return list<PageReport> without pages that don't exist in this language
     */
    private function check(ContentRepository $contentRepository, DimensionSpacePoint $dimension, array $pages, \DateTimeImmutable $now): array
    {
        $decisions = $this->decisions->findByDimension($contentRepository->id, $dimension->hash);
        $settings = $this->pageSettings->findAll($contentRepository->id);
        $roles = $this->securityContext->getRoles();

        $reports = [];
        foreach ($pages as ['ancestors' => $ancestors, 'nodes' => $nodes]) {
            $document = $nodes[0];
            // a page that only shines through from another language is audited there
            if ($document->originDimensionSpacePoint->hash !== $dimension->hash) {
                continue;
            }
            $id = $document->aggregateId->value;
            $lastChange = AuditRules::lastChange(array_map(
                static fn (Node $node) => $node->timestamps->originalLastModified ?? $node->timestamps->originalCreated,
                $nodes
            ));
            $review = $decisions[$id][Finding::ReviewDue->value] ?? null;
            $inherited = AuditRules::inherit(
                array_map(static fn (Node $ancestor) => $settings[$ancestor->aggregateId->value] ?? null, $ancestors),
                $this->defaultReviewIntervalMonths,
            );
            $own = $settings[$id] ?? new PageSettings();

            $issues = [];
            foreach ($nodes as $node) {
                if ($node->originDimensionSpacePoint->hash !== $dimension->hash) {
                    continue;
                }
                array_push($issues, ...$this->issues(
                    $contentRepository,
                    $node,
                    $node->aggregateId->equals($document->aggregateId),
                    $decisions[$node->aggregateId->value] ?? [],
                    $this->authorizationService->getNodePermissions($node, $roles)->edit,
                ));
            }

            $reports[] = new PageReport(
                $document,
                $ancestors,
                $dimension,
                $lastChange,
                $review,
                $own,
                $inherited,
                AuditRules::isReviewDue($lastChange, $review?->decidedAt, $own->over($inherited)->intervalMonths, $now),
                $issues,
                $this->authorizationService->getNodePermissions($document, $roles)->edit,
            );
        }
        return $reports;
    }

    /**
     * @param array<string,Decision> $decisions of this node
     * @return list<Issue> without the ignored ones
     */
    private function issues(ContentRepository $contentRepository, Node $node, bool $isPage, array $decisions, bool $isEditable): array
    {
        $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName);
        if ($nodeType === null) {
            return [];
        }
        $issues = [];
        if ($isPage && $nodeType->hasProperty('metaDescription') && AuditRules::isMissingMetaDescription(
            self::text($node, 'metaDescription'),
            $node->getProperty('metaRobotsNoindex') === true,
        )) {
            $issues[] = new Issue(
                Finding::MissingMetaDescription,
                $node,
                Finding::MissingMetaDescription->value,
                null,
                AuditRules::causeHash(null),
                $isEditable,
            );
        }
        foreach ($this->alternativeTexts as $imageProperty => $textProperty) {
            if (!is_string($textProperty) || !$nodeType->hasProperty($imageProperty) || !$nodeType->hasProperty($textProperty)) {
                continue;
            }
            $image = $node->getProperty($imageProperty);
            if (!AuditRules::isMissingAlternativeText($image instanceof AssetInterface, self::text($node, $textProperty))) {
                continue;
            }
            // cropping creates a new variant of the same image
            $asset = $image instanceof AssetVariantInterface ? $image->getOriginalAsset() : $image;
            $issues[] = new Issue(
                Finding::MissingAlternativeText,
                $node,
                Finding::MissingAlternativeText->value . ':' . $imageProperty,
                $imageProperty,
                AuditRules::causeHash((string)$this->persistenceManager->getIdentifierByObject($asset)),
                $isEditable,
            );
        }
        return array_values(array_filter(
            $issues,
            static fn (Issue $issue) => !AuditRules::isIgnored(($decisions[$issue->key] ?? null)?->causeHash, $issue->causeHash),
        ));
    }

    private static function text(Node $node, string $propertyName): string
    {
        $value = $node->getProperty($propertyName);
        return is_string($value) ? $value : '';
    }

    private function isAudited(ContentRepository $contentRepository, Node $node): bool
    {
        $options = $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)?->getOptions();
        return ($options['contentAudit']['enabled'] ?? true) !== false;
    }

    private function isDocument(ContentRepository $contentRepository, Node $node): bool
    {
        return $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName)
            ?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT) ?? false;
    }
}
