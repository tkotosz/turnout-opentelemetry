<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests\Fixtures;

use Tkotosz\Types\Type;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

/** A class making a pipeline, used as a step. */
final class Greeting
{
    /** @return Pipeline<string, string, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Type::string(), 'Greeting')->pipe(static fn (string $name): string => "Hello, $name");
    }
}
