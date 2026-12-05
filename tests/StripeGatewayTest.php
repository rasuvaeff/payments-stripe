<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Rasuvaeff\Payments\CaptureMethod;
use Rasuvaeff\Payments\CapturePaymentRequest;
use Rasuvaeff\Payments\ConfirmationMethod;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\CreateRefundRequest;
use Rasuvaeff\Payments\CustomerReference;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\IdempotencyConflictException;
use Rasuvaeff\Payments\JsonResponseDecoder;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PartialRefundCapability;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentOperationRequest;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderDeclinedException;
use Rasuvaeff\Payments\RedirectToUrl;
use Rasuvaeff\Payments\RefundReason;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\RefundState;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\RetrieveRefundRequest;
use Rasuvaeff\Payments\SandboxCapability;
use Rasuvaeff\Payments\ThreeDsCapability;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\Payments\WebhookCapability;
use Rasuvaeff\PaymentsStripe\ConfirmOnClient;
use Rasuvaeff\PaymentsStripe\Internal\StripeAmount;
use Rasuvaeff\PaymentsStripe\Internal\StripeProvider;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PaymentsStripe\Internal\StripeSchema;
use Rasuvaeff\PaymentsStripe\Internal\StripeVocabulary;
use Rasuvaeff\PaymentsStripe\StripeCredentials;
use Rasuvaeff\PaymentsStripe\StripeGateway;
use Rasuvaeff\PaymentsStripe\StripeGatewayConfig;
use Rasuvaeff\PaymentsTesting\CancelGatewayAssertions;
use Rasuvaeff\PaymentsTesting\CaptureGatewayAssertions;
use Rasuvaeff\PaymentsTesting\ConfirmGatewayAssertions;
use Rasuvaeff\PaymentsTesting\PaymentGatewayAssertions;
use Rasuvaeff\PaymentsTesting\RefundGatewayAssertions;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(StripeGateway::class)]
#[Covers(StripeAmount::class)]
#[Covers(StripeSchema::class)]
#[Covers(StripeResponseMapper::class)]
#[Covers(StripeProvider::class)]
#[Covers(StripeVocabulary::class)]
final class StripeGatewayTest
{
    public function createsPaymentWithStripeFormAndContract(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(transport: $transport);
        $request = new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_create'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture', kind: 'payment_method'),
            customer: new CustomerReference(id: 'customer-1', providerId: 'cus_fixture'),
            captureMethod: CaptureMethod::Manual,
            confirmationMethod: ConfirmationMethod::Automatic,
            description: 'Fixture order',
            metadata: ['order_id' => 42, 'paid' => false],
            idempotencyKey: 'idem_create',
        );
        $attempt = PaymentGatewayAssertions::assertCreatePayment(gateway: $gateway, request: $request);
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        $requestSent = $sent->last();
        parse_str((string) $requestSent->getBody(), $form);

        Assert::same($requestSent->getMethod(), 'POST');
        Assert::same((string) $requestSent->getUri(), 'https://api.stripe.com/v1/payment_intents');
        Assert::same($requestSent->getHeaderLine('Authorization'), 'Bearer sk_test_fixture');
        Assert::same($requestSent->getHeaderLine('Stripe-Version'), '2026-07-29.dahlia');
        Assert::same($requestSent->getHeaderLine('Idempotency-Key'), 'idem_create');
        Assert::same($form, [
            'amount' => '2599',
            'currency' => 'usd',
            'capture_method' => 'manual',
            'confirmation_method' => 'automatic',
            'payment_method' => 'pm_fixture',
            'confirm' => 'true',
            'customer' => 'cus_fixture',
            'description' => 'Fixture order',
            'metadata' => ['order_id' => '42', 'paid' => 'false'],
        ]);
        Assert::same($attempt->state, PaymentState::Succeeded);
        Assert::same($attempt->payment->id, 'pi_fixtureSucceeded');
        Assert::same($attempt->requestInfo->requestId, 'req_fixture');
        Assert::same($attempt->requestInfo->retryAfterSeconds, 3);
    }

    public function mapsRequiredActionAndFailure(): void
    {
        $transport = $this->transportReturning(
            $this->response('payment-intent-requires-action'),
            $this->response('payment-intent-failed'),
        );
        $gateway = $this->gateway(transport: $transport);
        $action = $gateway->createPayment(request: $this->createRequest(operation: 'op_action'));
        $failed = $gateway->createPayment(request: $this->createRequest(operation: 'op_failed'));
        verify(fn() => $transport->send(Arg::any()), times: 2);

        Assert::same($action->state, PaymentState::RequiresAction);
        Assert::instanceOf($action->nextAction, RedirectToUrl::class);
        Assert::same($action->nextAction->url, 'https://hooks.stripe.test/redirect/fixture');
        // A declined card leaves the intent in `requires_payment_method`: the
        // customer can pay it with another card, so the state stays recoverable
        // and the decline travels in the failure alongside it.
        Assert::same($failed->state, PaymentState::RequiresPaymentMethod);
        Assert::true($failed->state->canTransitionTo(PaymentState::Succeeded));
        Assert::same($failed->failure?->code, 'card_declined');
        Assert::same($failed->failure?->details, [
            'type' => 'card_error',
            'parameter' => 'payment_method',
            'decline_code' => 'generic_decline',
        ]);
    }

    /**
     * Stripe refuses a client-side confirmation of a manual intent ("All
     * payment attempts must be made using a secret key"), so the client
     * secret is not offered; confirmPayment() confirms it server-side
     * (review 2026-11-28, S-B4).
     */
    public function confirmsAManualIntentOnTheServerInsteadOfTheClient(): void
    {
        $transport = $this->transportReturning(
            $this->response('payment-intent-requires-confirmation-manual'),
            $this->response('payment-intent-succeeded'),
            $this->response('payment-intent-succeeded'),
        );
        $gateway = $this->gateway(transport: $transport);
        $created = $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_manual_confirmation'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
            confirmationMethod: ConfirmationMethod::Manual,
        ));

        Assert::same($created->state, PaymentState::Pending);
        Assert::null($created->nextAction);

        $confirmed = ConfirmGatewayAssertions::assertConfirmPaymentIdempotency(
            gateway: $gateway,
            request: new PaymentOperationRequest(
                operationId: new OperationId(value: 'op_confirm'),
                payment: $this->paymentReference(),
                idempotencyKey: 'idem_confirm',
            ),
        );
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 3);
        $confirm = $sent->last();

        Assert::same($confirmed->state, PaymentState::Succeeded);
        Assert::same($confirm->getMethod(), 'POST');
        Assert::same((string) $confirm->getUri(), 'https://api.stripe.com/v1/payment_intents/pi_fixtureSucceeded/confirm');
        Assert::same($confirm->getHeaderLine('Idempotency-Key'), 'idem_confirm');
        Assert::same((string) $confirm->getBody(), '');
    }

    /**
     * A server-side confirmation that needs the customer (3-D Secure) has to
     * tell Stripe where to send them back (#10).
     */
    public function sendsTheReturnUrlWhenTheCreateConfirms(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(transport: $transport);
        $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_return'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
            returnUrl: 'https://shop.test/orders/42/return?step=3ds',
            cancelUrl: 'https://shop.test/orders/42/cancel',
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::same($form, [
            'amount' => '2599',
            'currency' => 'usd',
            'capture_method' => 'automatic',
            'confirmation_method' => 'automatic',
            'payment_method' => 'pm_fixture',
            'confirm' => 'true',
            'return_url' => 'https://shop.test/orders/42/return?step=3ds',
        ]);
    }

    /**
     * Stripe refuses `return_url` on a create that does not confirm, so both
     * unconfirmed creates leave it out instead of failing a request that
     * carries one for the sake of other adapters.
     */
    #[DataProvider('unconfirmedCreateProvider')]
    public function leavesTheReturnUrlOutOfAnUnconfirmedCreate(string $fixture, ?PaymentMethodReference $paymentMethod, ConfirmationMethod $confirmationMethod): void
    {
        $transport = $this->transport($fixture);
        $gateway = $this->gateway(transport: $transport);
        $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_return'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: $paymentMethod,
            confirmationMethod: $confirmationMethod,
            returnUrl: 'https://shop.test/orders/42/return',
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::same($form['confirm'] ?? null, 'false');
        Assert::false(\array_key_exists('return_url', $form));
    }

    /** @return iterable<string, array{string, PaymentMethodReference|null, ConfirmationMethod}> */
    public static function unconfirmedCreateProvider(): iterable
    {
        yield 'deferred' => ['payment-intent-deferred', null, ConfirmationMethod::Automatic];
        yield 'manual confirmation' => ['payment-intent-requires-confirmation-manual', new PaymentMethodReference(id: 'pm_fixture'), ConfirmationMethod::Manual];
    }

    public function sendsTheReturnUrlWithAConfirmation(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(transport: $transport);
        $gateway->confirmPayment(new PaymentOperationRequest(
            operationId: new OperationId(value: 'op_confirm'),
            payment: $this->paymentReference(),
            returnUrl: 'https://shop.test/orders/42/return',
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::same($form, ['return_url' => 'https://shop.test/orders/42/return']);
    }

    /**
     * The operation request serves a cancellation too, and Stripe's cancel
     * endpoint has no `return_url`.
     */
    public function keepsTheReturnUrlOutOfACancellation(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(transport: $transport);
        $gateway->cancelPayment(new PaymentOperationRequest(
            operationId: new OperationId(value: 'op_cancel'),
            payment: $this->paymentReference(),
            returnUrl: 'https://shop.test/orders/42/return',
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::same((string) $sent->last()->getBody(), '');
    }

    public function exposesTheClientSecretWhenClientConfirmationRemains(): void
    {
        $transport = $this->transport('payment-intent-requires-confirmation');
        $gateway = $this->gateway(transport: $transport);
        $attempt = $gateway->createPayment(request: $this->createRequest(operation: 'op_client_confirmation'));

        Assert::same($attempt->state, PaymentState::Pending);
        Assert::instanceOf($attempt->nextAction, ConfirmOnClient::class);
        Assert::same($attempt->nextAction->clientSecret(), 'pi_fixtureConfirmation_secret_test');
        Assert::same($attempt->nextAction->type(), 'confirm_on_client');
    }

    public function refusesManualConfirmationInTheDeferredFlowBeforeAnyRequest(): void
    {
        $transport = Understudy::for(TransportInterface::class);

        try {
            $this->gateway(transport: $transport)->createPayment(request: new CreatePaymentRequest(
                operationId: new OperationId(value: 'op_deferred_manual'),
                amount: new Money(minorUnits: 2599, currency: 'USD'),
                confirmationMethod: ConfirmationMethod::Manual,
            ));
            Assert::fail('Expected the deferred manual flow to be refused');
        } catch (\InvalidArgumentException $exception) {
            Assert::same(
                $exception->getMessage(),
                'Stripe manual confirmation needs a payment method; the deferred flow is confirmed on the client',
            );
        }

        verify(fn() => $transport->send(Arg::any()), times: 0);
    }

    /**
     * `Money` counts ISO 4217 minor units; Stripe keeps ISK two-decimal, so
     * 5000 ISK goes out as 500000 and comes back as 5000
     * (https://docs.stripe.com/currencies#special-cases; review S-B1).
     */
    public function sendsAndReadsIskInStripesTwoDecimalForm(): void
    {
        $transport = $this->transport('payment-intent-isk-succeeded');
        $attempt = $this->gateway(transport: $transport)->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_isk'),
            amount: new Money(minorUnits: 5000, currency: 'ISK'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::same($form['amount'] ?? null, '500000');
        Assert::same($form['currency'] ?? null, 'isk');
        Assert::true($attempt->amount->equals(new Money(minorUnits: 5000, currency: 'ISK')));
        Assert::true($attempt->capturedAmount?->equals(new Money(minorUnits: 5000, currency: 'ISK')) ?? false);
    }

    #[DataProvider('unrepresentableAmountProvider')]
    public function refusesAnAmountStripeCannotRepresentBeforeAnyRequest(\Closure $call, string $message): void
    {
        $transport = Understudy::for(TransportInterface::class);

        try {
            $call($this->gateway(transport: $transport), $this->paymentReference());
            Assert::fail('Expected the amount to be refused');
        } catch (\InvalidArgumentException $exception) {
            Assert::same($exception->getMessage(), $message);
        }

        verify(fn() => $transport->send(Arg::any()), times: 0);
    }

    /** @return iterable<string, array{\Closure(StripeGateway, PaymentReference): mixed, string}> */
    public static function unrepresentableAmountProvider(): iterable
    {
        $amounts = [
            'KWD' => [new Money(minorUnits: 5124, currency: 'KWD'), 'Stripe accepts KWD amounts only in multiples of 10 minor units'],
            // MGA is two-decimal in ISO 4217 and zero-decimal at Stripe: a
            // fraction of an ariary has no Stripe amount.
            'MGA' => [new Money(minorUnits: 10050, currency: 'MGA'), 'Stripe charges MGA in whole units: minor units must be a multiple of 100'],
        ];

        foreach ($amounts as $currency => [$money, $message]) {
            yield $currency . ' create' => [static fn(StripeGateway $gateway): mixed => $gateway->createPayment(request: new CreatePaymentRequest(
                operationId: new OperationId(value: 'op_refused'),
                amount: $money,
                paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
            )), $message];
            yield $currency . ' capture' => [static fn(StripeGateway $gateway, PaymentReference $payment): mixed => $gateway->capturePayment(request: new CapturePaymentRequest(
                operationId: new OperationId(value: 'op_refused'),
                payment: $payment,
                amount: $money,
            )), $message];
            yield $currency . ' refund' => [static fn(StripeGateway $gateway, PaymentReference $payment): mixed => $gateway->createRefund(request: new CreateRefundRequest(
                operationId: new OperationId(value: 'op_refused'),
                payment: $payment,
                amount: $money,
            )), $message];
        }
    }

    /**
     * MGA is two-decimal in ISO 4217 but zero-decimal at Stripe: 100.00 MGA
     * (`Money(10000, 'MGA')`) goes out as `amount=100`, and Stripe's 100
     * comes back as 10000. Sent unconverted, Stripe would charge 10 000 MGA.
     */
    public function sendsAndReadsMgaInStripesZeroDecimalForm(): void
    {
        $transport = $this->transport('payment-intent-mga-succeeded');
        $attempt = $this->gateway(transport: $transport)->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_mga'),
            amount: new Money(minorUnits: 10000, currency: 'MGA'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::same($form['amount'] ?? null, '100');
        Assert::same($form['currency'] ?? null, 'mga');
        Assert::true($attempt->amount->equals(new Money(minorUnits: 10000, currency: 'MGA')));
        Assert::true($attempt->capturedAmount?->equals(new Money(minorUnits: 10000, currency: 'MGA')) ?? false);
    }

    /**
     * Any caller key reaches Stripe verbatim as `Idempotency-Key` on every
     * mutating call, and a create without one sends the key the core
     * generated on the request (core 0.3), so a retry of the same request
     * object is answered from the first.
     */
    #[Property(runs: 100)]
    public function propagatesTheIdempotencyKeyVerbatim(string $key, string $operation): void
    {
        Classify::cover(strlen($key) > 108, 'longer than PayPal allows', 5.0);
        $transport = $this->transportReturning(
            $this->response('payment-intent-succeeded'),
            $this->response('refund-succeeded'),
        );
        $gateway = $this->gateway(transport: $transport);

        if ($operation === 'create') {
            $gateway->createPayment(request: new CreatePaymentRequest(
                operationId: new OperationId(value: 'op_key'),
                amount: new Money(minorUnits: 100, currency: 'USD'),
                paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
                idempotencyKey: $key,
            ));
        } elseif ($operation === 'capture') {
            $gateway->capturePayment(request: new CapturePaymentRequest(
                operationId: new OperationId(value: 'op_key'),
                payment: $this->paymentReference(),
                idempotencyKey: $key,
            ));
        } elseif ($operation === 'confirm') {
            $gateway->confirmPayment(request: new PaymentOperationRequest(
                operationId: new OperationId(value: 'op_key'),
                payment: $this->paymentReference(),
                idempotencyKey: $key,
            ));
        } else {
            $gateway->cancelPayment(request: new PaymentOperationRequest(
                operationId: new OperationId(value: 'op_key'),
                payment: $this->paymentReference(),
                idempotencyKey: $key,
            ));
        }

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        Assert::same($sent->last()->getHeaderLine('Idempotency-Key'), $key);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function propagatesTheIdempotencyKeyVerbatimGenerators(): array
    {
        return [
            'key' => Gen::stringFrom('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_.:', 1, 255),
            'operation' => Gen::elements(['create', 'capture', 'confirm', 'cancel']),
        ];
    }

    public function sendsTheGeneratedKeyOfACreateWithoutOne(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $request = $this->createRequest(operation: 'op_generated_key');
        $this->gateway(transport: $transport)->createPayment(request: $request);
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::same($sent->last()->getHeaderLine('Idempotency-Key'), $request->idempotencyKey);
        Assert::same(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $request->idempotencyKey), 1);
    }

    public function sendsNoKeyOnACaptureWithoutOne(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $this->gateway(transport: $transport)->capturePayment(request: new CapturePaymentRequest(
            operationId: new OperationId(value: 'op_no_key'),
            payment: $this->paymentReference(),
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);

        Assert::false($sent->last()->hasHeader('Idempotency-Key'));
    }

    /**
     * Stripe reports what it has taken in `amount_received`; after a partial
     * capture it is less than `amount` (review S-B2, core 0.3 field).
     */
    public function mapsTheCapturedAmountApartFromTheAuthorizedOne(): void
    {
        $payload = json_decode(Fixture::read(name: 'payment-intent-succeeded'), associative: true);
        \assert(is_array($payload));
        $payload['amount_received'] = 1000;
        $attempt = $this->gateway(transport: $this->transportReturning(new Response(status: 200, body: json_encode($payload))))
            ->retrievePayment(request: new RetrievePaymentRequest(operationId: new OperationId(value: 'op_partial'), payment: $this->paymentReference()));

        Assert::true($attempt->amount->equals(new Money(minorUnits: 2599, currency: 'USD')));
        Assert::true($attempt->capturedAmount?->equals(new Money(minorUnits: 1000, currency: 'USD')) ?? false);
        unset($payload['amount_received']);
        Assert::null($this->gateway(transport: $this->transportReturning(new Response(status: 200, body: json_encode($payload))))
            ->retrievePayment(request: new RetrievePaymentRequest(operationId: new OperationId(value: 'op_absent'), payment: $this->paymentReference()))
            ->capturedAmount);
    }

    /**
     * The capture contract of payments-testing: a Succeeded capture reports
     * exactly the requested amount, a Pending or Failed one nothing, any
     * other state at most the requested amount in the same currency. Stripe's
     * `amount_received` after `POST /capture` satisfies it in each state a
     * capture can end in.
     */
    #[DataProvider('captureOutcomeProvider')]
    public function satisfiesTheCaptureContractInEveryOutcome(string $status, int $received, ?int $requested, PaymentState $state): void
    {
        $payload = json_decode(Fixture::read(name: 'payment-intent-succeeded'), associative: true);
        \assert(is_array($payload));
        $payload['status'] = $status;
        $payload['amount_received'] = $received;
        $responses = [new Response(status: 200, body: (string) json_encode($payload))];

        if ($requested !== null) {
            array_unshift($responses, $this->response(fixture: 'payment-intent-succeeded'));
        }

        $attempt = CaptureGatewayAssertions::assertCapturePayment(
            gateway: $this->gateway(transport: $this->transportReturning(...$responses)),
            request: new CapturePaymentRequest(
                operationId: new OperationId(value: 'op_capture_' . $status),
                payment: $this->paymentReference(),
                amount: $requested === null ? null : new Money(minorUnits: $requested, currency: 'USD'),
                idempotencyKey: 'idem_capture_' . $status,
            ),
        );

        Assert::same($attempt->state, $state);
        Assert::same($attempt->capturedAmount?->minorUnits, $received);
    }

    /** @return iterable<string, array{string, int, ?int, PaymentState}> */
    public static function captureOutcomeProvider(): iterable
    {
        yield 'full capture' => ['succeeded', 2599, null, PaymentState::Succeeded];
        yield 'partial capture' => ['succeeded', 1000, 1000, PaymentState::Succeeded];
        yield 'processing' => ['processing', 0, 1000, PaymentState::Processing];
        yield 'canceled' => ['canceled', 0, null, PaymentState::Canceled];
    }

    /**
     * `capturedAmount` is the gross captured amount: Stripe's
     * `amount_received` does not fall when the payment is refunded, and the
     * adapter does not subtract refunds either — a refunded payment was
     * still collected.
     */
    public function keepsTheGrossCapturedAmountAfterARefund(): void
    {
        $payload = json_decode(Fixture::read(name: 'payment-intent-succeeded'), associative: true);
        \assert(is_array($payload));
        $payload['latest_charge'] = ['id' => 'ch_refunded', 'object' => 'charge', 'amount_refunded' => 2599, 'refunded' => true];
        $attempt = $this->gateway(transport: $this->transportReturning(new Response(status: 200, body: json_encode($payload))))
            ->retrievePayment(request: new RetrievePaymentRequest(operationId: new OperationId(value: 'op_refunded'), payment: $this->paymentReference()));

        Assert::same($attempt->state, PaymentState::Succeeded);
        Assert::true($attempt->capturedAmount?->equals(new Money(minorUnits: 2599, currency: 'USD')) ?? false);
    }

    /**
     * A card declined while a create was confirming: Stripe answers 402 and
     * the intent exists. Its id and the decline code reach the caller, so the
     * same intent can be retried instead of creating a second one.
     */
    public function keepsTheIntentOfADeclinedConfirmingCreate(): void
    {
        $transport = $this->transportReturning(new Response(status: 402, body: '{"error":{"type":"card_error","code":"card_declined","decline_code":"insufficient_funds","message":"Your card has insufficient funds.","payment_intent":{"id":"pi_declined","status":"requires_payment_method"}}}'));

        try {
            $this->gateway(transport: $transport)->createPayment(request: $this->createRequest(operation: 'op_declined'));
            Assert::fail('Expected the decline to be raised');
        } catch (ProviderDeclinedException $exception) {
            Assert::same($exception->details['payment_intent'] ?? null, 'pi_declined');
            Assert::same($exception->details['decline_code'] ?? null, 'insufficient_funds');
        }
    }

    /**
     * Stripe answers a key reused with other parameters with
     * `idempotency_error`, and a key whose first request is still running
     * with 409 `idempotency_key_in_use` — the core classifies both as
     * `IdempotencyConflictException`, and only the code tells the retryable
     * one apart. The adapter passes Stripe's error through unchanged.
     */
    #[DataProvider('idempotencyConflictProvider')]
    public function surfacesStripeIdempotencyConflicts(int $status, string $body, ?string $code, ?string $type): void
    {
        $transport = $this->transportReturning(new Response(status: $status, body: $body));

        try {
            $this->gateway(transport: $transport)->capturePayment(request: new CapturePaymentRequest(
                operationId: new OperationId(value: 'op_capture_conflict'),
                payment: $this->paymentReference(),
                idempotencyKey: 'idem_capture_conflict',
            ));
            Assert::fail('Expected the idempotency conflict to be raised');
        } catch (IdempotencyConflictException $exception) {
            Assert::same($exception->providerCode, $code);
            Assert::same($exception->providerType, $type);
        }
    }

    /** @return iterable<string, array{int, string, ?string, ?string}> */
    public static function idempotencyConflictProvider(): iterable
    {
        yield 'key reused with other parameters' => [400, '{"error":{"type":"idempotency_error","message":"Keys for idempotent requests can only be used with the same parameters they were first used with."}}', null, 'idempotency_error'];
        yield 'first request still running' => [409, '{"error":{"type":"invalid_request_error","code":"idempotency_key_in_use","message":"There is currently another in-progress request using this Idempotent Key."}}', 'idempotency_key_in_use', 'invalid_request_error'];
    }

    public function reportsNoRateLimitRemainingBecauseStripeSendsNone(): void
    {
        $attempt = $this->gateway(transport: $this->transport('payment-intent-succeeded'))
            ->createPayment(request: $this->createRequest(operation: 'op_rate_limit'));

        Assert::null($attempt->requestInfo->rateLimitRemaining);
    }

    /**
     * The deferred flow: no payment method on the request, so Stripe is asked
     * to enable automatic payment methods and to leave the intent unconfirmed.
     * It parks in `requires_payment_method` — recoverable, not failed — and
     * still hands back the client secret the Payment Element needs, which is
     * the whole reason to create an intent this way.
     */
    public function createsADeferredIntentForClientSideMethodSelection(): void
    {
        $transport = $this->transport('payment-intent-deferred');
        $gateway = $this->gateway(transport: $transport);
        $attempt = $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_deferred'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::same($form, [
            'amount' => '2599',
            'currency' => 'usd',
            'capture_method' => 'automatic',
            'confirmation_method' => 'automatic',
            'automatic_payment_methods' => ['enabled' => 'true'],
            'confirm' => 'false',
        ]);
        Assert::same($attempt->state, PaymentState::RequiresPaymentMethod);
        Assert::instanceOf($attempt->nextAction, ConfirmOnClient::class);
        Assert::same($attempt->nextAction->clientSecret(), 'pi_fixtureDeferred_secret_test');
    }

    public function prefersASpecificNextActionOverTheClientSecret(): void
    {
        $body = str_replace(
            '"next_action"',
            '"client_secret":"pi_fixtureAction_secret_test","next_action"',
            Fixture::read(name: 'payment-intent-requires-action'),
        );
        $transport = $this->transportReturning(new Response(status: 200, body: $body));
        $gateway = $this->gateway(transport: $transport);
        $attempt = $gateway->createPayment(request: $this->createRequest(operation: 'op_action_with_secret'));

        Assert::instanceOf($attempt->nextAction, RedirectToUrl::class);
        Assert::same($attempt->nextAction->url, 'https://hooks.stripe.test/redirect/fixture');
    }

    public function doesNotExposeTheClientSecretAfterTerminalStates(): void
    {
        $body = str_replace(
            '"next_action"',
            '"client_secret":"pi_fixtureSucceeded_secret_test","next_action"',
            Fixture::read(name: 'payment-intent-succeeded'),
        );
        $transport = $this->transportReturning(new Response(status: 200, body: $body));
        $gateway = $this->gateway(transport: $transport);
        $attempt = $gateway->createPayment(request: $this->createRequest(operation: 'op_succeeded_with_secret'));

        Assert::same($attempt->state, PaymentState::Succeeded);
        Assert::null($attempt->nextAction);
    }

    public function omitsTheClientSecretActionWhenThePayloadCarriesNone(): void
    {
        $payload = json_decode(Fixture::read(name: 'payment-intent-requires-confirmation'));
        \assert($payload instanceof \stdClass);
        unset($payload->client_secret);
        $transport = $this->transportReturning(new Response(status: 200, body: json_encode($payload)));
        $gateway = $this->gateway(transport: $transport);
        $attempt = $gateway->createPayment(request: $this->createRequest(operation: 'op_pending_without_secret'));

        Assert::same($attempt->state, PaymentState::Pending);
        Assert::null($attempt->nextAction);
    }

    public function createsPartialRefundWithContract(): void
    {
        $transport = $this->transportReturning(
            $this->response('payment-intent-succeeded'),
            $this->response('refund-succeeded'),
        );
        $gateway = $this->gateway(transport: $transport);
        $request = new CreateRefundRequest(
            operationId: new OperationId(value: 'op_refund'),
            payment: $this->paymentReference(),
            amount: new Money(minorUnits: 1000, currency: 'USD'),
            reason: new RefundReason(value: 'requested_by_customer'),
            idempotencyKey: 'idem_refund',
        );
        $attempt = RefundGatewayAssertions::assertCreateRefund(gateway: $gateway, request: $request);
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 2);
        [$read, $refund] = $sent->all();
        parse_str((string) $refund->getBody(), $form);

        Assert::same($read->getMethod(), 'GET');
        Assert::same((string) $read->getUri(), 'https://api.stripe.com/v1/payment_intents/pi_fixtureSucceeded');
        Assert::same($refund->getMethod(), 'POST');

        Assert::same($form, [
            'payment_intent' => 'pi_fixtureSucceeded',
            'amount' => '1000',
            'reason' => 'requested_by_customer',
        ]);
        Assert::same($attempt->state, RefundState::Succeeded);
        Assert::same($attempt->actualAmount?->minorUnits, 1000);
    }

    /**
     * Stripe takes a refund `amount` in the currency of the charge and has no
     * currency of its own for it ("how much of this charge to refund",
     * https://docs.stripe.com/api/refunds/create). A refund requested in
     * another currency would move money in the payment currency — 1000 JPY
     * asked, $10.00 refunded — so it is refused after reading the intent and
     * before anything is posted.
     */
    public function refusesARefundInAnotherCurrencyBeforeMoneyMoves(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(transport: $transport);

        try {
            $gateway->createRefund(request: new CreateRefundRequest(
                operationId: new OperationId(value: 'op_refund_jpy'),
                payment: $this->paymentReference(),
                amount: new Money(minorUnits: 1000, currency: 'JPY'),
                idempotencyKey: 'idem_refund_jpy',
            ));
        } catch (\InvalidArgumentException $exception) {
            Assert::same($exception->getMessage(), 'Stripe refund currency JPY does not match the payment currency USD');
            $this->assertOnlyTheIntentWasRead(transport: $transport);

            return;
        }

        Assert::fail('Expected the refund to be refused');
    }

    /**
     * `amount_to_capture` is likewise in the intent's currency
     * (https://docs.stripe.com/api/payment_intents/capture): capturing
     * 500 EUR on a USD intent would silently capture $5.00.
     */
    public function refusesACaptureInAnotherCurrencyBeforeMoneyMoves(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(transport: $transport);

        try {
            $gateway->capturePayment(request: new CapturePaymentRequest(
                operationId: new OperationId(value: 'op_capture_eur'),
                payment: $this->paymentReference(),
                amount: new Money(minorUnits: 500, currency: 'EUR'),
                idempotencyKey: 'idem_capture_eur',
            ));
        } catch (\InvalidArgumentException $exception) {
            Assert::same($exception->getMessage(), 'Stripe capture currency EUR does not match the payment currency USD');
            $this->assertOnlyTheIntentWasRead(transport: $transport);

            return;
        }

        Assert::fail('Expected the capture to be refused');
    }

    /**
     * Without an amount Stripe refunds or captures the remainder in the
     * payment's own currency, so there is nothing to compare and no extra
     * read.
     */
    public function fullRefundAndCaptureSkipTheCurrencyRead(): void
    {
        $transport = $this->transportReturning(
            $this->response('refund-succeeded'),
            $this->response('payment-intent-succeeded'),
        );
        $gateway = $this->gateway(transport: $transport);
        $gateway->createRefund(request: new CreateRefundRequest(
            operationId: new OperationId(value: 'op_refund_full'),
            payment: $this->paymentReference(),
        ));
        $gateway->capturePayment(request: new CapturePaymentRequest(
            operationId: new OperationId(value: 'op_capture_full'),
            payment: $this->paymentReference(),
        ));

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 2);
        [$refund, $capture] = $sent->all();
        Assert::same($refund->getMethod(), 'POST');
        Assert::same((string) $refund->getUri(), 'https://api.stripe.com/v1/refunds');
        Assert::same($capture->getMethod(), 'POST');
    }

    private function assertOnlyTheIntentWasRead(TransportInterface $transport): void
    {
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        Assert::same($sent->last()->getMethod(), 'GET');
        Assert::same((string) $sent->last()->getUri(), 'https://api.stripe.com/v1/payment_intents/pi_fixtureSucceeded');
    }

    public function mapsFailedRefund(): void
    {
        $gateway = $this->gateway(transport: $this->transport('refund-failed'));
        $attempt = $gateway->createRefund(request: new CreateRefundRequest(
            operationId: new OperationId(value: 'op_refund_failed'),
            payment: $this->paymentReference(),
        ));

        Assert::same($attempt->state, RefundState::Failed);
        Assert::same($attempt->failure?->code, 'lost_or_stolen_card');
        Assert::null($attempt->actualAmount);
    }

    public function retrievesCapturesCancelsAndRetrievesRefund(): void
    {
        $transport = $this->transportReturning(
            $this->response('payment-intent-succeeded'),
            $this->response('payment-intent-succeeded'),
            $this->response('payment-intent-succeeded'),
            $this->response('payment-intent-succeeded'),
            $this->response('refund-succeeded'),
        );
        $gateway = $this->gateway(transport: $transport);
        $payment = $this->paymentReference();
        PaymentGatewayAssertions::assertRetrievePayment(
            gateway: $gateway,
            request: new RetrievePaymentRequest(
                operationId: new OperationId(value: 'op_retrieve'),
                payment: $payment,
            ),
        );
        CaptureGatewayAssertions::assertCapturePayment(
            gateway: $gateway,
            request: new CapturePaymentRequest(
                operationId: new OperationId(value: 'op_capture'),
                payment: $payment,
                amount: new Money(minorUnits: 2599, currency: 'USD'),
                idempotencyKey: 'idem_capture',
            ),
        );
        CancelGatewayAssertions::assertCancelPayment(
            gateway: $gateway,
            request: new PaymentOperationRequest(
                operationId: new OperationId(value: 'op_cancel'),
                payment: $payment,
                idempotencyKey: 'idem_cancel',
            ),
        );
        RefundGatewayAssertions::assertRetrieveRefund(
            gateway: $gateway,
            request: new RetrieveRefundRequest(
                operationId: new OperationId(value: 'op_refund_retrieve'),
                refund: new RefundReference(
                    provider: $gateway->provider(),
                    id: 're_fixtureSucceeded',
                    kind: 'refund',
                ),
            ),
        );

        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 5);
        [$retrieve, $currencyRead, $capture, $cancel, $refund] = $sent->all();

        Assert::same($retrieve->getMethod(), 'GET');
        Assert::same((string) $retrieve->getUri(), 'https://api.stripe.com/v1/payment_intents/pi_fixtureSucceeded');
        Assert::same($currencyRead->getMethod(), 'GET');
        Assert::same((string) $currencyRead->getUri(), 'https://api.stripe.com/v1/payment_intents/pi_fixtureSucceeded');
        Assert::same((string) $capture->getUri(), 'https://api.stripe.com/v1/payment_intents/pi_fixtureSucceeded/capture');
        Assert::same((string) $capture->getBody(), 'amount_to_capture=2599');
        Assert::same((string) $cancel->getUri(), 'https://api.stripe.com/v1/payment_intents/pi_fixtureSucceeded/cancel');
        Assert::same((string) $refund->getUri(), 'https://api.stripe.com/v1/refunds/re_fixtureSucceeded');
    }

    public function advertisesCapabilitiesByCredentialMode(): void
    {
        $testTransport = Understudy::for(TransportInterface::class);
        $test = PaymentGatewayAssertions::assertCapabilities(gateway: $this->gateway(transport: $testTransport));
        $liveTransport = Understudy::for(TransportInterface::class);
        $live = $this->gateway(
            transport: $liveTransport,
            credentials: new StripeCredentials(secretKey: 'sk_live_fixture'),
        )->capabilities();

        Assert::same(count($test->all()), 4);
        Assert::same(count($live->all()), 3);
        Assert::true($test->get(WebhookCapability::class)?->signatureRequired ?? false);
        Assert::same($test->get(ThreeDsCapability::class)?->versions, ['2']);
        Assert::null($test->get(PartialRefundCapability::class)?->maximumRefunds);
        Assert::same($test->get(SandboxCapability::class)?->environment, 'stripe_test');
        Assert::null($live->get(SandboxCapability::class));
        Understudy::unused($testTransport);
        Understudy::unused($liveTransport);
    }

    public function rejectsForeignReferencesBeforeTransport(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class);
        $gateway->createRefund(request: new CreateRefundRequest(
            operationId: new OperationId(value: 'op_bad'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'pay_wrong'),
        ));
    }

    public function honorsCustomEndpointAndManualConfirmation(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(
            transport: $transport,
            config: new StripeGatewayConfig(
                apiBaseUri: 'https://stripe.proxy.test',
                apiVersion: '2026-08-26.dahlia',
            ),
        );
        $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_manual'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
            confirmationMethod: ConfirmationMethod::Manual,
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::same((string) $sent->last()->getUri(), 'https://stripe.proxy.test/v1/payment_intents');
        Assert::same($sent->last()->getHeaderLine('Stripe-Version'), '2026-08-26.dahlia');
        Assert::same($form['confirm'] ?? null, 'false');
    }

    /**
     * Stripe's test-mode shortcuts (`pm_card_visa`, `pm_card_threeDSecure2Required`,
     * https://docs.stripe.com/testing#cards) carry underscores after the
     * prefix. Refusing them made the sandbox suite throw before its first
     * request; a stripe-mock run found it. The id goes into the form body only.
     */
    #[DataProvider('paymentMethodIdProvider')]
    public function acceptsStripeTestPaymentMethodShortcuts(string $id, bool $accepted): void
    {
        $transport = $this->transport('payment-intent-succeeded');

        try {
            $this->gateway(transport: $transport)->createPayment(request: new CreatePaymentRequest(
                operationId: new OperationId(value: 'op_pm_shortcut'),
                amount: new Money(minorUnits: 2599, currency: 'USD'),
                paymentMethod: new PaymentMethodReference(id: $id, kind: 'payment_method'),
            ));
        } catch (\InvalidArgumentException $exception) {
            Assert::false($accepted);
            Assert::same($exception->getMessage(), 'Stripe payment method must use a pm_ id and payment_method kind');
            Understudy::unused($transport);

            return;
        }

        Assert::true($accepted);
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);
        Assert::same($form['payment_method'] ?? null, $id);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function paymentMethodIdProvider(): iterable
    {
        yield 'live id' => ['pm_1PgafyB7WZ01zgkW', true];
        yield 'test shortcut' => ['pm_card_visa', true];
        yield 'camel-case shortcut' => ['pm_card_threeDSecure2Required', true];
        yield 'bare prefix' => ['pm_', false];
        yield 'double underscore' => ['pm__visa', false];
        yield 'trailing underscore' => ['pm_card_', false];
        yield 'trailing newline' => ["pm_card_visa\n", false];
        yield 'other prefix' => ['card_visa', false];
    }

    public function enforcesAllProviderSpecificReferenceGrammars(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        $gateway = $this->gateway(transport: $transport);
        $provider = $gateway->provider();
        $other = new \Rasuvaeff\Payments\PaymentProvider(value: 'other');
        $cases = [
            fn() => $gateway->createPayment(request: new CreatePaymentRequest(
                operationId: new OperationId(value: 'bad_pm'),
                amount: new Money(minorUnits: 1, currency: 'USD'),
                paymentMethod: new PaymentMethodReference(id: 'xpm_fixture'),
            )),
            fn() => $gateway->createPayment(request: new CreatePaymentRequest(
                operationId: new OperationId(value: 'bad_kind'),
                amount: new Money(minorUnits: 1, currency: 'USD'),
                paymentMethod: new PaymentMethodReference(id: 'pm_fixture', kind: 'card'),
            )),
            fn() => $gateway->createPayment(request: new CreatePaymentRequest(
                operationId: new OperationId(value: 'bad_customer'),
                amount: new Money(minorUnits: 1, currency: 'USD'),
                paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
                customer: new CustomerReference(id: 'customer', providerId: 'xcus_fixture'),
            )),
            fn() => $gateway->retrievePayment(request: new RetrievePaymentRequest(
                operationId: new OperationId(value: 'bad_retrieve'),
                payment: new PaymentReference(provider: $other, id: 'pi_fixture'),
            )),
            fn() => $gateway->capturePayment(request: new CapturePaymentRequest(
                operationId: new OperationId(value: 'bad_capture'),
                payment: new PaymentReference(provider: $provider, id: 'xpi_fixture'),
            )),
            fn() => $gateway->cancelPayment(request: new PaymentOperationRequest(
                operationId: new OperationId(value: 'bad_cancel'),
                payment: new PaymentReference(provider: $provider, id: 'pi_fixture', kind: 'charge'),
            )),
            fn() => $gateway->createRefund(request: new CreateRefundRequest(
                operationId: new OperationId(value: 'bad_reason'),
                payment: new PaymentReference(provider: $provider, id: 'pi_fixture'),
                reason: new RefundReason(value: 'other'),
            )),
            fn() => $gateway->retrieveRefund(request: new RetrieveRefundRequest(
                operationId: new OperationId(value: 'bad_refund'),
                refund: new RefundReference(provider: $provider, id: 'xre_fixture'),
            )),
        ];

        $rejected = 0;

        foreach ($cases as $case) {
            try {
                $case();
                Assert::fail('Expected provider-specific reference validation');
            } catch (\InvalidArgumentException) {
                ++$rejected;
            }
        }

        Assert::same($rejected, count($cases));
        Understudy::unused($transport);
    }

    public function preservesMetadataBoundaryValuesAndRejectsUnsafeOnes(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $this->gateway(transport: $transport)->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'metadata_boundaries'),
            amount: new Money(minorUnits: 1, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
            metadata: [str_repeat('k', 40) => str_repeat('v', 500), 'nothing' => null, 'yes' => true],
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::same($form['metadata'][str_repeat('k', 40)] ?? null, str_repeat('v', 500));
        Assert::same($form['metadata']['nothing'] ?? null, '');
        Assert::same($form['metadata']['yes'] ?? null, 'true');

        foreach ([
            ['' => 'value'],
            [str_repeat('k', 41) => 'value'],
            ['bad[key]' => 'value'],
            ['key' => str_repeat('v', 501)],
        ] as $metadata) {
            $rejecting = Understudy::for(TransportInterface::class);

            try {
                $this->gateway(transport: $rejecting)->createPayment(request: new CreatePaymentRequest(
                    operationId: new OperationId(value: 'bad_metadata'),
                    amount: new Money(minorUnits: 1, currency: 'USD'),
                    paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
                    metadata: $metadata,
                ));
                Assert::fail('Expected unsafe Stripe metadata rejection');
            } catch (\InvalidArgumentException) {
            }
            Understudy::unused($rejecting);
        }
    }

    public function omitsCustomerWhenTheReferenceCarriesNoProviderId(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(transport: $transport);
        $gateway->createPayment(request: new CreatePaymentRequest(
            operationId: new OperationId(value: 'op_no_provider_customer'),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
            customer: new CustomerReference(id: 'customer-1'),
        ));
        $sent = Arg::captor(RequestInterface::class);
        verify(fn() => $transport->send($sent->capture()), times: 1);
        parse_str((string) $sent->last()->getBody(), $form);

        Assert::false(array_key_exists('customer', $form));
    }

    public function acceptsAPaymentReferenceWithoutAKind(): void
    {
        $transport = $this->transport('payment-intent-succeeded');
        $gateway = $this->gateway(transport: $transport);
        $attempt = $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'op_no_kind'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'pi_fixtureSucceeded'),
        ));

        Assert::same($attempt->payment->id, 'pi_fixtureSucceeded');
    }

    public function rejectsAPaymentReferenceWithAForeignKind(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Stripe payment reference must use provider stripe, a pi_ id and payment_intent kind');
        $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'op_foreign_kind'),
            payment: new PaymentReference(provider: $gateway->provider(), id: 'pi_fixtureSucceeded', kind: 'charge'),
        ));
    }

    public function rejectsAnOtherwiseValidPaymentReferenceFromAnotherProvider(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Stripe payment reference must use provider stripe, a pi_ id and payment_intent kind');
        $gateway->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'op_foreign_provider'),
            payment: new PaymentReference(
                provider: new PaymentProvider(value: 'other'),
                id: 'pi_fixtureSucceeded',
                kind: 'payment_intent',
            ),
        ));
    }

    public function namesTheUnsupportedRefundReason(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Unsupported Stripe refund reason "other"');
        $gateway->createRefund(request: new CreateRefundRequest(
            operationId: new OperationId(value: 'op_bad_reason'),
            payment: $this->paymentReference(),
            reason: new RefundReason(value: 'other'),
        ));
    }

    public function acceptsARefundReferenceWithoutAKind(): void
    {
        $gateway = $this->gateway(transport: $this->transport('refund-succeeded'));
        $attempt = $gateway->retrieveRefund(request: new RetrieveRefundRequest(
            operationId: new OperationId(value: 'op_refund_no_kind'),
            refund: new RefundReference(provider: $gateway->provider(), id: 're_fixtureSucceeded'),
        ));

        Assert::same($attempt->refund->id, 're_fixtureSucceeded');
    }

    public function rejectsARefundReferenceWithAForeignKind(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Stripe refund reference must use provider stripe, a re_ id and refund kind');
        $gateway->retrieveRefund(request: new RetrieveRefundRequest(
            operationId: new OperationId(value: 'op_refund_foreign_kind'),
            refund: new RefundReference(provider: $gateway->provider(), id: 're_fixtureSucceeded', kind: 'charge'),
        ));
    }

    public function rejectsAnOtherwiseValidRefundReferenceFromAnotherProvider(): void
    {
        $transport = Understudy::for(TransportInterface::class);
        Understudy::strict($transport);
        $gateway = $this->gateway(transport: $transport);

        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Stripe refund reference must use provider stripe, a re_ id and refund kind');
        $gateway->retrieveRefund(request: new RetrieveRefundRequest(
            operationId: new OperationId(value: 'op_refund_foreign_provider'),
            refund: new RefundReference(
                provider: new PaymentProvider(value: 'other'),
                id: 're_fixtureSucceeded',
                kind: 'refund',
            ),
        ));
    }

    private function gateway(
        TransportInterface $transport,
        ?StripeCredentials $credentials = null,
        ?StripeGatewayConfig $config = null,
    ): StripeGateway {
        $factory = new Psr17Factory();

        return new StripeGateway(
            credentials: $credentials ?? new StripeCredentials(secretKey: 'sk_test_fixture'),
            transport: $transport,
            requestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new JsonResponseDecoder(),
            clock: new FixedClock(time: new \DateTimeImmutable('@1785686500')),
            config: $config,
        );
    }

    private function transport(string $fixture): TransportInterface
    {
        return $this->transportReturning($this->response(fixture: $fixture));
    }

    private function transportReturning(Response ...$responses): TransportInterface
    {
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns(...$responses);

        return $transport;
    }

    private function response(string $fixture): Response
    {
        return new Response(
            status: 200,
            headers: [
                'Request-Id' => 'req_fixture',
                'Stripe-Rate-Limit-Remaining' => '99',
                'Retry-After' => '3',
            ],
            body: Fixture::read(name: $fixture),
        );
    }

    private function createRequest(string $operation): CreatePaymentRequest
    {
        return new CreatePaymentRequest(
            operationId: new OperationId(value: $operation),
            amount: new Money(minorUnits: 2599, currency: 'USD'),
            paymentMethod: new PaymentMethodReference(id: 'pm_fixture'),
        );
    }

    private function paymentReference(): PaymentReference
    {
        return new PaymentReference(
            provider: $this->gateway(transport: Understudy::for(TransportInterface::class))->provider(),
            id: 'pi_fixtureSucceeded',
            kind: 'payment_intent',
        );
    }
}
