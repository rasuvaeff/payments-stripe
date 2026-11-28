<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Rasuvaeff\PaymentsStripe\ConfirmOnClient;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(ConfirmOnClient::class)]
final class ConfirmOnClientTest
{
    public function exposesTheSecretAndItsType(): void
    {
        $action = new ConfirmOnClient(clientSecret: 'pi_1_secret_test');

        Assert::same($action->clientSecret(), 'pi_1_secret_test');
        Assert::same($action->type(), 'confirm_on_client');
    }

    #[DataProvider('invalidSecretProvider')]
    public function rejectsInvalidSecrets(string $clientSecret, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);
        new ConfirmOnClient(clientSecret: $clientSecret);
    }

    public static function invalidSecretProvider(): iterable
    {
        yield 'empty' => ['', 'Client secret must not be empty'];
        yield 'oversized' => [str_repeat('s', 513), 'Client secret must not exceed 512 bytes'];
    }

    /**
     * The client secret is meant for the customer's browser, not for a log
     * line: it is scoped to one PaymentIntent but still confirms a payment.
     */
    public function keepsTheClientSecretOutOfDumpsAndSerialization(): void
    {
        $action = new ConfirmOnClient(clientSecret: 'pi_fixture_secret_test');

        Assert::same($action->__debugInfo(), ["\0" . ConfirmOnClient::class . "\0clientSecret" => '[REDACTED]']);
        Assert::same($action->clientSecret(), 'pi_fixture_secret_test');

        Expect::exception(\LogicException::class);
        serialize($action);
    }

    /**
     * Symfony VarDumper overlays `__debugInfo()` on an `(array)` cast: only a
     * key naming the private property replaces it, any other key is shown
     * beside the clear value.
     */
    public function debugInfoOverridesEveryPropertyTheCastExposes(): void
    {
        $action = new ConfirmOnClient(clientSecret: 'pi_fixture_secret_test');
        $cast = (array) $action;

        Assert::same(array_keys($action->__debugInfo()), array_keys($cast));
        Assert::false(str_contains(var_export(array_replace($cast, $action->__debugInfo()), return: true), 'pi_fixture_secret_test'));
        Assert::false(str_contains(print_r($action, return: true), 'pi_fixture_secret_test'));
    }

    public function acceptsTheBoundaryLengths(): void
    {
        Assert::same((new ConfirmOnClient(clientSecret: 's'))->clientSecret(), 's');
        Assert::same((new ConfirmOnClient(clientSecret: str_repeat('s', 512)))->clientSecret(), str_repeat('s', 512));
    }

    /**
     * `json_encode()` of a PaymentAttempt used to carry `client_secret` in clear
     * because the property was public (review 2026-11-28, S-C6).
     */
    public function keepsTheClientSecretOutOfJsonAndArrayDumps(): void
    {
        $action = new ConfirmOnClient(clientSecret: 'pi_fixture_secret_test');

        Assert::same(json_encode($action), '{}');
        Assert::string(var_export(get_object_vars($action), return: true))->notContains('pi_fixture_secret_test');
    }

    public function refusesToBeRestoredFromSerializedState(): void
    {
        $action = new ConfirmOnClient(clientSecret: 'pi_fixture_secret_test');

        Expect::exception(\LogicException::class);
        $action->__unserialize(['smuggled' => 'value']);
    }

}
