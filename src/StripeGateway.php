<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\CancelGatewayInterface;
use Rasuvaeff\Payments\CapabilitySet;
use Rasuvaeff\Payments\CaptureGatewayInterface;
use Rasuvaeff\Payments\CapturePaymentRequest;
use Rasuvaeff\Payments\ConfirmationMethod;
use Rasuvaeff\Payments\ConfirmGatewayInterface;
use Rasuvaeff\Payments\CreatePaymentRequest;
use Rasuvaeff\Payments\CreateRefundRequest;
use Rasuvaeff\Payments\CustomerReference;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\PartialRefundCapability;
use Rasuvaeff\Payments\PaymentAttempt;
use Rasuvaeff\Payments\PaymentGatewayInterface;
use Rasuvaeff\Payments\PaymentMethodReference;
use Rasuvaeff\Payments\PaymentOperationRequest;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\ProviderRequestInfo;
use Rasuvaeff\Payments\RefundAttempt;
use Rasuvaeff\Payments\RefundGatewayInterface;
use Rasuvaeff\Payments\RefundReason;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\RequestBuilderInterface;
use Rasuvaeff\Payments\ResponseDecoderInterface;
use Rasuvaeff\Payments\RetrievePaymentRequest;
use Rasuvaeff\Payments\RetrieveRefundRequest;
use Rasuvaeff\Payments\SandboxCapability;
use Rasuvaeff\Payments\ThreeDsCapability;
use Rasuvaeff\Payments\TransportInterface;
use Rasuvaeff\Payments\WebhookCapability;
use Rasuvaeff\PaymentsStripe\Internal\StripeAmount;
use Rasuvaeff\PaymentsStripe\Internal\StripeProvider;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PaymentsStripe\Internal\StripeSchema;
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
    ConfirmGatewayInterface,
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
        private ResponseDecoderInterface $responseDecoder,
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
        $paymentMethod = $request->paymentMethod;
        $data = [
            'amount' => StripeAmount::toWire(money: $request->amount),
            'currency' => strtolower($request->amount->currency),
            'capture_method' => $request->captureMethod->value,
            'confirmation_method' => $request->confirmationMethod->value,
        ];

        if ($paymentMethod instanceof PaymentMethodReference) {
            $this->assertPaymentMethod(id: $paymentMethod->id, kind: $paymentMethod->kind);
            $data[StripeVocabulary::PAYMENT_METHOD] = $paymentMethod->id;
            $data['confirm'] = $request->confirmationMethod === ConfirmationMethod::Automatic ? 'true' : 'false';
        } else {
            $this->assertDeferredConfirmation(method: $request->confirmationMethod);
            $data['automatic_payment_methods[enabled]'] = 'true';
            $data['confirm'] = 'false';
        }

        // Stripe takes return_url only on a call that confirms the intent and
        // refuses it otherwise, so an unconfirmed create (the deferred flow, a
        // manual-confirmation create) leaves it out: the browser passes it to
        // Stripe.js, or confirmPayment() sends it.
        if ($request->returnUrl !== null && $data['confirm'] === 'true') {
            $data['return_url'] = $request->returnUrl;
        }

        $customer = $request->customer;

        if ($customer instanceof CustomerReference && $customer->providerId !== null) {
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

        if ($request->amount instanceof Money) {
            $wireAmount = StripeAmount::toWire(money: $request->amount);
            $this->assertPaymentCurrency(payment: $request->payment, amount: $request->amount, operation: 'capture');
            $data['amount_to_capture'] = $wireAmount;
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

    /**
     * Confirms an intent created with {@see ConfirmationMethod::Manual} and a
     * payment method. Stripe requires such an intent to be confirmed with the
     * secret key (https://docs.stripe.com/api/payment_intents/create#create_payment_intent-confirmation_method),
     * so the browser's client secret cannot do it.
     */
    #[\Override]
    public function confirmPayment(PaymentOperationRequest $request): PaymentAttempt
    {
        $this->assertPaymentReference(reference: $request->payment);
        [$payload, $requestInfo] = $this->send(
            method: 'POST',
            path: '/v1/payment_intents/' . $request->payment->id . '/confirm',
            data: $request->returnUrl !== null ? ['return_url' => $request->returnUrl] : [],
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

        if ($request->amount instanceof Money) {
            $wireAmount = StripeAmount::toWire(money: $request->amount);
            $this->assertPaymentCurrency(payment: $request->payment, amount: $request->amount, operation: 'refund');
            $data['amount'] = $wireAmount;
        }

        if ($request->reason instanceof RefundReason) {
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
     * Stripe takes `amount_to_capture` and a refund `amount` in the currency
     * of the PaymentIntent (https://docs.stripe.com/api/payment_intents/capture,
     * https://docs.stripe.com/api/refunds/create; a refund's optional
     * `currency` is for refunds without a PaymentIntent). An amount in another
     * currency would move money in the payment's currency — 1000 JPY asked,
     * $10.00 refunded — so the intent is read first and a mismatch is refused
     * before anything is posted. A currency never changes after the intent is
     * created, so the read cannot race the write.
     */
    private function assertPaymentCurrency(PaymentReference $payment, Money $amount, string $operation): void
    {
        [$payload] = $this->send(method: 'GET', path: '/v1/payment_intents/' . $payment->id);
        $intent = StripeSchema::parse(schema: StripeSchema::paymentIntent(), payload: $payload, what: 'PaymentIntent');
        $currency = StripeResponseMapper::money(payload: $intent)->currency;

        if ($currency !== $amount->currency) {
            throw new \InvalidArgumentException(
                'Stripe ' . $operation . ' currency ' . $amount->currency . ' does not match the payment currency ' . $currency,
            );
        }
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

    /**
     * Only reached when the caller supplied a payment method. Omitting it is
     * the deferred flow: Stripe creates the intent with
     * `automatic_payment_methods` enabled and no method attached, parks it in
     * `requires_payment_method`, and the Payment Element collects the method
     * client-side against the returned client secret. Such an intent cannot be
     * confirmed server-side, so `confirm` is forced off.
     */
    private function assertPaymentMethod(string $id, ?string $kind): void
    {
        if (
            ($kind !== null && $kind !== StripeVocabulary::PAYMENT_METHOD)
            // Underscore-separated words admit the test-mode shortcuts
            // (`pm_card_visa`); the id only ever reaches the form body.
            || preg_match('/^' . preg_quote(StripeVocabulary::PAYMENT_METHOD_ID_PREFIX, '/') . '[A-Za-z0-9]+(?:_[A-Za-z0-9]+)*\z/', $id) !== 1
        ) {
            throw new \InvalidArgumentException('Stripe payment method must use a pm_ id and payment_method kind');
        }
    }

    /**
     * A deferred intent (no payment method) is confirmed by Stripe.js with
     * the client secret, which Stripe refuses for `confirmation_method=manual`
     * ("All payment attempts must be made using a secret key"), and there is
     * no payment method for {@see confirmPayment()} to confirm with. Created
     * anyway, the intent could never be paid.
     */
    private function assertDeferredConfirmation(ConfirmationMethod $method): void
    {
        if ($method === ConfirmationMethod::Manual) {
            throw new \InvalidArgumentException(
                'Stripe manual confirmation needs a payment method; the deferred flow is confirmed on the client',
            );
        }
    }

    private function assertPaymentReference(PaymentReference $reference): void
    {
        if (
            $reference->provider->value !== StripeProvider::get()->value
            || ($reference->kind !== null && $reference->kind !== StripeVocabulary::PAYMENT_INTENT)
            || preg_match('/^' . preg_quote(StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, '/') . '[A-Za-z0-9]+\z/', $reference->id) !== 1
        ) {
            throw new \InvalidArgumentException('Stripe payment reference must use provider stripe, a pi_ id and payment_intent kind');
        }
    }

    private function assertRefundReference(RefundReference $reference): void
    {
        if (
            $reference->provider->value !== StripeProvider::get()->value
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
        if (!in_array($reason, self::REFUND_REASONS, strict: true)) {
            throw new \InvalidArgumentException('Unsupported Stripe refund reason "' . $reason . '"');
        }
    }
}
