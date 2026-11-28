<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Payments\FormRequestBuilder;
use Rasuvaeff\Payments\JsonResponseDecoder;
use Rasuvaeff\Payments\Psr18Transport;

/**
 * Wires the default Stripe gateway composition from PSR implementations:
 * a PSR-18 client behind {@see Psr18Transport}, the form-encoded request
 * builder Stripe's API expects and the shared JSON response decoder.
 *
 * ```php
 * $gateway = StripeGatewayFactory::create(
 *     credentials: new StripeCredentials($_ENV['STRIPE_SECRET_KEY']),
 *     client: $psr18Client,
 *     requestFactory: $psr17Factory, // RequestFactoryInterface & StreamFactoryInterface
 *     clock: $clock,
 * );
 * ```
 *
 * Applications needing a custom transport or decoder still compose
 * {@see StripeGateway} by hand.
 *
 * @api
 */
final readonly class StripeGatewayFactory
{
    public static function create(
        StripeCredentials $credentials,
        ClientInterface $client,
        RequestFactoryInterface&StreamFactoryInterface $requestFactory,
        ClockInterface $clock,
        ?StripeGatewayConfig $config = null,
    ): StripeGateway {
        return new StripeGateway(
            credentials: $credentials,
            transport: new Psr18Transport(client: $client),
            requestBuilder: new FormRequestBuilder(requestFactory: $requestFactory, streamFactory: $requestFactory),
            responseDecoder: new JsonResponseDecoder(),
            clock: $clock,
            config: $config,
        );
    }
}
