<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

use Psr\Clock\ClockInterface;

final readonly class FixedClock implements ClockInterface
{
    public function __construct(private \DateTimeImmutable $time) {}

    #[\Override]
    public function now(): \DateTimeImmutable
    {
        return $this->time;
    }
}
