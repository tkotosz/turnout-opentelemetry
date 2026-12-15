<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests;

use InvalidArgumentException;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Tkotosz\NoThrow\NoThrow;
use Tkotosz\Types\Type;
use Turnout\OpenTelemetry\Spans;
use Turnout\OpenTelemetry\Tests\Fixtures\Greeting;
use Turnout\OpenTelemetry\Tests\Fixtures\Lying;
use Turnout\OpenTelemetry\Tests\Fixtures\NothingToSay;
use Turnout\OpenTelemetry\Tests\Fixtures\Refuse;
use Turnout\OpenTelemetry\Tests\Fixtures\Shout;
use Turnout\OpenTelemetry\Tests\Fixtures\Texts;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Pipeline;

final class SpansTest extends TestCase
{
    private Exported $exported;

    protected function setUp(): void
    {
        $this->exported = new Exported();
    }

    public function testARunGetsASpanHoldingItsStages(): void
    {
        $spans = new Spans($this->exported->tracer());
        $say = Pipeline::for(Type::string(), 'Say')->pipe(new Shout())->pipe(new Refuse());

        $spans->runStarted('Say', '20261215-120000-000000-abcd');
        $say->run('hi', $spans);
        $spans->runEnded('value', true);

        self::assertSame(['Shout', 'Refuse', 'turnout Say'], $this->exported->names());
        self::assertSame('turnout Say', $this->exported->parentOf('Shout'));
        self::assertSame('turnout Say', $this->exported->parentOf('Refuse'));
        self::assertNull($this->exported->parentOf('turnout Say'));
        self::assertSame(
            [
                'turnout.run_id' => '20261215-120000-000000-abcd',
                'turnout.outcome' => 'value',
                'turnout.run_kept' => true,
            ],
            $this->exported->attributes('turnout Say'),
        );
        self::assertSame(StatusCode::STATUS_UNSET, $this->exported->named('turnout Say')->getStatus()->getCode());
    }

    public function testARunNotRecordedHasNoId(): void
    {
        $spans = new Spans($this->exported->tracer());

        $spans->runStarted('Say', null);
        $spans->runEnded('error', false);

        self::assertSame(
            ['turnout.outcome' => 'error', 'turnout.run_kept' => false],
            $this->exported->attributes('turnout Say'),
        );
    }

    public function testAStageSaysWhatItIsAndWhereItIsWritten(): void
    {
        $spans = new Spans($this->exported->tracer());

        Pipeline::for(Type::string())->pipe(new Shout())->run('hi', $spans);

        $invoke = new ReflectionMethod(Shout::class, '__invoke');
        self::assertSame(
            [
                'turnout.kind' => 'step',
                'code.function.name' => Shout::class . '::__invoke',
                'code.file.path' => $invoke->getFileName(),
                'code.line.number' => $invoke->getStartLine(),
                'turnout.outcome' => 'value',
            ],
            $this->exported->attributes('Shout'),
        );
        self::assertSame(StatusCode::STATUS_UNSET, $this->exported->named('Shout')->getStatus()->getCode());
    }

    public function testAFunctionAndAMethodAreNamedAsPhpNamesThem(): void
    {
        $spans = new Spans($this->exported->tracer());

        Pipeline::for(Type::string())
            ->pipe('Turnout\OpenTelemetry\Tests\Fixtures\whisper')
            ->pipe([Texts::class, 'exclaim'])
            ->run('HI', $spans);

        self::assertSame(
            'Turnout\OpenTelemetry\Tests\Fixtures\whisper',
            $this->exported->attributes('whisper')['code.function.name'],
        );
        self::assertSame(
            Texts::class . '::exclaim',
            $this->exported->attributes('Texts::exclaim')['code.function.name'],
        );
    }

    public function testAClosureIsNamedByWhereItIsWritten(): void
    {
        $spans = new Spans($this->exported->tracer());

        $line = __LINE__ + 1;
        Pipeline::for(Type::string())->pipe(static fn (string $text): string => "$text!")->run('hi', $spans);

        $name = 'closure at SpansTest.php:' . $line;
        self::assertSame(
            [
                'turnout.kind' => 'step',
                'code.file.path' => __FILE__,
                'code.line.number' => $line,
                'turnout.outcome' => 'value',
            ],
            $this->exported->attributes($name),
        );
    }

    public function testTheNameGivenWins(): void
    {
        $spans = new Spans($this->exported->tracer());

        Pipeline::for(Type::string())->pipe(new Shout(), 'Shout it')->run('hi', $spans);

        self::assertSame(['Shout it'], $this->exported->names());
    }

