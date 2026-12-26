<?php

namespace App\Domain\Partner;

use App\Models\PartnerMaster;

/**
 * Counts business references to a partner so B17 can block deletion while
 * still allowing disable (design: referenced partners may only be disabled).
 */
interface PartnerReferenceChecker
{
    public function referenceCount(int $tenantId, PartnerMaster $partner): int;
}
