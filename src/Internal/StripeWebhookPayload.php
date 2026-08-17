<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Internal;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Payments\WebhookInput;

/**
 * @internal
 */
final class StripeWebhookPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function decode(WebhookInput $input): array
    {
        try {
            $payload = json_decode($input->rawBody, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MalformedResponseException('Stripe webhook body is not valid JSON', previous: $exception);
        }

        if (!is_array($payload) || array_is_list($payload)) {
            throw new MalformedResponseException('Stripe webhook body must be a JSON object');
        }

        foreach (array_keys($payload) as $key) {
            if (!is_string($key)) {
                throw new MalformedResponseException('Stripe webhook body must be a JSON object');
            }
        }

        /** @var array<string, mixed> $object */
        $object = $payload;

        return $object;
    }

    private function __construct() {}
}
