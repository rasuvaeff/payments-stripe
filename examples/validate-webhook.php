<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Rasuvaeff\Payments\InvalidWebhook;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsContracts\PaymentProvider;
use Rasuvaeff\PaymentsContracts\ProviderEventType;
use Rasuvaeff\PaymentsStripe\StripeWebhookEventRecognizer;
use Rasuvaeff\PaymentsStripe\StripeWebhookEventTypeExtractor;
use Rasuvaeff\PaymentsStripe\StripeWebhookPayloadMapper;
use Rasuvaeff\PaymentsStripe\StripeWebhookSecret;
use Rasuvaeff\PaymentsStripe\StripeWebhookValidator;

require dirname(__DIR__) . '/vendor/autoload.php';

$rawBody = file_get_contents(dirname(__DIR__) . '/fixtures/v1/webhook-payment-intent-succeeded.json');

if (!is_string($rawBody)) {
    throw new RuntimeException('Unable to read webhook fixture');
}

$timestamp = 1_785_686_500;
$secret = new StripeWebhookSecret(value: 'whsec_example_only');
$clock = new readonly class ($timestamp) implements ClockInterface {
    public function __construct(private int $timestamp) {}

    #[\Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $this->timestamp);
    }
};
$input = new WebhookInput(
    rawBody: $rawBody,
    provider: new PaymentProvider(value: 'stripe'),
    headers: [
        'Stripe-Signature' => 't=' . $timestamp . ',v1=' . $secret->sign(payload: $timestamp . '.' . $rawBody),
    ],
);
$validation = (new StripeWebhookValidator(secret: $secret, clock: $clock))->validate(input: $input);

if ($validation instanceof InvalidWebhook) {
    throw new RuntimeException($validation->reason);
}

$typeName = (new StripeWebhookEventTypeExtractor())->extract(input: $input);
$type = is_string($typeName)
    ? (new StripeWebhookEventRecognizer())->recognize(providerEventType: $typeName)
    : null;

if (!$type instanceof ProviderEventType) {
    throw new RuntimeException('Webhook type is not recognized');
}

$event = (new StripeWebhookPayloadMapper())->map(input: $input, type: $type);

echo $event->providerEventId . ' ' . $event->type->name . ' ' . $event->state->value . PHP_EOL;
