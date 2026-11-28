<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Internal;

use Rasuvaeff\Payments\MalformedResponseException;

/**
 * @internal
 */
final class StripePayload
{
    /**
     * @param array<string, mixed> $payload
     * @return non-empty-string
     */
    public static function string(array $payload, string $key): string
    {
        if (!isset($payload[$key]) || !is_string($payload[$key]) || $payload[$key] === '') {
            throw new MalformedResponseException('Stripe response field "' . $key . '" must be a non-empty string');
        }

        return $payload[$key];
    }

    /**
     * @param array<string, mixed> $payload
     * @return non-empty-string|null
     */
    public static function nullableString(array $payload, string $key): ?string
    {
        if (!isset($payload[$key])) {
            return null;
        }

        if (!is_string($payload[$key]) || $payload[$key] === '') {
            throw new MalformedResponseException('Stripe response field "' . $key . '" must be a non-empty string or null');
        }

        return $payload[$key];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function integer(array $payload, string $key): int
    {
        if (!isset($payload[$key]) || !is_int($payload[$key])) {
            throw new MalformedResponseException('Stripe response field "' . $key . '" must be an integer');
        }

        return $payload[$key];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public static function nullableObject(array $payload, string $key): ?array
    {
        if (!isset($payload[$key])) {
            return null;
        }

        if ($payload[$key] instanceof \stdClass) {
            return self::stringKeyed(value: get_object_vars($payload[$key]), key: $key);
        }

        if (is_array($payload[$key]) && !array_is_list($payload[$key])) {
            return self::stringKeyed(value: $payload[$key], key: $key);
        }

        throw new MalformedResponseException('Stripe response field "' . $key . '" must be an object or null');
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $value, string $key): array
    {
        foreach (array_keys($value) as $objectKey) {
            if (!is_string($objectKey)) {
                throw new MalformedResponseException('Stripe response field "' . $key . '" must be an object or null');
            }
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function object(array $payload, string $key): array
    {
        return self::nullableObject(payload: $payload, key: $key)
            ?? throw new MalformedResponseException('Stripe response field "' . $key . '" must be an object');
    }

    private function __construct() {}
}
