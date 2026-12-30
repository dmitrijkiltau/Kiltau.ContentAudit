<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Controller;

use Kiltau\ContentAudit\Domain\AuditRules;
use Kiltau\ContentAudit\Domain\Decision;
use Kiltau\ContentAudit\Domain\Finding;
use Kiltau\ContentAudit\Domain\PageReport;
use Kiltau\ContentAudit\Domain\PageSettings;
use Kiltau\ContentAudit\Service\AuditScanner;
use Kiltau\ContentAudit\Service\Decisions;
use Kiltau\ContentAudit\Service\Labels;
use Kiltau\ContentAudit\Service\PageSettingsStore;
use Kiltau\ContentAudit\Service\Presenter;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Fusion\View\FusionView;
use Neos\Neos\Controller\Module\AbstractModuleController;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\FrontendRouting\SiteDetection\SiteDetectionResult;

/**
 * Shows which pages need attention. It writes reviews, ignored findings, owners and intervals, never content.
 */
#[Flow\Scope('singleton')]
class ContentAuditController extends AbstractModuleController
{
    /** the value of the finding filter that lists every page */
    private const string ALL_PAGES = 'all';

    private const int MAXIMUM_INTERVAL_MONTHS = 1200;

    protected $defaultViewObjectName = FusionView::class;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected AuditScanner $scanner;

