<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\PaymentsStripe\StripeCredentials;
use Rasuvaeff\PaymentsStripe\StripeGatewayFactory;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(StripeGatewayFactory::class)]
final class StripeGatewayFactoryTest
{
    public function wiresTheDefaultGatewayComposition(): void
    {
        $factory = new Psr17Factory();
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))->returns(new Response(status: 200, body: Fixture::read(name: 'payment-intent-succeeded')));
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
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: 1);
        $request = $sent->last();

        Assert::same($attempt->state, PaymentState::Succeeded);
        Assert::same($attempt->payment->id, 'pi_fixtureSucceeded');
        Assert::same($request->getMethod(), 'POST');
        Assert::same((string) $request->getUri(), 'https://api.stripe.com/v1/payment_intents');
        Assert::same($request->getHeaderLine('Authorization'), 'Bearer sk_test_fixture');
        Assert::same($request->getHeaderLine('Content-Type'), 'application/x-www-form-urlencoded');
        Assert::same($request->getHeaderLine('Idempotency-Key'), 'idem_factory');
    }

    public function honorsACustomConfiguration(): void
    {
        $factory = new Psr17Factory();
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))->returns(new Response(status: 200, body: Fixture::read(name: 'payment-intent-succeeded')));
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

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $client->sendRequest($sent->capture()), times: 1);

        Assert::same((string) $sent->last()->getUri(), 'https://stripe.proxy.test/v1/payment_intents/pi_fixtureSucceeded');
    }
}
