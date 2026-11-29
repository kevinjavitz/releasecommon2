<?php
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Stripe\Test\Unit;

use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use SalesIgniter\Common\SubModules\Stripe\Plugin\QuietWebhooksForAuthorizeOnly;
use StripeIntegration\Payments\Helper\Webhooks;

/**
 * Which of the Stripe module's webhooks an authorise-only off-session order (waiverdamage's deposit card hold) keeps
 * from the module; proven on the Stripe test account by waiverdamage's CardHoldStripeOnSandboxTest::testWebhooks*.
 */
#[AllowMockObjectsWithoutExpectations]
class QuietWebhooksForAuthorizeOnlyTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(Webhooks::class)) {
            $this->markTestSkipped('stripe/stripe-payments is not installed here');
        }
    }

    public static function cases(): array
    {
        return [
            'authorisation recorded again' => ['charge.succeeded', true, 'processing', false, true],
            'authorisation, an ordinary Stripe order' => ['charge.succeeded', false, 'processing', false, false],
            'capture after the owner invoiced' => ['charge.captured', true, 'processing', true, true],
            'capture made in the Dashboard, nothing invoiced' => ['charge.captured', true, 'processing', false, false],
            'capture on an ordinary order' => ['charge.captured', false, 'processing', true, false],
            'cancel after a release' => ['payment_intent.canceled', true, Order::STATE_CANCELED, false, true],
            'cancel of a closed order' => ['payment_intent.canceled', true, Order::STATE_CLOSED, true, true],
            'authorisation ran out while open' => ['payment_intent.canceled', true, 'processing', false, false],
            'cancel on an ordinary order' => ['payment_intent.canceled', false, Order::STATE_CANCELED, false, false],
        ];
    }

    #[DataProvider('cases')]
    public function testWhatIsLeftToTheOwner(string $type, bool $authorizeOnly, string $state, bool $invoiced, bool $skipped): void
    {
        $order = $this->order($authorizeOnly, $state, $invoiced);
        $ran = false;
        $result = $this->plugin($order)->aroundProcess(new \stdClass(), function () use (&$ran) {
            $ran = true;
            return 'module';
        }, ['id' => 'evt_1', 'type' => $type], ['id' => 'ch_1']);

        self::assertSame(!$skipped, $ran, $skipped ? 'left to the owner' : 'handled by the module');
        self::assertSame($skipped ? null : 'module', $result);
    }

    public function testOtherEventsAreNotEvenLookedUp(): void
    {
        $om = $this->createMock(ObjectManagerInterface::class);
        $om->expects($this->never())->method('get');
        $plugin = new QuietWebhooksForAuthorizeOnly($om, $this->createStub(LoggerInterface::class));
        self::assertSame('module', $plugin->aroundProcess(new \stdClass(), fn() => 'module', ['id' => 'evt_2', 'type' => 'charge.refunded'], []));
    }

    public function testAnEventWhoseOrderIsNotFoundGoesToTheModule(): void
    {
        $helper = $this->createStub(Webhooks::class);
        $helper->method('loadOrderFromEvent')->willThrowException(new \RuntimeException('no Order #'));
        $om = $this->createStub(ObjectManagerInterface::class);
        $om->method('get')->willReturn($helper);
        $plugin = new QuietWebhooksForAuthorizeOnly($om, $this->createStub(LoggerInterface::class));
        self::assertSame('module', $plugin->aroundProcess(new \stdClass(), fn() => 'module', ['id' => 'evt_3', 'type' => 'charge.succeeded'], []));
    }

    private function plugin(Order $order): QuietWebhooksForAuthorizeOnly
    {
        $helper = $this->createStub(Webhooks::class);
        $helper->method('loadOrderFromEvent')->willReturn($order);
        $om = $this->createMock(ObjectManagerInterface::class);
        $om->expects($this->once())->method('get')->with('StripeIntegration\\Payments\\Helper\\Webhooks')->willReturn($helper);

        return new QuietWebhooksForAuthorizeOnly($om, $this->createStub(LoggerInterface::class));
    }

    private function order(bool $authorizeOnly, string $state, bool $invoiced): Order
    {
        $payment = $this->createPartialMock(Payment::class, ['getMethod', 'getAdditionalInformation']);
        $payment->method('getMethod')->willReturn('stripe_payments');
        $payment->method('getAdditionalInformation')->willReturnCallback(
            static fn($key = null) => $key === 'sicommon_authorize_only' && $authorizeOnly ? 'true' : null
        );
        $order = $this->createPartialMock(Order::class, ['getPayment', 'hasInvoices', 'getState', 'getIncrementId']);
        $order->method('getPayment')->willReturn($payment);
        $order->method('hasInvoices')->willReturn($invoiced);
        $order->method('getState')->willReturn($state);
        $order->method('getIncrementId')->willReturn('000000902');

        return $order;
    }
}
