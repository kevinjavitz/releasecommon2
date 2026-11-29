<?php
declare(strict_types=1);

namespace SalesIgniter\Common\Test\Unit\Plugin\OffSession;

use Magento\Payment\Model\Method\Adapter;
use PHPUnit\Framework\TestCase;
use SalesIgniter\Common\Model\Payment\OffSession\ChargeSubjectInterface;
use SalesIgniter\Common\Model\Payment\OffSession\MitContext;
use SalesIgniter\Common\Plugin\OffSession\AuthorizeOnlyAdapter;

class AuthorizeOnlyAdapterTest extends TestCase
{
    private function action(MitContext $mit, string $storeAction): string
    {
        $plugin = new AuthorizeOnlyAdapter($mit);
        return (string)$plugin->afterGetConfigPaymentAction($this->createStub(Adapter::class), $storeAction);
    }

    public function testOutsideAnOffSessionChargeTheStoreActionStands(): void
    {
        $this->assertSame('authorize_capture', $this->action(new MitContext(), 'authorize_capture'));
    }

    public function testAnOffSessionChargeWithoutTheFlagStillCaptures(): void
    {
        $mit = new MitContext();
        $seen = $mit->run($this->createStub(ChargeSubjectInterface::class), true, fn () => $this->action($mit, 'authorize_capture'));
        $this->assertSame('authorize_capture', $seen);
    }

    public function testTheFlagTurnsAuthorizeCaptureIntoAuthorize(): void
    {
        $mit = new MitContext();
        $seen = $mit->run(
            $this->createStub(ChargeSubjectInterface::class),
            true,
            fn () => [$this->action($mit, 'authorize_capture'), $this->action($mit, 'authorize'), $this->action($mit, 'order')],
            [MitContext::AUTHORIZE_ONLY => true]
        );
        $this->assertSame(['authorize', 'authorize', 'order'], $seen);
        $this->assertFalse($mit->authorizesOnly(), 'the flag ends with run()');
        $this->assertSame('authorize_capture', $this->action($mit, 'authorize_capture'));
    }
}
