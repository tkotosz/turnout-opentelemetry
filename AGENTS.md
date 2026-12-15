# tkotosz/turnout-opentelemetry

OpenTelemetry spans for Turnout pipeline runs (`src/`, namespace `Turnout\OpenTelemetry\`): `Spans`,
the library's `ObservesRuns` observer, a span per run and per stage. At run time it needs
`tkotosz/turnout-pipeline` and `open-telemetry/api` only; the SDK is a development dependency, for
the tests (its in-memory exporter, `tests/Exported.php`), with `nyholm/psr7` and
`symfony/http-client` only because the SDK requires a PSR-17 and a PSR-18 implementation, and
`open-telemetry/sem-conv` at `^1.38` only because older SDK releases allow a sem-conv too old for
them (the lowest-dependencies run breaks without it). `tkotosz/turnout-phpstan` types the
pipelines in the tests; `thecodingmachine/safe` is for the tests only.

- Install: `composer install` (`composer.lock` is not committed: CI resolves the dependencies
  fresh, highest and lowest).
- Tests: `vendor/bin/phpunit`. `tests/ReadmeTest.php` runs the README's example: its comments on
  their own lines are what it must print.
- Static analysis: `vendor/bin/phpstan analyse` (level max, `src/` and `tests/`; with the
  deprecation rules, the PHPUnit extension and the strict rules, `?:` allowed, and Turnout's
  extension). `tests/Fixtures/Lying.php`, a step claiming `#[NoThrow]` and throwing on purpose, is
  left out.
- Code style: `vendor/bin/phpcs` (PSR-12, and classes imported with `use`, root-namespace ones too),
  `vendor/bin/phpcbf` fixes what it reports.
- Mutation testing: `infection` with pcov or Xdebug (CI: PHP 8.4 with pcov); at least the share
  of covered mutants set in `infection.json5` must be caught. In CI a pull request mutates only
  the lines it changes (`--git-diff-lines --git-diff-base=origin/main
  --ignore-msi-with-no-mutations`, the same locally on a branch); a push to `main` and the weekly
  run mutate all of `src/`, and an escaped mutant found there is fixed in a pull request of its
  own. Without pcov locally, after
  `composer install`, in a container working on a copy (nothing written back):

  ```sh
  docker run --rm -v "$PWD":/src:ro php:8.4-cli sh -c '
    pecl install pcov >/dev/null 2>&1 && docker-php-ext-enable pcov
    curl -fsSL -o /usr/local/bin/infection https://github.com/infection/infection/releases/latest/download/infection.phar
    chmod +x /usr/local/bin/infection && cp -r /src /work && cd /work
    infection --threads=max --no-progress --show-mutations'
  ```
- Documentation: `docs/` (Markdown, MyST, Sphinx), published on Read the Docs; the build command
  is at the top of `docs/conf.py`. The build is strict: a warning fails it.
- CI (`.github/workflows/ci.yml`): its job names are the required checks of the "CI must pass"
  ruleset; renaming a job or changing the matrix means updating the ruleset.
