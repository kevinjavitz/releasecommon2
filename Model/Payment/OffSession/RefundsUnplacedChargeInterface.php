<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\Model\Payment\OffSession;

/**
 * Optional for a strategy that takes the money in configureQuote(), before the order (Stripe), like
 * CancelsUnplacedChargeInterface but for a charge: when the order step fails, a consumer that will NOT retry with the
 * same subject reference (and so never reuses the charge, unlike subscriptions) gives the money back at once.
 * Added in 1.2.62 for waiverdamage's deposit charges (review M2); subscriptions keep the reuse path.
 */
interface RefundsUnplacedChargeInterface
{
    /**
     * Refund (or cancel, while uncaptured) what configureQuote() took for $subject and no order recorded.
     *
     * @return bool true when nothing is left taken (also when nothing was); false when it could not be given back
     */
    public function refundUnplaced(ChargeSubjectInterface $subject): bool;
}
