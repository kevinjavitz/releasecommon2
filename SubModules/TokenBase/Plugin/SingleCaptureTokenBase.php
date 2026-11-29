<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\TokenBase\Plugin;

use Magento\Payment\Model\InfoInterface;
use ParadoxLabs\TokenBase\Model\AbstractMethod;
use SalesIgniter\Common\SubModules\TokenBase\Model\TokenBaseStrategy;

/**
 * An order placed authorise-only (TokenBaseStrategy::AUTHORIZE_ONLY_FLAG on its payment: waiverdamage's deposit
 * card hold) is captured ONCE: while it is being captured, "Reauthorize on Partial Invoice" reads 0, so a partial
 * capture leaves the rest released instead of putting a new authorisation for it on the customer's card
 * (TokenBase AbstractMethod::afterCapture(); M1 sandbox: a 100 hold re-authorised after a capture stayed on the card).
 */
class SingleCaptureTokenBase
{
    /** @var bool */
    private $singleCapture = false;

    public function aroundCapture(AbstractMethod $subject, callable $proceed, InfoInterface $payment, $amount)
    {
        $previous = $this->singleCapture;
        $this->singleCapture = (string)$payment->getAdditionalInformation(TokenBaseStrategy::AUTHORIZE_ONLY_FLAG) === 'true';
        try {
            return $proceed($payment, $amount);
        } finally {
            $this->singleCapture = $previous;
        }
    }

    public function afterGetConfigData(AbstractMethod $subject, $result, $key, $storeId = null)
    {
        return $this->singleCapture && $key === 'reauthorize_partial_invoice' ? 0 : $result;
    }
}