    public function testConstructsAreNamedByTheirKindAndHoldTheirStages(): void
    {
        $spans = new Spans($this->exported->tracer());
        $line = __LINE__ + 2;
        $shoutAll = Pipeline::for(Type::listOf(Type::string()))
            ->pipe(Pipeline::each(Pipeline::for(Type::string(), 'Each text')->pipe(new Shout())));

        $shoutAll->run(['a', 'b'], $spans);

        // a pipeline given to pipe() is a stage of its own: here the one each() makes
        self::assertSame(['Shout', 'Shout', 'each', 'each Each text'], $this->exported->names());
        self::assertSame('each Each text', $this->exported->parentOf('each'));
        foreach ($this->exported->spans() as $span) {
            if ($span->getName() === 'Shout') {
                self::assertSame($this->exported->named('each')->getSpanId(), $span->getParentSpanId());
            }
        }
        self::assertSame(
            [
                'turnout.kind' => 'each',
                'code.file.path' => __FILE__,
                'code.line.number' => $line,
                'turnout.outcome' => 'value',
            ],
            $this->exported->attributes('each'),
        );
    }

    public function testAPipelineAClassMakesIsNamedByTheClass(): void
    {
        $spans = new Spans($this->exported->tracer());

        Pipeline::for(Type::string())
            ->pipe(Greeting::class)
            ->resolve(static fn (string $class): object => new $class())
            ->run('Ann', $spans);

        $invoke = new ReflectionMethod(Greeting::class, '__invoke');
        $line = $invoke->getStartLine();
        self::assertIsInt($line);
        $step = 'closure at Greeting.php:' . ($line + 2);
        self::assertSame('Greeting', $this->exported->parentOf($step));
        self::assertSame(
            [
                'turnout.kind' => 'pipeline',
                'code.function.name' => Greeting::class . '::__invoke',
                'code.file.path' => $invoke->getFileName(),
                'code.line.number' => $invoke->getStartLine(),
                'turnout.outcome' => 'value',
            ],
            $this->exported->attributes('Greeting'),
        );
    }

    public function testADomainErrorIsAnOutcomeNotAnErrorStatus(): void
    {
        $spans = new Spans($this->exported->tracer());

        Pipeline::for(Type::string())->pipe(new Refuse())->run('', $spans);

        $attributes = $this->exported->attributes('Refuse');
        self::assertSame('error', $attributes['turnout.outcome']);
        self::assertSame(NothingToSay::class, $attributes['turnout.error']);
        self::assertSame(StatusCode::STATUS_UNSET, $this->exported->named('Refuse')->getStatus()->getCode());
        self::assertSame([], $this->exported->named('Refuse')->getEvents());
    }

