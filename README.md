# gruff-php

[![Latest Version on Packagist](https://img.shields.io/packagist/v/blundergoat/gruff-php.svg?style=flat-square)](https://packagist.org/packages/blundergoat/gruff-php)
[![Total Downloads](https://img.shields.io/packagist/dt/blundergoat/gruff-php.svg?style=flat-square)](https://packagist.org/packages/blundergoat/gruff-php)
[![PHP Version Require](https://img.shields.io/packagist/dependency-v/blundergoat/gruff-php/php?style=flat-square)](https://packagist.org/packages/blundergoat/gruff-php)
[![CI](https://img.shields.io/github/actions/workflow/status/blundergoat/gruff-php/ci.yml?branch=main&style=flat-square&label=CI)](https://github.com/blundergoat/gruff-php/actions/workflows/ci.yml)
[![License](https://img.shields.io/packagist/l/blundergoat/gruff-php.svg?style=flat-square)](LICENSE)

`gruff-php` is an opinionated PHP code-quality analyzer. It scans PHP projects, scores findings across quality pillars, and emits reports for terminals, CI annotations, SARIF consumers, static HTML, and a local dashboard. It is heuristic static analysis; run it beside PHPStan, Psalm, PHPUnit, PHP-CS-Fixer, PHPCS, security scanners, and code review, not instead of them.

## Mission

gruff-php exists to make AI-generated code safe for a human to sign off on. A coding agent can write code that compiles and passes its tests while quietly misunderstanding the requirement, and someone who didn't write it still has to review it. gruff gives that reviewer something concrete to check:

- **Legible enough to verify.** Complexity and nesting are capped, and every method and named function, public or private, needs a doc comment stating its intent. A doc comment that contradicts the code is a sign the change needs a closer look.
- **Secure where the eye fails.** Security and sensitive-data rules catch the mistakes a reviewer skims past.
- **Tested for real, not padded.** Test-quality rules flag low-signal tests, such as trivial snapshots and exception checks that test only the type. The checks for assertion-free tests and tests that never call their subject are opt-in.

Run it as a pre-commit hook, a CI gate (`--fail-on`), or the agent's own verification step to push the agent toward code a human can approve. [`docs/mission.md`](https://github.com/blundergoat/gruff-php/blob/main/docs/mission.md) has the full rationale.

## Status At A Glance

| Field | Value |
| --- | --- |
| Current source | `0.9.0` |
| Runtime | PHP `^8.3` |
| Package | `blundergoat/gruff-php` |
| Binary | `bin/gruff-php` from checkout; `vendor/bin/gruff-php` after install |
| Rule catalogue | 79 rules across 10 pillars |
| Primary config | `.gruff-php.yaml`; legacy `.gruff.yaml` is accepted when the primary file is absent |
| Analysis schema | `gruff.analysis.v3` |
| Baseline schema | `gruff.baseline.v3` |
| Severity gate | `--fail-on` with `none`, `advisory`, `warning`, `error` |
| Dashboard | `127.0.0.1:8765` by default |

## Requirements

- PHP `8.3+`.
- Composer for dependency installation.
- Git only for diff and branch-review modes.
- Infection only when mutation-analysis flags are used.

Runtime dependencies are `nikic/php-parser` plus Symfony Console, Finder, Process, and Yaml.

On Linux, if the pcov coverage extension is active, Gruff can restart PHP once
with coverage off to speed up scans. Your command-line `-d` settings still win.
Only direct launches and Composer proxies can restart. Gruff skips the
restart when a startup script is configured with
`auto_prepend_file`, the process command line is unreadable or a required
function is disabled. To keep coverage on while debugging Gruff, run
`GRUFF_PHP_NO_RESTART=1 vendor/bin/gruff-php analyse .`.

## Install

Install as a project dev dependency:

```bash
composer require --dev blundergoat/gruff-php
vendor/bin/gruff-php summary .
```

From a source checkout:

```bash
git clone https://github.com/blundergoat/gruff-php.git
cd gruff-php
composer install
php bin/gruff-php --help
```

## Quick Start

Run the first scan from your project root. Gruff uses its built-in defaults when the project has no configuration.

```bash
vendor/bin/gruff-php summary .

# Explore without failing because of findings.
vendor/bin/gruff-php analyse --fail-on none

# Gate on warning and error findings.
vendor/bin/gruff-php analyse --fail-on warning

# Check your unstaged edits. If git fails, the command fails too, instead of passing on an empty patch.
(set -o pipefail; git diff | vendor/bin/gruff-php analyse --diff - --fail-on warning)

# Check a coding agent's edits. Low-confidence findings are reported but do not fail the check.
vendor/bin/gruff-php hook --diff working-tree --fail-on warning --min-confidence medium .

# Emit SARIF for code scanning.
vendor/bin/gruff-php analyse --format sarif --fail-on none > gruff-php.sarif

# Generate a fresh-start baseline.
vendor/bin/gruff-php analyse --generate-baseline

# Start the local dashboard.
vendor/bin/gruff-php dashboard
```

## Commands

| Command | Purpose |
| --- | --- |
| `analyse [paths...]` | Run the analyzer and print findings. |
| `summary [paths...]` | Print compact score, pillar, rule, and file summaries. |
| `report [paths...]` | Render an HTML or JSON report to stdout or `--output`. |
| `hook [paths...]` | Run gruff-php using the cross-analyzer agent-hook contract; emits `gruff.hook.v2` JSON. |
| `dashboard` | Serve the local browser dashboard. |
| `init` | Write a compact [`.gruff-php.yaml`](https://github.com/blundergoat/gruff-php/blob/main/docs/configuration.md) that inherits rule defaults. |
| `migrate-config` | Rewrite a 0.5 config for the current schema, writing the result to a different file. |
| `check-ignore <paths...>` | Report whether gruff would ignore each path, with the matching source and pattern. |
| `list-rules [rule-id]` | Print rule metadata as a table or JSON, or show one rule's detail view. |
| `list`, `help`, `completion` | Symfony Console command catalogue, help, and shell completion support. |

## Output Formats

In the JSON analysis report, `paths.extensions.php.paths.scanned` lists the project-relative paths counted in `paths.analysedFiles`, sorted with each file listed once.

`analyse --format <fmt>` accepts:

| Format | Use it for |
| --- | --- |
| `text` | Human terminal output. |
| `json` | Full `gruff.analysis.v3` report. |
| `html` | Self-contained inspection report. |
| `markdown` | Pull-request or issue comment summary. |
| `github` | GitHub Actions workflow annotations. |
| `hotspot` | File-level hotspot JSON. |
| `sarif` | SARIF 2.1.0 for code scanning. |

`report --format <fmt>` accepts `html` and `json`.

Both `analyse` and `summary` use the project’s `gruff-baseline.json`. To see reviewed findings, run `gruff-php summary --no-baseline .`. To use another file, run `gruff-php summary --baseline reviews.json .`.

## Exit Codes

| Code | Meaning |
| --- | --- |
| `0` | Run completed and no finding met `--fail-on`. |
| `1` | At least one finding met `--fail-on`. |
| `2` | Fatal diagnostic such as config failure, missing path, parse error, baseline error, history-file error, diff failure, mutation-tool failure, or invalid input. |

`analyse` defaults to `--fail-on advisory`.

## CI Usage

Generic CI command:

```bash
vendor/bin/gruff-php analyse --format github --fail-on warning
```

A GitHub Actions job that uploads SARIF to code scanning:

```yaml
jobs:
  gruff:
    runs-on: ubuntu-latest
    permissions:
      actions: read
      contents: read
      security-events: write
    steps:
      - uses: actions/checkout@v7
      - uses: shivammathur/setup-php@v2
        with:
          php-version: "8.3"
      - run: composer install --no-interaction --prefer-dist
      - run: vendor/bin/gruff-php analyse --format sarif --fail-on none > gruff-php.sarif
      - uses: github/codeql-action/upload-sarif@v4
        with:
          sarif_file: gruff-php.sarif
```

A security-only gate can skip the adoption baseline:

```bash
vendor/bin/gruff-php analyse --profile security --no-baseline --fail-on warning
```

On `analyse` and `report`, `--profile default` keeps the configured rules and score, just like omitting the flag. `--profile security` enables security and sensitive-data rules even when project settings disable them. CLI filters then narrow the selection. Only pillars with active rules count toward the grade. The command exits with code `2` if the filters remove every rule or `--include-rule` names a rule outside the profile. If a filtered save would discard unchecked reviews, it exits `2` and preserves the baseline. Use a separate filename for the filtered scan, or pass `--force` to discard those reviews.

## Configuration

To customize thresholds, optionally create `.gruff-php.yaml` in the project root.

```bash
vendor/bin/gruff-php init
vendor/bin/gruff-php summary .
```

`analyse`, `report`, `dashboard`, `summary`, `hook`, and `check-ignore` load the file automatically unless you pass `--config <path>` or `--no-config`. If `.gruff-php.yaml` is absent, legacy `.gruff.yaml` still loads. Unknown keys and unsupported rule options fail closed; run `vendor/bin/gruff-php migrate-config` to convert a `0.5` config without modifying the original file.

```yaml
schemaVersion: gruff-php.config.v0.1
minimumPhpVersion: 8.3

failOn:
  analyse: advisory
  report: none
  dashboard: none

paths:
  ignore:
    - tests/Fixtures/**
    - generated

allowlists:
  acceptedAbbreviations: [age, app, db, dob, dto, fs, id, io, key, log, max, min, now, raw, rx, tx, ui, url, utc]

rules:
  size.method-length:
    threshold: 80
    severity: error
  complexity.cyclomatic:
    enabled: false
```

Use `vendor/bin/gruff-php list-rules --format json` to inspect supported thresholds and options, or see [Configuration](https://github.com/blundergoat/gruff-php/blob/main/docs/configuration.md) for `extends`, `minimumSeverity`, `failureConditions`, `deepScanBudget`, and `sensitiveExclusions`.

## Rules And Pillars

The built-in catalogue contains 79 registry rules:

| Pillar | Rules |
| --- | ---: |
| `size` | 6 |
| `complexity` | 4 |
| `maintainability` | 1 |
| `dead-code` | 6 |
| `naming` | 6 |
| `documentation` | 15 |
| `modernisation` | 2 |
| `security` | 13 |
| `sensitive-data` | 7 |
| `test-quality` | 19 |

Some `dead-code` rules keep a `waste.*` prefix for historical continuity. When you filter by pillar rather than rule name, read the `pillar` field from `list-rules --format json`.

## Baselines And Changed-Code Scans

Baselines suppress reviewed findings by counted identity, so a team can freeze known debt without turning rules off. Each `gruff.baseline.v3` row under `occurrences` stores a SHA-256 `identity` (tool language, rule ID, project-relative path, and symbol plus declaration ordinal, or normalised message when no symbol exists) alongside an accepted `count`.

- **Survives ordinary edits:** Shifting lines or rewording a rule message does not expire an entry tied to a named symbol, and two same-named declarations in one file stay distinct. Extra occurrences beyond the accepted count report as new; missing ones report as resolved.
- **Except unnamed declarations:** A finding inside an unnamed closure or arrow function, or on an anonymous class itself, carries that declaration's line in its symbol (such as `closure@31`), so lines added above it make the finding look new.
- **No baselining secrets:** Sensitive-data findings are never baseline-eligible. Generated baselines count them under `sensitive.counts` with no rows, so secrets stay visible until fixed or recorded with a reason under `sensitiveExclusions`.
- **Legacy baselines fail closed (exit `2`):** Carry a `gruff.baseline.v2` file forward once with `analyse --migrate-baseline <old> --generate-baseline <new>`, after migrating any 0.5 config or pointing `--config` at the migrated file (the original stays untouched). A `gruff.baseline.v1` file cannot be migrated (`--migrate-baseline` refuses it); regenerate it from a reviewed scan with `analyse --generate-baseline <new path>`, or in place with `--force` at the default `gruff-baseline.json`.
- **Known blind spot:** Because rows match by `count`, fixing one instance while adding another under the same identity stays within budget and looks unchanged.

```bash
vendor/bin/gruff-php analyse --generate-baseline
vendor/bin/gruff-php analyse --baseline=gruff-baseline.json --fail-on warning
vendor/bin/gruff-php analyse --no-baseline --fail-on none
```

Run `analyse . --generate-baseline` to save `gruff-baseline.json` at the project root. The next scan loads it automatically. In a folder shared with another Gruff tool, use a separate filename for each tool. For example, save with `--generate-baseline gruff-php-baseline.json` and load with `--baseline gruff-php-baseline.json`. Both paths start in the directory where you run the command.

The receipt counts accepted occurrences. Sensitive findings and findings whose symbol contains `#` stay visible and count towards the exit status. Only these unsaved findings can trip `--fail-on` during a successful save.

A narrower scan that would drop unchecked reviews exits `2` and leaves the file unchanged. Rerun the original scan or use `--force` if you intend to discard those reviews. Changed-line scans cannot save a baseline, even with `--force`.

Changed-code scans narrow findings to edited regions and report how many findings were filtered out:

```bash
vendor/bin/gruff-php analyse --format json --changed-ranges "3-3,8-10" src/Example.php --fail-on none
vendor/bin/gruff-php analyse --format json --since HEAD src/Example.php --fail-on none
git diff | vendor/bin/gruff-php analyse --format json --diff - --fail-on none
```

In a nested package, pipe Git’s default repository-relative diff. Gruff keeps only changes in the selected package.
Plain unified patches without `diff --git` headers use package-relative paths.

Bare `--diff` compares the working tree against `HEAD`. Choose how broadly edits match findings with `--changed-scope`:

- `symbol` (default): keeps ordinary findings whose line or enclosing declaration overlaps a changed hunk; keeps file and class aggregates only when the hunk touches their reported anchor.
- `hunk`: strict changed-line filtering only.
- `file`: also keeps file-level and overlapping class-level aggregates for changed files.

In JSON output, changed-region runs report the filtered count at both `summary.suppressedFindings` and `diff.filteredFindings` (equal values).

Branch review compares your working tree against a base ref and separates introduced, removed, and unchanged findings:

```bash
vendor/bin/gruff-php analyse --diff-base=origin/main --changed-only --fail-on none
```

Display filters (`--min-severity`, `--show-rule`, `--hide-rule`, `--show-pillar`, `--hide-pillar`, `--include-pillar`, `--exclude-pillar`) change what a report shows, never the score or exit code. Execution flags (`--include-rule`, `--exclude-rule`) change which rules run, as in `hook`: an excluded rule does not run, and scores and exit codes reflect the narrower run.

## Mutation Analysis

Mutation analysis is optional. `gruff-php` can ingest an Infection JSON report or run Infection before ingesting the report path you provide:

```bash
vendor/bin/gruff-php analyse --infection-report=infection-report.json
vendor/bin/gruff-php analyse --infection-run --infection-report=infection-report.json
```

Run Infection from the project whose executable and configuration you intend to use. A scan of another project can ingest its existing Infection report.

The dashboard does not run mutation analysis.

## Dashboard

```bash
vendor/bin/gruff-php dashboard
vendor/bin/gruff-php dashboard --host=127.0.0.1 --port=8765 --project=/path/to/project
```

The dashboard serves a local control page and refresh endpoint. It has no authentication and is intended for local development; keep it on loopback unless the network is trusted.

In polyglot repositories, remember that `gruff-go`, `gruff-php`, and `gruff-py` all default to port `8765`; use `--port` when running multiple dashboards at the same time.

## Trust Boundary

Default scans are local source inspections. `gruff-php` parses PHP files and selected project metadata; it does not execute target application code, run tests, query vulnerability feeds, or contact package registries. Git is used only for explicit diff modes. External processes are used for explicitly requested features such as Infection runs. Sensitive-data previews are redacted before they reach terminal, JSON, SARIF, GitHub, Markdown, or HTML output.

## Stability Contract

The current pre-1.0 line treats rule IDs, finding fingerprints, baseline identity, `gruff.analysis.v3`, `gruff.baseline.v3`, SARIF rendering, and CLI exit semantics as compatibility-sensitive. Breaking changes wait for a minor release and are recorded in [`CHANGELOG.md`](CHANGELOG.md).

## How It Compares

| Tool | Relationship |
| --- | --- |
| PHPStan / Psalm | Type-aware static analysis. `gruff-php` adds scoring, baselines, reports, dashboard, and heuristic project-quality rules. |
| PHPUnit | Runtime tests. `gruff-php` can flag test-quality smells but does not prove behavior. |
| PHP-CS-Fixer / PHPCS | Formatting and style policy. `gruff-php` does not format code. |
| Infection | Mutation testing. `gruff-php` can ingest or run Infection, but mutation analysis remains optional. |
| Composer audit | Advisory-backed dependency checks. `gruff-php` reports local static signals and does not replace advisory feeds. |

## Development

```bash
composer install
composer check
composer test
composer format:check
bash scripts/preflight-checks.sh
```

Performance checks are available with `composer perf`; mutation workflows live in `scripts/mutation-test-diff.sh` and `scripts/mutation-test-full.sh`. Maintainer release steps are in [Releasing](https://github.com/blundergoat/gruff-php/blob/main/docs/releasing.md).

## Documentation

- [Mission](https://github.com/blundergoat/gruff-php/blob/main/docs/mission.md)
- [Documentation index](https://github.com/blundergoat/gruff-php/blob/main/docs/README.md)
- [Configuration](https://github.com/blundergoat/gruff-php/blob/main/docs/configuration.md)
- [Rules](https://github.com/blundergoat/gruff-php/blob/main/docs/rules.md)
- [CI integration](https://github.com/blundergoat/gruff-php/blob/main/docs/ci-integration.md)
- [Output formats](https://github.com/blundergoat/gruff-php/blob/main/docs/output-formats.md)
- [Upgrading](UPGRADING.md)
- [Changelog](CHANGELOG.md)
- [Contributing](https://github.com/blundergoat/gruff-php/blob/main/CONTRIBUTING.md)
- [Security](SECURITY.md)
- [Support](SUPPORT.md)
- [Summary command](https://github.com/blundergoat/gruff-php/blob/main/docs/gruff-cli-summary.md)
- [Agent instructions](https://github.com/blundergoat/gruff-php/blob/main/docs/gruff-cli-agent-instructions.md)
- [Branch review](https://github.com/blundergoat/gruff-php/blob/main/docs/gruff-cli-branch-review.md)
- [Naming conventions](https://github.com/blundergoat/gruff-php/blob/main/docs/naming-conventions.md)
- [Releasing](https://github.com/blundergoat/gruff-php/blob/main/docs/releasing.md) - maintainer-only

## Author

Built by [Matthew Hansen](https://www.blundergoat.com/about).

## License

[MIT](LICENSE)
