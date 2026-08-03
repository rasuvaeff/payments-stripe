<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Rasuvaeff\Payments\TransportInterface;

final class QueueTransport implements TransportInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface> */
    private array $responses;

    public function __construct(ResponseInterface ...$responses)
    {
        $this->responses = array_values($responses);
    }

    #[\Override]
    public function send(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return array_shift($this->responses)
            ?? throw new \LogicException('No queued Stripe response');
    }
}