    #[Flow\Inject]
    protected Presenter $presenter;

    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\Inject]
    protected Decisions $decisions;

    #[Flow\Inject]
    protected PageSettingsStore $pageSettings;

    #[Flow\Inject]
    protected UserService $userService;

    public function indexAction(?string $finding = null, ?string $dimension = null, ?string $owner = null): void
    {
        $contentRepository = $this->contentRepository();
        $dimensions = $this->scanner->dimensions($contentRepository);
        $finding = $finding === self::ALL_PAGES ? self::ALL_PAGES : Finding::tryFrom($finding ?? '')?->value;
        $dimension = isset($dimensions[$dimension ?? '']) ? $dimension : null;

        $now = new \DateTimeImmutable();
        $pages = [];
        foreach ($dimension === null ? $dimensions : [$dimensions[$dimension]] as $dimensionSpacePoint) {
            array_push($pages, ...$this->scanner->scanSites($contentRepository, $dimensionSpacePoint, $now));
        }

        $owners = $this->owners($pages);
        $owner = isset($owners[$owner ?? '']) ? $owner : null;
        if ($owner !== null) {
            $pages = array_values(array_filter($pages, static fn (PageReport $page) => $page->settings()->ownerUserId === $owner));
        }
        $open = array_values(array_filter($pages, static fn (PageReport $page) => $page->counts() !== []));
        $listed = match ($finding) {
            null => $open,
            self::ALL_PAGES => $pages,
            default => array_values(array_filter($open, static fn (PageReport $page) => isset($page->counts()[$finding]))),
        };

        $findings = [];
        foreach (Finding::cases() as $case) {
            $findings[] = [
                'finding' => $case->value,
                'count' => count(array_filter($open, static fn (PageReport $page) => isset($page->counts()[$case->value]))),
            ];
        }

        $this->view->assignMultiple([
            'pages' => $this->presenter->tree($contentRepository, $listed, count($dimensions) > 1),
            'finding' => $finding,
            'findings' => $findings,
            'openCount' => count($open),
            'pageCount' => count($pages),
            'dimension' => $dimension,
            'languages' => array_map(
                fn (DimensionSpacePoint $point) => $this->labels->language($contentRepository, $point),
                $dimensions
            ),
            'owner' => $owner,
            'owners' => $owners,
        ]);
    }

    /**
     * One page, loaded by htmx when its row is opened
     */
    public function detailsAction(string $document, string $dimension): void
    {
        $contentRepository = $this->contentRepository();
        $page = $this->scanPage($contentRepository, $document, $dimension);
        $this->view->assignMultiple([
            'details' => $this->presenter->details($contentRepository, $page),
        ]);
    }

    /**
     * Loaded by htmx in place of the details, as is the result of ignoring
     */
    public function reviewAction(string $document, string $dimension): void
    {
        $this->assertPost();
        $contentRepository = $this->contentRepository();
        $page = $this->scanPage($contentRepository, $document, $dimension);
        $userId = $this->userService->getCurrentUser()?->getId()->value;

        if ($userId === null || !$page->isEditable) {
            $this->showResult($contentRepository, $page, 'denied');
            return;
        }
        $this->decisions->record(
            $contentRepository->id,
            $page->document->aggregateId->value,
            $dimension,
            Finding::ReviewDue->value,
            new Decision(AuditRules::causeHash(null), $userId, new \DateTimeImmutable()),
        );
        $this->response->setHttpHeader('HX-Trigger', 'contentAudited');
        $this->showResult($contentRepository, $this->scanPage($contentRepository, $document, $dimension), 'reviewed');
    }

    /**
     * @param string $cause identifies what the user was shown
     */
    public function ignoreAction(string $document, string $dimension, string $node, string $key, string $cause = ''): void
    {
        $this->assertPost();
        $contentRepository = $this->contentRepository();
        $page = $this->scanPage($contentRepository, $document, $dimension);
        $userId = $this->userService->getCurrentUser()?->getId()->value;

        $issue = null;
        foreach ($page->issues as $candidate) {
            if ($candidate->node->aggregateId->value === $node && $candidate->key === $key) {
                $issue = $candidate;
            }
        }
        $result = match (true) {
            $issue === null || !hash_equals($issue->causeHash, $cause) => 'changed',
            $userId === null || !$issue->isEditable => 'denied',
            default => 'ignored',
        };
        if ($result === 'ignored') {
            $this->decisions->record(
                $contentRepository->id,
                $node,
                $dimension,
                $key,
                new Decision($issue->causeHash, $userId, new \DateTimeImmutable()),
            );
            $page = $this->scanPage($contentRepository, $document, $dimension);
            $this->response->setHttpHeader('HX-Trigger', 'contentAudited');
        }
        $this->showResult($contentRepository, $page, $result);
    }

    /**
     * Owner and interval reach the pages below as well, so htmx loads the whole module again
     *
     * @param string $owner user id, empty to inherit
     * @param string $interval months, empty to inherit
     */
    public function settingsAction(string $document, string $dimension, string $owner = '', string $interval = ''): string
    {
        $this->assertPost();
        $contentRepository = $this->contentRepository();
        $page = $this->scanPage($contentRepository, $document, $dimension);
        if (!$page->isEditable) {
            $this->throwStatus(403);
        }
        if ($owner !== '' && !isset($this->presenter->users()[$owner])) {
            $this->throwStatus(400);
        }
        if ($interval !== '' && (!ctype_digit($interval) || (int)$interval > self::MAXIMUM_INTERVAL_MONTHS)) {
            $this->throwStatus(400);
        }
        $this->pageSettings->save(
            $contentRepository->id,
            $page->document->aggregateId->value,
            new PageSettings($owner === '' ? null : $owner, $interval === '' ? null : (int)$interval),
        );
        $this->response->setHttpHeader('HX-Refresh', 'true');
        return '';
    }

    private function showResult(ContentRepository $contentRepository, PageReport $page, string $result): void
    {
        $this->view->assignMultiple([
            'result' => $result,
            'details' => $this->presenter->details($contentRepository, $page),
            'page' => $this->presenter->page($contentRepository, $page),
        ]);
    }

    /**
     * The choices of the owner filter: the user first, then everyone who owns one of the pages
     *
     * @param list<PageReport> $pages
     * @return array<string,string> labels by user id
     */
    private function owners(array $pages): array
    {
        $owners = [];
        $currentUserId = $this->userService->getCurrentUser()?->getId()->value;
        if ($currentUserId !== null) {
            $owners[$currentUserId] = $this->labels->translate('filter.owner.mine');
        }
        foreach ($pages as $page) {
            $ownerUserId = $page->settings()->ownerUserId;
            if ($ownerUserId !== null && !isset($owners[$ownerUserId])) {
                $owners[$ownerUserId] = $this->presenter->userName($ownerUserId);
            }
        }
        return $owners;
    }

    private function assertPost(): void
    {
        // Flow protects only unsafe methods against CSRF
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            $this->throwStatus(405);
        }
    }

    private function scanPage(ContentRepository $contentRepository, string $document, string $dimension): PageReport
    {
        $dimensionSpacePoint = $this->scanner->dimensions($contentRepository)[$dimension] ?? null;
        $documentId = NodeAggregateId::tryFromString($document);
        $page = $dimensionSpacePoint === null || $documentId === null
            ? null
            : $this->scanner->scanPage($contentRepository, $dimensionSpacePoint, $documentId, new \DateTimeImmutable());
        if ($page === null) {
            $this->throwStatus(404);
        }
        return $page;
    }

    private function contentRepository(): ContentRepository
    {
        return $this->contentRepositoryRegistry->get(
            SiteDetectionResult::fromRequest($this->request->getHttpRequest())->contentRepositoryId
        );
    }
}
