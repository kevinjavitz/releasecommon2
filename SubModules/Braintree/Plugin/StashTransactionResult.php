<?php
/**
 * Copyright © SalesIgniter. All rights reserved.
 * See https://rentalbookingsoftware.com/license.html for license details.
 */
declare(strict_types=1);

namespace SalesIgniter\Common\SubModules\Braintree\Plugin;

use Magento\Payment\Gateway\Http\TransferInterface;
use PayPal\Braintree\Gateway\Http\Client\TransactionSale;
use SalesIgniter\Common\Model\Payment\OffSession\MitContext;

/**
 * During a merchant-initiated charge, keep Braintree's raw result (processor response code, gateway
 * rejection reason, status) for the decline classifier: the module turns a decline into a generic
 * message.
 */
class StashTransactionResult
{
    /** @var MitContext */
    private $context;

    public function __construct(MitContext $context)
    {
        $this->context = $context;
    }

    public function afterPlaceRequest(TransactionSale $subject, array $response, TransferInterface $transfer): array
    {
        if (!$this->context->isActive()) {
            return $response;
        }
        $object = $response['object'] ?? null;
        $stash = ['gateway' => 'braintree'];
        if (is_object($object)) {
            $transaction = $object->transaction ?? null;
            if ($transaction !== null) {
                $stash['code'] = (string)($transaction->processorResponseCode ?? '');
                $stash['status'] = (string)($transaction->status ?? '');
                $stash['gateway_rejection'] = (string)($transaction->gatewayRejectionReason ?? '');
                $stash['text'] = (string)($transaction->processorResponseText ?? '');
                // when the authorisation runs out (waiverdamage's deposit card hold renews before it); UTC
                $expires = $transaction->authorizationExpiresAt ?? null;
                if ($expires instanceof \DateTimeInterface) {
                    $stash['authorization_expires_at'] = (new \DateTimeImmutable('@' . $expires->getTimestamp()))->format('Y-m-d H:i:s');
                }
            }
            if (isset($object->message)) {
                $stash['message'] = (string)$object->message;
            }
            // validation errors (a sale refused before any transaction): their codes, read through __get because the
            // SDK's Error\Validation has no __isset (`??` and isset() never see them); waiverdamage reads them
            $codes = [];
            try {
                $errors = $object->errors ?? null;
                if (is_object($errors) && method_exists($errors, 'deepAll')) {
                    foreach ((array)$errors->deepAll() as $error) {
                        $code = is_object($error) ? (string)$error->code : '';
                        if ($code !== '') {
                            $codes[] = $code;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $codes = [];
            }
            if ($codes) {
                $stash['validation_codes'] = array_values(array_unique($codes));
            }
            $stash['success'] = (bool)($object->success ?? false);
        }
        $this->context->stashGatewayResult($stash);
        return $response;
    }
}
