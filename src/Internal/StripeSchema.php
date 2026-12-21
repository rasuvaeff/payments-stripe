<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Internal;

use Rasuvaeff\Payments\MalformedResponseException;
use Rasuvaeff\Schema\Schema;
use Rasuvaeff\Schema\SchemaInterface;
use Rasuvaeff\Schema\Type\ObjectProperty;
use Rasuvaeff\Schema\Unknown;

/**
 * The subset of Stripe's PaymentIntent, Refund and Event objects the adapter
 * reads, as `rasuvaeff/schema` definitions. One definition parses untrusted
 * responses and webhook bodies and, through `arbitrary()`, generates the
 * well-formed payloads the mapper property tests feed back in.
 *
 * Unknown keys are stripped: Stripe adds fields in every API version, and a
 * field the adapter does not read must not make an answer malformed.
 *
 * Text bounds are the byte caps of the core value objects the values end up
 * in (`String must be at most N bytes`), so a value the schema accepts never
 * trips a value object and every generated payload maps.
 * Identifier patterns are re-checked with a `\z` anchor by the mappers, since
 * a schema pattern's `$` also matches before a trailing newline; the redirect
 * URL and the next action type get the same re-check through
 * {@see self::assertRedirectUrl()} and {@see self::assertActionType()}, because
 * a schema pattern cannot carry `\z` at all.
 *
 * @internal
 */
final class StripeSchema
{
    private const string URL_SHAPE = '^https://[a-z][a-z0-9-]*(\.[a-z][a-z0-9-]*)*(/[A-Za-z0-9._~/?=&%:-]*)?';
    private const string URL_PATTERN = self::URL_SHAPE . '$';
    private const string URL_PATTERN_END_ANCHORED = self::URL_SHAPE . '\z';
    private const string ACTION_TYPE_SHAPE = '^[a-z][a-z0-9_]*';
    private const string ACTION_TYPE_PATTERN = self::ACTION_TYPE_SHAPE . '$';
    private const string ACTION_TYPE_PATTERN_END_ANCHORED = self::ACTION_TYPE_SHAPE . '\z';

    /** @return SchemaInterface<*> */
    public static function paymentIntent(): SchemaInterface
    {
        return Schema::object([
            'id' => self::id(prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX),
            'amount' => Schema::int()->nonNegative(),
            'amount_received' => Schema::int()->nonNegative()->optional(),
            'currency' => self::currency(),
            'created' => Schema::int()->nonNegative(),
            'status' => self::status(),
            'confirmation_method' => Schema::nullable(Schema::string()->max(255))->optional(),
            'client_secret' => Schema::nullable(self::bytes(maximum: 512))->optional(),
            'last_payment_error' => Schema::nullable(Schema::object([
                'code' => self::optionalText(maximum: 128),
                'decline_code' => self::optionalText(maximum: 128),
                'message' => self::optionalText(maximum: 1024),
                'type' => self::optionalText(maximum: 128),
                'param' => self::optionalText(maximum: 1024),
            ], unknown: Unknown::Strip))->optional(),
            'next_action' => Schema::nullable(Schema::union([
                Schema::object([
                    'type' => Schema::literal('redirect_to_url'),
                    'redirect_to_url' => Schema::object([
                        'url' => Schema::string()->regex(self::URL_PATTERN)->max(2048),
                    ], unknown: Unknown::Strip),
                ], unknown: Unknown::Strip),
                // Any other action, its details kept for UseSdk. A redirect
                // that failed the branch above must not slip through here.
                Schema::object([
                    'type' => Schema::string()->regex(self::ACTION_TYPE_PATTERN)->max(63),
                ], unknown: Unknown::Passthrough)->refine(
                    static fn(array $action): bool => $action['type'] !== 'redirect_to_url',
                    'A redirect_to_url action needs a valid redirect_to_url.url',
                ),
            ]))->optional(),
        ], unknown: Unknown::Strip);
    }

    /** @return SchemaInterface<*> */
    public static function refund(): SchemaInterface
    {
        return Schema::object([
            'id' => self::id(prefix: StripeVocabulary::REFUND_ID_PREFIX),
            'amount' => Schema::int()->nonNegative(),
            'currency' => self::currency(),
            'created' => Schema::int()->nonNegative(),
            'status' => Schema::nullable(self::status())->optional(),
            'failure_reason' => self::optionalText(maximum: 128),
            StripeVocabulary::PAYMENT_INTENT => self::paymentIntentLink(),
        ], unknown: Unknown::Strip);
    }

    /**
     * An event envelope. `data.object` stays a raw map: the payment or refund
     * schema that applies depends on the event type, and the webhook mapper
     * reads only `id`, `status` and `payment_intent` from it.
     * @return SchemaInterface<*>
     */
    public static function event(): SchemaInterface
    {
        return Schema::object([
            'id' => self::id(prefix: StripeVocabulary::EVENT_ID_PREFIX),
            'type' => Schema::string()->regex('^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$')->max(255),
            'created' => Schema::int()->nonNegative(),
            'account' => Schema::json()->optional(),
            'data' => Schema::object([
                'object' => Schema::mapOf(Schema::json()),
            ], unknown: Unknown::Strip),
        ], unknown: Unknown::Strip);
    }

