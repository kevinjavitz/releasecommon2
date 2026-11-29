<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Stripe\Plugin;

use Magento\Payment\Model\MethodInterface;
use SalesIgniter\Common\Model\Payment\OffSession\MitContext;
use StripeIntegration\Payments\Model\PaymentMethod;

/**
 * MitContext::AUTHORIZE_ONLY for Stripe (waiverdamage's deposit card hold), the twin of
 * Plugin\OffSession\AuthorizeOnlyVault: inside MitContext::run() with the flag, the Stripe method's
 * authorize_capture becomes authorize, so the order placed from the off-session PaymentIntent (which
 * StripeStrategy created with capture_method manual) records an open authorisation, not a paid invoice.
 * Applies to the StripePaymentsFacade virtual type (stripe_payments) through its class.
 */
class AuthorizeOnlyStripe
{
    /** @var MitContext */
    private $mit;

    public function __construct(MitContext $mit)
    {
        $this->mit = $mit;
    }

    public function afterGetConfigPaymentAction(PaymentMethod $subject, $result)
    {
        if ($result === MethodInterface::ACTION_AUTHORIZE_CAPTURE && $this->mit->authorizesOnly()) {
            return MethodInterface::ACTION_AUTHORIZE;
        }

        return $result;
    }
}
