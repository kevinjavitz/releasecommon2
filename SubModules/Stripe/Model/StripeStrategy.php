<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Stripe\Model;

use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;
use SalesIgniter\Common\Model\Payment\OffSession\CancelsUnplacedChargeInterface;
use SalesIgniter\Common\Model\Payment\OffSession\ChargeSubjectInterface;
use SalesIgniter\Common\Model\Payment\OffSession\ConfirmsOnSessionInterface;
use SalesIgniter\Common\Model\Payment\OffSession\Decline;
use SalesIgniter\Common\Model\Payment\OffSession\MitContext;
use SalesIgniter\Common\Model\Payment\OffSession\PaymentDeclinedException;
use SalesIgniter\Common\Model\Payment\OffSession\RefundsUnplacedChargeInterface;
use SalesIgniter\Common\Model\Payment\OffSession\StrategyInterface;
use SalesIgniter\Common\Model\Payment\OffSession\SubjectSaverInterface;
use StripeIntegration\Payments\Model\Checkout\Flow;
use StripeIntegration\Payments\Model\Config as StripeConfig;

/**
 * Off-session charges with the official Stripe module. The module keeps no Magento_Vault tokens: the
 * card is a Stripe PaymentMethod on the customer's Stripe Customer, saved for off-session use at
 * checkout (Plugin\SaveCardForOffSession).
 *
 * A charge comes first, then the order: an off-session PaymentIntent (off_session + confirm,
 * merchant-initiated) for the quote's total; on success the Stripe module's own "order from charge"
 * path records it (Checkout\Flow::$creatingOrderFromCharge), so transactions, invoices, refunds from
 * a credit memo and its webhooks work as for any Stripe order. The PaymentIntent then gets the order
 * number in its metadata.
 *
 * - idempotency key: <subject reference>-<quote id> (subscriptions: sisub-<id>-<cycle>-<quote>);
 * - authentication_required / requires_action: action_required, the customer confirms through a
 *   payment link (SCA);
 * - a charge that succeeded but whose order failed is reused for the next attempt with the same
 *   subject reference (payment_data.stripe_pending, saved at once through SubjectSaverInterface),
 *   never charged twice.
 *
 * Authorise only (payment data key MitContext::AUTHORIZE_ONLY, waiverdamage's deposit card hold): the PaymentIntent
 * is created with capture_method manual and must stop at requires_capture; Plugin\AuthorizeOnlyStripe makes the
 * order authorise (not invoice) while MitContext::run() carries the same flag. The charge's capture_before is
 * kept with stripe_pending and stashed as authorization_expires_at (UTC) once the order exists. If anything after
 * configureQuote() fails, cancelUnplaced() cancels the authorisation (a captured charge is left for reuse).
 *
 * On-session (ConfirmsOnSessionInterface, 1.2.62): for a card whose bank asks for the customer (3-D Secure), the
 * consumer's page starts a PaymentIntent that is not confirmed (startOnSession(): client secret + publishable key for
 * Stripe.js confirmCardPayment()), the customer confirms it there, and adoptOnSession() puts it in stripe_pending with
 * on_session set: configureQuote() then records it like a reused charge, checked against the quote (amount, currency,
 * customer, capture method), and throws ACTION_REQUIRED instead of charging off-session when it cannot be used.
 *
 * The Stripe module's Checkout\Flow and Config are taken from the object manager by name in the constructor,
 * the same shared instances constructor injection gave, so no Stripe type is in the constructor:
 * setup:di:compile reads every constructor under SubModules/*, also on stores without Stripe, where this
 * sub-module is not registered (Test/Unit/Architecture/SubModulesCompileSafeTest).
 */
class StripeStrategy implements StrategyInterface, CancelsUnplacedChargeInterface, ConfirmsOnSessionInterface, RefundsUnplacedChargeInterface
{
    /** the Stripe.js the Stripe module loads (its view/frontend/requirejs-config.js) */
    public const STRIPE_JS = 'https://js.stripe.com/dahlia/stripe.js';
    /** PaymentIntent states in which the customer can still confirm it */
    private const CONFIRMABLE = ['requires_payment_method', 'requires_confirmation', 'requires_action'];

