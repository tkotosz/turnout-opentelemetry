<?php

declare(strict_types=1);

namespace Turnout\OpenTelemetry\Tests;

use ArrayObject;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Assert;

/** The spans a test made, as the SDK exports them: kept in memory, read by name. */
final class Exported
{
    /** @var ArrayObject<int, mixed> */
    private ArrayObject $storage;

    private TracerProvider $provider;

    public function __construct()
    {
        $this->storage = new ArrayObject();
        $this->provider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($this->storage)));
    }

    public function tracer(): TracerInterface
    {
        return $this->provider->getTracer('turnout');
    }

    /** @return list<ImmutableSpan> in the order they ended */
    public function spans(): array
    {
        $spans = [];
        foreach ($this->storage as $span) {
            Assert::assertInstanceOf(ImmutableSpan::class, $span);
            $spans[] = $span;
        }

        return $spans;
    }

    /** @return list<string> the names of the spans, in the order they ended */
    public function names(): array
    {
        return array_map(static fn (ImmutableSpan $span): string => $span->getName(), $this->spans());
    }

    /** The one span of that name. */
    public function named(string $name): ImmutableSpan
    {
        $found = array_values(array_filter(
            $this->spans(),
            static fn (ImmutableSpan $span): bool => $span->getName() === $name,
        ));
        Assert::assertCount(1, $found, "one span named $name");

        return $found[0];
    }

    /** The name of the span's parent among those exported, or null for one whose parent is not. */
    public function parentOf(string $name): ?string
    {
        $parentId = $this->named($name)->getParentSpanId();
        foreach ($this->spans() as $span) {
            if ($span->getSpanId() === $parentId) {
                return $span->getName();
            }
        }

        return null;
    }

    /** @return array<mixed> */
    public function attributes(string $name): array
    {
        return $this->named($name)->getAttributes()->toArray();
    }
}
