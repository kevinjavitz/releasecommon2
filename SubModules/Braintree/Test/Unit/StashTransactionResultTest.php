<?php
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Braintree\Test\Unit;

use Magento\Payment\Gateway\Http\TransferInterface;
use PHPUnit\Framework\TestCase;
use SalesIgniter\Common\Model\Payment\OffSession\ChargeSubjectInterface;
use SalesIgniter\Common\Model\Payment\OffSession\MitContext;
use SalesIgniter\Common\SubModules\Braintree\Plugin\StashTransactionResult;

class StashTransactionResultTest extends TestCase
{
    private const SALE = 'PayPal\\Braintree\\Gateway\\Http\\Client\\TransactionSale';

    protected function setUp(): void
    {
        if (!class_exists(self::SALE)) {
            self::markTestSkipped('PayPal_Braintree is not installed.');
        }
    }

    public function testASuccessfulAuthorisationStashesWhenItRunsOutInUtc(): void
    {
        $mit = new MitContext();
        $plugin = new StashTransactionResult($mit);
        $transaction = (object)[
            'processorResponseCode' => '1000',
            'status' => 'authorized',
            'gatewayRejectionReason' => null,
            'processorResponseText' => 'Approved',
            'authorizationExpiresAt' => new \DateTime('2026-12-02 20:24:29', new \DateTimeZone('Asia/Kathmandu')),
        ];
        $mit->run($this->createStub(ChargeSubjectInterface::class), true, function () use ($plugin, $transaction) {
            $plugin->afterPlaceRequest(
                $this->createStub(self::SALE),
                ['object' => (object)['success' => true, 'transaction' => $transaction]],
                $this->createStub(TransferInterface::class)
            );
        });

        $this->assertSame('2026-12-02 14:39:29', $mit->gatewayResult()['authorization_expires_at'] ?? null);
        $this->assertSame('authorized', $mit->gatewayResult()['status'] ?? null);
    }

    public function testNoExpiryNoKey(): void
    {
        $mit = new MitContext();
        $plugin = new StashTransactionResult($mit);
        $mit->run($this->createStub(ChargeSubjectInterface::class), true, function () use ($plugin) {
            $plugin->afterPlaceRequest(
                $this->createStub(self::SALE),
                ['object' => (object)['success' => true, 'transaction' => (object)['status' => 'submitted_for_settlement']]],
                $this->createStub(TransferInterface::class)
            );
        });

        $this->assertArrayNotHasKey('authorization_expires_at', $mit->gatewayResult());
    }
}
