<?php
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Stripe\Test\Unit;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment as QuotePayment;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SalesIgniter\Common\Model\Payment\OffSession\ChargeSubjectInterface;
use SalesIgniter\Common\Model\Payment\OffSession\Decline;
use SalesIgniter\Common\Model\Payment\OffSession\MitContext;
use SalesIgniter\Common\Model\Payment\OffSession\PaymentDeclinedException;
use SalesIgniter\Common\Model\Payment\OffSession\SavedCardRequirement;
use SalesIgniter\Common\Model\Payment\OffSession\SavedCardRequirementInterface;
use SalesIgniter\Common\Model\Payment\OffSession\StrategyInterface;
use SalesIgniter\Common\Model\Payment\OffSession\SubjectSaverInterface;
use SalesIgniter\Common\SubModules\Stripe\Model\DeclineMapper;
use SalesIgniter\Common\SubModules\Stripe\Model\StripeGateway;
use SalesIgniter\Common\SubModules\Stripe\Model\StripeStrategy;
use SalesIgniter\Common\SubModules\Stripe\Plugin\SaveCardForOffSession;
use SalesIgniter\Common\Test\Unit\Model\Payment\OffSession\Fixture\Subject;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use StripeIntegration\Payments\Helper\Generic as StripeHelper;
use StripeIntegration\Payments\Model\Checkout\Flow;
use StripeIntegration\Payments\Model\Config as StripeConfig;

/**
 * The Stripe sub-module with a mocked Stripe client: what an off-session charge sends (the
 * subject's reference, description and metadata), how Stripe's answers are read, the double-charge
 * guard and the decline classes. Moved from the subscriptions Stripe sub-module.
 */
#[AllowMockObjectsWithoutExpectations]
class StripeOffSessionTest extends TestCase
{
    /** @var string[] references saved */
    private $saved = [];

    protected function setUp(): void
    {
        // the sub-module is registered only where the Stripe module is installed; so are its tests
        if (!class_exists(Flow::class)) {
            $this->markTestSkipped('stripe/stripe-payments is not installed here');
        }
    }

    /** @param array<string, object> $objects class name => the instance the object manager hands out */
    private function objectManager(array $objects): ObjectManagerInterface
    {
        $om = $this->createMock(ObjectManagerInterface::class);
        $om->expects($this->exactly(count($objects)))->method('get')
            ->willReturnCallback(fn(string $type) => $objects[$type] ?? self::fail('unexpected object manager get(' . $type . ')'));
        return $om;
    }

    private function subject(array $paymentData): Subject
    {
        return new Subject([
            'reference' => 'sisub-7-2',
            'description' => 'Subscription S000007, renewal 2',
            'metadata' => ['sisub_subscription' => 'S000007', 'sisub_cycle' => 2],
            'payment_method' => 'stripe_payments',
            'payment_data' => $paymentData,
        ]);
    }

    private function quote(float $total): Quote
    {
        $payment = $this->getMockBuilder(QuotePayment::class)->disableOriginalConstructor()->onlyMethods(['importData', 'setQuote'])->getMock();
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getPayment', 'collectTotals', 'getId'])->getMock();
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('collectTotals')->willReturnSelf();
        $quote->method('getId')->willReturn(55);
        $quote->setData(['grand_total' => $total, 'quote_currency_code' => 'USD']);
        return $quote;
    }

    private function strategy(StripeGateway $gateway, ?Flow $flow = null, bool $active = true, bool $savable = true): StripeStrategy
    {
        $config = $this->createStub(StripeConfig::class);
        $config->method('getConfigData')->willReturn($active ? '1' : '0');
        $saver = $this->createStub(SubjectSaverInterface::class);
        $saver->method('supports')->willReturn($savable);
        $saver->method('save')->willReturnCallback(function (ChargeSubjectInterface $s) {
            $this->saved[] = $s->getOffSessionReference();
        });
        $om = $this->objectManager([Flow::class => $flow ?? new Flow(), StripeConfig::class => $config]);
        return new StripeStrategy($gateway, $om, $saver, $this->createStub(LoggerInterface::class));
    }

    private function intent(array $values): PaymentIntent
    {
        return PaymentIntent::constructFrom($values + ['object' => 'payment_intent']);
    }

