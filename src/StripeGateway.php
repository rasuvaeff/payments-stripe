<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\JsonResponseDecoder;
use Rasuvaeff\Payments\RequestBuilderInterface;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\PaymentsContracts\CancelGatewayInterface;
use Rasuvaeff\PaymentsContracts\CapabilitySet;
use Rasuvaeff\PaymentsContracts\CaptureGatewayInterface;
use Rasuvaeff\PaymentsContracts\CapturePaymentRequest;
use Rasuvaeff\PaymentsContracts\ConfirmationMethod;
use Rasuvaeff\PaymentsContracts\CreatePaymentRequest;
use Rasuvaeff\PaymentsContracts\CreateRefundRequest;
use Rasuvaeff\PaymentsContracts\PartialRefundCapability;
use Rasuvaeff\PaymentsContracts\PaymentAttempt;
use Rasuvaeff\PaymentsContracts\PaymentGatewayInterface;
use Rasuvaeff\PaymentsContracts\PaymentOperationRequest;
use Rasuvaeff\PaymentsContracts\PaymentProvider;
use Rasuvaeff\PaymentsContracts\PaymentReference;
use Rasuvaeff\PaymentsContracts\ProviderRequestInfo;
use Rasuvaeff\PaymentsContracts\RefundAttempt;
use Rasuvaeff\PaymentsContracts\RefundGatewayInterface;
use Rasuvaeff\PaymentsContracts\RefundReference;
use Rasuvaeff\PaymentsContracts\RetrievePaymentRequest;
use Rasuvaeff\PaymentsContracts\RetrieveRefundRequest;
use Rasuvaeff\PaymentsContracts\SandboxCapability;
use Rasuvaeff\PaymentsContracts\ThreeDsCapability;
use Rasuvaeff\PaymentsContracts\WebhookCapability;
use Rasuvaeff\PaymentsStripe\Internal\StripeProvider;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PaymentsStripe\Internal\StripeVocabulary;

/**
 * Stripe PaymentIntent and refund gateway using provider-neutral contracts.
 *
 * @api
 */
