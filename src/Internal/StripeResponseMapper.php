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
 * Maps the Stripe objects parsed by {@see StripeSchema} onto the core contract.
 *
 * @internal
 */
final readonly class StripeResponseMapper
{
    private const int ID_MAXIMUM_LENGTH = 255;

    /**
     * @param array<string, mixed> $payload
     */
    public function paymentAttempt(
        array $payload,
        OperationId $operationId,
        ProviderRequestInfo $requestInfo,
    ): PaymentAttempt {
        $intent = StripeSchema::parse(schema: StripeSchema::paymentIntent(), payload: $payload, what: 'PaymentIntent');

        try {
            return $this->buildPaymentAttempt(intent: $intent, operationId: $operationId, requestInfo: $requestInfo);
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
        $refund = StripeSchema::parse(schema: StripeSchema::refund(), payload: $payload, what: 'refund');

        try {
            return $this->buildRefundAttempt(
                refund: $refund,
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
     * A core value object refused a provider value. Only
     * MalformedResponseException is terminal for the webhook pipeline and
     * tells a caller the provider answered something this adapter cannot
     * represent.
     */
    public static function malformed(\InvalidArgumentException $exception): MalformedResponseException
    {
        return new MalformedResponseException(
            'Stripe response contains a value the payment contract rejects: ' . $exception->getMessage(),
            previous: $exception,
        );
    }

    public function requestInfo(ResponseInterface $response, \DateTimeImmutable $receivedAt): ProviderRequestInfo
    {
        $requestId = trim($response->getHeaderLine('Request-Id'));

        try {
            return new ProviderRequestInfo(
                receivedAt: $receivedAt,
                requestId: $requestId !== '' ? $requestId : null,
                retryAfterSeconds: $this->nonNegativeHeader(response: $response, name: 'Retry-After'),
            );
        } catch (\InvalidArgumentException $exception) {
            // A diagnostic header the core VO refuses (a request id above its
            // byte cap) is a provider answer the contract rejects — the same
            // translation the payload mappers do, not a raw
            // InvalidArgumentException escaping the mapper.
            throw self::malformed(exception: $exception);
        }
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
    /**
     * @param array<string, mixed> $payload a payload {@see StripeSchema} parsed
     */
    public static function money(array $payload, string $key = 'amount'): Money
    {
        return StripeAmount::fromWire(
            amount: self::integer(value: $payload[$key] ?? null),
            currency: strtoupper(self::text(value: $payload['currency'] ?? null)),
        );
    }

    public static function timestamp(int $timestamp): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $timestamp);
    }

    /**
     * @psalm-assert non-empty-string $id
     */
    public static function assertId(string $id, string $prefix, string $name): void
    {
        if (preg_match('/^' . $prefix . '[A-Za-z0-9]+\z/', $id) !== 1 || strlen($id) > self::ID_MAXIMUM_LENGTH) {
            throw new MalformedResponseException($name . ' has invalid format');
        }
    }

    /**
     * @param array<string, mixed> $intent
     */
    private function buildPaymentAttempt(
        array $intent,
        OperationId $operationId,
        ProviderRequestInfo $requestInfo,
    ): PaymentAttempt {
        $id = self::text(value: $intent['id'] ?? null);
        self::assertId(id: $id, prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');
        $status = self::text(value: $intent['status'] ?? null);
        $createdAt = self::timestamp(timestamp: self::integer(value: $intent['created'] ?? null));
        $updatedAt = $requestInfo->receivedAt < $createdAt ? $createdAt : $requestInfo->receivedAt;
        $state = self::paymentState(status: $status);

        return new PaymentAttempt(
            operationId: $operationId,
            provider: StripeProvider::get(),
            payment: new PaymentReference(provider: StripeProvider::get(), id: $id, kind: StripeVocabulary::PAYMENT_INTENT),
            amount: self::money(payload: $intent),
            state: $state,
            rawStatus: $status,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            requestInfo: $requestInfo,
            failure: $this->paymentFailure(intent: $intent, status: $status),
            nextAction: $this->nextAction(intent: $intent, state: $state),
            capturedAmount: isset($intent['amount_received']) ? self::money(payload: $intent, key: 'amount_received') : null,
        );
    }

    /**
     * @param array<string, mixed> $refund
     */
    private function buildRefundAttempt(
        array $refund,
        OperationId $operationId,
        ProviderRequestInfo $requestInfo,
        ?PaymentReference $fallbackPayment,
        ?Money $requestedAmount,
    ): RefundAttempt {
        $id = self::text(value: $refund['id'] ?? null);
        self::assertId(id: $id, prefix: StripeVocabulary::REFUND_ID_PREFIX, name: 'Stripe refund id');
        $status = $this->optionalText(value: $refund['status'] ?? null) ?? 'pending';
        $amount = self::money(payload: $refund);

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

        $createdAt = self::timestamp(timestamp: self::integer(value: $refund['created'] ?? null));
        $updatedAt = $requestInfo->receivedAt < $createdAt ? $createdAt : $requestInfo->receivedAt;
        $state = self::refundState(status: $status);
        $failureReason = $this->optionalText(value: $refund['failure_reason'] ?? null);

        return new RefundAttempt(
            operationId: $operationId,
            provider: StripeProvider::get(),
            refund: new RefundReference(provider: StripeProvider::get(), id: $id, kind: StripeVocabulary::REFUND),
            payment: $this->paymentReference(link: $refund[StripeVocabulary::PAYMENT_INTENT] ?? null, fallback: $fallbackPayment),
            requestedAmount: $requestedAmount ?? $amount,
            actualAmount: $state === RefundState::Succeeded ? $amount : null,
            state: $state,
            rawStatus: $status,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            requestInfo: $requestInfo,
            failure: $status === StripeVocabulary::STATUS_FAILED
                ? new PaymentFailure(code: $failureReason ?? 'refund_failed')
                : null,
        );
    }

    /**
     * @param array<string, mixed> $intent
     */
    private function paymentFailure(array $intent, string $status): ?PaymentFailure
    {
        $error = $intent['last_payment_error'] ?? null;

        if (!is_array($error)) {
            return $status === StripeVocabulary::STATUS_REQUIRES_PAYMENT_METHOD
                ? new PaymentFailure(code: 'payment_method_required')
                : null;
        }

        $type = $this->optionalText(value: $error['type'] ?? null);
        $parameter = $this->optionalText(value: $error['param'] ?? null);
        $declineCode = $this->optionalText(value: $error['decline_code'] ?? null);
        $details = [];

        foreach (['type' => $type, 'parameter' => $parameter, 'decline_code' => $declineCode] as $key => $value) {
            if ($value !== null) {
                $details[$key] = $value;
            }
        }

        return new PaymentFailure(
            code: $this->optionalText(value: $error['code'] ?? null) ?? $declineCode ?? 'payment_failed',
            message: $this->optionalText(value: $error['message'] ?? null),
            retryable: in_array($type, ['api_error', 'rate_limit_error'], strict: true),
            details: $details,
        );
    }

    /**
     * @param array<string, mixed> $intent
     */
    private function nextAction(array $intent, PaymentState $state): ?NextAction
    {
        if (isset($intent['next_action']) && is_array($intent['next_action'])) {
            return $this->specificAction(nextAction: $intent['next_action']);
        }

        if (!in_array($state, [PaymentState::Pending, PaymentState::RequiresAction, PaymentState::RequiresPaymentMethod], strict: true)) {
            return null;
        }

        // Stripe refuses a client-side confirmation of a manual intent: it is
        // confirmed with the secret key through confirmPayment().
        if (($intent['confirmation_method'] ?? null) === 'manual') {
            return null;
        }

        $clientSecret = $this->optionalText(value: $intent['client_secret'] ?? null);

        return $clientSecret !== null ? new ConfirmOnClient(clientSecret: $clientSecret) : null;
    }

    /**
     * @param array<array-key, mixed> $nextAction
     * @return RedirectToUrl|UseSdk
     */
    private function specificAction(array $nextAction): NextAction
    {
        $type = self::text(value: $nextAction['type'] ?? null);
        StripeSchema::assertActionType(type: $type);
        $details = $nextAction[$type] ?? [];

        if ($type === 'redirect_to_url' && is_array($details)) {
            $url = self::text(value: $details['url'] ?? null);
            StripeSchema::assertRedirectUrl(url: $url);

            return new RedirectToUrl(url: $url);
        }

        if (!is_array($details) || ($details !== [] && array_is_list($details))) {
            throw new MalformedResponseException('Stripe response field "' . $type . '" must be an object or null');
        }

        /** @var array<string, scalar|null> $safe */
        $safe = ['type' => $type];

        foreach (array_keys($details) as $key) {
            if (
                is_string($key)
                && (is_scalar($details[$key]) || $details[$key] === null)
                && preg_match('/secret|token|key/i', $key) !== 1
            ) {
                $safe[$key] = $details[$key];
            }
        }

        return new UseSdk(sdkName: 'stripe', payload: $safe);
    }

    private function paymentReference(mixed $link, ?PaymentReference $fallback): PaymentReference
    {
        $id = match (true) {
            is_string($link) => $link,
            is_array($link) && isset($link['id']) && is_string($link['id']) => $link['id'],
            default => null,
        };

        if ($id !== null) {
            self::assertId(id: $id, prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');

            return new PaymentReference(provider: StripeProvider::get(), id: $id, kind: StripeVocabulary::PAYMENT_INTENT);
        }

        if ($fallback instanceof PaymentReference) {
            return $fallback;
        }

        throw new MalformedResponseException('Stripe refund response must reference a PaymentIntent');
    }

    /**
     * A field the schema guarantees; the check only narrows the type.
     *
     * @return non-empty-string
     */
    private static function text(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new MalformedResponseException('Stripe response field must be a non-empty string');
        }

        return $value;
    }

    /**
     * An optional text field; Stripe sends `null` or `""` for "none".
     *
     * @return non-empty-string|null
     */
    private function optionalText(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function integer(mixed $value): int
    {
        if (!is_int($value)) {
            throw new MalformedResponseException('Stripe response field must be an integer');
        }

        return $value;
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