    public function testAnOffSessionChargeComesFirstThenTheOrderIsRecordedFromIt(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->expects($this->once())->method('chargeOffSession')
            ->with('cus_T1', 'pm_T1', 30.0, 'USD', 'Subscription S000007, renewal 2', ['sisub_subscription' => 'S000007', 'sisub_cycle' => '2'], 'sisub-7-2-55', 1)
            ->willReturn($this->intent(['id' => 'pi_OK', 'status' => 'succeeded', 'amount' => 3000]));
        $flow = new Flow();
        $s = $this->subject(['strategy' => 'stripe', 'stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1']);
        $quote = $this->quote(30.0);
        $this->strategy($gateway, $flow)->configureQuote($s, $quote);
        self::assertSame(['payment_intent' => 'pi_OK'], $flow->creatingOrderFromCharge, 'the Stripe module records this charge, no second charge');
        self::assertSame('pm_T1', $quote->getPayment()->getAdditionalInformation('token'));
        self::assertSame('true', $quote->getPayment()->getAdditionalInformation(StrategyInterface::PAYMENT_FLAG));
        self::assertSame(['reference' => 'sisub-7-2', 'id' => 'pi_OK', 'amount' => 3000], $s->getPaymentData()['stripe_pending']);
        self::assertSame(['sisub-7-2'], $this->saved, 'saved at once, before the order is placed');
    }

    public function testAChargeWhoseOrderFailedIsReusedForTheSameReference(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->expects($this->never())->method('chargeOffSession');
        $gateway->method('retrievePaymentIntent')->willReturn($this->intent(['id' => 'pi_PREV', 'status' => 'succeeded', 'amount' => 3000]));
        $flow = new Flow();
        $s = $this->subject(['stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1', 'stripe_pending' => ['reference' => 'sisub-7-2', 'id' => 'pi_PREV', 'amount' => 3000]]);
        $this->strategy($gateway, $flow)->configureQuote($s, $this->quote(30.0));
        self::assertSame(['payment_intent' => 'pi_PREV'], $flow->creatingOrderFromCharge);
    }

    public function testAPendingChargeOfAnotherReferenceIsNotReused(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->expects($this->never())->method('retrievePaymentIntent');
        $gateway->expects($this->once())->method('chargeOffSession')->willReturn($this->intent(['id' => 'pi_NEW', 'status' => 'succeeded', 'amount' => 3000]));
        $s = $this->subject(['stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1', 'stripe_pending' => ['reference' => 'sisub-7-1', 'id' => 'pi_OLD', 'amount' => 3000]]);
        $this->strategy($gateway)->configureQuote($s, $this->quote(30.0));
        self::assertSame('pi_NEW', $s->getPaymentData()['stripe_pending']['id']);
    }

    public function testAnIssuerAskingForTheCustomerIsActionRequired(): void
    {
        $gateway = $this->createStub(StripeGateway::class);
        $gateway->method('chargeOffSession')->willReturn($this->intent(['id' => 'pi_3DS', 'status' => 'requires_action', 'amount' => 3000]));
        try {
            $this->strategy($gateway)->configureQuote($this->subject(['stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1']), $this->quote(30.0));
            self::fail('no decline');
        } catch (PaymentDeclinedException $e) {
            self::assertSame(Decline::ACTION_REQUIRED, $e->getDecline()->getClass());
        }
    }

    public function testASubjectNothingCanSaveIsNeverCharged(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->expects($this->never())->method('chargeOffSession');
        $s = $this->subject(['stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1']);
        self::assertSame(Decline::CONFIG, $this->strategy($gateway, null, true, false)->readiness($s, $this->quote(1.0))[0]);
        $this->expectException(PaymentDeclinedException::class);
        $this->strategy($gateway, null, true, false)->configureQuote($s, $this->quote(30.0));
    }

    public function testTheCardIsLookedUpFromTheFirstPaymentAndReadinessChecksIt(): void
    {
        $gateway = $this->createStub(StripeGateway::class);
        $gateway->method('retrievePaymentIntent')->willReturn($this->intent(['id' => 'pi_FIRST', 'customer' => 'cus_A', 'payment_method' => 'pm_A', 'status' => 'succeeded']));
        $s = $this->subject(['strategy' => 'stripe', 'stripe_payment_intent' => 'pi_FIRST']);
        self::assertNull($this->strategy($gateway)->readiness($s, $this->quote(1.0)));
        self::assertSame('cus_A', $s->getPaymentData()['stripe_customer_id']);
        self::assertSame('pm_A', $s->getPaymentData()['stripe_payment_method']);
        self::assertSame(Decline::ACTION_REQUIRED, $this->strategy($this->createStub(StripeGateway::class))->readiness($this->subject([]), $this->quote(1.0))[0]);
        self::assertSame(Decline::CONFIG, $this->strategy($gateway, null, false)->readiness($this->subject(['stripe_customer_id' => 'c', 'stripe_payment_method' => 'p']), $this->quote(1.0))[0]);
    }