    public const CODE = 'stripe';
    public const METHOD = 'stripe_payments';
    /** marks the payment of an order placed authorise only (read by Plugin\QuietWebhooksForAuthorizeOnly) */
    public const AUTHORIZE_ONLY_FLAG = 'sicommon_authorize_only';

    /** @var StripeGateway */
    private $gateway;
    /** @var Flow */
    private $flow;
    /** @var StripeConfig */
    private $stripeConfig;
    /** @var SubjectSaverInterface */
    private $saver;
    /** @var LoggerInterface */
    private $logger;
    /** @var ObjectManagerInterface */
    private $objectManager;
    /** @var MitContext|null */
    private $mit;

    public function __construct(
        StripeGateway $gateway,
        ObjectManagerInterface $objectManager,
        SubjectSaverInterface $saver,
        LoggerInterface $logger,
        ?MitContext $mit = null
    ) {
        $this->objectManager = $objectManager;
        $this->mit = $mit;
        $this->gateway = $gateway;
        $this->flow = $objectManager->get(Flow::class);
        $this->stripeConfig = $objectManager->get(StripeConfig::class);
        $this->saver = $saver;
        $this->logger = $logger;
    }

    public function getCode(): string
    {
        return self::CODE;
    }

    public function captureFromOrder(ChargeSubjectInterface $subject, OrderInterface $order): void
    {
        $payment = $order->getPayment();
        $intent = (string)($payment->getLastTransId() ?: $payment->getAdditionalInformation('payment_intent_id'));
        $intent = preg_replace('/-(capture|refund|void).*$/', '', $intent);
        $data = [
            'strategy' => self::CODE,
            'checkout_method' => (string)$payment->getMethod(),
            'stripe_customer_id' => (string)$payment->getAdditionalInformation('customer_stripe_id') ?: null,
            'stripe_payment_intent' => strpos((string)$intent, 'pi_') === 0 ? $intent : null,
        ];
        $token = (string)$payment->getAdditionalInformation('token');
        if (strpos($token, 'pm_') === 0) {
            $data['stripe_payment_method'] = $token;
        }
        $subject->setPaymentMethod(self::METHOD);
        $subject->setVaultTokenId(null);
        $subject->setPaymentData($data);
    }

    public function readiness(ChargeSubjectInterface $subject, Quote $quote): ?array
    {
        if (!$this->saver->supports($subject)) {
            return [Decline::CONFIG, (string)__('Nothing can save the payment details of %1.', $subject->getOffSessionReference())];
        }
        try {
            [$customer, $method] = $this->resolve($subject);
        } catch (\Throwable $e) {
            return [Decline::CONFIG, (string)__('Stripe could not be reached: %1', $e->getMessage())];
        }
        if ($customer === '' || $method === '') {
            return [Decline::ACTION_REQUIRED, (string)__('No saved card at Stripe. Please pay and save a card.')];
        }
        if (!$this->methodActive($subject)) {
            return [Decline::CONFIG, (string)__('Stripe is not enabled for this store.')];
        }
        return null;
    }

