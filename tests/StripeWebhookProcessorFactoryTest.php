<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface;
use Rasuvaeff\Payments\ObservedPaymentEvent;
use Rasuvaeff\Payments\PaymentProvider;
use Rasuvaeff\Payments\ProcessedWebhook;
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
        $factory = new Psr17Factory();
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

    private function input(): WebhookInput
    {
        $rawBody = Fixture::read(name: 'webhook-payment-intent-succeeded');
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
    public function claim(PaymentProvider $provider, string $providerEventId): ?WebhookClaimToken
    {
        $key = $provider->value . ':' . $providerEventId;

        if (isset($this->claims[$key]) || isset($this->completed[$key])) {
            return null;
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

final class QueuedAcceptance implements WebhookEventAcceptanceInterface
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