final readonly class StripeGateway implements
    PaymentGatewayInterface,
    CaptureGatewayInterface,
    CancelGatewayInterface,
    RefundGatewayInterface
{
    private const array REFUND_REASONS = ['duplicate', 'fraudulent', 'requested_by_customer'];
    private const int METADATA_KEY_MAXIMUM_LENGTH = 40;
    private const int METADATA_VALUE_MAXIMUM_LENGTH = 500;

    private StripeGatewayConfig $config;
    private StripeResponseMapper $mapper;

    public function __construct(
        private StripeCredentials $credentials,
        private TransportInterface $transport,
        private RequestBuilderInterface $requestBuilder,
        private JsonResponseDecoder $responseDecoder,
        private ClockInterface $clock,
        ?StripeGatewayConfig $config = null,
    ) {
        $this->config = $config ?? new StripeGatewayConfig();
        $this->mapper = new StripeResponseMapper();
    }

    #[\Override]
    public function provider(): PaymentProvider
    {
        return StripeProvider::get();
    }

    #[\Override]
    public function capabilities(): CapabilitySet
    {
        $capabilities = [
            new WebhookCapability(signatureRequired: true),
            new ThreeDsCapability(versions: ['2']),
            new PartialRefundCapability(),
        ];

        if ($this->credentials->isTestMode()) {
            $capabilities[] = new SandboxCapability(environment: 'stripe_test');
        }

        return CapabilitySet::of(...$capabilities);
    }

    #[\Override]
    public function createPayment(CreatePaymentRequest $request): PaymentAttempt
    {
        $this->assertPaymentMethod(id: $request->paymentMethod->id, kind: $request->paymentMethod->kind);
        $data = [
            'amount' => $request->amount->minorUnits,
            'currency' => strtolower($request->amount->currency),
            StripeVocabulary::PAYMENT_METHOD => $request->paymentMethod->id,
            'capture_method' => $request->captureMethod->value,
            'confirmation_method' => $request->confirmationMethod->value,
            'confirm' => $request->confirmationMethod === ConfirmationMethod::Automatic ? 'true' : 'false',
        ];

        $customer = $request->customer;

        if ($customer instanceof \Rasuvaeff\PaymentsContracts\CustomerReference && $customer->providerId !== null) {
            $customerId = $customer->providerId;
            $this->assertCustomerId(id: $customerId);
            $data['customer'] = $customerId;
        }

        if ($request->description !== null) {
            $data['description'] = $request->description;
        }

        $data += $this->metadata(metadata: $request->metadata);
        [$payload, $requestInfo] = $this->send(
            method: 'POST',
            path: '/v1/payment_intents',
            data: $data,
            idempotencyKey: $request->idempotencyKey,
        );

        return $this->mapper->paymentAttempt(
            payload: $payload,
            operationId: $request->operationId,
            requestInfo: $requestInfo,
        );
    }

    #[\Override]
    public function retrievePayment(RetrievePaymentRequest $request): PaymentAttempt
    {
        $this->assertPaymentReference(reference: $request->payment);
        [$payload, $requestInfo] = $this->send(
            method: 'GET',
            path: '/v1/payment_intents/' . $request->payment->id,
        );

        return $this->mapper->paymentAttempt(
            payload: $payload,
            operationId: $request->operationId,
            requestInfo: $requestInfo,
        );
    }

    #[\Override]
    public function capturePayment(CapturePaymentRequest $request): PaymentAttempt
    {
        $this->assertPaymentReference(reference: $request->payment);
        $data = [];

        if ($request->amount instanceof \Rasuvaeff\PaymentsContracts\Money) {
            $data['amount_to_capture'] = $request->amount->minorUnits;
        }

        [$payload, $requestInfo] = $this->send(
            method: 'POST',
            path: '/v1/payment_intents/' . $request->payment->id . '/capture',
            data: $data,
            idempotencyKey: $request->idempotencyKey,
        );

        return $this->mapper->paymentAttempt(
            payload: $payload,
            operationId: $request->operationId,
            requestInfo: $requestInfo,
        );
    }

    #[\Override]
    public function cancelPayment(PaymentOperationRequest $request): PaymentAttempt
    {
        $this->assertPaymentReference(reference: $request->payment);
        [$payload, $requestInfo] = $this->send(
            method: 'POST',
            path: '/v1/payment_intents/' . $request->payment->id . '/cancel',
            idempotencyKey: $request->idempotencyKey,
        );

        return $this->mapper->paymentAttempt(
            payload: $payload,
            operationId: $request->operationId,
            requestInfo: $requestInfo,
        );
    }

    #[\Override]
    public function createRefund(CreateRefundRequest $request): RefundAttempt
    {
        $this->assertPaymentReference(reference: $request->payment);
        $data = [StripeVocabulary::PAYMENT_INTENT => $request->payment->id];

        if ($request->amount instanceof \Rasuvaeff\PaymentsContracts\Money) {
            $data['amount'] = $request->amount->minorUnits;
        }

        if ($request->reason instanceof \Rasuvaeff\PaymentsContracts\RefundReason) {
            $this->assertRefundReason(reason: $request->reason->value);
            $data['reason'] = $request->reason->value;
        }

        [$payload, $requestInfo] = $this->send(
            method: 'POST',
            path: '/v1/refunds',
            data: $data,
            idempotencyKey: $request->idempotencyKey,
        );

        return $this->mapper->refundAttempt(
            payload: $payload,
            operationId: $request->operationId,
            requestInfo: $requestInfo,
            fallbackPayment: $request->payment,
            requestedAmount: $request->amount,
        );
    }

    #[\Override]
    public function retrieveRefund(RetrieveRefundRequest $request): RefundAttempt
    {
        $this->assertRefundReference(reference: $request->refund);
        [$payload, $requestInfo] = $this->send(
            method: 'GET',
            path: '/v1/refunds/' . $request->refund->id,
        );

        return $this->mapper->refundAttempt(
            payload: $payload,
            operationId: $request->operationId,
            requestInfo: $requestInfo,
        );
    }

    /**
     * @param array<string, scalar|null> $data
     * @return array{array<string, mixed>, ProviderRequestInfo}
     */
    private function send(
        string $method,
        string $path,
        array $data = [],
        ?string $idempotencyKey = null,
    ): array {
        $request = $this->requestBuilder->build(
            method: $method,
            uri: $this->config->apiBaseUri . $path,
            data: $data,
            auth: $this->credentials->authentication(
                apiVersion: $this->config->apiVersion,
                idempotencyKey: $idempotencyKey,
            ),
        );
        $response = $this->transport->send(request: $request);
        $requestInfo = $this->mapper->requestInfo(response: $response, receivedAt: $this->clock->now());

        return [$this->responseDecoder->decode(response: $response), $requestInfo];
    }

    /**
     * @param array<string, scalar|null> $metadata
     * @return array<string, scalar|null>
     */
    private function metadata(array $metadata): array
    {
        $data = [];

        foreach ($metadata as $key => $value) {
            if (
                $key === ''
                || strlen($key) > self::METADATA_KEY_MAXIMUM_LENGTH
                || preg_match('/[\[\]\x00-\x1F\x7F]/', $key) === 1
            ) {
                throw new \InvalidArgumentException('Stripe metadata keys must be at most 40 bytes and cannot contain brackets');
            }

            $encoded = match (true) {
                $value === null => '',
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            };

            if (strlen($encoded) > self::METADATA_VALUE_MAXIMUM_LENGTH) {
                throw new \InvalidArgumentException('Stripe metadata values must be at most 500 bytes');
            }

            $data['metadata[' . $key . ']'] = $encoded;
        }

        return $data;
    }

    private function assertPaymentMethod(string $id, ?string $kind): void
    {
        if (
            ($kind !== null && $kind !== StripeVocabulary::PAYMENT_METHOD)
            || preg_match('/^' . preg_quote(StripeVocabulary::PAYMENT_METHOD_ID_PREFIX, '/') . '[A-Za-z0-9]+\z/', $id) !== 1
        ) {
            throw new \InvalidArgumentException('Stripe payment method must use a pm_ id and payment_method kind');
        }
    }

    private function assertPaymentReference(PaymentReference $reference): void
    {
        if (
            $reference->provider != StripeProvider::get()
            || ($reference->kind !== null && $reference->kind !== StripeVocabulary::PAYMENT_INTENT)
            || preg_match('/^' . preg_quote(StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, '/') . '[A-Za-z0-9]+\z/', $reference->id) !== 1
        ) {
            throw new \InvalidArgumentException('Stripe payment reference must use provider stripe, a pi_ id and payment_intent kind');
        }
    }

    private function assertRefundReference(RefundReference $reference): void
    {
        if (
            $reference->provider != StripeProvider::get()
            || ($reference->kind !== null && $reference->kind !== StripeVocabulary::REFUND)
            || preg_match('/^' . preg_quote(StripeVocabulary::REFUND_ID_PREFIX, '/') . '[A-Za-z0-9]+\z/', $reference->id) !== 1
        ) {
            throw new \InvalidArgumentException('Stripe refund reference must use provider stripe, a re_ id and refund kind');
        }
    }

    private function assertCustomerId(string $id): void
    {
        if (preg_match('/^' . preg_quote(StripeVocabulary::CUSTOMER_ID_PREFIX, '/') . '[A-Za-z0-9]+\z/', $id) !== 1) {
            throw new \InvalidArgumentException('Stripe customer reference must use a cus_ provider id');
        }
    }

    private function assertRefundReason(string $reason): void
    {
        if (!in_array($reason, self::REFUND_REASONS, true)) {
            throw new \InvalidArgumentException('Unsupported Stripe refund reason "' . $reason . '"');
        }
    }
}