    public function configureQuote(ChargeSubjectInterface $subject, Quote $quote): void
    {
        if (!$this->saver->supports($subject)) {
            $message = (string)__('Nothing can save the payment details of %1.', $subject->getOffSessionReference());
            throw new PaymentDeclinedException(__('%1', $message), new Decline(Decline::CONFIG, 'no_saver', $message));
        }
        [$customer, $method] = $this->resolve($subject);
        $payment = $quote->getPayment();
        $payment->setQuote($quote);
        $payment->importData(['method' => self::METHOD]);
        $payment->setAdditionalInformation('token', $method);
        $payment->setAdditionalInformation('customer_stripe_id', $customer);
        $payment->setAdditionalInformation(self::PAYMENT_FLAG, 'true');
        $quote->setTotalsCollectedFlag(false)->collectTotals();

        $reference = $subject->getOffSessionReference();
        $data = $subject->getPaymentData();
        $authorizeOnly = !empty($data[MitContext::AUTHORIZE_ONLY]);
        if ($authorizeOnly) {
            $payment->setAdditionalInformation(self::AUTHORIZE_ONLY_FLAG, 'true');
        }
        // an authorisation must stay one; a charge may be anything Stripe counts as paid or paying
        $accepted = $authorizeOnly ? ['requires_capture'] : ['succeeded', 'processing', 'requires_capture'];
        $pending = (array)($data['stripe_pending'] ?? []);
        $intent = null;
        if (!empty($pending['on_session'])) {
            // a payment the customer confirmed (adoptOnSession()): that one or nothing, never a second charge
            $intent = $this->onSessionIntent($pending, $reference, $customer, $quote, $accepted, $authorizeOnly, $subject->getStoreId());
        } elseif (($pending['reference'] ?? null) === $reference && !empty($pending['id'])) {
            // charged earlier for this reference but no order was placed: reuse that charge
            try {
                $previous = $this->gateway->retrievePaymentIntent((string)$pending['id'], $subject->getStoreId());
                if (in_array($previous->status, $accepted, true)
                    && ((string)($previous->capture_method ?? 'automatic') === 'manual') === $authorizeOnly
                    && abs((int)$previous->amount - (int)($pending['amount'] ?? -1)) === 0) {
                    $intent = $previous;
                }
            } catch (\Throwable $e) {
                $intent = null;
            }
        }
        if ($intent === null) {
            $intent = $this->gateway->chargeOffSession(
                $customer,
                $method,
                (float)$quote->getGrandTotal(),
                (string)$quote->getQuoteCurrencyCode(),
                $subject->getOffSessionDescription(),
                array_map('strval', $subject->getOffSessionMetadata()),
                $reference . '-' . (int)$quote->getId(),
                $subject->getStoreId(),
                $authorizeOnly
            );
        }
        $status = (string)$intent->status;
        if ($status === 'requires_action' || $status === 'requires_confirmation') {
            throw new PaymentDeclinedException(
                __('The card issuer asked the customer to confirm the payment.'),
                new Decline(Decline::ACTION_REQUIRED, 'authentication_required', (string)__('The card issuer asked the customer to confirm the payment.'))
            );
        }
        if (!in_array($status, $accepted, true)) {
            if ($authorizeOnly && in_array($status, ['succeeded', 'processing'], true)) {
                // never happens with capture_method manual; if it did, the money was taken: keep it for reuse
                $this->logger->error('[sicommon] Stripe: an authorise-only PaymentIntent was captured: ' . $intent->id);
            }
            $message = (string)($intent->last_payment_error->message ?? __('The payment was not completed.'));
            throw new PaymentDeclinedException(__('%1', $message), new Decline(Decline::SOFT, (string)($intent->last_payment_error->decline_code ?? $status), $message));
        }
        $data['stripe_pending'] = ['reference' => $reference, 'id' => (string)$intent->id, 'amount' => (int)$intent->amount]
            + (!empty($pending['on_session']) ? ['on_session' => true] : []);
        if ($authorizeOnly) {
            $data['stripe_pending']['capture_before'] = $this->captureBefore($intent, $subject->getStoreId());
        }
        $subject->setPaymentData($data);
        $this->saver->save($subject);
        // the Stripe module records this charge on the order instead of charging again
        $this->flow->creatingOrderFromCharge = ['payment_intent' => (string)$intent->id];
    }

    public function isAsync(ChargeSubjectInterface $subject): bool
    {
        return false;
    }

    public function isManual(ChargeSubjectInterface $subject): bool
    {
        return false;
    }

