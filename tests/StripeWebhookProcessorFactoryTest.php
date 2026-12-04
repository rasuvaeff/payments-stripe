<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Psr\Http\Client\ClientInterface;
use Rasuvaeff\Payments\ObservedPaymentEvent;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\ProcessedWebhook;
use Rasuvaeff\Payments\WebhookClaimState;
use Rasuvaeff\Payments\WebhookClaimToken;
use Rasuvaeff\Payments\WebhookEventAcceptanceInterface;
use Rasuvaeff\Payments\WebhookEventQueueInterface;
use Rasuvaeff\Payments\WebhookEventStoreInterface;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsStripe\StripeWebhookProcessorFactory;
use Rasuvaeff\PaymentsStripe\StripeWebhookSecret;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(StripeWebhookProcessorFactory::class)]
final class StripeWebhookProcessorFactoryTest
{
    private const int NOW = 1_785_686_500;

    public function assemblesAWorkingWebhookPipeline(): void
    {
        $client = Understudy::for(ClientInterface::class);
        $eventStore = new InMemoryEventStore();
        $queue = new RecordingQueue();
        $processor = StripeWebhookProcessorFactory::create(
            secret: new StripeWebhookSecret(value: 'whsec_test'),
            clock: new FixedClock(time: new \DateTimeImmutable('@' . self::NOW)),
            eventStore: $eventStore,
            eventAcceptance: new QueuedAcceptance(queue: $queue),
        );

        $result = $processor->process(input: $this->input());

        Assert::instanceOf($result, ProcessedWebhook::class);
        Assert::same($result->event->providerEventId, 'evt_fixturePaymentSucceeded');
        Assert::same($queue->accepted?->providerEventId, 'evt_fixturePaymentSucceeded');
        Understudy::unused($client);
    }

    /**
     * An endpoint on another API series is a configuration fault, identical
     * on every redelivery. It must stay loud and retryable: a 204 (rejected
     * or unsupported) would make Stripe drop every payment event of a
     * misconfigured endpoint for good. The pipeline lets it escape, the HTTP
     * layer answers 5xx, and Stripe redelivers once the endpoint is fixed.
     */
    public function leavesAnEventOfAnotherApiSeriesRetryable(): void
    {
        $queue = new RecordingQueue();
        $processor = StripeWebhookProcessorFactory::create(
            secret: new StripeWebhookSecret(value: 'whsec_test'),
            clock: new FixedClock(time: new \DateTimeImmutable('@' . self::NOW)),
            eventStore: new InMemoryEventStore(),
            eventAcceptance: new QueuedAcceptance(queue: $queue),
        );
        $body = str_replace('2026-07-29.dahlia', '2026-09-30.endive', Fixture::read(name: 'webhook-payment-intent-succeeded'));

        try {
            $processor->process(input: $this->input(rawBody: $body));
            Assert::fail('Expected the series mismatch to escape the pipeline');
        } catch (\LogicException $exception) {
            Assert::string($exception->getMessage())->contains('2026-09-30.endive is not of the dahlia series');
        }

        Assert::null($queue->accepted);
    }

    private function input(?string $rawBody = null): WebhookInput
    {
        $rawBody ??= Fixture::read(name: 'webhook-payment-intent-succeeded');
        $timestamp = self::NOW;

        return new WebhookInput(
            rawBody: $rawBody,
            provider: new PaymentProvider(value: 'stripe'),
            headers: ['Stripe-Signature' => 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, 'whsec_test')],
        );
    }
}

final class InMemoryEventStore implements WebhookEventStoreInterface
{
    /** @var array<string, WebhookClaimToken> */
    private array $claims = [];

    /** @var array<string, true> */
    private array $completed = [];

    #[\Override]
    public function claim(PaymentProvider $provider, string $providerEventId): WebhookClaimToken|WebhookClaimState
    {
        $key = $provider->value . ':' . $providerEventId;

        if (isset($this->completed[$key])) {
            return WebhookClaimState::Completed;
        }

        if (isset($this->claims[$key])) {
            return WebhookClaimState::InFlight;
        }

        return $this->claims[$key] = WebhookClaimToken::generate();
    }

    #[\Override]
    public function complete(PaymentProvider $provider, string $providerEventId, WebhookClaimToken $token): void
    {
        $key = $provider->value . ':' . $providerEventId;

        if ($this->owns(key: $key, token: $token)) {
            unset($this->claims[$key]);
            $this->completed[$key] = true;
        }
    }

    #[\Override]
    public function release(PaymentProvider $provider, string $providerEventId, WebhookClaimToken $token): void
    {
        $key = $provider->value . ':' . $providerEventId;

        if ($this->owns(key: $key, token: $token)) {
            unset($this->claims[$key]);
        }
    }

    private function owns(string $key, WebhookClaimToken $token): bool
    {
        return isset($this->claims[$key]) && $this->claims[$key]->equals($token);
    }
}

final readonly class QueuedAcceptance implements WebhookEventAcceptanceInterface
{
    public function __construct(private WebhookEventQueueInterface $queue) {}

    #[\Override]
    public function policy(): \Rasuvaeff\Payments\WebhookAcknowledgementPolicy
    {
        return \Rasuvaeff\Payments\WebhookAcknowledgementPolicy::AfterValidation;
    }

    #[\Override]
    public function accept(ObservedPaymentEvent $event): void
    {
        $this->queue->enqueue(event: $event);
    }
}

final class RecordingQueue implements WebhookEventQueueInterface
{
    public ?ObservedPaymentEvent $accepted = null;

    #[\Override]
    public function enqueue(ObservedPaymentEvent $event): void
    {
        $this->accepted = $event;
    }
}
