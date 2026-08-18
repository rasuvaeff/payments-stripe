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

        Assert::same($action->clientSecret, 'pi_1_secret_test');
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

        Assert::same($action->__debugInfo(), ['clientSecret' => '[REDACTED]']);
        Assert::same($action->clientSecret, 'pi_fixture_secret_test');

        Expect::exception(\LogicException::class);
        serialize($action);
    }

    public function refusesToBeRestoredFromSerializedState(): void
    {
        $action = new ConfirmOnClient(clientSecret: 'pi_fixture_secret_test');

        Expect::exception(\LogicException::class);
        $action->__unserialize(['smuggled' => 'value']);
    }

}
