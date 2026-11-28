<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\OpenApiContract\Contract;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\JsonResponseDecoder;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentException;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\RedirectToUrl;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\RefundState;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\RetrieveRefundRequest;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsStripe\Internal\StripeAmount;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PaymentsStripe\Internal\StripeSchema;
use Rasuvaeff\PaymentsStripe\StripeCredentials;
use Rasuvaeff\PaymentsStripe\StripeGateway;
use Rasuvaeff\PropertyTesting\OpenApi\NegativeResponseCaseArbitrary;
use Rasuvaeff\PropertyTesting\OpenApi\ResponseCaseArbitrary;
use Rasuvaeff\PropertyTesting\OpenApi\ResponseMaterializer;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

use function Rasuvaeff\Understudy\when;

/**
 * Acceptance fixture for rasuvaeff/property-testing-openapi#13: generated
 * provider responses drive the real PSR-18 decode -> map path. Valid cases
 * must map to the documented provider-neutral state; structurally invalid
 * cases must fail closed as MalformedResponseException instead of producing
 * a wrong state. The spec is the hand-minimized fixture in
 * fixtures/openapi/stripe-payments.json.
 */
#[Test]
#[Covers(StripeSchema::class)]
#[Covers(StripeResponseMapper::class)]
#[Covers(StripeAmount::class)]
final class OpenApiResponseContractTest
{
    private const string PAYMENT_OPERATION = 'GetPaymentIntentsIntent';

    private const string REFUND_OPERATION = 'GetRefundsRefund';

    /**
     * Fields the payload mapper never reads: `client_secret` is a secret
     * carrier handed to the client, and `object` is the Stripe type marker
     * this adapter identifies responses by operation instead. A contract
     * violation on one of them is invisible to the gateway.
     *
     * @var list<string>
     */
    private const array MAPPER_UNREAD_FIELDS = ['client_secret', 'object'];

    public function generatedPaymentIntentsMapToTheDocumentedState(): void
    {
        $contract = $this->contract();
        $operation = $contract->operation(self::PAYMENT_OPERATION);
        $factory = new Psr17Factory();
        $materializer = new ResponseMaterializer($factory, $factory);
        $arbitrary = (new ResponseCaseArbitrary())->forOperation($operation, 200);
        $seen = ['next action' => 0, 'client secret' => 0, 'failure' => 0];
        foreach (range(1, 60) as $seed) {
            $case = $arbitrary->generate(new Random($seed))->value;
            $response = $materializer->materialize($operation, $case);
            $contract->validateResponse(self::PAYMENT_OPERATION, $response)->assertValid();
            /** @var array{id: string, status: string, amount: int, currency: string, next_action?: array{redirect_to_url: array{url: string}}|null, client_secret?: string, last_payment_error?: array<string, string>|null} $body */
            $body = $case['body']['value'];

            $attempt = $this->gateway($response)->retrievePayment(request: new RetrievePaymentRequest(
                operationId: new OperationId(value: 'op_openapi'),
                payment: $this->paymentReference($body['id']),
            ));

            Assert::same($attempt->payment->id, $body['id']);
            Assert::same($attempt->state, StripeResponseMapper::paymentState(status: $body['status']));
            Assert::same($attempt->rawStatus, $body['status']);
            Assert::true($attempt->amount->equals(new Money(minorUnits: $body['amount'], currency: strtoupper($body['currency']))));
            if (($body['next_action'] ?? null) !== null) {
                Assert::instanceOf($attempt->nextAction, RedirectToUrl::class);
                Assert::same($attempt->nextAction->url, $body['next_action']['redirect_to_url']['url']);
                ++$seen['next action'];
            }
            $seen['client secret'] += array_key_exists('client_secret', $body) ? 1 : 0;
            $seen['failure'] += ($body['last_payment_error'] ?? null) !== null || $body['status'] === 'requires_payment_method' ? 1 : 0;
        }

        foreach ($seen as $label => $count) {
            Assert::true($count > 0, $label . ' never generated');
        }
    }

