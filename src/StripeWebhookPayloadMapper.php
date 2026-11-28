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
use Rasuvaeff\PaymentsStripe\Internal\StripeProvider;
use Rasuvaeff\PaymentsStripe\Internal\StripeResponseMapper;
use Rasuvaeff\PaymentsStripe\Internal\StripeSchema;
use Rasuvaeff\PaymentsStripe\Internal\StripeVocabulary;
use Rasuvaeff\PaymentsStripe\Internal\StripeWebhookPayload;

/**
 * Maps supported Stripe event objects without retaining their raw payload.
 *
 * @api
 */
final readonly class StripeWebhookPayloadMapper implements WebhookPayloadMapperInterface
{
    #[\Override]
    public function map(WebhookInput $input, ProviderEventType $type): ObservedPaymentEvent
    {
        if ($type->provider->value !== StripeProvider::get()->value) {
            throw new \InvalidArgumentException('Stripe webhook mapper requires the stripe provider');
        }

        $payload = StripeWebhookPayload::decode(input: $input);
        $this->assertOwnAccount(payload: $payload);
        $this->assertApiSeries(payload: $payload);
        $event = StripeSchema::parse(schema: StripeSchema::event(), payload: $payload, what: 'event');

        try {
            return $this->mapEvent(event: $event, type: $type);
        } catch (\InvalidArgumentException $exception) {
            throw StripeResponseMapper::malformed(exception: $exception);
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function mapEvent(array $event, ProviderEventType $type): ObservedPaymentEvent
    {
        /** @var array{id: non-empty-string, type: non-empty-string, created: int<0, max>, data: array{object: array<string, mixed>}} $event */
        $eventId = $event['id'];
        StripeResponseMapper::assertId(id: $eventId, prefix: StripeVocabulary::EVENT_ID_PREFIX, name: 'Stripe event id');

        if ($event['type'] !== $type->name) {
            throw new MalformedResponseException('Stripe webhook type does not match the recognized event type');
        }

        $occurredAt = StripeResponseMapper::timestamp(timestamp: $event['created']);
        $object = $event['data']['object'];

        if (str_starts_with($type->name, StripeVocabulary::PAYMENT_INTENT . '.')) {
            /** @var array{id: non-empty-string, status: non-empty-string} $intent */
            $intent = StripeSchema::parse(schema: StripeSchema::eventPaymentIntent(), payload: $object, what: 'event PaymentIntent');
            StripeResponseMapper::assertId(id: $intent['id'], prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');

            return new ObservedPaymentEvent(
                providerEventId: $eventId,
                type: $type,
                payment: new PaymentReference(provider: StripeProvider::get(), id: $intent['id'], kind: StripeVocabulary::PAYMENT_INTENT),
                state: StripeResponseMapper::paymentState(status: $intent['status']),
                rawStatus: $intent['status'],
                occurredAt: $occurredAt,
            );
        }

        if (str_starts_with($type->name, StripeVocabulary::REFUND . '.')) {
            /** @var array{id: non-empty-string, status?: non-empty-string|null, payment_intent?: non-empty-string|array{id: non-empty-string}|null} $refund */
            $refund = StripeSchema::parse(schema: StripeSchema::eventRefund(), payload: $object, what: 'event refund');
            StripeResponseMapper::assertId(id: $refund['id'], prefix: StripeVocabulary::REFUND_ID_PREFIX, name: 'Stripe refund id');
            $status = $refund['status'] ?? 'pending';

            return new ObservedPaymentEvent(
                providerEventId: $eventId,
                type: $type,
                payment: new PaymentReference(
                    provider: StripeProvider::get(),
                    id: $this->paymentIntentId(link: $refund[StripeVocabulary::PAYMENT_INTENT] ?? null),
                    kind: StripeVocabulary::PAYMENT_INTENT,
                ),
                state: StripeResponseMapper::refundState(status: $status),
                rawStatus: $status,
                occurredAt: $occurredAt,
                refund: new RefundReference(provider: StripeProvider::get(), id: $refund['id'], kind: StripeVocabulary::REFUND),
            );
        }

        throw new UnsupportedWebhookEventException('Stripe webhook event "' . $type->name . '" is not a payment or refund event');
    }

    /**
     * @param non-empty-string|array{id: non-empty-string}|null $link
     * @return non-empty-string
     */
    private function paymentIntentId(string|array|null $link): string
    {
        $id = is_array($link) ? $link['id'] : $link;

        if ($id === null) {
            throw new MalformedResponseException('Stripe refund webhook must reference a PaymentIntent');
        }

        StripeResponseMapper::assertId(id: $id, prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX, name: 'Stripe PaymentIntent id');

        return $id;
    }

    /**
     * An event's shape follows the API version of the endpoint that sent it,
     * not the version the gateway pins. An endpoint on another series is a
     * configuration error, identical on every redelivery: it is neither mapped
     * by guess nor answered 204 — `MalformedResponseException` and
     * `UnsupportedWebhookEventException` both acknowledge, and Stripe would
     * drop every payment event of that endpoint for good. A `LogicException`
     * escapes the core pipeline (as its own provider-mismatch fault does), the
     * delivery is answered 5xx and Stripe redelivers once the endpoint is
     * fixed. A legacy event without a string `api_version` is mapped.
     *
     * @param array<string, mixed> $payload
     */
    private function assertApiSeries(array $payload): void
    {
        if (!isset($payload['api_version']) || !is_string($payload['api_version'])) {
            return;
        }

        $version = $payload['api_version'];

        if (!str_ends_with($version, '.' . StripeGatewayConfig::API_SERIES)) {
            throw new \LogicException(
                'Stripe event API version ' . $version . ' is not of the ' . StripeGatewayConfig::API_SERIES
                . ' series this adapter maps; create the webhook endpoint with a '
                . StripeGatewayConfig::API_SERIES . ' API version',
            );
        }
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
}
