<?php

namespace App\Domain\Partner;

use App\Models\PartnerMaster;

/**
 * Default reference checker used until module-specific tables register a
 * concrete implementation via the container.
 */
final class NullPartnerReferenceChecker implements PartnerReferenceChecker
{
    public function referenceCount(int $tenantId, PartnerMaster $partner): int
    {
        return 0;
    }
}
