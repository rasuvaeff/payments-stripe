<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\WebhookEventTypeExtractorInterface;
use Rasuvaeff\Payments\WebhookInput;
use Rasuvaeff\PaymentsStripe\Internal\StripeWebhookPayload;

/**
 * @api
 */
final readonly class StripeWebhookEventTypeExtractor implements WebhookEventTypeExtractorInterface
{
    /**
     * Returns null for a body it cannot read: the extractor runs outside the
     * processor's mapping guard, so a throw here would release the claim and
     * answer 503, and the provider would redeliver the same bytes forever.
     * Null becomes `UnknownWebhookEvent` instead.
     *
     * @return non-empty-string|null
     */
    #[\Override]
    public function extract(WebhookInput $input): ?string
    {
        try {
            $payload = StripeWebhookPayload::decode(input: $input);
        } catch (MalformedResponseException) {
            return null;
        }

        return isset($payload['type']) && is_string($payload['type']) && $payload['type'] !== ''
            ? $payload['type']
            : null;
    }
}
