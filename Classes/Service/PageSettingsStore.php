<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Service;

use Doctrine\DBAL\Connection;
use Kiltau\ContentAudit\Domain\PageSettings;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\Flow\Annotations as Flow;

/**
 * Owner and review interval of the pages, the same for all languages
 */
#[Flow\Scope('singleton')]
class PageSettingsStore
{
    private const string TABLE = 'kiltau_contentaudit_page';

    public function __construct(
        private readonly Connection $dbal,
    ) {
    }

    /**
     * @return array<string,PageSettings> by node aggregate id
     */
    public function findAll(ContentRepositoryId $contentRepositoryId): array
    {
        $rows = $this->dbal->iterateAssociative(
            'SELECT node_aggregate_id, owner_user_id, interval_months FROM ' . self::TABLE . '
                WHERE content_repository_id = :cr',
            ['cr' => $contentRepositoryId->value]
        );
        $settings = [];
        foreach ($rows as $row) {
            $settings[$row['node_aggregate_id']] = new PageSettings(
                $row['owner_user_id'],
                $row['interval_months'] === null ? null : (int)$row['interval_months'],
            );
        }
        return $settings;
    }

    public function save(ContentRepositoryId $contentRepositoryId, string $nodeAggregateId, PageSettings $settings): void
    {
        $key = [
            'content_repository_id' => $contentRepositoryId->value,
            'node_aggregate_id' => $nodeAggregateId,
        ];
        $this->dbal->transactional(function () use ($key, $settings): void {
            $this->dbal->delete(self::TABLE, $key);
            if ($settings->ownerUserId !== null || $settings->intervalMonths !== null) {
                $this->dbal->insert(self::TABLE, [
                    ...$key,
                    'owner_user_id' => $settings->ownerUserId,
                    'interval_months' => $settings->intervalMonths,
                ]);
            }
        });
    }
}
