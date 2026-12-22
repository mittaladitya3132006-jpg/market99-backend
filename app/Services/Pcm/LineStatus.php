<?php

namespace App\Services\Pcm;

final class LineStatus
{
    public const DRAFT           = 'DRAFT';
    public const PENDING         = 'PENDING';
    public const QUERY           = 'QUERY';
    public const APPROVED        = 'APPROVED';
    public const SENT_TO_FUSION  = 'SENT_TO_FUSION';
    public const POSTED          = 'POSTED';
    public const FUSION_REJECTED = 'FUSION_REJECTED';
    public const REJECTED        = 'REJECTED';
    public const REJECT_ACCEPTED = 'REJECT_ACCEPTED';
    public const WITHDRAWN       = 'WITHDRAWN';

    /** Counted in "Expenses Under Approval" (cash spent, not yet posted). */
    public const UNDER_APPROVAL = [self::PENDING, self::QUERY, self::APPROVED, self::SENT_TO_FUSION, self::FUSION_REJECTED];

    /** Consumes daily / monthly limit. */
    public const LIMIT_ACTIVE = [self::PENDING, self::QUERY, self::APPROVED, self::SENT_TO_FUSION, self::POSTED, self::FUSION_REJECTED];

    /** Still open for month-end decision by Finance. */
    public const MONTH_END_OPEN = [self::PENDING, self::QUERY];
}
