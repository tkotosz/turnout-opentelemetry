<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests\Fixtures;

use RuntimeException;
use Tkotosz\NoThrow\NoThrow;

/**
 * A step claiming to throw nothing, and throwing: its exception leaves the run. Left out of
 * PHPStan's analysis (phpstan.dist.neon), which would refuse the claim, rightly.
 */
#[NoThrow]
final class Lying
{
    public function __invoke(string $text): string
    {
        throw new RuntimeException($text);
    }
}