    public function testAStageThatThrewHasTheErrorStatusAndTheExceptionRecorded(): void
    {
        $spans = new Spans($this->exported->tracer());
        $explode = static fn (string $text): string => throw new RuntimeException("no $text");
        $line = __LINE__ - 1;

        $spans->runStarted('Explode', null);
        Pipeline::for(Type::string())
            ->pipe($explode, 'Explode')
            ->pipeError(#[NoThrow] static fn (BrokenPipe $broken): string => 'broken', 'Recover')
            ->run('way', $spans);
        $spans->runEnded('broken', false);

        $explode = $this->exported->named('Explode');
        self::assertSame(StatusCode::STATUS_ERROR, $explode->getStatus()->getCode());
        self::assertSame('no way', $explode->getStatus()->getDescription());
        self::assertSame(
            [
                'turnout.kind' => 'step',
                'code.file.path' => __FILE__,
                'code.line.number' => $line,
                'turnout.outcome' => 'thrown',
                'error.type' => RuntimeException::class,
            ],
            $this->exported->attributes('Explode'),
        );
        $events = $explode->getEvents();
        self::assertCount(1, $events);
        self::assertSame('exception', $events[0]->getName());
        self::assertSame(RuntimeException::class, $events[0]->getAttributes()->get('exception.type'));

        self::assertSame(StatusCode::STATUS_UNSET, $this->exported->named('Recover')->getStatus()->getCode());
        $run = $this->exported->named('turnout Explode');
        self::assertSame(StatusCode::STATUS_ERROR, $run->getStatus()->getCode());
        self::assertSame('the run ended broken', $run->getStatus()->getDescription());
    }

    public function testAStageGivingOnABrokenPipeGivesADomainError(): void
    {
        $spans = new Spans($this->exported->tracer());

        Pipeline::for(Type::string())
            ->pipe(Pipeline::for(Type::string(), 'Inner')->pipe(
                static fn (string $text): string => throw new RuntimeException($text),
                'Explode',
            ))
            ->run('way', $spans);

        self::assertSame('Explode', $this->exported->names()[0]);
        $attributes = $this->exported->attributes('Inner');
        self::assertSame('error', $attributes['turnout.outcome']);
        self::assertSame(BrokenPipe::class, $attributes['turnout.error']);
        self::assertSame(StatusCode::STATUS_UNSET, $this->exported->named('Inner')->getStatus()->getCode());
    }

    public function testAnExceptionLeavingTheRunFailsEveryStageAroundIt(): void
    {
        $spans = new Spans($this->exported->tracer());
        $pipeline = Pipeline::for(Type::string())
            ->pipe(Pipeline::for(Type::string(), 'Inner')->pipe(new Lying(), 'Explode'));

        $spans->runStarted('Leave', null);
        $thrown = null;
        try {
            $pipeline->run('way', $spans);
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }
        $spans->runEnded('thrown', false);

        self::assertInstanceOf(RuntimeException::class, $thrown, 'the exception left the run');

        self::assertSame(['Explode', 'Inner', 'turnout Leave'], $this->exported->names());
        self::assertSame(StatusCode::STATUS_ERROR, $this->exported->named('Inner')->getStatus()->getCode());
        self::assertSame('thrown', $this->exported->attributes('Inner')['turnout.outcome']);
        $run = $this->exported->named('turnout Leave');
        self::assertSame('the run ended thrown', $run->getStatus()->getDescription());
    }

    public function testValuesNeverGoOnSpans(): void
    {
        $spans = new Spans($this->exported->tracer());

        $spans->runStarted('Say', null);
        Pipeline::for(Type::string())->pipe(new Shout())->run('secret', $spans);
        $spans->runEnded('value', false);

        foreach ($this->exported->spans() as $span) {
            $written = json_encode($span->getAttributes()->toArray(), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsStringIgnoringCase('secret', $written);
        }
    }

    public function testWithoutARunSpanStagesAreChildrenOfTheCurrentSpan(): void
    {
        $spans = new Spans($this->exported->tracer());
        $request = $this->exported->tracer()->spanBuilder('GET /say')->startSpan();
        $scope = $request->activate();

        Pipeline::for(Type::string())->pipe(new Shout())->pipe(new Refuse())->run('hi', $spans);

        $scope->detach();
        $request->end();
        self::assertSame('GET /say', $this->exported->parentOf('Shout'));
        self::assertSame('GET /say', $this->exported->parentOf('Refuse'));
    }

    public function testTheSpanOfAStageIsCurrentWhileItRuns(): void
    {
        $spans = new Spans($this->exported->tracer());
        $tracer = $this->exported->tracer();

        Pipeline::for(Type::string())
            ->pipe(static function (string $text) use ($tracer): string {
                $tracer->spanBuilder('SELECT')->startSpan()->end();

                return $text;
            }, 'Query')
            ->run('hi', $spans);

        self::assertSame('Query', $this->exported->parentOf('SELECT'));
        self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'nothing is left current');
    }

    public function testTheRunSpanIsHeldByTheSpanCurrentWhenItStarts(): void
    {
        $spans = new Spans($this->exported->tracer());
        $request = $this->exported->tracer()->spanBuilder('GET /say')->startSpan();
        $scope = $request->activate();

        $spans->runStarted('Say', null);
        $spans->runEnded('value', false);
        $scope->detach();
        $request->end();

        self::assertSame('GET /say', $this->exported->parentOf('turnout Say'));
        self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'nothing is left current');
    }

    public function testPastTheLimitStagesGetNoSpanAndTheHoldingStageCountsThem(): void
    {
        $spans = new Spans($this->exported->tracer(), most: 3);
        $shoutAll = Pipeline::for(Type::listOf(Type::string()))
            ->pipe(Pipeline::each(Pipeline::for(Type::string())->pipe(new Shout())));

        $spans->runStarted('Shout all', null);
        $shoutAll->run(['a', 'b', 'c', 'd', 'e'], $spans);
        $spans->runEnded('value', false);

        // the pipeline each() makes, each, and the first item's step
        self::assertSame(['Shout', 'each', 'each string', 'turnout Shout all'], $this->exported->names());
        self::assertSame(4, $this->exported->attributes('each')['turnout.spans_dropped']);
        self::assertArrayNotHasKey('turnout.spans_dropped', $this->exported->attributes('turnout Shout all'));
    }