    public function generatedRefundsMapToTheDocumentedState(): void
    {
        $contract = $this->contract();
        $operation = $contract->operation(self::REFUND_OPERATION);
        $factory = new Psr17Factory();
        $materializer = new ResponseMaterializer($factory, $factory);
        $arbitrary = (new ResponseCaseArbitrary())->forOperation($operation, 200);
        foreach (range(1, 60) as $seed) {
            $case = $arbitrary->generate(new Random($seed))->value;
            $response = $materializer->materialize($operation, $case);
            $contract->validateResponse(self::REFUND_OPERATION, $response)->assertValid();
            /** @var array{id: string, status?: string|null, amount: int, currency: string, payment_intent: string} $body */
            $body = $case['body']['value'];

            $attempt = $this->gateway($response)->retrieveRefund(request: new RetrieveRefundRequest(
                operationId: new OperationId(value: 'op_openapi'),
                refund: $this->refundReference($body['id']),
            ));

            Assert::same($attempt->refund->id, $body['id']);
            Assert::same($attempt->state, StripeResponseMapper::refundState(status: $body['status'] ?? 'pending'));
            Assert::same($attempt->payment?->id, $body['payment_intent']);
        }
    }

    /**
     * The critical Stripe states, pinned as deterministic examples on top of
     * the random phase; each example must both conform to the minimized spec
     * and map to the exact provider-neutral outcome.
     *
     * @param array<string, mixed> $payload
     */
    #[DataProvider('criticalStateProvider')]
    public function criticalStatesArePinned(array $payload, PaymentState $state, ?string $failureCode, ?string $redirectUrl): void
    {
        $contract = $this->contract();
        $operation = $contract->operation(self::PAYMENT_OPERATION);
        $factory = new Psr17Factory();
        $response = (new ResponseMaterializer($factory, $factory))->materialize($operation, [
            'operationKey' => self::PAYMENT_OPERATION,
            'status' => 200,
            'headers' => [],
            'body' => ['mediaType' => 'application/json', 'encoding' => 'json', 'value' => $payload],
            'misuse' => null,
        ]);
        $contract->validateResponse(self::PAYMENT_OPERATION, $response)->assertValid();

        $attempt = $this->gateway($response)->retrievePayment(request: new RetrievePaymentRequest(
            operationId: new OperationId(value: 'op_openapi'),
            payment: $this->paymentReference('pi_openapifixture'),
        ));

        Assert::same($attempt->state, $state);
        Assert::same($attempt->failure?->code, $failureCode);
        if ($redirectUrl !== null) {
            Assert::instanceOf($attempt->nextAction, RedirectToUrl::class);
            Assert::same($attempt->nextAction->url, $redirectUrl);
        }
    }

