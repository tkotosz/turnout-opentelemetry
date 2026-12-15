# tkotosz/turnout-opentelemetry

[![License](https://poser.pugx.org/tkotosz/turnout-opentelemetry/license)](https://packagist.org/packages/tkotosz/turnout-opentelemetry)
[![Latest Stable Version](https://poser.pugx.org/tkotosz/turnout-opentelemetry/version)](https://packagist.org/packages/tkotosz/turnout-opentelemetry)
[![CI](https://github.com/tkotosz/turnout-opentelemetry/actions/workflows/ci.yml/badge.svg)](https://github.com/tkotosz/turnout-opentelemetry/actions/workflows/ci.yml)
[![Documentation](https://readthedocs.org/projects/turnout-opentelemetry/badge/?version=latest)](https://turnout-opentelemetry.readthedocs.io/)

OpenTelemetry spans for [Turnout](https://github.com/tkotosz/turnout-pipeline) pipeline runs: a
span for a run, and one inside it for every stage the run goes through (steps, handlers, nested
pipelines, constructs), sent over OTLP to any monitoring that takes it. A stage's span says what
it is, where it is written and how it ended; values never go on spans.

`Spans` is the library's observer (`Turnout\Pipeline\ObservesRuns`). It needs the library and
OpenTelemetry's API only: the application brings the SDK and its exporter, as for any
OpenTelemetry instrumentation.

```sh
composer require tkotosz/turnout-opentelemetry
```

PHP 8.4 or later.

## Usage

```php
<?php

use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Tkotosz\Types\Type;
use Turnout\OpenTelemetry\Spans;
use Turnout\Pipeline\Pipeline;

$exporter = new InMemoryExporter(); // an application sends them over OTLP instead
$provider = new TracerProvider(new SimpleSpanProcessor($exporter));
$spans = new Spans($provider->getTracer('turnout'));

$shout = Pipeline::for(Type::string(), 'Shout')
    ->pipe(static fn (string $text): string => trim($text), 'Trim')
    ->pipe(static fn (string $text): string => strtoupper($text), 'Shout it');

$spans->runStarted('Shout', null); // the framework tells it of every run it makes
$shout->run(' hi ', $spans);
$spans->runEnded('value', false);

foreach ($exporter->getSpans() as $span) {
    echo $span->getName(), ': ', $span->getAttributes()->get('turnout.outcome'), "\n";
}
// Trim: value
// Shout it: value
// turnout Shout: value
```

In a Turnout application, `Spans` is the container's `Observer` (`config/services.php`), and the
framework tells it of every request and command it runs.

## Documentation

- [What the spans say](https://turnout-opentelemetry.readthedocs.io/en/latest/spans.html): names,
  attributes, errors, the limit on spans per run.
- [Setting it up](https://turnout-opentelemetry.readthedocs.io/en/latest/setup.html): in a Turnout
  application, and with the library only.

## Development

```sh
composer install
vendor/bin/phpunit                 # the tests, and the README's example
vendor/bin/phpstan analyse         # level max, strict rules
vendor/bin/phpcs                   # code style (PSR-12, classes imported with use); vendor/bin/phpcbf fixes it
```

## License

MIT, see `LICENSE`.