    public function testThePlacedOrderNumberGoesToStripeAndThePendingChargeIsCleared(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->expects($this->once())->method('updatePaymentIntent')->with('pi_OK', $this->callback(
            fn($p) => ($p['metadata']['Order #'] ?? '') === '000000123' && $p['description'] === 'Order #000000123 (Subscription S000007, renewal 2)'
        ));
        $flow = new Flow();
        $flow->creatingOrderFromCharge = ['payment_intent' => 'pi_OK'];
        $s = $this->subject(['stripe_pending' => ['reference' => 'sisub-7-2', 'id' => 'pi_OK', 'amount' => 3000]]);
        $order = $this->getMockBuilder(\Magento\Sales\Model\Order::class)->disableOriginalConstructor()->onlyMethods(['getIncrementId'])->getMock();
        $order->method('getIncrementId')->willReturn('000000123');
        $this->strategy($gateway, $flow)->afterOrderPlaced($s, $order);
        self::assertNull($flow->creatingOrderFromCharge);
        self::assertArrayNotHasKey('stripe_pending', $s->getPaymentData());
    }

    public function testTheStrategyUsesTheStripeModulesSharedCheckoutFlow(): void
    {
        $flow = new Flow();
        $config = $this->createStub(StripeConfig::class);
        $gateway = $this->createStub(StripeGateway::class);
        $gateway->method('chargeOffSession')->willReturn($this->intent(['id' => 'pi_SHARED', 'status' => 'succeeded', 'amount' => 3000]));
        $saver = $this->createStub(SubjectSaverInterface::class);
        $saver->method('supports')->willReturn(true);
        // the object manager is asked once per Stripe object, by class name, when the strategy is built
        $strategy = new StripeStrategy($gateway, $this->objectManager([Flow::class => $flow, StripeConfig::class => $config]), $saver, $this->createStub(LoggerInterface::class));
        $strategy->configureQuote($this->subject(['stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1']), $this->quote(30.0));
        self::assertSame(['payment_intent' => 'pi_SHARED'], $flow->creatingOrderFromCharge, 'the instance the Stripe module reads when it places the order');
    }

    public function testTheGatewayCallsStripeThroughTheStripeModulesConfiguredClient(): void
    {
        $config = $this->createMock(StripeConfig::class);
        $config->expects($this->once())->method('initStripe')->with(null, 3);
        $config->method('getStripeClient')->willReturn(null);
        $gateway = new StripeGateway($this->objectManager([StripeConfig::class => $config, StripeHelper::class => $this->createStub(StripeHelper::class)]));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Stripe is not configured for this store (API keys).');
        $gateway->retrievePaymentIntent('pi_X', 3);
    }

    public static function declines(): array
    {
        return [
            'insufficient funds' => ['card_declined', 'insufficient_funds', '', Decline::SOFT],
            'generic decline' => ['card_declined', 'generic_decline', '', Decline::SOFT],
            'expired' => ['expired_card', '', '', Decline::HARD],
            'lost card' => ['card_declined', 'lost_card', '', Decline::HARD],
            'do not try again' => ['card_declined', 'generic_decline', 'do_not_try_again', Decline::HARD],
            'SCA off session' => ['authentication_required', 'authentication_required', '', Decline::ACTION_REQUIRED],
        ];
    }

    #[DataProvider('declines')]
    public function testDeclineClasses(string $code, string $declineCode, string $advice, string $class): void
    {
        $body = ['error' => array_filter(['type' => 'card_error', 'code' => $code, 'decline_code' => $declineCode, 'advice_code' => $advice, 'message' => 'Your card was declined.'])];
        $e = CardException::factory('Your card was declined.', 402, json_encode($body), $body, null, $code, $declineCode ?: null);
        self::assertSame($class, (new DeclineMapper())->map([], $e)->getClass());
    }

    public function testOtherErrorsAreNotStripes(): void
    {
        self::assertNull((new DeclineMapper())->map([], new \RuntimeException('x')));
    }