    public static function criticalStateProvider(): iterable
    {
        $base = ['id' => 'pi_openapifixture', 'object' => 'payment_intent', 'amount' => 2599, 'currency' => 'usd', 'created' => 1785686400];
        yield 'requires_payment_method synthesizes a failure' => [$base + ['status' => 'requires_payment_method'], PaymentState::RequiresPaymentMethod, 'payment_method_required', null];
        yield 'declined card keeps the decline code' => [$base + ['status' => 'requires_payment_method', 'last_payment_error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds']], PaymentState::RequiresPaymentMethod, 'card_declined', null];
        yield 'requires_action carries the redirect' => [$base + ['status' => 'requires_action', 'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'https://hooks0/redirect']]], PaymentState::RequiresAction, null, 'https://hooks0/redirect'];
        yield 'succeeded with an optional client secret' => [$base + ['status' => 'succeeded', 'client_secret' => 'pi_openapifixture_secret_openapifixture'], PaymentState::Succeeded, null, null];
        yield 'processing without optional branches' => [$base + ['status' => 'processing'], PaymentState::Processing, null, null];
    }

    #[DataProvider('refundStateProvider')]
    public function criticalRefundStatesArePinned(?string $status, RefundState $state): void
    {
        $contract = $this->contract();
        $operation = $contract->operation(self::REFUND_OPERATION);
        $factory = new Psr17Factory();
        $payload = ['id' => 're_openapifixture', 'object' => 'refund', 'amount' => 2599, 'currency' => 'usd', 'created' => 1785686400, 'payment_intent' => 'pi_openapifixture'];
        if ($status !== null) {
            $payload['status'] = $status;
        }
        $response = (new ResponseMaterializer($factory, $factory))->materialize($operation, [
            'operationKey' => self::REFUND_OPERATION,
            'status' => 200,
            'headers' => [],
            'body' => ['mediaType' => 'application/json', 'encoding' => 'json', 'value' => $payload],
            'misuse' => null,
        ]);
        $contract->validateResponse(self::REFUND_OPERATION, $response)->assertValid();

        $attempt = $this->gateway($response)->retrieveRefund(request: new RetrieveRefundRequest(
            operationId: new OperationId(value: 'op_openapi'),
            refund: $this->refundReference('re_openapifixture'),
        ));

        Assert::same($attempt->state, $state);
    }

    public static function refundStateProvider(): iterable
    {
        yield 'succeeded' => ['succeeded', RefundState::Succeeded];
        yield 'failed' => ['failed', RefundState::Failed];
        yield 'absent status defaults to pending' => [null, RefundState::Pending];
    }

    /**
     * Fields the mapper may never read for a given payload shape: the
     * `object` marker is not verified at all, an undocumented `status` maps
     * forward-compatibly, and `client_secret` is read only beside a present
     * `next_action` — as a string, never as a pattern. A violation on one
     * of them can reach the gateway invisible, which the dedicated
     * permissive test pins; every other field must fail closed.
     */
    #[DataProvider('rejectedCategoryProvider')]
    public function structurallyInvalidResponsesFailClosed(string $method): void
    {
        $contract = $this->contract();
        $operation = $contract->operation(self::PAYMENT_OPERATION);
        $factory = new Psr17Factory();
        $materializer = new ResponseMaterializer($factory, $factory);
        /** @var \Rasuvaeff\PropertyTesting\ArbitraryInterface<array{operationKey: string, status: int, headers: array<string, string|list<string>>, body: null|array{mediaType: string, encoding: 'json'|'raw', value: mixed}, misuse: null|array{kind: non-empty-string, location: string, name: string}}> $arbitrary */
        $arbitrary = (new NegativeResponseCaseArbitrary())->{$method}($operation, 200);
        foreach (range(1, 15) as $seed) {
            $case = $arbitrary->generate(new Random($seed))->value;
            $response = $materializer->materialize($operation, $case);

            Assert::false($contract->validateResponse(self::PAYMENT_OPERATION, $response)->isValid());

            try {
                $this->gateway($response)->retrievePayment(request: new RetrievePaymentRequest(
                    operationId: new OperationId(value: 'op_openapi'),
                    payment: $this->paymentReference('pi_openapifixture'),
                ));
                Assert::true(
                    in_array($case['misuse']['name'] ?? null, self::MAPPER_UNREAD_FIELDS, strict: true),
                    message: 'Expected the malformed payload to fail closed, got a mapped attempt for misuse ' . json_encode($case['misuse']),
                );
            } catch (MalformedResponseException) {
                Assert::true(actual: true);
            }
        }
    }

    public static function rejectedCategoryProvider(): iterable
    {
        yield 'missing required field' => ['missingRequiredForOperation'];
        yield 'type mismatch' => ['typeMismatchForOperation'];
        yield 'boundary (negative amount)' => ['boundaryMismatchForOperation'];
        yield 'id pattern' => ['patternMismatchForOperation'];
        yield 'malformed JSON' => ['malformedJsonForOperation'];
    }

    public function anUndeclaredErrorStatusRaisesTheProviderException(): void
    {
        $contract = $this->contract();
        $operation = $contract->operation(self::PAYMENT_OPERATION);
        $factory = new Psr17Factory();
        $case = (new NegativeResponseCaseArbitrary())->undeclaredStatusForOperation($operation, 200)->generate(new Random(3))->value;
        $response = (new ResponseMaterializer($factory, $factory))->materialize($operation, $case);

        Assert::false($contract->validateResponse(self::PAYMENT_OPERATION, $response)->isValid());

        try {
            $this->gateway($response)->retrievePayment(request: new RetrievePaymentRequest(
                operationId: new OperationId(value: 'op_openapi'),
                payment: $this->paymentReference('pi_openapifixture'),
            ));
            Assert::true(actual: false, message: 'Expected a provider exception for status ' . $case['status']);
        } catch (PaymentException $exception) {
            Assert::false($exception instanceof MalformedResponseException);
        }
    }

    /**
     * The mapper is deliberately forward-compatible where Stripe evolves: an
     * undocumented `status` maps to the recoverable Pending state, and the
     * unread `object` marker is not verified — whatever the generated valid
     * `status` spells, the attempt maps by it. The contract oracle still
     * proves every payload invalid — this pins the divergence instead of
     * hiding it. Splitting by the generator's chosen field, not by a seed,
     * keeps the pin intact when the generator's seed mapping moves again.
     */
    public function enumAndObjectMarkerViolationsAreMappedPermissively(): void
    {
        $contract = $this->contract();
        $operation = $contract->operation(self::PAYMENT_OPERATION);
        $factory = new Psr17Factory();
        $materializer = new ResponseMaterializer($factory, $factory);
        $arbitrary = (new NegativeResponseCaseArbitrary())->enumMismatchForOperation($operation, 200);

        $sawStatus = false;
        $sawMarker = false;
        foreach (range(1, 15) as $seed) {
            $case = $arbitrary->generate(new Random($seed))->value;
            $response = $materializer->materialize($operation, $case);

            Assert::false($contract->validateResponse(self::PAYMENT_OPERATION, $response)->isValid());

            $attempt = $this->gateway($response)->retrievePayment(request: new RetrievePaymentRequest(
                operationId: new OperationId(value: 'op_openapi'),
                payment: $this->paymentReference('pi_openapifixture'),
            ));
            $name = $case['misuse']['name'] ?? null;
            if ($name === 'status') {
                $sawStatus = true;
                Assert::same($attempt->state, PaymentState::Pending);
            } elseif ($name === 'object') {
                $sawMarker = true;
            }
        }
        Assert::true($sawStatus, message: 'The generator produced no undocumented-status case over 15 seeds');
        Assert::true($sawMarker, message: 'The generator produced no object-marker case over 15 seeds');
    }

    private function contract(): Contract
    {
        return Contract::fromFile(__DIR__ . '/../fixtures/openapi/stripe-payments.json');
    }

    private function gateway(ResponseInterface $response): StripeGateway
    {
        $factory = new Psr17Factory();
        $transport = Understudy::for(TransportInterface::class);
        when(fn() => $transport->send(Arg::any()))->returns($response);

        return new StripeGateway(
            credentials: new StripeCredentials(secretKey: 'sk_test_fixture'),
            transport: $transport,
            requestBuilder: new FormRequestBuilder(requestFactory: $factory, streamFactory: $factory),
            responseDecoder: new JsonResponseDecoder(),
            clock: new FixedClock(time: new \DateTimeImmutable('@1785686500')),
        );
    }

    private function paymentReference(string $id): PaymentReference
    {
        return new PaymentReference(provider: $this->gateway(new \Nyholm\Psr7\Response())->provider(), id: $id, kind: 'payment_intent');
    }

    private function refundReference(string $id): RefundReference
    {
        return new RefundReference(provider: $this->gateway(new \Nyholm\Psr7\Response())->provider(), id: $id, kind: 'refund');
    }
}
