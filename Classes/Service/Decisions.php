<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Service;

use Doctrine\DBAL\Connection;
use Kiltau\ContentAudit\Domain\Decision;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\Flow\Annotations as Flow;

/**
 * The reviews and ignored findings, one for each node, language and finding
 */
#[Flow\Scope('singleton')]
class Decisions
{
    private const string TABLE = 'kiltau_contentaudit_decision';

    public function __construct(
        private readonly Connection $dbal,
    ) {
    }

    /**
     * @return array<string,array<string,Decision>> by node aggregate id and finding key
     */
    public function findByDimension(ContentRepositoryId $contentRepositoryId, string $dimensionHash): array
    {
        $rows = $this->dbal->iterateAssociative(
            'SELECT node_aggregate_id, finding, cause_hash, user_id, decided_at FROM ' . self::TABLE . '
                WHERE content_repository_id = :cr AND dimension_hash = :dimension',
            ['cr' => $contentRepositoryId->value, 'dimension' => $dimensionHash]
        );
        $decisions = [];
        foreach ($rows as $row) {
            $decisions[$row['node_aggregate_id']][$row['finding']] = new Decision(
                $row['cause_hash'],
                $row['user_id'],
                new \DateTimeImmutable($row['decided_at'], new \DateTimeZone('UTC')),
            );
        }
        return $decisions;
    }

    public function record(
        ContentRepositoryId $contentRepositoryId,
        string $nodeAggregateId,
        string $dimensionHash,
        string $finding,
        Decision $decision,
    ): void {
        $key = [
            'content_repository_id' => $contentRepositoryId->value,
            'node_aggregate_id' => $nodeAggregateId,
            'dimension_hash' => $dimensionHash,
            'finding' => $finding,
        ];
        $this->dbal->transactional(function () use ($key, $decision): void {
            $this->dbal->delete(self::TABLE, $key);
            $this->dbal->insert(self::TABLE, [
                ...$key,
                'cause_hash' => $decision->causeHash,
                'user_id' => $decision->userId,
                'decided_at' => $decision->decidedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ]);
        });
    }
}