    public function testACheckoutThatNeedsTheCardSavesItOffSession(): void
    {
        $provider = $this->createStub(SavedCardRequirementInterface::class);
        $provider->method('requiresSavedCard')->willReturn(true);
        $plugin = new SaveCardForOffSession(new SavedCardRequirement([$provider]), new MitContext());
        $config = $this->createStub(StripeConfig::class);
        $payment = $this->getMockBuilder(QuotePayment::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()->onlyMethods(['getPayment'])->getMock();
        $quote->method('getPayment')->willReturn($payment);
        self::assertSame('off_session', $plugin->afterGetSetupFutureUsage($config, null, $quote));
        $payment->setAdditionalInformation('token', 'pm_SAVED');
        self::assertNull($plugin->afterGetSetupFutureUsage($config, null, $quote), 'a card saved at Stripe already');
        $mit = new MitContext();
        $during = new SaveCardForOffSession(new SavedCardRequirement([$provider]), $mit);
        $mit->run($this->subject([]), false, fn() => self::assertSame('on_session', $during->afterGetSetupFutureUsage($config, 'on_session', $quote)));
    }

    // ---- MitContext::AUTHORIZE_ONLY (waiverdamage's deposit card hold) -----------------------------------

    private function holdStrategy(StripeGateway $gateway, Flow $flow, MitContext $mit): StripeStrategy
    {
        $config = $this->createStub(StripeConfig::class);
        $config->method('getConfigData')->willReturn('1');
        $saver = $this->createStub(SubjectSaverInterface::class);
        $saver->method('supports')->willReturn(true);
        $om = $this->objectManager([Flow::class => $flow, StripeConfig::class => $config]);
        return new StripeStrategy($gateway, $om, $saver, $this->createStub(LoggerInterface::class), $mit);
    }

    private function holdSubject(array $more = []): Subject
    {
        return $this->subject($more + ['strategy' => 'stripe', 'stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1', MitContext::AUTHORIZE_ONLY => true]);
    }

    public function testAuthorizeOnlyAsksForAManualCaptureAndStashesWhenItRunsOut(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->expects($this->once())->method('chargeOffSession')
            ->with('cus_T1', 'pm_T1', 100.0, 'USD', $this->anything(), $this->anything(), 'sisub-7-2-55', 1, true)
            ->willReturn($this->intent([
                'id' => 'pi_HOLD', 'status' => 'requires_capture', 'capture_method' => 'manual', 'amount' => 10000,
                'latest_charge' => ['id' => 'ch_HOLD', 'object' => 'charge', 'payment_method_details' => ['card' => ['capture_before' => 1796000000]]],
            ]));
        $flow = new Flow();
        $mit = new MitContext();
        $s = $this->holdSubject();
        $strategy = $this->holdStrategy($gateway, $flow, $mit);
        $quote = $this->quote(100.0);
        $strategy->configureQuote($s, $quote);
        self::assertSame('true', $quote->getPayment()->getAdditionalInformation(StripeStrategy::AUTHORIZE_ONLY_FLAG), 'the order is marked authorise only (QuietWebhooksForAuthorizeOnly)');
        self::assertSame(1796000000, $s->getPaymentData()['stripe_pending']['capture_before']);
        self::assertSame(['payment_intent' => 'pi_HOLD'], $flow->creatingOrderFromCharge);

        $order = $this->createStub(\Magento\Sales\Api\Data\OrderInterface::class);
        $order->method('getIncrementId')->willReturn('000000901');
        $mit->run($s, true, function () use ($strategy, $s, $order) {
            $strategy->afterOrderPlaced($s, $order);
        }, [MitContext::AUTHORIZE_ONLY => true]);
        self::assertSame(gmdate('Y-m-d H:i:s', 1796000000), $mit->gatewayResult()['authorization_expires_at']);
        self::assertArrayNotHasKey('stripe_pending', $s->getPaymentData());
    }

    public function testAuthorizeOnlyRefusesAnIntentThatWasCaptured(): void
    {
        $gateway = $this->createStub(StripeGateway::class);
        $gateway->method('chargeOffSession')->willReturn($this->intent(['id' => 'pi_CAP', 'status' => 'succeeded', 'amount' => 10000]));
        $this->expectException(PaymentDeclinedException::class);
        $this->holdStrategy($gateway, new Flow(), new MitContext())->configureQuote($this->holdSubject(), $this->quote(100.0));
    }

    public function testAuthorizeOnlyNeverReusesACapturedCharge(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->method('retrievePaymentIntent')->willReturn($this->intent(['id' => 'pi_PREV', 'status' => 'requires_capture', 'capture_method' => 'automatic', 'amount' => 10000]));
        $gateway->expects($this->once())->method('chargeOffSession')
            ->willReturn($this->intent(['id' => 'pi_NEW', 'status' => 'requires_capture', 'capture_method' => 'manual', 'amount' => 10000, 'latest_charge' => null]));
        $s = $this->holdSubject(['stripe_pending' => ['reference' => 'sisub-7-2', 'id' => 'pi_PREV', 'amount' => 10000]]);
        $this->holdStrategy($gateway, new Flow(), new MitContext())->configureQuote($s, $this->quote(100.0));
        self::assertSame('pi_NEW', $s->getPaymentData()['stripe_pending']['id']);
        self::assertSame(0, $s->getPaymentData()['stripe_pending']['capture_before'], 'no charge, no expiry: the consumer falls back');
    }

    public function testCancelUnplacedCancelsAnAuthorisationOnly(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->expects($this->once())->method('cancelPaymentIntent')->with('pi_HOLD', 1)
            ->willReturn($this->intent(['id' => 'pi_HOLD', 'status' => 'canceled']));
        $flow = new Flow();
        $flow->creatingOrderFromCharge = ['payment_intent' => 'pi_HOLD'];
        $s = $this->holdSubject(['stripe_pending' => ['reference' => 'sisub-7-2', 'id' => 'pi_HOLD', 'amount' => 10000]]);
        $this->holdStrategy($gateway, $flow, new MitContext())->cancelUnplaced($s);
        self::assertNull($flow->creatingOrderFromCharge, 'a later order in this process is not recorded from it');
        self::assertArrayNotHasKey('stripe_pending', $s->getPaymentData());

        $charge = $this->createMock(StripeGateway::class);
        $charge->expects($this->never())->method('cancelPaymentIntent');
        $paid = $this->subject(['stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1', 'stripe_pending' => ['reference' => 'sisub-7-2', 'id' => 'pi_PAID', 'amount' => 3000]]);
        $this->holdStrategy($charge, new Flow(), new MitContext())->cancelUnplaced($paid);
        self::assertSame('pi_PAID', $paid->getPaymentData()['stripe_pending']['id'], 'a captured charge stays for reuse');
    }

    /** waiverdamage review M2: a charge whose order never came is refunded (captured) or cancelled (uncaptured) */
    public function testRefundUnplacedGivesTheMoneyBack(): void
    {
        $gateway = $this->createMock(StripeGateway::class);
        $gateway->method('retrievePaymentIntent')->willReturnCallback(fn(string $id) => $this->intent(['id' => $id, 'status' => $id === 'pi_PAID' ? 'succeeded' : 'requires_capture']));
        $gateway->expects($this->once())->method('refundPaymentIntent')->with('pi_PAID', 'sisub-7-2-refund-unplaced', 1);
        $gateway->expects($this->once())->method('cancelPaymentIntent')->with('pi_AUTH', 1)->willReturn($this->intent(['id' => 'pi_AUTH', 'status' => 'canceled']));
        $strategy = $this->holdStrategy($gateway, new Flow(), new MitContext());
        foreach (['pi_PAID', 'pi_AUTH'] as $id) {
            $s = $this->subject(['stripe_customer_id' => 'cus_T1', 'stripe_payment_method' => 'pm_T1', 'stripe_pending' => ['reference' => 'sisub-7-2', 'id' => $id, 'amount' => 3000]]);
            self::assertTrue($strategy->refundUnplaced($s), $id);
            self::assertArrayNotHasKey('stripe_pending', $s->getPaymentData(), $id);
        }
        self::assertTrue($strategy->refundUnplaced($this->subject([])), 'nothing taken: nothing to do');
    }

    public function testTheOrderOnlyAuthorisesInsideAnAuthorizeOnlyRun(): void
    {
        $mit = new MitContext();
        $plugin = new \SalesIgniter\Common\SubModules\Stripe\Plugin\AuthorizeOnlyStripe($mit);
        $invoicing = new \SalesIgniter\Common\SubModules\Stripe\Plugin\NoInvoiceForAuthorizeOnly($mit);
        $method = $this->createStub(\StripeIntegration\Payments\Model\PaymentMethod::class);
        $config = $this->createStub(StripeConfig::class);
        self::assertSame('authorize_capture', $plugin->afterGetConfigPaymentAction($method, 'authorize_capture'));
        self::assertTrue($invoicing->afterIsAutomaticInvoicingEnabled($config, true));
        $s = $this->holdSubject();
        $mit->run($s, true, function () use ($plugin, $invoicing, $method, $config) {
            self::assertSame('authorize', $plugin->afterGetConfigPaymentAction($method, 'authorize_capture'));
            self::assertFalse($invoicing->afterIsAutomaticInvoicingEnabled($config, true));
        }, [MitContext::AUTHORIZE_ONLY => true]);
        $mit->run($s, true, function () use ($plugin, $method) {
            self::assertSame('authorize_capture', $plugin->afterGetConfigPaymentAction($method, 'authorize_capture'), 'a plain off-session charge still captures');
        });
    }
}
