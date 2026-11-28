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
use Testo\Core\Exception\SkipTest;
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
            throw new SkipTest('STRIPE_SECRET_KEY is not set; the sandbox suite never runs without a test-mode key');
        }

        $credentials = new StripeCredentials(secretKey: $secretKey);

        if (!$credentials->isTestMode()) {
            throw new SkipTest('STRIPE_SECRET_KEY is not a test-mode key (sk_test_ or rk_test_); refusing to call live Stripe');
        }

        $factory = new Psr17Factory();
        $gateway = new StripeGateway(
            credentials: $credentials,
            transport: new Psr18Transport(client: new \GuzzleHttp\Client(['timeout' => 30, 'http_errors' => false])),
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
