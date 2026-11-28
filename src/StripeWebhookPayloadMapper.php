<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\ObservedPaymentEvent;
use Rasuvaeff\Payments\PaymentReference;
use Rasuvaeff\Payments\ProviderEventType;
use Rasuvaeff\Payments\RefundReference;
use Rasuvaeff\Payments\UnsupportedWebhookEventException;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\Payments\WebhookPayloadMapperInterface;
use Rasuvaeff\PaymentsStripe\Internal\StripePayload;
use Rasuvaeff\PaymentsStripe\Internal\StripeProvider;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PaymentsStripe\Internal\StripeVocabulary;
use Rasuvaeff\PaymentsStripe\Internal\StripeWebhookPayload;

/**
 * Maps supported Stripe event objects without retaining their raw payload.
 *
 * @api
 */
final readonly class StripeWebhookPayloadMapper implements WebhookPayloadMapperInterface
{
    private const int ID_MAXIMUM_LENGTH = 255;

    #[\Override]
    public function map(WebhookInput $input, ProviderEventType $type): ObservedPaymentEvent
    {
        if ($type->provider->value !== StripeProvider::get()->value) {
            throw new \InvalidArgumentException('Stripe webhook mapper requires the stripe provider');
        }

        try {
            return $this->mapPayload(payload: StripeWebhookPayload::decode(input: $input), type: $type);
        } catch (\InvalidArgumentException $exception) {
            throw StripeResponseMapper::malformed(exception: $exception);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function mapPayload(array $payload, ProviderEventType $type): ObservedPaymentEvent
    {
        $this->assertOwnAccount(payload: $payload);
        $eventId = StripePayload::string(payload: $payload, key: 'id');
        $this->assertId(id: $eventId, prefix: StripeVocabulary::EVENT_ID_PREFIX, name: 'Stripe event id');
        $payloadType = StripePayload::string(payload: $payload, key: 'type');

        if ($payloadType !== $type->name) {
            throw new MalformedResponseException('Stripe webhook type does not match the recognized event type');
        }

        $occurredAt = StripeResponseMapper::timestamp(payload: $payload, key: 'created');
        $object = StripePayload::object(
            payload: StripePayload::object(payload: $payload, key: 'data'),
            key: 'object',
        );

        if (str_starts_with($type->name, StripeVocabulary::PAYMENT_INTENT . '.')) {
            return $this->paymentEvent(
                eventId: $eventId,
                type: $type,
                object: $object,
                occurredAt: $occurredAt,
            );
        }

        if (str_starts_with($type->name, StripeVocabulary::REFUND . '.')) {
            return $this->refundEvent(
                eventId: $eventId,
                type: $type,
                object: $object,
                occurredAt: $occurredAt,
            );
        }

        throw new UnsupportedWebhookEventException('Stripe webhook event "' . $type->name . '" is not a payment or refund event');
    }

    /**
     * @param array<string, mixed> $object
     */
    private function paymentEvent(
        string $eventId,
        ProviderEventType $type,
        array $object,
        \DateTimeImmutable $occurredAt,
    ): ObservedPaymentEvent {
        $paymentId = StripePayload::string(payload: $object, key: 'id');
        $this->assertId(id: $paymentId, prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');
        $status = StripePayload::string(payload: $object, key: 'status');

        return new ObservedPaymentEvent(
            providerEventId: $eventId,
            type: $type,
            payment: new PaymentReference(provider: StripeProvider::get(), id: $paymentId, kind: StripeVocabulary::PAYMENT_INTENT),
            state: StripeResponseMapper::paymentState(status: $status),
            rawStatus: $status,
            occurredAt: $occurredAt,
        );
    }

    /**
     * @param array<string, mixed> $object
     */
    private function refundEvent(
        string $eventId,
        ProviderEventType $type,
        array $object,
        \DateTimeImmutable $occurredAt,
    ): ObservedPaymentEvent {
        $refundId = StripePayload::string(payload: $object, key: 'id');
        $this->assertId(id: $refundId, prefix: StripeVocabulary::REFUND_ID_PREFIX, name: 'Stripe refund id');
        $paymentId = $this->paymentIntentId(object: $object);
        $status = StripePayload::nullableString(payload: $object, key: 'status') ?? 'pending';

        return new ObservedPaymentEvent(
            providerEventId: $eventId,
            type: $type,
            payment: new PaymentReference(provider: StripeProvider::get(), id: $paymentId, kind: StripeVocabulary::PAYMENT_INTENT),
            state: StripeResponseMapper::refundState(status: $status),
            rawStatus: $status,
            occurredAt: $occurredAt,
            refund: new RefundReference(provider: StripeProvider::get(), id: $refundId, kind: StripeVocabulary::REFUND),
        );
    }

    /**
     * @param array<string, mixed> $object
     * @return non-empty-string
     */
    private function paymentIntentId(array $object): string
    {
        if (isset($object[StripeVocabulary::PAYMENT_INTENT]) && is_string($object[StripeVocabulary::PAYMENT_INTENT])) {
            $this->assertId(id: $object[StripeVocabulary::PAYMENT_INTENT], prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');

            return $object[StripeVocabulary::PAYMENT_INTENT];
        }

        if (
            isset($object[StripeVocabulary::PAYMENT_INTENT])
            && (is_array($object[StripeVocabulary::PAYMENT_INTENT]) || $object[StripeVocabulary::PAYMENT_INTENT] instanceof \stdClass)
        ) {
            $paymentObject = StripePayload::object(payload: $object, key: StripeVocabulary::PAYMENT_INTENT);
            $id = StripePayload::string(payload: $paymentObject, key: 'id');
            $this->assertId(id: $id, prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');

            return $id;
        }

        throw new MalformedResponseException('Stripe refund webhook must reference a PaymentIntent');
    }

    /**
     * Rejects events that belong to a connected account.
     *
     * A Connect platform receives its connected accounts' events on the same
     * endpoint, signed with the same secret; only the event's `account` field
     * separates them. This package models one merchant account, so an event
     * carrying `account` is not ours: mapping it would attach a foreign
     * account's payment to this merchant's order.
     *
     * The verdict is a property of the event and will not change on redelivery,
     * so it is reported as unsupported — acknowledged, never retried.
     *
     * @param array<string, mixed> $payload
     */
    private function assertOwnAccount(array $payload): void
    {
        $account = $payload['account'] ?? null;

        if ($account !== null) {
            throw new UnsupportedWebhookEventException(
                'Stripe webhook belongs to a connected account; Stripe Connect is not supported',
            );
        }
    }

    /**
     * @psalm-assert non-empty-string $id
     */
    private function assertId(string $id, string $prefix, string $name): void
    {
        if (preg_match('/^' . preg_quote($prefix, '/') . '[A-Za-z0-9]+\z/', $id) !== 1 || strlen($id) > self::ID_MAXIMUM_LENGTH) {
            throw new MalformedResponseException($name . ' has invalid format');
        }
    }
}
