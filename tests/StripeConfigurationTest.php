<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\PaymentsStripe\StripeCredentials;
use Rasuvaeff\PaymentsStripe\StripeGatewayConfig;
use Rasuvaeff\PaymentsStripe\StripeWebhookSecret;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(StripeCredentials::class)]
#[Covers(StripeGatewayConfig::class)]
#[Covers(StripeWebhookSecret::class)]
final class StripeConfigurationTest
{
    public function buildsAuthenticationWithoutExposingSecret(): void
    {
        $credentials = new StripeCredentials(secretKey: 'sk_test_fixture');
        $headers = $credentials->authentication(
            apiVersion: '2026-07-29.dahlia',
            idempotencyKey: 'idem_1',
        )->headers();

        Assert::same($headers, [
            'Authorization' => 'Bearer sk_test_fixture',
            'Stripe-Version' => '2026-07-29.dahlia',
            'Idempotency-Key' => 'idem_1',
        ]);
        Assert::true($credentials->isTestMode());
        Assert::false((new StripeCredentials(secretKey: 'sk_live_fixture'))->isTestMode());
        // Restricted test keys are test mode too (review 2026-11-28, S-C2).
        Assert::true((new StripeCredentials(secretKey: 'rk_test_fixture'))->isTestMode());
        Assert::false((new StripeCredentials(secretKey: 'rk_live_fixture'))->isTestMode());
    }

    public function exposesPinnedApiDefaults(): void
    {
        $config = new StripeGatewayConfig();

        Assert::same($config->apiBaseUri, 'https://api.stripe.com');
        Assert::same($config->apiVersion, '2026-07-29.dahlia');
    }

    public function signsCanonicalPayload(): void
    {
        $secret = new StripeWebhookSecret(value: 'whsec_fixture');

        Assert::same(
            $secret->sign(payload: '123.body'),
            hash_hmac('sha256', '123.body', 'whsec_fixture'),
        );
    }

    public function acceptsDocumentedMaximumSecretLengths(): void
    {
        $credentials = new StripeCredentials(secretKey: str_repeat('x', 512));
        $webhook = new StripeWebhookSecret(value: 'whsec_' . str_repeat('x', 506));

        Assert::false($credentials->isTestMode());
        Assert::same(strlen($webhook->sign(payload: 'body')), 64);
    }

    public function rejectsInvalidWebhookSecretsAndApiVersions(): void
    {
        foreach (['', 'secret', "whsec_bad\n", 'whsec_' . str_repeat('x', 507)] as $secret) {
            try {
                new StripeWebhookSecret(value: $secret);
                Assert::fail('Expected invalid Stripe webhook secret');
            } catch (\InvalidArgumentException) {
            }
        }

        Expect::exception(\InvalidArgumentException::class);
        new StripeGatewayConfig(apiVersion: '2026-07-29');
    }

    /**
     * Response and event shapes follow the API version's series, and the
     * schemas and fixtures of this package are those of `dahlia`: another
     * dated `dahlia` release is accepted, another series is not.
     */
    public function acceptsOnlyTheDahliaSeries(): void
    {
        Assert::same((new StripeGatewayConfig(apiVersion: '2026-08-26.dahlia'))->apiVersion, '2026-08-26.dahlia');

        foreach (['not-a-date.dahlia' => 'Invalid Stripe API version', '2026-09-30.notdahlia' => 'is not of the dahlia series'] as $version => $message) {
            try {
                new StripeGatewayConfig(apiVersion: $version);
                Assert::fail('Expected ' . $version . ' to be refused');
            } catch (\InvalidArgumentException $exception) {
                Assert::string($exception->getMessage())->contains($message);
            }
        }

        Expect::exception(\InvalidArgumentException::class)->withMessage(
            'Stripe API version 2026-09-30.endive is not of the dahlia series this adapter maps; '
            . 'a different Stripe API series needs a different version of rasuvaeff/payments-stripe',
        );
        new StripeGatewayConfig(apiVersion: '2026-09-30.endive');
    }

