<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Rasuvaeff\Payments\ProviderEventType;
use Rasuvaeff\Payments\WebhookEventRecognizerInterface;
use Rasuvaeff\PaymentsStripe\Internal\StripeProvider;

/**
 * @api
 */
final readonly class StripeWebhookEventRecognizer implements WebhookEventRecognizerInterface
{
    #[\Override]
    public function recognize(string $providerEventType): ?ProviderEventType
    {
        if (
            strlen($providerEventType) > 255
            || preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)+\z/', $providerEventType) !== 1
        ) {
            return null;
        }

        return new ProviderEventType(provider: StripeProvider::get(), name: $providerEventType);
    }
}
