<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\Plugin\OffSession;

use Magento\Payment\Model\MethodInterface;
use Magento\Vault\Model\Method\Vault;
use SalesIgniter\Common\Model\Payment\OffSession\MitContext;

/**
 * Inside MitContext::run() with MitContext::AUTHORIZE_ONLY, a saved-card (Magento_Vault) payment authorises
 * instead of charging: Order\Payment::place() reads getConfigPaymentAction() and runs "authorize" (the
 * provider's vault_authorize command) instead of "authorize_capture" (vault_sale). Vault delegates the action
 * to its provider's setting, so without this the store's own choice wins.
 *
 * Only on Vault (the class every vault facade virtual type is built on), only while the flag is set, and only
 * from authorize_capture to authorize: a method with any other action (an initialize-type method, "order")
 * is left alone and the consumer, which checks the placed order, sees it was not an authorisation.
 */
class AuthorizeOnlyVault
{
    /** @var MitContext */
    private $mit;

    public function __construct(MitContext $mit)
    {
        $this->mit = $mit;
    }

    /**
     * @param Vault $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterGetConfigPaymentAction(Vault $subject, $result)
    {
        if ($result === MethodInterface::ACTION_AUTHORIZE_CAPTURE && $this->mit->authorizesOnly()) {
            return MethodInterface::ACTION_AUTHORIZE;
        }

        return $result;
    }
}