    public function afterOrderPlaced(ChargeSubjectInterface $subject, OrderInterface $order): void
    {
        $this->flow->creatingOrderFromCharge = null;
        $data = $subject->getPaymentData();
        $intent = (string)($data['stripe_pending']['id'] ?? '');
        $captureBefore = (int)($data['stripe_pending']['capture_before'] ?? 0);
        if ($captureBefore > 0) {
            // read by the consumer after run(), like Braintree's stash (UTC)
            $mit = $this->mit();
            $mit->stashGatewayResult(['authorization_expires_at' => gmdate('Y-m-d H:i:s', $captureBefore)] + $mit->gatewayResult());
        }
        unset($data['stripe_pending']);
        $subject->setPaymentData($data);
        if ($intent === '') {
            return;
        }
        try {
            // the Stripe module's webhooks and dashboard links find orders by this metadata
            $this->gateway->updatePaymentIntent($intent, [
                'description' => (string)__('Order #%1 (%2)', $order->getIncrementId(), $subject->getOffSessionDescription()),
                'metadata' => ['Order #' => (string)$order->getIncrementId()],
            ], $subject->getStoreId());
        } catch (\Throwable $e) {
            $this->logger->warning('[sicommon] Stripe: order number not written to ' . $intent . ': ' . $e->getMessage());
        }
    }

    public function cancelUnplaced(ChargeSubjectInterface $subject): void
    {
        $this->flow->creatingOrderFromCharge = null;
        $data = $subject->getPaymentData();
        $id = (string)($data['stripe_pending']['id'] ?? '');
        if ($id === '' || empty($data[MitContext::AUTHORIZE_ONLY])) {
            return;
        }
        try {
            $intent = $this->gateway->cancelPaymentIntent($id, $subject->getStoreId());
            if ((string)$intent->status !== 'canceled') {
                $this->logger->error('[sicommon] Stripe: the unplaced authorisation ' . $id . ' is ' . $intent->status . ', not canceled');
                return;
            }
        } catch (\Throwable $e) {
            $this->logger->error('[sicommon] Stripe: the unplaced authorisation ' . $id . ' could not be cancelled: ' . $e->getMessage());
            return;
        }
        unset($data['stripe_pending']);
        $subject->setPaymentData($data);
        try {
            $this->saver->save($subject);
        } catch (\Throwable $e) {
            // the next attempt finds a canceled PaymentIntent and charges anew
        }
    }

    public function refundUnplaced(ChargeSubjectInterface $subject): bool
    {
        $this->flow->creatingOrderFromCharge = null;
        $data = $subject->getPaymentData();
        $id = (string)($data['stripe_pending']['id'] ?? '');
        if ($id === '') {
            return true;
        }
        try {
            $intent = $this->gateway->retrievePaymentIntent($id, $subject->getStoreId());
            $status = (string)$intent->status;
            if ($status === 'requires_capture') {
                $status = (string)$this->gateway->cancelPaymentIntent($id, $subject->getStoreId())->status;
            } elseif ($status === 'succeeded') {
                $this->gateway->refundPaymentIntent($id, $subject->getOffSessionReference() . '-refund-unplaced', $subject->getStoreId());
                $status = 'refunded';
            }
            if (!in_array($status, ['canceled', 'refunded'], true)) {
                $this->logger->error('[sicommon] Stripe: the unplaced charge ' . $id . ' is ' . $status . ', not refunded');
                return false;
            }
        } catch (\Throwable $e) {
            $this->logger->error('[sicommon] Stripe: the unplaced charge ' . $id . ' could not be refunded: ' . $e->getMessage());
            return false;
        }
        unset($data['stripe_pending']);
        $subject->setPaymentData($data);

        return true;
    }