    #[DataProvider('invalidCredentialProvider')]
    public function rejectsInvalidCredentials(string $secret): void
    {
        Expect::exception(\InvalidArgumentException::class);
        new StripeCredentials(secretKey: $secret);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCredentialProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['sk_test bad'];
        yield 'control' => ["sk_test_bad\n"];
        yield 'oversized' => [str_repeat('x', 513)];
    }

    #[DataProvider('invalidConfigProvider')]
    public function rejectsInvalidConfig(string $uri): void
    {
        Expect::exception(\InvalidArgumentException::class);
        new StripeGatewayConfig(apiBaseUri: $uri);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidConfigProvider(): iterable
    {
        yield 'http' => ['http://api.stripe.com'];
        yield 'trailing slash' => ['https://api.stripe.com/'];
        yield 'query' => ['https://api.stripe.com?x=1'];
        yield 'fragment' => ['https://api.stripe.com#x'];
    }

    /**
     * `#[\SensitiveParameter]` only redacts stack traces. A dump of the object
     * itself — `var_dump()`, an error-page dumper, a container dump — is how a
     * credential most often reaches a log, so the value is hidden there too,
     * and serializing it is refused outright rather than writing it to a cache
     * or a session.
     */
    #[DataProvider('secretCarrierProvider')]
    public function keepsSecretsOutOfDumpsAndSerialization(object $carrier, array $expectedDump): void
    {
        Assert::same($carrier->__debugInfo(), $expectedDump);

        Expect::exception(\LogicException::class);
        serialize($carrier);
    }

    #[DataProvider('secretCarrierProvider')]
    public function refusesToBeRestoredFromSerializedState(object $carrier, array $expectedDump): void
    {
        Assert::true($expectedDump !== []);

        Expect::exception(\LogicException::class);
        $carrier->__unserialize(['smuggled' => 'value']);
    }

    /**
     * Symfony VarDumper (`dump()`, `dd()`, the debug toolbar) reads the object
     * through an `(array)` cast and then overlays `__debugInfo()`: a key that
     * names the private property replaces it, any other key is added beside
     * it. So every property the cast exposes must come back from
     * `__debugInfo()` under its own mangled name, redacted — and `print_r()`
     * and `var_dump()` still show no secret.
     */
    #[DataProvider('secretValueProvider')]
    public function debugInfoOverridesEveryPropertyTheCastExposes(object $carrier, string $secret): void
    {
        $cast = (array) $carrier;
        $overlaid = array_replace($cast, $carrier->__debugInfo());

        Assert::same(array_keys($carrier->__debugInfo()), array_keys($cast));
        Assert::false(str_contains(var_export($overlaid, return: true), $secret));
        Assert::false(str_contains(print_r($carrier, return: true), $secret));
        ob_start();
        var_dump($carrier);
        Assert::false(str_contains((string) ob_get_clean(), $secret));
        Assert::same(json_encode($carrier), '{}');
    }

    /** @return iterable<string, array{object, non-empty-string}> */
    public static function secretValueProvider(): iterable
    {
        yield 'api credentials' => [new StripeCredentials(secretKey: 'sk_test_fixture'), 'sk_test_fixture'];
        yield 'webhook secret' => [new StripeWebhookSecret(value: 'whsec_fixture'), 'whsec_fixture'];
    }

    /** @return iterable<string, array{object, array<string, string>}> */
    public static function secretCarrierProvider(): iterable
    {
        yield 'api credentials' => [
            new StripeCredentials(secretKey: 'sk_test_fixture'),
            ["\0" . StripeCredentials::class . "\0secretKey" => '[REDACTED]'],
        ];
        yield 'webhook secret' => [
            new StripeWebhookSecret(value: 'whsec_fixture'),
            ["\0" . StripeWebhookSecret::class . "\0value" => '[REDACTED]'],
        ];
    }

}