    /**
     * The object of a `payment_intent.*` event.
     * @return SchemaInterface<*>
     */
    public static function eventPaymentIntent(): SchemaInterface
    {
        return Schema::object([
            'id' => self::id(prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX),
            'status' => self::status(),
        ], unknown: Unknown::Strip);
    }

    /**
     * The object of a `refund.*` event.
     * @return SchemaInterface<*>
     */
    public static function eventRefund(): SchemaInterface
    {
        return Schema::object([
            'id' => self::id(prefix: StripeVocabulary::REFUND_ID_PREFIX),
            'status' => Schema::nullable(self::status())->optional(),
            StripeVocabulary::PAYMENT_INTENT => self::paymentIntentLink(),
        ], unknown: Unknown::Strip);
    }

    /**
     * Parses a decoded payload, turning every refusal into the terminal
     * `MalformedResponseException`. Nested JSON objects arrive from the
     * core decoder as `stdClass`; the schema reads arrays.
     *
     * @return array<string, mixed>
     * @param SchemaInterface<*> $schema
     */
    public static function parse(SchemaInterface $schema, mixed $payload, string $what): array
    {
        $result = $schema->parse(self::normalize(value: $payload));

        if (!$result->ok) {
            throw new MalformedResponseException('Stripe ' . $what . ' is malformed: ' . $result->summary(limit: 3));
        }

        $value = $result->value;

        if (!is_array($value)) {
            throw new MalformedResponseException('Stripe ' . $what . ' is malformed: not an object');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    public static function normalize(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        if (!is_array($value)) {
            return $value;
        }

        return array_map(static fn(mixed $item): mixed => self::normalize(value: $item), $value);
    }

    /**
     * The mapper's re-check of a `redirect_to_url.url`, the same shape the
     * schema validates anchored by `\z` instead of `$`. A schema pattern
     * cannot carry `\z` at all — the parity law requires the pattern to be
     * generatable — so the anchored check lives here, next to the pattern it
     * mirrors: `$` also matches before a single trailing newline, and a URL
     * carrying one must not reach `RedirectToUrl`, whose own `httpsUrl` check
     * reads a byte-agnostic parse_url result.
     */
    public static function assertRedirectUrl(string $url): void
    {
        // `#` delimiters: the shape carries `/` and cannot carry `#`.
        if (preg_match('#' . self::URL_PATTERN_END_ANCHORED . '#', $url) !== 1) {
            throw new MalformedResponseException('Stripe redirect URL has invalid format');
        }
    }

    /**
     * The mapper's re-check of a `next_action.type`: without the `\z` anchor
     * `redirect_to_url` plus a newline would pass the generic branch and skip
     * the redirect URL check.
     */
    public static function assertActionType(string $type): void
    {
        if (preg_match('/' . self::ACTION_TYPE_PATTERN_END_ANCHORED . '/', $type) !== 1) {
            throw new MalformedResponseException('Stripe next action type has invalid format');
        }
    }

    /** @return SchemaInterface<string> */
    private static function id(string $prefix): SchemaInterface
    {
        return Schema::string()->regex('^' . $prefix . '[A-Za-z0-9]+$')->max(255);
    }

    /** @return SchemaInterface<string> */
    private static function currency(): SchemaInterface
    {
        return Schema::string()->regex('^[A-Za-z]{3}$');
    }

    /** @return SchemaInterface<string> */
    private static function status(): SchemaInterface
    {
        return self::bytes(maximum: 255, minimum: 1);
    }

    /**
     * @param positive-int $maximum
     * @return ObjectProperty<string|null>
     */
    private static function optionalText(int $maximum): ObjectProperty
    {
        return Schema::nullable(self::bytes(maximum: $maximum))->optional();
    }

    /**
     * @param positive-int $maximum
     * @param int<0, max> $minimum
     * @return SchemaInterface<string>
     */
    private static function bytes(int $maximum, int $minimum = 0): SchemaInterface
    {
        return Schema::string()
            ->min($minimum)
            ->max($maximum)
            ->refine(static fn(string $value): bool => strlen($value) <= $maximum, 'String must be at most ' . $maximum . ' bytes');
    }

    /**
     * A refund names its PaymentIntent by id, by an expanded object, or not
     * at all (a refund of a bare charge).
     * @return ObjectProperty<*>
     */
    private static function paymentIntentLink(): ObjectProperty
    {
        return Schema::nullable(Schema::union([
            self::id(prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX),
            Schema::object([
                'id' => self::id(prefix: StripeVocabulary::PAYMENT_INTENT_ID_PREFIX),
            ], unknown: Unknown::Strip),
        ]))->optional();
    }

    private function __construct() {}
}