    public function testAtMost200StagesOfARunGetASpanUnlessSaidOtherwise(): void
    {
        $spans = new Spans($this->exported->tracer());
        $shoutAll = Pipeline::for(Type::listOf(Type::string()))
            ->pipe(Pipeline::each(Pipeline::for(Type::string())->pipe(new Shout())));

        $spans->runStarted('Shout all', null);
        $shoutAll->run(array_fill(0, 250, 'a'), $spans);
        $spans->runEnded('value', false);

        // the run, the pipeline each() makes, each, and 198 items' steps
        self::assertCount(201, $this->exported->spans());
        self::assertSame(52, $this->exported->attributes('each')['turnout.spans_dropped']);
    }

    public function testStagesWithoutASpanEndAsAnyOther(): void
    {
        $spans = new Spans($this->exported->tracer(), most: 1);
        $refused = Pipeline::for(Type::string(), 'Refused')->pipe(new Refuse());
        $thrown = Pipeline::for(Type::string(), 'Thrown')
            ->pipe(static fn (string $text): string => throw new RuntimeException($text));

        Pipeline::for(Type::string())->pipe($refused)->run('', $spans);
        Pipeline::for(Type::string())->pipe($thrown)->run('', $spans);

        self::assertSame(['Refused', 'Thrown'], $this->exported->names());
        self::assertSame(1, $this->exported->attributes('Refused')['turnout.spans_dropped']);
        self::assertSame(1, $this->exported->attributes('Thrown')['turnout.spans_dropped']);
        self::assertSame(StatusCode::STATUS_UNSET, $this->exported->named('Thrown')->getStatus()->getCode());
        self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'nothing is left current');
    }

    public function testStagesInsideAStageWithoutASpanAreCountedByTheNearestThatHasOne(): void
    {
        $spans = new Spans($this->exported->tracer(), most: 1);
        $nested = Pipeline::for(Type::string())
            ->pipe(Pipeline::for(Type::string(), 'Outer')->pipe(
                Pipeline::for(Type::string(), 'Inner')->pipe(new Shout()),
            ));

        $nested->run('a', $spans);

        self::assertSame(['Outer'], $this->exported->names());
        self::assertSame(2, $this->exported->attributes('Outer')['turnout.spans_dropped']);
    }

    public function testWithNoSpansForStagesTheRunCountsThem(): void
    {
        $spans = new Spans($this->exported->tracer(), most: 0);

        $spans->runStarted('Say', null);
        Pipeline::for(Type::string())->pipe(new Shout())->pipe(new Refuse())->run('hi', $spans);
        $spans->runEnded('value', false);

        self::assertSame(['turnout Say'], $this->exported->names());
        self::assertSame(2, $this->exported->attributes('turnout Say')['turnout.spans_dropped']);
    }

    public function testWithoutARunOrAStageWithASpanDroppedStagesAreNotCounted(): void
    {
        $spans = new Spans($this->exported->tracer(), most: 0);

        Pipeline::for(Type::string())->pipe(new Shout())->run('hi', $spans);

        self::assertSame([], $this->exported->names());
    }

    public function testTheLimitCountsAgainForEachRun(): void
    {
        $spans = new Spans($this->exported->tracer(), most: 1);
        $say = Pipeline::for(Type::string())->pipe(new Shout())->pipe(new Refuse());

        foreach (['one', 'two'] as $run) {
            $spans->runStarted($run, null);
            $say->run('hi', $spans);
            $spans->runEnded('value', false);
        }

        self::assertSame(['Shout', 'turnout one', 'Shout', 'turnout two'], $this->exported->names());
    }

    public function testWithoutARunTheLimitCountsForEachOutermostStage(): void
    {
        $spans = new Spans($this->exported->tracer(), most: 2);
        $nested = Pipeline::for(Type::string())
            ->pipe(Pipeline::for(Type::string(), 'First')->pipe(new Shout())->pipe(new Refuse()))
            ->pipe(Pipeline::for(Type::string(), 'Second')->pipe(new Shout())->pipe(new Refuse()));

        $nested->run('hi', $spans);

        self::assertSame(['Shout', 'First', 'Shout', 'Second'], $this->exported->names());
        self::assertSame(1, $this->exported->attributes('First')['turnout.spans_dropped']);
        self::assertSame(1, $this->exported->attributes('Second')['turnout.spans_dropped']);
    }

    public function testARunInsideAStageHasALimitOfItsOwnAndGivesTheOuterOneBack(): void
    {
        $spans = new Spans($this->exported->tracer(), most: 2);
        $inner = Pipeline::for(Type::string())->pipe(new Shout());
        $outer = Pipeline::for(Type::string())
            ->pipe(static function (string $text) use ($spans, $inner): string|BrokenPipe {
                $spans->runStarted('Inner', null);
                $shouted = $inner->run($text, $spans);
                $spans->runEnded('value', false);

                return $shouted;
            }, 'Run inside')
            ->pipe(new Refuse())
            ->pipe(new Shout(), 'Past the limit');

        $spans->runStarted('Outer', null);
        $outer->run('hi', $spans);
        $spans->runEnded('value', false);

        self::assertSame(
            ['Shout', 'turnout Inner', 'Run inside', 'Refuse', 'turnout Outer'],
            $this->exported->names(),
        );
        self::assertSame('Run inside', $this->exported->parentOf('turnout Inner'));
        self::assertSame('turnout Inner', $this->exported->parentOf('Shout'));
        self::assertSame(1, $this->exported->attributes('turnout Outer')['turnout.spans_dropped']);
    }

    public function testTheEndOfARunEndsTheStagesStillOpenInIt(): void
    {
        $spans = new Spans($this->exported->tracer());
        $outer = new StepDescription('step', 'App\Outer', 'string', 'string');
        $inner = new StepDescription('step', 'App\Inner', 'string', 'string');

        $spans->runStarted('Say', null);
        $spans->started($outer, 'hi');
        $spans->started($inner, 'hi');
        $spans->runEnded('thrown', false);

        self::assertSame(['Inner', 'Outer', 'turnout Say'], $this->exported->names());
        self::assertSame('Outer', $this->exported->parentOf('Inner'));
        self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'nothing is left current');
    }

    public function testTheEndOfARunWithoutOneChangesNothing(): void
    {
        $spans = new Spans($this->exported->tracer());
        $step = new StepDescription('step', 'App\Open', 'string', 'string');

        $spans->started($step, 'hi');
        $spans->runEnded('value', false);
        self::assertSame([], $this->exported->names());

        $spans->gave($step, 'hi');
        self::assertSame(['Open'], $this->exported->names());
    }

    public function testTheEndOfAStageWhenNoneIsOpenChangesNothing(): void
    {
        $spans = new Spans($this->exported->tracer());
        $step = new StepDescription('step', 'App\Never', 'string', 'string');

        $spans->runStarted('Say', null);
        $spans->gave($step, 'hi');
        $spans->gave($step, new NothingToSay());
        $spans->failed($step, new RuntimeException('no'));
        self::assertSame([], $this->exported->names());
        $spans->runEnded('value', false);
        $spans->gave($step, 'hi');

        self::assertSame(['turnout Say'], $this->exported->names());
        self::assertSame(StatusCode::STATUS_UNSET, $this->exported->named('turnout Say')->getStatus()->getCode());
    }

    public function testALabelWithoutANamespaceIsTheName(): void
    {
        $spans = new Spans($this->exported->tracer());
        $step = new StepDescription('handler', 'Recover', 'string', 'string', file: '/app/Recover.php', line: 7);

        $spans->started($step, 'hi');
        $spans->gave($step, 'hi');

        self::assertSame(
            [
                'turnout.kind' => 'handler',
                'code.function.name' => 'Recover::__invoke',
                'code.file.path' => '/app/Recover.php',
                'code.line.number' => 7,
                'turnout.outcome' => 'value',
            ],
            $this->exported->attributes('Recover'),
        );
    }

    public function testWithoutANameOrALabelTheKindIsTheName(): void
    {
        $spans = new Spans($this->exported->tracer());
        $empty = new StepDescription('tee', '', 'string', 'string', name: '');
        $endsInASeparator = new StepDescription('step', 'App\\', 'string', 'string');
        $construct = new StepDescription('validateAll', 'validate all', 'string', 'string');

        foreach ([$empty, $endsInASeparator, $construct] as $step) {
            $spans->started($step, 'hi');
            $spans->gave($step, 'hi');
        }

        self::assertSame(['tee', 'step', 'validateAll'], $this->exported->names());
    }

    public function testAConstructWrittenSomewhereHasNoFunctionName(): void
    {
        $spans = new Spans($this->exported->tracer());
        $step = new StepDescription('choose', 'choose', 'string', 'mixed', file: '/app/Api.php', line: 12);

        $spans->started($step, 'hi');
        $spans->gave($step, 'hi');

        self::assertSame(
            [
                'turnout.kind' => 'choose',
                'code.file.path' => '/app/Api.php',
                'code.line.number' => 12,
                'turnout.outcome' => 'value',
            ],
            $this->exported->attributes('choose'),
        );
    }

    public function testTheLimitIsNeverNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Spans: most must be 0 or more, -1 given');

        new Spans($this->exported->tracer(), most: -1);
    }
}
