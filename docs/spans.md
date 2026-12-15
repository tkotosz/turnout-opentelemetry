# What the spans say

`Spans` gives a run a span, and every stage the run goes through a span inside it: steps, tees,
error handlers, nested pipelines, and the constructs (`choose`, `each`, `all`, `validateAll`,
`validateEach`, `answering`), each holding the stages inside it. A span is a child of the span
current when it starts: the run's, the stage holding it, or, for a run, the request's or the
message's span made by another instrumentation. Each span is current while its stage runs, so what
a step does that is instrumented on its own (a database query, an HTTP call) falls inside the
step's span.

A run in the monitoring, a request for `POST /users` holding its run:

```text
POST /users                          (the HTTP instrumentation's)
└─ turnout POST /users               the run
   ├─ ReadSignUp                     a step written as a class
   ├─ SignUp                         a nested pipeline a class makes
   │  ├─ Check the name              a step given a name
   │  └─ SaveUser
   │     └─ INSERT INTO users        (the database instrumentation's)
   └─ RespondCreated
```

## Names

- **A run**: `turnout <name>`, the name the runner gives it (a route's, a command's, the
  pipeline's).
- **A stage**: the name it was given (`pipe($step, 'Check the stock')`); else, for a step, tee,
  handler or nested pipeline, what it is without the namespace: its class (`SignUp`), its function
  or method (`Users::find`), or for a closure where it is written (`closure at Api.php:12`); else,
  for a construct, its kind (`choose`, `each`).

## Attributes

On a stage's span:

| Attribute | Value |
|---|---|
| `turnout.kind` | `step`, `tee`, `handler`, `pipeline`, or the construct's kind |
| `code.function.name` | the function its code is, as PHP names it: `App\SignUp::__invoke`, `App\Users::find`; none for a closure or a construct |
| `code.file.path`, `code.line.number` | where it is written, when it is written somewhere (not for a pipeline given as an object) |
| `turnout.outcome` | `value`, `error` (a domain error) or `thrown` |
| `turnout.error` | the class of the domain error it gave |
| `error.type` | the class of the exception it threw |
| `turnout.spans_dropped` | how many stages inside it got no span ([the limit](#the-limit)) |

On a run's span:

| Attribute | Value |
|---|---|
| `turnout.run_id` | the run's id, when the run is recorded: the name of its trace file |
| `turnout.outcome` | `value`, `error`, `broken` (a stage threw, and the pipeline gave it on as its error) or `thrown` (an exception left the run) |
| `turnout.run_kept` | whether its trace was kept: a run to replay in the viewer |
| `turnout.spans_dropped` | how many of its outermost stages got no span |

The code attributes are OpenTelemetry's semantic conventions for code; the others are Turnout's.

## Errors

- **A stage that threw** ends with the error status, the exception's message as its description,
  and the exception recorded on it (an `exception` event with its class, message and stack
  trace). An exception that leaves the run (from code marked `#[NoThrow]`) fails every stage
  around it too.
- **A domain error** is an answer the pipeline handles (a 404, a 409): `turnout.outcome` is
  `error` and `turnout.error` names its class, and the status stays unset. An error rate in the
  monitoring then counts only what broke. A stage that gives on a `BrokenPipe` (what a stage
  holding one that threw gives) is the same: `turnout.error` is `Turnout\Pipeline\BrokenPipe`.
- **A run** ends with the error status when it ended `broken` or `thrown`.

## No values

A value never goes on a span: not the input a stage was given, not what it gave. Spans are sent
to a monitoring service and kept there; the values a run carries are often personal data. A run's
values, when they are needed, are in its trace file, which the application decides to keep (and
to keep values in) on its own: `turnout.run_id` names the file.

## The limit

An `each` over 10,000 items would make tens of thousands of spans. At most 200 stages of a run get
a span; set another limit with `most`:

```php
new Spans($tracer, most: 500);
```

Past it, a stage still runs but gets no span, and the nearest stage holding it that has a span
(or the run) counts it in `turnout.spans_dropped`. The stages are still in the run's trace file.
With `most: 0`, only runs get spans.

A run counts its own stages: a run started inside a stage of another (a use case a step runs
through the framework) has a limit of its own. Without a run span (a pipeline run with the library
only, and no `runStarted()`), each outermost stage counts on its own.
