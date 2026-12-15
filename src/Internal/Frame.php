<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Internal;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\ScopeInterface;

/**
 * @internal A run or a stage open on the stack of `Spans`: its span, made current while it is
 * open, or none for a stage past the limit; how many stages inside it were given no span; for a
 * run, the stages the run outside it had left, given back when it ends.
 */
final class Frame
{
    public int $dropped = 0;

    private function __construct(
        public readonly ?SpanInterface $span,
        public readonly ?ScopeInterface $scope,
        public readonly ?int $outerLeft,
    ) {
    }

    /** A run's span, made current; `$outerLeft`: the stages the run outside it had left. */
    public static function run(SpanInterface $span, int $outerLeft): self
    {
        return new self($span, $span->activate(), $outerLeft);
    }

    /** A stage's span, made current. */
    public static function stage(SpanInterface $span): self
    {
        return new self($span, $span->activate(), null);
    }

    /** A stage past the limit: no span. */
    public static function dropped(): self
    {
        return new self(null, null, null);
    }

    public function isRun(): bool
    {
        return $this->outerLeft !== null;
    }

    /** Its span ended, with how many stages inside it were given none; the span before it current again. */
    public function close(): void
    {
        if ($this->dropped > 0) {
            $this->span?->setAttribute('turnout.spans_dropped', $this->dropped);
        }
        $this->scope?->detach();
        $this->span?->end();
    }
}
