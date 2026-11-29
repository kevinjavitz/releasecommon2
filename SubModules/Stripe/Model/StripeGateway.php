<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Stripe\Model;

use Magento\Framework\ObjectManagerInterface;
use StripeIntegration\Payments\Helper\Generic as StripeHelper;
use StripeIntegration\Payments\Model\Config as StripeConfig;

/**
 * The few Stripe API calls the off-session charges need, through the Stripe module's own configured client (its
 * keys, mode and API version for the store being charged). One class so tests can replace it.
 *
 * The Stripe module's Config and Generic helper are taken from the object manager by name, the same shared
 * instances constructor injection gave, so no Stripe type is in the constructor: setup:di:compile reads every
 * constructor under SubModules/*, also on stores without Stripe, where this sub-module is not registered
 * (Test/Unit/Architecture/SubModulesCompileSafeTest).
 */
class StripeGateway
{
    /** @var StripeConfig */
    private $config;
    /** @var StripeHelper */
    private $helper;

    public function __construct(ObjectManagerInterface $objectManager)
    {
        $this->config = $objectManager->get(StripeConfig::class);
        $this->helper = $objectManager->get(StripeHelper::class);
    }

    /**
     * A merchant-initiated charge on a saved payment method: off_session + confirm, so Stripe flags it
     * as MIT and answers at once. A decline throws \Stripe\Exception\CardException.
     *
     * $authorizeOnly (MitContext::AUTHORIZE_ONLY, waiverdamage's deposit card hold): capture_method manual, so the
     * PaymentIntent stops at requires_capture (an authorisation, captured or cancelled later), with latest_charge
     * expanded for its capture_before (when the authorisation runs out).
     *
     * @param array<string, string> $metadata
     * @return \Stripe\PaymentIntent
     */
    public function chargeOffSession(
        string $customerId,
        string $paymentMethodId,
        float $amount,
        string $currency,
        string $description,
        array $metadata,
        string $idempotencyKey,
        $storeId = null,
        bool $authorizeOnly = false
    ) {
        $client = $this->client($storeId);
        $params = [
            'amount' => $this->helper->convertMagentoAmountToStripeAmount($amount, strtolower($currency)),
            'currency' => strtolower($currency),
            'customer' => $customerId,
            'payment_method' => $paymentMethodId,
            'off_session' => true,
            'confirm' => true,
            'description' => $description,
            'metadata' => $metadata,
        ];
        if ($authorizeOnly) {
            $params['capture_method'] = 'manual';
            $params['expand'] = ['latest_charge'];
        }
        return $client->paymentIntents->create($params, ['idempotency_key' => $idempotencyKey]);
    }

    /**
     * The same payment taken with the customer present (ConfirmsOnSessionInterface): created NOT confirmed, for
     * Stripe.js confirmCardPayment() on the page (3-D Secure when the bank asks). Cards only, so Stripe.js needs no
     * return URL. $authorizeOnly: capture_method manual, as for chargeOffSession().
     *
     * @param array<string, string> $metadata
     * @return \Stripe\PaymentIntent
     */
    public function createOnSession(
        string $customerId,
        string $paymentMethodId,
        float $amount,
        string $currency,
        string $description,
        array $metadata,
        string $idempotencyKey,
        $storeId = null,
        bool $authorizeOnly = false
    ) {
        $params = [
            'amount' => $this->stripeAmount($amount, $currency),
            'currency' => strtolower($currency),
            'customer' => $customerId,
            'payment_method' => $paymentMethodId,
            'payment_method_types' => ['card'],
            'description' => $description,
            'metadata' => $metadata,
        ];
        if ($authorizeOnly) {
            $params['capture_method'] = 'manual';
        }
        return $this->client($storeId)->paymentIntents->create($params, ['idempotency_key' => $idempotencyKey]);
    }

    /** $amount in Stripe's minor units for $currency (zero-decimal currencies as they are) */
    public function stripeAmount(float $amount, string $currency): int
    {
        return (int)$this->helper->convertMagentoAmountToStripeAmount($amount, strtolower($currency));
    }

    /** the store's publishable key (the mode the Stripe module is set to), for Stripe.js */
    public function publishableKey($storeId = null): string
    {
        return (string)$this->config->getPublishableKey(null, $storeId);
    }

    /**
     * Cancel a PaymentIntent that is still uncaptured (an authorisation nobody will capture): Stripe releases it.
     *
     * @return \Stripe\PaymentIntent
     */
    public function cancelPaymentIntent(string $id, $storeId = null)
    {
        return $this->client($storeId)->paymentIntents->cancel($id, []);
    }

    /**
     * Refund a captured PaymentIntent in full (a charge whose order never came, RefundsUnplacedChargeInterface).
     *
     * @return \Stripe\Refund
     */
    public function refundPaymentIntent(string $id, string $idempotencyKey, $storeId = null)
    {
        return $this->client($storeId)->refunds->create(['payment_intent' => $id], ['idempotency_key' => $idempotencyKey]);
    }

    /** @return \Stripe\Charge */
    public function retrieveCharge(string $id, $storeId = null)
    {
        return $this->client($storeId)->charges->retrieve($id, []);
    }

    /** @return \Stripe\PaymentIntent */
    public function retrievePaymentIntent(string $id, $storeId = null)
    {
        return $this->client($storeId)->paymentIntents->retrieve($id, []);
    }

    /** @param array<string, mixed> $params */
    public function updatePaymentIntent(string $id, array $params, $storeId = null): void
    {
        $this->client($storeId)->paymentIntents->update($id, $params);
    }

    /** @return \Stripe\PaymentMethod */
    public function retrievePaymentMethod(string $id, $storeId = null)
    {
        return $this->client($storeId)->paymentMethods->retrieve($id, []);
    }

    /** @return \Stripe\StripeClient */
    private function client($storeId)
    {
        $this->config->initStripe(null, $storeId);
        $client = $this->config->getStripeClient();
        if (!$client) {
            throw new \Magento\Framework\Exception\LocalizedException(__('Stripe is not configured for this store (API keys).'));
        }
        return $client;
    }
}
