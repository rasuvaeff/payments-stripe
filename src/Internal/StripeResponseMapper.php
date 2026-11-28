<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Internal;

use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\Money;
use Rasuvaeff\Payments\NextAction;
use Rasuvaeff\Payments\OperationId;
use Rasuvaeff\Payments\PaymentAttempt;
use Rasuvaeff\Payments\PaymentFailure;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\PaymentState;
use Rasuvaeff\Payments\ProviderRequestInfo;
use Rasuvaeff\Payments\RedirectToUrl;
use Rasuvaeff\Payments\RefundAttempt;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\RefundState;
use Rasuvaeff\Payments\UseSdk;
use Rasuvaeff\PaymentsStripe\ConfirmOnClient;

/**
 * @internal
 */
final readonly class StripeResponseMapper
{
    /**
     * @param array<string, mixed> $payload
     */
    public function paymentAttempt(
        array $payload,
        OperationId $operationId,
        ProviderRequestInfo $requestInfo,
    ): PaymentAttempt {
        try {
            return $this->buildPaymentAttempt(payload: $payload, operationId: $operationId, requestInfo: $requestInfo);
        } catch (\InvalidArgumentException $exception) {
            throw self::malformed(exception: $exception);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function refundAttempt(
        array $payload,
        OperationId $operationId,
        ProviderRequestInfo $requestInfo,
        ?PaymentReference $fallbackPayment = null,
        ?Money $requestedAmount = null,
    ): RefundAttempt {
        try {
            return $this->buildRefundAttempt(
                payload: $payload,
                operationId: $operationId,
                requestInfo: $requestInfo,
                fallbackPayment: $fallbackPayment,
                requestedAmount: $requestedAmount,
            );
        } catch (\InvalidArgumentException $exception) {
            throw self::malformed(exception: $exception);
        }
    }

    /**
     * A core value object refused a provider value (an oversized id, a
     * malformed URL, an empty client secret). Only MalformedResponseException
     * is terminal for the webhook pipeline and tells a caller the provider
     * answered something this adapter cannot represent.
     */
    public static function malformed(\InvalidArgumentException $exception): MalformedResponseException
    {
        return new MalformedResponseException(
            'Stripe response contains a value the payment contract rejects: ' . $exception->getMessage(),
            previous: $exception,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildPaymentAttempt(
        array $payload,
        OperationId $operationId,
        ProviderRequestInfo $requestInfo,
    ): PaymentAttempt {
        $id = StripePayload::string(payload: $payload, key: 'id');
        $this->assertId(id: $id, prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');
        $status = StripePayload::string(payload: $payload, key: 'status');
        $amount = self::money(payload: $payload);
        $createdAt = self::timestamp(payload: $payload, key: 'created');
        $updatedAt = $requestInfo->receivedAt < $createdAt ? $createdAt : $requestInfo->receivedAt;

        return new PaymentAttempt(
            operationId: $operationId,
            provider: StripeProvider::get(),
            payment: new PaymentReference(provider: StripeProvider::get(), id: $id, kind: StripeVocabulary::PAYMENT_INTENT),
            amount: $amount,
            state: self::paymentState(status: $status),
            rawStatus: $status,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            requestInfo: $requestInfo,
            failure: $this->paymentFailure(payload: $payload, status: $status),
            nextAction: $this->nextAction(payload: $payload, state: self::paymentState(status: $status)),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function buildRefundAttempt(
        array $payload,
        OperationId $operationId,
        ProviderRequestInfo $requestInfo,
        ?PaymentReference $fallbackPayment,
        ?Money $requestedAmount,
    ): RefundAttempt {
        $id = StripePayload::string(payload: $payload, key: 'id');
        $this->assertId(id: $id, prefix: StripeVocabulary::REFUND_ID_PREFIX, name: 'Stripe refund id');
        $status = StripePayload::nullableString(payload: $payload, key: 'status') ?? 'pending';
        $amount = self::money(payload: $payload);

        // The gateway checked the requested currency against the intent
        // before the call, so a refund answered in another one means Stripe
        // and the adapter disagree about the payment. Saying so names the
        // refund; letting the core's RefundAttempt guard throw instead would
        // read as "nothing happened" after money moved, and a pending refund
        // would record the requested currency without a word.
        if ($requestedAmount instanceof Money && $requestedAmount->currency !== $amount->currency) {
            throw new MalformedResponseException(
                'Stripe refund ' . $id . ' is in ' . $amount->currency . ', not the requested ' . $requestedAmount->currency,
            );
        }

        $payment = $this->paymentReference(payload: $payload, fallback: $fallbackPayment);
        $createdAt = self::timestamp(payload: $payload, key: 'created');
        $updatedAt = $requestInfo->receivedAt < $createdAt ? $createdAt : $requestInfo->receivedAt;
        $state = self::refundState(status: $status);

        return new RefundAttempt(
            operationId: $operationId,
            provider: StripeProvider::get(),
            refund: new RefundReference(provider: StripeProvider::get(), id: $id, kind: StripeVocabulary::REFUND),
            payment: $payment,
            requestedAmount: $requestedAmount ?? $amount,
            actualAmount: $state === RefundState::Succeeded ? $amount : null,
            state: $state,
            rawStatus: $status,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            requestInfo: $requestInfo,
            failure: $this->refundFailure(payload: $payload, status: $status),
        );
    }

    public function requestInfo(ResponseInterface $response, \DateTimeImmutable $receivedAt): ProviderRequestInfo
    {
        $requestId = trim($response->getHeaderLine('Request-Id'));

        return new ProviderRequestInfo(
            receivedAt: $receivedAt,
            requestId: $requestId !== '' ? $requestId : null,
            retryAfterSeconds: $this->nonNegativeHeader(response: $response, name: 'Retry-After'),
        );
    }

    /**
     * `requires_payment_method` maps to {@see PaymentState::RequiresPaymentMethod},
     * never to `Failed`. Stripe returns a declined intent to that status and
     * the customer may pay it with another card, so the same intent can still
     * reach `succeeded`; `Failed` is terminal and would model a recoverable
     * decline as the end of the payment.
     *
     * Any unrecognised status maps to `Pending` — never to a terminal state,
     * and never to `Succeeded`.
     */
    public static function paymentState(string $status): PaymentState
    {
        return match ($status) {
            StripeVocabulary::STATUS_CANCELED => PaymentState::Canceled,
            StripeVocabulary::STATUS_PROCESSING => PaymentState::Processing,
            StripeVocabulary::STATUS_REQUIRES_ACTION => PaymentState::RequiresAction,
            StripeVocabulary::STATUS_REQUIRES_CAPTURE => PaymentState::RequiresCapture,
            StripeVocabulary::STATUS_REQUIRES_PAYMENT_METHOD => PaymentState::RequiresPaymentMethod,
            StripeVocabulary::STATUS_SUCCEEDED => PaymentState::Succeeded,
            default => PaymentState::Pending,
        };
    }

    public static function refundState(string $status): RefundState
    {
        return match ($status) {
            StripeVocabulary::STATUS_SUCCEEDED => RefundState::Succeeded,
            StripeVocabulary::STATUS_FAILED => RefundState::Failed,
            StripeVocabulary::STATUS_CANCELED => RefundState::Canceled,
            default => RefundState::Pending,
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function money(array $payload): Money
    {
        return StripeAmount::fromWire(
            amount: StripePayload::integer(payload: $payload, key: 'amount'),
            currency: strtoupper(StripePayload::string(payload: $payload, key: 'currency')),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function timestamp(array $payload, string $key): \DateTimeImmutable
    {
        $timestamp = StripePayload::integer(payload: $payload, key: $key);

        if ($timestamp < 0) {
            throw new MalformedResponseException('Stripe response timestamp cannot be negative');
        }

        return new \DateTimeImmutable('@' . $timestamp);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function paymentFailure(array $payload, string $status): ?PaymentFailure
    {
        $error = StripePayload::nullableObject(payload: $payload, key: 'last_payment_error');

        if ($error === null) {
            return $status === StripeVocabulary::STATUS_REQUIRES_PAYMENT_METHOD
                ? new PaymentFailure(code: 'payment_method_required')
                : null;
        }

        $code = $this->optionalString(payload: $error, key: 'code')
            ?? $this->optionalString(payload: $error, key: 'decline_code')
            ?? 'payment_failed';
        $message = $this->optionalString(payload: $error, key: 'message');
        $type = $this->optionalString(payload: $error, key: 'type');
        $parameter = $this->optionalString(payload: $error, key: 'param');
        $declineCode = $this->optionalString(payload: $error, key: 'decline_code');
        $details = [];

        foreach (['type' => $type, 'parameter' => $parameter, 'decline_code' => $declineCode] as $key => $value) {
            if ($value !== null) {
                $details[$key] = $value;
            }
        }

        return new PaymentFailure(
            code: $code,
            message: $message,
            retryable: in_array($type, ['api_error', 'rate_limit_error'], strict: true),
            details: $details,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function refundFailure(array $payload, string $status): ?PaymentFailure
    {
        if ($status !== StripeVocabulary::STATUS_FAILED) {
            return null;
        }

        $reason = StripePayload::nullableString(payload: $payload, key: 'failure_reason') ?? 'refund_failed';

        return new PaymentFailure(code: $reason);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function nextAction(array $payload, PaymentState $state): ?NextAction
    {
        $nextAction = StripePayload::nullableObject(payload: $payload, key: 'next_action');

        if ($nextAction !== null) {
            return $this->specificAction(nextAction: $nextAction);
        }

        if (
            !in_array($state, [PaymentState::Pending, PaymentState::RequiresAction, PaymentState::RequiresPaymentMethod], strict: true)
        ) {
            return null;
        }

        // Stripe refuses a client-side confirmation of a manual intent: it is
        // confirmed with the secret key through confirmPayment().
        if (($payload['confirmation_method'] ?? null) === 'manual') {
            return null;
        }

        $clientSecret = StripePayload::nullableString(payload: $payload, key: 'client_secret');

        return $clientSecret !== null ? new ConfirmOnClient(clientSecret: $clientSecret) : null;
    }

    /**
     * @param array<string, mixed> $nextAction
     * @return RedirectToUrl|UseSdk
     */
    private function specificAction(array $nextAction): NextAction
    {
        $type = StripePayload::string(payload: $nextAction, key: 'type');
        $details = StripePayload::nullableObject(payload: $nextAction, key: $type) ?? [];

        if ($type === 'redirect_to_url') {
            return new RedirectToUrl(url: StripePayload::string(payload: $details, key: 'url'));
        }

        /** @var array<string, scalar|null> $safe */
        $safe = ['type' => $type];

        foreach (array_keys($details) as $key) {
            if (
                (
                    is_string($details[$key])
                    || is_int($details[$key])
                    || is_float($details[$key])
                    || is_bool($details[$key])
                    || $details[$key] === null
                )
                && preg_match('/secret|token|key/i', $key) !== 1
            ) {
                $safe[$key] = $details[$key];
            }
        }

        return new UseSdk(sdkName: 'stripe', payload: $safe);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function paymentReference(array $payload, ?PaymentReference $fallback): PaymentReference
    {
        if (isset($payload[StripeVocabulary::PAYMENT_INTENT]) && is_string($payload[StripeVocabulary::PAYMENT_INTENT])) {
            $this->assertId(id: $payload[StripeVocabulary::PAYMENT_INTENT], prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');

            return new PaymentReference(
                provider: StripeProvider::get(),
                id: $payload[StripeVocabulary::PAYMENT_INTENT],
                kind: StripeVocabulary::PAYMENT_INTENT,
            );
        }

        if (
            isset($payload[StripeVocabulary::PAYMENT_INTENT])
            && (is_array($payload[StripeVocabulary::PAYMENT_INTENT]) || $payload[StripeVocabulary::PAYMENT_INTENT] instanceof \stdClass)
        ) {
            $paymentObject = StripePayload::object(payload: $payload, key: StripeVocabulary::PAYMENT_INTENT);
            $id = StripePayload::string(payload: $paymentObject, key: 'id');
            $this->assertId(id: $id, prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');

            return new PaymentReference(provider: StripeProvider::get(), id: $id, kind: StripeVocabulary::PAYMENT_INTENT);
        }

        if ($fallback instanceof PaymentReference) {
            return $fallback;
        }

        throw new MalformedResponseException('Stripe refund response must reference a PaymentIntent');
    }

    /**
     * @param array<string, mixed> $payload
     * @return non-empty-string|null
     */
    private function optionalString(array $payload, string $key): ?string
    {
        return isset($payload[$key]) && is_string($payload[$key]) && $payload[$key] !== ''
            ? $payload[$key]
            : null;
    }

    private function assertId(string $id, string $prefix, string $name): void
    {
        if (preg_match('/^' . preg_quote($prefix, '/') . '[A-Za-z0-9]+\z/', $id) !== 1 || strlen($id) > 255) {
            throw new MalformedResponseException($name . ' has invalid format');
        }
    }

    private function nonNegativeHeader(ResponseInterface $response, string $name): ?int
    {
        $value = trim($response->getHeaderLine($name));

        if ($value === '' || preg_match('/^[0-9]+\z/', $value) !== 1) {
            return null;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($integer) && $integer >= 0 ? $integer : null;
    }
}