    public function startOnSession(ChargeSubjectInterface $subject, float $amount, string $currency, ?string $previousId = null): array
    {
        [$customer, $method] = $this->resolve($subject);
        if ($customer === '' || $method === '') {
            $message = (string)__('No saved card at Stripe. Please pay and save a card.');
            throw new PaymentDeclinedException(__('%1', $message), new Decline(Decline::CONFIG, 'no_saved_card', $message));
        }
        $storeId = $subject->getStoreId();
        $authorizeOnly = !empty($subject->getPaymentData()[MitContext::AUTHORIZE_ONLY]);
        $intent = null;
        if ($previousId !== null && $previousId !== '') {
            try {
                $previous = $this->gateway->retrievePaymentIntent($previousId, $storeId);
                if ($this->isThatPayment($previous, $customer, $amount, $currency, $authorizeOnly)
                    && (in_array((string)$previous->status, self::CONFIRMABLE, true) || in_array((string)$previous->status, $this->accepted($authorizeOnly), true))) {
                    if ((string)$previous->status === 'requires_payment_method') {
                        // after a failed bank check Stripe takes the card off the payment: the saved card goes back on
                        $this->gateway->updatePaymentIntent((string)$previous->id, ['payment_method' => $method], $storeId);
                    }
                    $intent = $previous;
                }
            } catch (\Throwable $e) {
                $intent = null;
            }
        }
        if ($intent === null) {
            $intent = $this->gateway->createOnSession(
                $customer,
                $method,
                $amount,
                $currency,
                $subject->getOffSessionDescription(),
                array_map('strval', $subject->getOffSessionMetadata()) + ['on_session' => '1'],
                $subject->getOffSessionReference() . '-on-session' . ($previousId ? '-after-' . $previousId : ''),
                $storeId,
                $authorizeOnly
            );
        }

        return [
            'id' => (string)$intent->id,
            'confirmed' => in_array((string)$intent->status, $this->accepted($authorizeOnly), true),
            'gateway' => self::CODE,
            'script' => self::STRIPE_JS,
            'publishable_key' => $this->gateway->publishableKey($storeId),
            'client_secret' => (string)$intent->client_secret,
        ];
    }

    public function adoptOnSession(ChargeSubjectInterface $subject, string $id, float $amount, string $currency): void
    {
        [$customer] = $this->resolve($subject);
        $data = $subject->getPaymentData();
        $authorizeOnly = !empty($data[MitContext::AUTHORIZE_ONLY]);
        try {
            $intent = $this->gateway->retrievePaymentIntent($id, $subject->getStoreId());
        } catch (\Throwable $e) {
            $message = (string)__('Stripe could not be reached: %1', $e->getMessage());
            throw new PaymentDeclinedException(__('%1', $message), new Decline(Decline::SOFT, 'unreachable', $message));
        }
        if (!$this->isThatPayment($intent, $customer, $amount, $currency, $authorizeOnly)) {
            $message = (string)__('That payment is not the one for %1.', $subject->getOffSessionReference());
            throw new PaymentDeclinedException(__('%1', $message), new Decline(Decline::CONFIG, 'not_this_payment', $message));
        }
        $status = (string)$intent->status;
        if (in_array($status, self::CONFIRMABLE, true)) {
            $message = (string)__('The card issuer asked the customer to confirm the payment.');
            throw new PaymentDeclinedException(__('%1', $message), new Decline(Decline::ACTION_REQUIRED, 'authentication_required', $message));
        }
        if (!in_array($status, $this->accepted($authorizeOnly), true)) {
            $message = (string)($intent->last_payment_error->message ?? __('The payment was not completed.'));
            throw new PaymentDeclinedException(__('%1', $message), new Decline(Decline::SOFT, $status, $message));
        }
        $data['stripe_pending'] = [
            'reference' => $subject->getOffSessionReference(),
            'id' => (string)$intent->id,
            'amount' => (int)$intent->amount,
            'on_session' => true,
        ];
        $subject->setPaymentData($data);
    }

    public function cancelOnSession(string $id, int $storeId): bool
    {
        try {
            $intent = $this->gateway->retrievePaymentIntent($id, $storeId);
            $status = (string)$intent->status;
            if ($status === 'canceled') {
                return true;
            }
            if (!in_array($status, array_merge(self::CONFIRMABLE, ['requires_capture']), true)) {
                return false;
            }
            return (string)$this->gateway->cancelPaymentIntent($id, $storeId)->status === 'canceled';
        } catch (\Throwable $e) {
            $this->logger->warning('[sicommon] Stripe: the on-session payment ' . $id . ' was not cancelled: ' . $e->getMessage());
            return false;
        }
    }

    /** @return string[] the PaymentIntent states that count as done: an authorisation must stay one */
    private function accepted(bool $authorizeOnly): array
    {
        return $authorizeOnly ? ['requires_capture'] : ['succeeded', 'processing', 'requires_capture'];
    }

