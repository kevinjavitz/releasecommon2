<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Stripe\Plugin;

use SalesIgniter\Common\Model\Payment\OffSession\MitContext;
use StripeIntegration\Payments\Model\Config;

/**
 * A store whose Stripe payment action is "authorize" with Automatic Invoicing on would give an order placed
 * from an authorised PaymentIntent an unpaid invoice (PaymentIntent::processSuccessfulOrder). Inside
 * MitContext::run() with MitContext::AUTHORIZE_ONLY that order must stay an open authorisation with nothing
 * invoiced (waiverdamage's deposit card hold captures it later, with its own invoice), so the setting reads off.
 */
class NoInvoiceForAuthorizeOnly
{
    /** @var MitContext */
    private $mit;

    public function __construct(MitContext $mit)
    {
        $this->mit = $mit;
    }

    public function afterIsAutomaticInvoicingEnabled(Config $subject, $result)
    {
        return $this->mit->authorizesOnly() ? false : $result;
    }
}
