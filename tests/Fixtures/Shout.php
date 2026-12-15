<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests\Fixtures;

/** A step written as a class: the text in capitals. */
final class Shout
{
    public function __invoke(string $text): string
    {
        return strtoupper($text);
    }
}
