<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Stripe\Plugin;

use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Psr\Log\LoggerInterface;
use SalesIgniter\Common\SubModules\Stripe\Model\StripeStrategy;

/**
 * The Stripe module's webhooks for an order placed off-session and authorise only (StripeStrategy::AUTHORIZE_ONLY_FLAG
 * on its payment: waiverdamage's deposit card hold). Its owner records the authorisation when the order is placed,
 * and later captures it (with its own invoice) or releases it, so three of the module's handlers would handle the
 * same money twice (Stripe test account, 2026-11-30):
 *
 * - charge.succeeded records the authorisation again ("Authorized amount of ... via Stripe"); arriving after a
 *   release (Stripe retries a webhook for days) it re-opens the cancelled order. Skipped.
 * - charge.captured: the module skips its own captures by a cache mark that lives an hour; after a cache flush it
 *   adds a second capture record and "Partially captured ... Please invoice the order offline". Skipped once the
 *   order has an invoice (its owner captured it). A capture made in the Stripe Dashboard before that is still
 *   recorded by the module.
 * - payment_intent.canceled after a release finds the order cancelled already; the module comments and tries to
 *   cancel it again. Skipped while the order is cancelled or closed. An authorisation that ran out, or was
 *   cancelled in the Dashboard while the order was open, is still handled by the module.
 *
 * Other orders, other events, and any event whose order cannot be found here go to the module untouched. The
 * Stripe helper comes from the object manager by name (Test/Unit/Architecture/SubModulesCompileSafeTest).
 */
class QuietWebhooksForAuthorizeOnly
{
    public const EVENTS = ['charge.succeeded', 'charge.captured', 'payment_intent.canceled'];
    private const WEBHOOKS_HELPER = 'StripeIntegration\\Payments\\Helper\\Webhooks';

    /** @var ObjectManagerInterface */
    private $objectManager;
    /** @var LoggerInterface */
    private $logger;

    public function __construct(ObjectManagerInterface $objectManager, LoggerInterface $logger)
    {
        $this->objectManager = $objectManager;
        $this->logger = $logger;
    }

    /**
     * Around process($arrEvent, $object) of the module's ChargeSucceeded, ChargeCaptured and PaymentIntentCanceled.
     *
     * @param object $subject
     * @param mixed $arrEvent
     * @param mixed $object
     * @return mixed
     */
    public function aroundProcess($subject, callable $proceed, $arrEvent, $object)
    {
        $type = is_array($arrEvent) ? (string)($arrEvent['type'] ?? '') : '';
        if (in_array($type, self::EVENTS, true)) {
            $order = $this->order($arrEvent);
            if ($order !== null && $this->skips($type, $order)) {
                $this->logger->info(sprintf(
                    '[sicommon] Stripe: %s (%s) left alone: order %s was placed authorise only, its owner settles it',
                    $type,
                    (string)($arrEvent['id'] ?? ''),
                    (string)$order->getIncrementId()
                ));
                return null;
            }
        }

        return $proceed($arrEvent, $object);
    }

    private function order(array $event): ?Order
    {
        try {
            $order = $this->objectManager->get(self::WEBHOOKS_HELPER)->loadOrderFromEvent($event);
        } catch (\Throwable $e) {
            return null;
        }

        return $order instanceof Order ? $order : null;
    }

    private function skips(string $type, Order $order): bool
    {
        $payment = $order->getPayment();
        if ($payment === null || (string)$payment->getMethod() !== StripeStrategy::METHOD
            || (string)$payment->getAdditionalInformation(StripeStrategy::AUTHORIZE_ONLY_FLAG) !== 'true'
        ) {
            return false;
        }
        if ($type === 'charge.succeeded') {
            return true;
        }
        if ($type === 'charge.captured') {
            return (bool)$order->hasInvoices();
        }

        return in_array((string)$order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED], true);
    }
}
