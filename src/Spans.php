<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry;

use InvalidArgumentException;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use Throwable;
use Turnout\OpenTelemetry\Internal\Frame;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\ObservesRuns;

/**
 * OpenTelemetry spans for pipeline runs: an observer giving every stage a run goes through
 * (steps, tees, handlers, nested pipelines and constructs) a span, a child of the span current
 * when it starts, and, when told about the run as a whole (`ObservesRuns`), a span for the run
 * holding them. Each span is made current while its stage runs, so the spans of what a step
 * does (a database query, an HTTP call, instrumented on their own) fall inside it.
 *
 * Values never go on a span: a stage's span says what it is, where it is written and how it
 * ended (a value, a domain error by class, or an exception, recorded, with the error status).
 * A domain error is an answer the pipeline handles: its span keeps the status unset, so an error
 * rate in the monitoring counts only what broke.
 *
 * At most `$most` stages of a run get a span: past it, a stage still runs but gets no span, and
 * the stage holding it (or the run) counts it in `turnout.spans_dropped`. Without a run span (a
 * pipeline run with only `$pipeline->run($input, $spans)`), each outermost stage counts on its own.
 */
final class Spans implements ObservesRuns
{
    /** @var list<Frame> the run and the stages open now, the innermost last */
    private array $open = [];

    /** How many more stages of the current run get a span. */
    private int $left;

    /**
     * @param TracerInterface $tracer the tracer the spans are made with (the application's
     *                                provider gives it: `$provider->getTracer('turnout')`)
     * @param int $most the most stages of a run that get a span
     * @throws InvalidArgumentException when `$most` is negative
     */
    public function __construct(private readonly TracerInterface $tracer, private readonly int $most = 200)
    {
        if ($most < 0) {
            throw new InvalidArgumentException(sprintf('Spans: most must be 0 or more, %d given', $most));
        }
        $this->left = $most;
    }

    /** A span for the run, `turnout <name>`, with its id when it is recorded: current until the run ends. */
    public function runStarted(string $name, ?string $runId): void
    {
        $span = $this->tracer->spanBuilder('turnout ' . $name);
        if ($runId !== null) {
            $span->setAttribute('turnout.run_id', $runId);
        }
        $this->open[] = Frame::run($span->startSpan(), $this->left);
        $this->left = $this->most;
    }

    /**
     * The run's span ended, with how the run ended and whether its trace was kept; the error status
     * when something broke (`broken`, `thrown`). A stage still open inside it (one the observer was
     * not told the end of) is ended first. Told without a run open, it does nothing.
     */
    public function runEnded(string $outcome, bool $kept): void
    {
        $at = array_key_last(array_filter($this->open, static fn (Frame $frame): bool => $frame->isRun()));
        if ($at === null) {
            return;
        }
        $run = $this->open[$at];
        foreach (array_reverse(array_slice($this->open, $at + 1)) as $inside) {
            $inside->close();
        }
        $this->open = array_slice($this->open, 0, $at);

        $run->span?->setAttribute('turnout.outcome', $outcome);
        $run->span?->setAttribute('turnout.run_kept', $kept);
        if ($outcome === 'broken' || $outcome === 'thrown') {
            $run->span?->setStatus(StatusCode::STATUS_ERROR, "the run ended $outcome");
        }
        $run->close();
        $this->left = $run->outerLeft ?? $this->most;
    }

    /** A span for the stage, a child of the span current now, or none past the limit. */
    public function started(StepDescription $step, mixed $input): void
    {
        if ($this->open === []) {
            $this->left = $this->most;
        }
        if ($this->left === 0) {
            $this->countDropped();
            $this->open[] = Frame::dropped();

            return;
        }
        $this->left--;

        $span = $this->tracer->spanBuilder(self::name($step))->setAttribute('turnout.kind', $step->kind);
        if ($step->file !== null) {
            $function = self::functionName($step);
            if ($function !== null) {
                $span->setAttribute('code.function.name', $function);
            }
            $span->setAttribute('code.file.path', $step->file);
            $span->setAttribute('code.line.number', $step->line);
        }
        $this->open[] = Frame::stage($span->startSpan());
    }

    /** The stage's span ended: it gave a value, or a domain error (its class). */
    public function gave(StepDescription $step, mixed $output): void
    {
        $frame = $this->endingStage();
        if ($output instanceof DomainError) {
            $frame?->span?->setAttribute('turnout.outcome', 'error');
            $frame?->span?->setAttribute('turnout.error', $output::class);
        } else {
            $frame?->span?->setAttribute('turnout.outcome', 'value');
        }
        $frame?->close();
    }

    /** The stage's span ended with the error status: it threw; the exception is recorded on it. */
    public function failed(StepDescription $step, Throwable $exception): void
    {
        $frame = $this->endingStage();
        $frame?->span?->setAttribute('turnout.outcome', 'thrown');
        $frame?->span?->setAttribute('error.type', $exception::class);
        $frame?->span?->recordException($exception);
        $frame?->span?->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());
        $frame?->close();
    }

    /** The stage open innermost, taken off the stack; none when the run is innermost, or nothing is open. */
    private function endingStage(): ?Frame
    {
        $last = $this->open === [] ? null : $this->open[array_key_last($this->open)];
        if ($last === null || $last->isRun()) {
            return null;
        }
        array_pop($this->open);

        return $last;
    }

    /** A stage given no span is counted by the innermost open stage (or run) that has one. */
    private function countDropped(): void
    {
        foreach (array_reverse($this->open) as $frame) {
            if ($frame->span !== null) {
                $frame->dropped++;

                return;
            }
        }
    }

    /**
     * The name it was given; else, for a step, tee, handler or nested pipeline, its label without
     * the namespace (`SignUp`, `Users::find`, `closure at Api.php:12`); else, for a construct,
     * its kind (`choose`).
     *
     * @return non-empty-string
     */
    private static function name(StepDescription $step): string
    {
        if ($step->name !== null && $step->name !== '') {
            return $step->name;
        }
        if (!self::hasLabel($step)) {
            return $step->kind;
        }
        $parts = explode('\\', $step->label);
        $short = $parts[array_key_last($parts)];

        return $short !== '' ? $short : $step->kind;
    }

    /**
     * The function its file and line are of, as PHP names it (`App\SignUp::__invoke`,
     * `App\Users::find`, `App\shout`); none for a closure or a construct.
     */
    private static function functionName(StepDescription $step): ?string
    {
        if (!self::hasLabel($step) || str_starts_with($step->label, 'closure at ')) {
            return null;
        }
        if (str_contains($step->label, '::') || function_exists($step->label)) {
            return $step->label;
        }

        return $step->label . '::__invoke';
    }

    /** A step, tee, handler or nested pipeline: labelled by its class, function or closure. */
    private static function hasLabel(StepDescription $step): bool
    {
        return in_array($step->kind, ['step', 'tee', 'handler', 'pipeline'], true);
    }
}
