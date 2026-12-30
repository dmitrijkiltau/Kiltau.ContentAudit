<?php

declare(strict_types=1);

namespace Kiltau\ContentAudit\Domain;

enum Finding: string
{
    case ReviewDue = 'reviewDue';
    case MissingMetaDescription = 'missingMetaDescription';
    case MissingAlternativeText = 'missingAlternativeText';
}
