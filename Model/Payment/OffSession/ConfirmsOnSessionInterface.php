<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\Model\Payment\OffSession;

/**
 * Optional for a strategy (like CancelsUnplacedChargeInterface): the same payment taken with the customer present
 * (on-session), for a charge the card issuer will not let through off-session (Decline::ACTION_REQUIRED, 3-D Secure).
 * Added in 1.2.62 for waiverdamage's deposit card hold confirm page; the off-session API is unchanged.
 *
 *  1. startOnSession(): the gateway's payment for the subject, not confirmed yet, with what the page's script needs
 *     (Stripe: Stripe.js confirmCardPayment() with the client secret). The consumer keeps the returned id with its
 *     own record and never takes an id from the browser. A previous id is reused while it can still be confirmed,
 *     or once it is confirmed ('confirmed' => true: nothing is left for the customer to do).
 *  2. The customer confirms it in the browser (their bank's check, if it asks for one).
 *  3. adoptOnSession() on the subject about to be charged, then the usual readiness(), configureQuote() and
 *     MitContext::run(): configureQuote() records that payment instead of charging again, and refuses
 *     (ACTION_REQUIRED) rather than charge off-session when it can no longer be used.
 *
 * cancelOnSession() lets go of a started payment nobody will use (an authorisation is released).
 */
interface ConfirmsOnSessionInterface
{
    /**
     * @param string|null $previousId what an earlier call returned for the same subject
     * @return array{id: string, confirmed: bool, gateway: string, script: string, publishable_key: string, client_secret: string}
     * @throws PaymentDeclinedException when the subject has no card the gateway can take it on (CONFIG)
     */
    public function startOnSession(ChargeSubjectInterface $subject, float $amount, string $currency, ?string $previousId = null): array;

    /**
     * Checks $id is that payment (the subject's customer, $amount in $currency, an authorisation when the subject
     * authorises only) and that the customer confirmed it, then keeps it in the subject's payment data for
     * configureQuote().
     *
     * @throws PaymentDeclinedException ACTION_REQUIRED while the customer has not confirmed it; SOFT or CONFIG otherwise
     */
    public function adoptOnSession(ChargeSubjectInterface $subject, string $id, float $amount, string $currency): void;

    /** true when the payment is let go (or was already); false when it could not be */
    public function cancelOnSession(string $id, int $storeId): bool;
}
