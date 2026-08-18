<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\PaymentsStripe\StripeCredentials;
use Rasuvaeff\PaymentsStripe\StripeGatewayFactory;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(StripeGatewayFactory::class)]
final class StripeGatewayFactoryTest
{
    public function wiresTheDefaultGatewayComposition(): void
    {
        $factory = new Psr17Factory();
        $client = new QueueHttpClient(new Response(status: 200, body: Fixture::read(name: 'payment-intent-succeeded')));
        $gateway = StripeGatewayFactory::create(
            credentials: new StripeCredentials(secretKey: 'sk_test_fixture'),
            client: $client,
            requestFactory: $factory,
            clock: new FixedClock(time: new \DateTimeImmutable('@1785686500')),
        );

        $attempt = $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_factory'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
            idempotencyKey: 'idem_factory',
        ));
        $sent = $client->requests[0];

        Assert::same($attempt->state, PaymentState::Succeeded);
        Assert::same($attempt->payment->id, 'pi_fixtureSucceeded');
        Assert::same($sent->getMethod(), 'POST');
        Assert::same((string) $sent->getUri(), 'https://api.stripe.com/v1/payment_intents');
        Assert::same($sent->getHeaderLine('Authorization'), 'Bearer sk_test_fixture');
        Assert::same($sent->getHeaderLine('Content-Type'), 'application/x-www-form-urlencoded');
        Assert::same($sent->getHeaderLine('Idempotency-Key'), 'idem_factory');
    }

    public function honorsACustomConfiguration(): void
    {
        $factory = new Psr17Factory();
        $client = new QueueHttpClient(new Response(status: 200, body: Fixture::read(name: 'payment-intent-succeeded')));
        $gateway = StripeGatewayFactory::create(
            credentials: new StripeCredentials(secretKey: 'sk_test_fixture'),
            client: $client,
            requestFactory: $factory,
            clock: new FixedClock(time: new \DateTimeImmutable('@1785686500')),
            config: new \Rasuvaeff\PaymentsStripe\StripeGatewayConfig(apiBaseUri: 'https://stripe.proxy.test'),
        );
        $gateway->retrievePayment(request: new \Rasuvaeff\Payments\RetrievePaymentRequest(
            operationId: new OperationId(value: 'op_factory_config'),
            payment: new \Rasuvaeff\Payments\PaymentReference(provider: $gateway->provider(), id: 'pi_fixtureSucceeded', kind: 'payment_intent'),
        ));

        Assert::same((string) $client->requests[0]->getUri(), 'https://stripe.proxy.test/v1/payment_intents/pi_fixtureSucceeded');
    }
}
