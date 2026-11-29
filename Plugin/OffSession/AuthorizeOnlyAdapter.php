<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\Plugin\OffSession;

use Magento\Payment\Model\Method\Adapter;
use Magento\Payment\Model\MethodInterface;
use SalesIgniter\Common\Model\Payment\OffSession\MitContext;

/**
 * MitContext::AUTHORIZE_ONLY for Payment Gateway methods (Magento\Payment\Model\Method\Adapter facades), the twin
 * of AuthorizeOnlyVault: inside MitContext::run() with the flag, authorize_capture becomes authorize. The saved-card
 * charges that place an order through such a facade are ParadoxLabs TokenBase's (Authorize.Net CIM, CyberSource);
 * a Vault method asks its provider's facade, which answers the same. Outside an authorise-only run: untouched.
 */
class AuthorizeOnlyAdapter
{
    /** @var MitContext */
    private $mit;

    public function __construct(MitContext $mit)
    {
        $this->mit = $mit;
    }

    public function afterGetConfigPaymentAction(Adapter $subject, $result)
    {
        if ($result === MethodInterface::ACTION_AUTHORIZE_CAPTURE && $this->mit->authorizesOnly()) {
            return MethodInterface::ACTION_AUTHORIZE;
        }

        return $result;
    }
}
