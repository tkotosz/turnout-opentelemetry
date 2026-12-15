# Setting it up

`Spans` takes the tracer it makes spans with, and the most stages of a run that get a span:

```php
public function __construct(TracerInterface $tracer, int $most = 200)
```

The tracer comes from the application's OpenTelemetry SDK, configured as the application
configures it (OpenTelemetry's `OTEL_*` variables, or in code). This package needs OpenTelemetry's
API only: the SDK, the exporter and how spans are sent are the application's.

## In a Turnout application

Install the package, the SDK and the OTLP exporter:

```sh
composer require tkotosz/turnout-opentelemetry open-telemetry/sdk open-telemetry/exporter-otlp
```

Allow the Composer plugins the SDK asks for when Composer asks: `tbachert/spi` registers the
exporters, and `php-http/discovery` finds the HTTP client the OTLP exporter sends with (one is
needed, such as `symfony/http-client` or `guzzlehttp/guzzle`).

Then make `Spans` the container's `Observer`, in `config/services.php`:

```{code-block} php
:caption: config/services.php

<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Common\Util\ShutdownHandler;
use OpenTelemetry\SDK\Trace\TracerProviderFactory;
use Turnout\OpenTelemetry\Spans;
use Turnout\Pipeline\Observer;

return [
    // …

    // a span for every run and its stages, sent where the OTEL_* variables say
    Observer::class => static function (): Observer {
        $provider = (new TracerProviderFactory())->create();
        // spans are sent in batches: the last one when PHP ends
        ShutdownHandler::register($provider->shutdown(...));

        return new Spans($provider->getTracer('turnout'));
    },
];
```

The framework tells the container's `Observer` about every request and command it runs, and,
for an observer that implements `ObservesRuns` as `Spans` does, about each run as a whole: the run
span. The variables go in `.env` files or the server's environment, like the application's other
settings:

```sh
OTEL_SERVICE_NAME=my-api
OTEL_TRACES_EXPORTER=otlp
OTEL_EXPORTER_OTLP_ENDPOINT=http://collector:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
```

With `OTEL_TRACES_EXPORTER=none`, nothing is sent (tests, or where there is no collector).

The run's span is a child of the span current when the run starts: the request's span, when the
application's HTTP requests are instrumented too (OpenTelemetry's PSR-15 auto-instrumentation, or
a middleware of the application's own), so the run sits inside the request's trace beside its
database and HTTP calls.

A trace id in the application's log lines is the logger's business: OpenTelemetry's PSR-3
instrumentation, or a processor of the logger's.

## With the library only

`Spans` is an `Observer`: give it to a run.

```php
$spans = new Spans($tracerProvider->getTracer('turnout'));

$pipeline->run($input, $spans);
```

The stages' spans are children of the span current at that moment, as in an application. To
give the run a span of its own, tell `Spans` about the run, as a framework does
([Observing runs](https://turnout-pipeline.readthedocs.io/en/latest/observing.html#a-run-as-a-whole)
in the library's documentation):

```php
$spans->runStarted('Import users', null);
try {
    $result = $pipeline->run($input, $spans);
} catch (Throwable $exception) {
    $spans->runEnded('thrown', false);
    throw $exception;
}
$spans->runEnded(match (true) {
    $result instanceof BrokenPipe => 'broken',
    $result instanceof DomainError => 'error',
    default => 'value',
}, false);
```

The second argument of `runStarted()` is the run's id when it is recorded
(`Recorder::id()`), and the second of `runEnded()` whether its trace was kept.

One `Spans` serves any number of runs, one after the other, and runs started inside the stages
of another.
