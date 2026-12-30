<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Domain;

use Neos\Flow\Annotations as Flow;

#[Flow\Proxy(false)]
final class AuditRules
{
    /**
     * @param list<\DateTimeImmutable> $changes when each node of a page was last changed
     */
    public static function lastChange(array $changes): ?\DateTimeImmutable
    {
        return $changes === [] ? null : max($changes);
    }

    /**
     * A page is due once both the last change and the last review are older than its interval
     *
     * @param int $intervalMonths 0 means never
     */
    public static function isReviewDue(
        ?\DateTimeImmutable $lastChange,
        ?\DateTimeImmutable $lastReview,
        int $intervalMonths,
        \DateTimeImmutable $now,
    ): bool {
        $dates = array_filter([$lastChange, $lastReview]);
        return $intervalMonths > 0 && $dates !== [] && $now > self::addMonths(max($dates), $intervalMonths);
    }

    /**
     * @param bool $noIndex search engines don't list the page, so nobody sees its description
     */
    public static function isMissingMetaDescription(?string $description, bool $noIndex): bool
    {
        return !$noIndex && trim($description ?? '') === '';
    }

    public static function isMissingAlternativeText(bool $hasImage, ?string $alternativeText): bool
    {
        return $hasImage && trim($alternativeText ?? '') === '';
    }

    /**
     * Identifies what a finding was about when it was ignored, empty if there is nothing to tell apart
     */
    public static function causeHash(?string $cause): string
    {
        return $cause === null ? '' : hash('sha256', $cause);
    }

    /**
     * Ignoring lasts until the cause changes
     *
     * @param string|null $ignoredCauseHash NULL if the finding was never ignored
     */
    public static function isIgnored(?string $ignoredCauseHash, string $causeHash): bool
    {
        return $ignoredCauseHash === $causeHash;
    }

    /**
     * Owner and interval a page inherits, each from the nearest page that has it
     *
     * @param list<PageSettings|null> $chain the values of the pages from the site downwards
     */
    public static function inherit(array $chain, int $defaultIntervalMonths): PageSettings
    {
        $result = new PageSettings(null, $defaultIntervalMonths);
        foreach ($chain as $settings) {
            $result = $settings?->over($result) ?? $result;
        }
        return $result;
    }

    /**
     * The end of a shorter month instead of an overflow into the next one
     */
    private static function addMonths(\DateTimeImmutable $date, int $months): \DateTimeImmutable
    {
        $month = $date->modify('first day of this month')->modify('+' . $months . ' months');
        return $month->setDate(
            (int)$month->format('Y'),
            (int)$month->format('n'),
            min((int)$date->format('j'), (int)$month->format('t')),
        );
    }
}
