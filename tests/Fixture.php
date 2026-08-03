<?php

declare(strict_types=1);

namespace Rasuvaeff\PaymentsStripe\Tests;

final class Fixture
{
    public static function read(string $name): string
    {
        $contents = file_get_contents(__DIR__ . '/../fixtures/v1/' . $name . '.json');

        if (!is_string($contents)) {
            throw new \RuntimeException('Unable to read fixture "' . $name . '"');
        }

        return $contents;
    }

    private function __construct() {}
}
