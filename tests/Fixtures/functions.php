<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests\Fixtures;

function whisper(string $text): string
{
    return strtolower($text);
}
