<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Rasuvaeff\Payments\WebhookEventTypeExtractorInterface;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsStripe\Internal\StripeWebhookPayload;

/**
 * @api
 */
final readonly class StripeWebhookEventTypeExtractor implements WebhookEventTypeExtractorInterface
{
    /** @return non-empty-string|null */
    #[\Override]
    public function extract(WebhookInput $input): ?string
    {
        $payload = StripeWebhookPayload::decode(input: $input);

        return isset($payload['type']) && is_string($payload['type']) && $payload['type'] !== ''
            ? $payload['type']
            : null;
    }
}
