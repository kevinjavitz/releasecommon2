<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\Model\Payment\OffSession;

/**
 * A strategy that puts something on the card in configureQuote(), before the order exists (Stripe), and can
 * take it off again when no order came of it.
 *
 * Only an authorisation (a subject charged with MitContext::AUTHORIZE_ONLY in its payment data) is cancelled:
 * a captured charge stays for the strategy's own reuse path (Stripe's stripe_pending), so it is never charged
 * twice. The consumer calls this when anything after configureQuote() fails; it never throws.
 */
interface CancelsUnplacedChargeInterface
{
    public function cancelUnplaced(ChargeSubjectInterface $subject): void;
}