    /** the subject's customer, the amount in the currency, a manual capture exactly when it authorises only */
    private function isThatPayment($intent, string $customer, float $amount, string $currency, bool $authorizeOnly): bool
    {
        $intentCustomer = is_object($intent->customer ?? null) ? (string)$intent->customer->id : (string)($intent->customer ?? '');

        return $customer !== '' && $intentCustomer === $customer
            && strtolower((string)$intent->currency) === strtolower($currency)
            && (int)$intent->amount === $this->gateway->stripeAmount($amount, $currency)
            && (((string)($intent->capture_method ?? 'automatic')) === 'manual') === $authorizeOnly;
    }

    /**
     * stripe_pending from adoptOnSession(): the confirmed PaymentIntent, checked again against this quote.
     *
     * @param array<string, mixed> $pending
     * @param string[] $accepted
     * @throws PaymentDeclinedException ACTION_REQUIRED when it cannot be used (never falls back to an off-session charge)
     */
    private function onSessionIntent(array $pending, string $reference, string $customer, Quote $quote, array $accepted, bool $authorizeOnly, int $storeId)
    {
        $intent = null;
        if (($pending['reference'] ?? null) === $reference && !empty($pending['id'])) {
            try {
                $intent = $this->gateway->retrievePaymentIntent((string)$pending['id'], $storeId);
            } catch (\Throwable $e) {
                $intent = null;
            }
        }
        if ($intent === null
            || !in_array((string)$intent->status, $accepted, true)
            || !$this->isThatPayment($intent, $customer, (float)$quote->getGrandTotal(), (string)$quote->getQuoteCurrencyCode(), $authorizeOnly)) {
            $message = (string)__('The payment the customer confirmed can no longer be used. Please confirm it again.');
            throw new PaymentDeclinedException(__('%1', $message), new Decline(Decline::ACTION_REQUIRED, 'on_session_unusable', $message));
        }

        return $intent;
    }

    /** Unix time the authorisation runs out (the charge's capture_before), 0 when Stripe does not say. */
    private function captureBefore($intent, int $storeId): int
    {
        try {
            $charge = $intent->latest_charge ?? null;
            if (is_string($charge) && $charge !== '') {
                $charge = $this->gateway->retrieveCharge($charge, $storeId);
            }
            return is_object($charge) ? (int)($charge->payment_method_details->card->capture_before ?? 0) : 0;
        } catch (\Throwable $e) {
            $this->logger->warning('[sicommon] Stripe: capture_before not read for ' . $intent->id . ': ' . $e->getMessage());
            return 0;
        }
    }

    private function mit(): MitContext
    {
        if ($this->mit === null) {
            $this->mit = $this->objectManager->get(MitContext::class);
        }
        return $this->mit;
    }

    /**
     * The Stripe customer and payment method to charge; the payment method is looked up from the
     * first order's PaymentIntent the first time.
     *
     * @return array{0: string, 1: string}
     */
    public function resolve(ChargeSubjectInterface $subject): array
    {
        $data = $subject->getPaymentData();
        $customer = (string)($data['stripe_customer_id'] ?? '');
        $method = (string)($data['stripe_payment_method'] ?? '');
        if (($customer === '' || $method === '') && !empty($data['stripe_payment_intent'])) {
            $intent = $this->gateway->retrievePaymentIntent((string)$data['stripe_payment_intent'], $subject->getStoreId());
            $customer = $customer !== '' ? $customer : (string)$intent->customer;
            $method = $method !== '' ? $method : (string)(is_object($intent->payment_method) ? $intent->payment_method->id : $intent->payment_method);
            $data['stripe_customer_id'] = $customer ?: null;
            $data['stripe_payment_method'] = $method ?: null;
            $subject->setPaymentData($data);
        }
        return [$customer, $method];
    }

    private function methodActive(ChargeSubjectInterface $subject): bool
    {
        return (bool)(int)$this->stripeConfig->getConfigData('active', null, $subject->getStoreId());
    }
}
