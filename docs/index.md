# Turnout OpenTelemetry

OpenTelemetry spans for [Turnout](https://turnout-pipeline.readthedocs.io/) pipeline runs: a span
for a run, and one inside it for every stage the run goes through, sent over OTLP to any monitoring
that takes it (Grafana, Jaeger, New Relic, Datadog, Elastic, …). A run's trace file stays what the
viewer replays; the spans are the same run in the form monitoring takes in, inside the request's or
the message's trace.

```sh
composer require tkotosz/turnout-opentelemetry
```

`Spans` is an observer of the library's (`Turnout\Pipeline\ObservesRuns`). The package needs the
library and OpenTelemetry's API only: the application brings the SDK and its exporter.

```{toctree}
:maxdepth: 2

spans
setup
```
