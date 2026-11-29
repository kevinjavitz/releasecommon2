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

    public function testValidationErrorCodesAreStashedThoughTheSdkHasNoIsset(): void
    {
        if (!class_exists('Braintree\\Result\\Error')) {
            self::markTestSkipped('The Braintree SDK is not installed.');
        }
        $mit = new MitContext();
        $plugin = new StashTransactionResult($mit);
        $class = 'Braintree\\Result\\Error';
        $result = new $class([
            'errors' => ['errors' => [], 'transaction' => ['errors' => [
                ['attribute' => 'payment_method_token', 'code' => '91518', 'message' => 'Payment method token is invalid.'],
            ]]],
            'message' => 'Payment method token is invalid.',
            'params' => [],
        ]);
        $mit->run($this->createStub(ChargeSubjectInterface::class), true, function () use ($plugin, $result) {
            $plugin->afterPlaceRequest($this->createStub(self::SALE), ['object' => $result], $this->createStub(TransferInterface::class));
        });

        $this->assertSame(['91518'], $mit->gatewayResult()['validation_codes'] ?? null);
        $this->assertSame('Payment method token is invalid.', $mit->gatewayResult()['message'] ?? null);
    }

    public function testASuccessfulSaleHasNoValidationCodes(): void
    {
        $mit = new MitContext();
        $plugin = new StashTransactionResult($mit);
        $mit->run($this->createStub(ChargeSubjectInterface::class), true, function () use ($plugin) {
            $plugin->afterPlaceRequest(
                $this->createStub(self::SALE),
                ['object' => (object)['success' => true, 'transaction' => (object)['status' => 'authorized']]],
                $this->createStub(TransferInterface::class)
            );
        });

        $this->assertArrayNotHasKey('validation_codes', $mit->gatewayResult());
    }
}
