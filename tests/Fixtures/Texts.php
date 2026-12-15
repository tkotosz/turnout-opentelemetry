<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests\Fixtures;

/** Steps written as a static method and as a function. */
final class Texts
{
    public static function exclaim(string $text): string
    {
        return "$text!";
    }
}
