<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests\Integration;

use Nyholm\Psr7\Factory\Psr17Factory;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\CreateRefundRequest;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\JsonResponseDecoder;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\Psr18Transport;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\RetrieveRefundRequest;
use Rasuvaeff\PaymentsStripe\StripeCredentials;
use Rasuvaeff\PaymentsStripe\StripeGateway;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;

#[Test]
#[CoversNothing]
final class StripeSandboxIntegrationTest
{
    private const string TEST_PAYMENT_METHOD = 'pm_card_visa';

    public function createsConfirmsAndRefundsATestModePayment(): void
    {
        $secretKey = \getenv('STRIPE_SECRET_KEY');

        if ($secretKey === false || $secretKey === '') {
            return;
        }

        $factory = new Psr17Factory();
        $gateway = new StripeGateway(
            credentials: new StripeCredentials(secretKey: (string) $secretKey),
            transport: new Psr18Transport(client: new \Nyholm\Psr7\Client()),
            requestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new JsonResponseDecoder(),
            clock: new SystemClock(),
        );

        $suffix = bin2hex(random_bytes(6));
        $created = $gateway->createPayment(new CreatePaymentRequest(
            operationId: new OperationId(value: 'it-create-' . $suffix),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: self::TEST_PAYMENT_METHOD),
            idempotencyKey: 'it-' . $suffix,
        ));

        Assert::same($created->payment->kind, 'payment_intent');
        Assert::true($created->rawStatus !== '');

        $retrieved = $gateway->retrievePayment(new RetrievePaymentRequest(
            operationId: new OperationId(value: 'it-retrieve-' . $suffix),
            payment: $created->payment,
        ));

        Assert::same($retrieved->payment->id, $created->payment->id);
        Assert::true($retrieved->state === PaymentState::Succeeded || $retrieved->state === PaymentState::Processing);

        if ($retrieved->state !== PaymentState::Succeeded) {
            return;
        }

        $refund = $gateway->createRefund(new CreateRefundRequest(
            operationId: new OperationId(value: 'it-refund-' . $suffix),
            payment: $retrieved->payment,
            idempotencyKey: 'it-refund-' . $suffix,
        ));

        Assert::same($refund->refund->kind, 'refund');

        $retrievedRefund = $gateway->retrieveRefund(new RetrieveRefundRequest(
            operationId: new OperationId(value: 'it-refund-get-' . $suffix),
            refund: $refund->refund,
        ));

        Assert::same($retrievedRefund->refund->id, $refund->refund->id);
    }
}
