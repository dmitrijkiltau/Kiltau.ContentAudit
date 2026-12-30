<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Tests\Unit;

use Kiltau\ContentAudit\Domain\AuditRules;
use Kiltau\ContentAudit\Domain\PageSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AuditRulesTest extends TestCase
{
    public static function reviewCases(): iterable
    {
        yield 'change and review are older' => ['2025-01-01', '2025-06-01', 12, '2026-12-30', true];
        yield 'recent change' => ['2026-06-01', '2025-01-01', 12, '2026-12-30', false];
        yield 'recent review' => ['2025-01-01', '2026-06-01', 12, '2026-12-30', false];
        yield 'never reviewed' => ['2025-01-01', null, 12, '2026-12-30', true];
        yield 'exactly the interval' => ['2025-12-30', null, 12, '2026-12-30', false];
        yield 'one second more' => ['2025-12-30', null, 12, '2026-12-30 00:00:01', true];
        yield 'interval 0 means never' => ['2000-01-01', null, 0, '2026-12-30', false];
        yield 'nothing known' => [null, null, 12, '2026-12-30', false];
        yield 'end of a shorter month' => ['2026-01-31', null, 1, '2026-02-28 00:00:01', true];
        yield 'end of a shorter month, not yet' => ['2026-01-31', null, 1, '2026-02-28', false];
        yield 'over the new year' => ['2026-11-30', null, 3, '2027-02-28', false];
    }

    #[Test]
    #[DataProvider('reviewCases')]
    public function aReviewIsDue(?string $change, ?string $review, int $months, string $now, bool $expected): void
    {
        self::assertSame(
            $expected,
            AuditRules::isReviewDue(self::date($change), self::date($review), $months, self::date($now)),
        );
    }

    #[Test]
    public function theNewestChangeCounts(): void
    {
        self::assertEquals(
            self::date('2026-03-01'),
            AuditRules::lastChange([self::date('2025-01-01'), self::date('2026-03-01'), self::date('2026-02-01')]),
        );
        self::assertNull(AuditRules::lastChange([]));
    }

    #[Test]
    public function anEmptyMetaDescriptionIsMissingUnlessThePageIsNoindex(): void
    {
        self::assertTrue(AuditRules::isMissingMetaDescription(null, false));
        self::assertTrue(AuditRules::isMissingMetaDescription("  \n", false));
        self::assertFalse(AuditRules::isMissingMetaDescription('About us', false));
        self::assertFalse(AuditRules::isMissingMetaDescription(null, true));
    }

    #[Test]
    public function anImageNeedsAnAlternativeText(): void
    {
        self::assertTrue(AuditRules::isMissingAlternativeText(true, null));
        self::assertTrue(AuditRules::isMissingAlternativeText(true, ' '));
        self::assertFalse(AuditRules::isMissingAlternativeText(true, 'A lighthouse'));
        self::assertFalse(AuditRules::isMissingAlternativeText(false, null));
    }

    #[Test]
    public function anIgnoredImageIsReportedAgainOnceReplaced(): void
    {
        $ignored = AuditRules::causeHash('old-image');
        self::assertTrue(AuditRules::isIgnored($ignored, AuditRules::causeHash('old-image')));
        self::assertFalse(AuditRules::isIgnored($ignored, AuditRules::causeHash('new-image')));
        self::assertFalse(AuditRules::isIgnored(null, AuditRules::causeHash(null)));
        self::assertTrue(AuditRules::isIgnored('', AuditRules::causeHash(null)));
    }

    #[Test]
    public function ownerAndIntervalComeFromTheNearestPageThatHasThem(): void
    {
        $settings = AuditRules::inherit(
            [new PageSettings('anna', 6), null, new PageSettings('ben', null)],
            12,
        );
        self::assertSame('ben', $settings->ownerUserId);
        self::assertSame(6, $settings->intervalMonths);
    }

    #[Test]
    public function withoutAnyValuesTheDefaultIntervalApplies(): void
    {
        $settings = AuditRules::inherit([null, new PageSettings()], 12);
        self::assertNull($settings->ownerUserId);
        self::assertSame(12, $settings->intervalMonths);
    }

    #[Test]
    public function anIntervalOfZeroIsInheritedToo(): void
    {
        $settings = AuditRules::inherit([new PageSettings(null, 6), new PageSettings(null, 0)], 12);
        self::assertSame(0, $settings->intervalMonths);
    }

    private static function date(?string $date): ?\DateTimeImmutable
    {
        return $date === null ? null : new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
    }
}
