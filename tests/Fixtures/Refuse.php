<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests\Fixtures;

/** A step giving a domain error for an empty text. */
final class Refuse
{
    public function __invoke(string $text): string|NothingToSay
    {
        return $text === '' ? new NothingToSay() : $text;
    }
}
