# Configuration

gruff-php reads YAML configuration and applies it before rule analysis.

## Starting a project

Run `vendor/bin/gruff-php init` to create `.gruff-php.yaml`. The starter lists ignored paths and the 16 accepted abbreviations. Rules inherit the installed defaults. Uncomment the `size.file-length` example to set a limit and severity together.

For an existing project, [review the upgrade instructions](../UPGRADING.md#refresh-your-config-after-upgrading) before running `init --force`. It keeps local ignores and settings that differ from current defaults, then lists each redundant setting it removed.

## Discovery

Default discovery checks the project root in this order:

1. `.gruff-php.yaml`
2. `.gruff.yaml`

Use `--config <path>` to load a specific YAML file, or `--no-config` to run
with built-in defaults.

## Root Keys

Supported top-level sections are:

- `schemaVersion`
- `extends`
- `minimumPhpVersion`
- `deepScanBudget`
- `minimumSeverity`
- `failOn`
- `failureConditions`
- `paths`
- `allowlists`
- `selection`
- `sensitiveExclusions`
- `rules`

Unknown top-level keys are rejected so config mistakes fail early.

## Bounded Deep Scans

PHP files are classified before the deep-scan guard runs. By default, a PHP file over either 20,000 lines or 2,000,000 bytes keeps raw-text checks (file size, sensitive-data, and config checks) and skips token masking, PHP parsing, AST walking, and other structural rules. The file still counts as analysed, leaves the scoring denominator, and emits a nonfatal `bounded-deep-scan` diagnostic across every output format naming its path, measured lines and bytes, both limits, and the winning override source.

```yaml
deepScanBudget:
  enabled: true
  maxLines: 20000
  maxBytes: 2000000
```

Use `--deep-scan-budget <lines>:<bytes>` to replace both values for one invocation, or `--deep-scan-budget off` to disable the guard. CLI values take precedence over config. Non-PHP text and config files never pass through this guard.

## Schema Version

`schemaVersion` is required at the top of every `.gruff-php.yaml`. The only
value accepted today is `gruff-php.config.v0.1`:

```yaml
schemaVersion: gruff-php.config.v0.1
```

Configs missing this key fail to load with a hint pointing at
`gruff-php init --force`. See
[`ADR-015`](../.goat-flow/learning-loop/decisions/ADR-015-per-command-minimum-severity.md)
for the rationale.

## Extends

`extends` can load a bundled preset or another YAML file before applying the
current file's overrides:

```yaml
schemaVersion: gruff-php.config.v0.1
extends: gruff.recommended
```

Bundled presets are `gruff.recommended`, `gruff.starter`, and `gruff.strict`.
Relative paths resolve from the file that declares `extends`. Inheritance chains
resolve ancestor-first; cycles, chains deeper than five hops, and unknown preset
names fail fast.

## Minimum Severity

`minimumSeverity` is the report's display floor. It takes one severity —
`advisory`, `warning`, or `error` — and hides every finding below it from
the report:

```yaml
minimumSeverity: warning
```

The floor changes what a report shows, never what it decides: a finding it
hides still counts toward the exit code and the score. `none` is not a floor
value, and a per-command map is rejected with an error pointing at `failOn` and
`gruff-php migrate-config`, which converts legacy 0.5 configs out of place
(moving `minimumSeverity` maps to `failOn`, removing retired rule IDs, and
renaming legacy rule aliases).

## Fail On

`failOn` sets the exit-code threshold per gating command. Keys are `analyse`,
`report`, and `dashboard`; values are `advisory`, `warning`, `error`, or `none`:

```yaml
failOn:
  analyse: advisory
  report: none
  dashboard: none
```

The validator rejects every other key, including `summary`, `init`, and
`list-rules`, because those commands do not gate exit codes and silently
accepting them would hide a CI misconfiguration. It also rejects every other
value (including the `gruff-go` alias `never`) with an error naming the four
accepted values.

Across the Gruff family only `analyse` and `report` exist in every port, so a
polyglot repository sharing one `failOn` block should write only those two keys.
`dashboard` is accepted by `gruff-go`, `gruff-php`, and `gruff-py`, and
`summary` by `gruff-go` and `gruff-ts`; each other port exits `2` on an
unsupported key rather than ignoring it.

Precedence when resolving the effective threshold:

1. CLI `--fail-on` flag (when set explicitly)
2. `failOn.<command>` from `.gruff-php.yaml`
3. Binary default (`advisory` for `analyse`, `none` for `report` and `dashboard`)

By default, `analyse` fails on `advisory` and above so every visible finding can
gate CI. Pass `--fail-on error` or set `failOn.analyse: error` when you only
want error-level findings to fail the build.

An undocumented method or function (`docs.missing-phpdoc`) is a warning, so an
error-only gate lets it through. To stop on it without stopping on advisories,
use `--fail-on warning` or set `failOn.analyse: warning`. Both stop on every
warning, not only this one. The rule has no threshold, so gruff-php rejects a
`severity` setting for it.

## Failure Conditions

`failureConditions` sets count-based gates for `analyse`. Use it when the policy
is "allow N findings, fail above N" rather than a simple severity floor:

```yaml
failureConditions:
  total: 200
  severityThresholds:
    error: 0
    warning: 5
    advisory: 50
```

Any configured cap that is exceeded fails the run. An explicit CLI `--fail-on`
flag overrides `failureConditions`. To gate only change-introduced findings,
configure `newFindings` and provide a reference point with `--baseline` or
`--diff-base`:

```yaml
failureConditions:
  newFindings:
    severityThresholds:
      error: 0
```

With a baseline as the reference point, a finding counts as new when its
`gruff.baseline.v3` identity has more live instances than the baseline accepted,
so ordinary line shifts don't trip the gate. The exception is a finding inside
an unnamed closure or arrow function, or on an anonymous class itself, whose
symbol carries that declaration's line (such as `closure@31`).

Legacy baselines fail closed. Carry a `gruff.baseline.v2` file's reviews forward
once with `analyse --migrate-baseline <old> --generate-baseline <new>`, after
migrating any 0.5 config or pointing `--config` at the migrated file. A
`gruff.baseline.v1` file can't be migrated: regenerate it with
`analyse --generate-baseline`, adding `--force` to overwrite the default
`gruff-baseline.json`.

## Paths

Use `paths.ignore` for project-specific ignore patterns. The CLI also honours
Git/default ignores unless `--include-ignored` is passed.

The default ignores include third-party copies, build output and minified
files at any depth and in any letter case, even when Git tracks them:
directories named `vendor`, `vendors`, `third_party`, `third-party` or
`bower_components` (reason `dependency`) or `dist` (reason `build-output`), and
files with `.min.` directly before the final extension, such as
`settings.min.json` (reason `generated`). An explicit file operand or
`--include-ignored` scans them.

```yaml
paths:
  ignore:
    - legacy/**
    - tests/Fixtures/**
```

`paths.ignore` is authoritative in every invocation mode: a matching path is
excluded from analysis and produces no findings however it was supplied — a
directory walk, an explicit file operand, or any diff/changed-region scan
(`--diff`, `--diff -`, `--changed-ranges`, `--since`, `--diff-base`).
`--include-ignored` opts back into Git/default-ignored paths only; it never
overrides `paths.ignore`.

Each excluded path is reported in the JSON report's `paths.details` array with a
canonical `reason`, the `source` that excluded it (`config`, `default`,
`generated`, or `gitignore`), and the matching `pattern` when that source has
one. `paths.ignoredPaths` is the ordered path projection of the same rows:

```json
"paths": {
  "details": [
    { "path": "legacy/Report.php", "reason": "config-ignore", "source": "config", "pattern": "legacy/**" }
  ],
  "ignoredPaths": ["legacy/Report.php"]
}
```

Use `gruff-php check-ignore <path>...` to ask whether gruff would ignore a path,
and why, without running an analysis (see [CI integration](ci-integration.md)).

## Allowlists

Use allowlists for deliberate short-abbreviation exceptions:

```yaml
allowlists:
  acceptedAbbreviations:
    - age
    - app
    - db
    - dob
    - dto
    - fs
    - id
    - io
    - key
    - log
    - max
    - min
    - now
    - raw
    - rx
    - tx
    - ui
    - url
    - utc
```

`allowlists.acceptedAbbreviations` is matched case-insensitively by
`naming.abbreviation-allowlist`. Common two- and three-letter English words
(such as `fee`, `row`, `tax`, `day`, `end`, `map`, `sum`, `tag`, `zip`) and
universal technical terms (such as `api`, `csv`, `env`, `ids`, `jwt`, `pdf`,
`sql`, `xml`) stay quiet out of the box and remain disjoint from the sixteen
seeded terms. Gruff seeds `age`, `app`, `db`, `fs`, `id`, `io`, `key`, `log`,
`max`, `min`, `now`, `raw`, `rx`, `tx`, `ui`, and `url` when this key is absent.
Supplying the key replaces that seeded list, so include every seeded term the
project still accepts as well as domain abbreviations such as `dob`, `dto`, and
`utc`. An unaccepted short abbreviation remains an advisory `CONSIDER` finding;
the allowlist is a deliberate project decision, not an automatic classification
of the name as good or bad.

## Selection

Selection narrows the active rule set:

```yaml
selection:
  pillars: [security, complexity]
  excludeRules: [security.error-suppression]
```

## Sensitive Exclusions

`sensitiveExclusions` is the only config setting that suppresses a sensitive-data finding. Keeping it separate from `selection` ensures the ban on text- or value-based matching stays structural:

```yaml
sensitiveExclusions:
  - rule: sensitive-data.aws-access-key
    path: tests/Fixtures/SensitiveExclusions/AwsSample.php
    reason: Synthetic key used by the scanner fixtures; not a live credential.
```

Separately, a built-in test-path skip hides findings from every security rule, and every sensitive-data rule except `sensitive-data.pii-test-fixture`, in test, fixture, and example files, counting each skip in `suppressions`. Configured entries apply first, so a finding claimed by an entry is counted under that entry.

**Entries are authored by hand.** gruff never converts a reported finding, message, or preview value
into an entry, and there is no command that writes one for you. Every finding you accept is a
decision you record yourself, with the rationale a later reviewer will read.

An entry suppresses a finding only when all of the following hold:

- the finding's rule id equals `rule` exactly;
- the finding's project-relative path equals `path` exactly;
- `symbol` is absent, or the finding's symbol equals it exactly.

Nothing else is suppressed. The same rule in another file keeps reporting, and a different rule in
the same file keeps reporting. No sensitive-data rule stamps a symbol today, so an entry carrying
`symbol` legitimately matches nothing - that is correct behaviour, not a bug.

A suppressed finding leaves scoring and the exit code exactly as an accepted baseline finding does,
and is never invisible: every entry publishes a row in the report's `suppressions` array, and the
text report prints a `Suppressed findings:` total naming each entry and its reason. An entry that
matches nothing reports `suppressed: 0` rather than failing, so fixing the underlying problem never
breaks a build.

`summary` applies the same entries, so its counts and grade agree with `analyse` over the same tree,
and its text output prints the same `Suppressed findings:` total below the digest. Its
`gruff.summary.v3` JSON publishes the same `suppressions` array as `analyse`, one
`{index, rule, paths, symbol?, reason, suppressed}` row per configured entry, so the count is
readable from `summary --format json` directly.

These shapes are rejected at load time, each with a message naming the entry index and the offending
key, and each exiting `2`:

| Rejected | Why |
| --- | --- |
| `rule` missing, empty, or carrying a wildcard, glob, or regular expression | a blanket suppression hides findings nobody reviewed |
| `rule` naming a pillar such as `sensitive-data` | a pillar selector is blanket suppression wearing a rule id |
| `rule` naming an unknown rule id | a typo must fail loudly, not silently suppress nothing |
| `rule` naming a rule outside the sensitive-data pillar | this section governs that pillar alone; use `selection` for the rest |
| `path` missing, empty, absolute, containing `..`, or containing a glob | an entry names exactly one reviewed file inside the project |
| any other key, including `message_contains`, `messageContains`, `value`, and `preview` | matching on reported text reintroduces value-based suppression |
| `reason` missing, empty, or whitespace-only | a suppression nobody explained is a suppression nobody can review |
| a second entry with the same `rule`, `path`, and `symbol` | two entries claiming one scope would split the audit count arbitrarily |

## Rules

Per-rule overrides live under `rules.<rule-id>`:

```yaml
rules:
  size.file-length:
    enabled: true
    threshold: 800
    severity: warning
```

Run `vendor/bin/gruff-php list-rules --format json` to inspect rule IDs and
available defaults.

### Finding action metadata

Classified findings keep their existing messages, severities, scoring, and
`--fail-on` behaviour, while machine-readable consumers receive two optional
metadata keys:

- `remediationAction` is `APPLY`, `CONSIDER`, or the reserved `CONFIGURE` value.
- `configurationKey` is the full config path when the rule offers a deliberate
  hatch, for example `allowlists.acceptedAbbreviations`.

`CONFIGURE` is reserved and not emitted by any current rule. `docs.missing-constant-phpdoc`
and `docs.regex-comment` emit `APPLY`; `naming.abbreviation-allowlist` emits
`CONSIDER` because either renaming the identifier or adding it to
`allowlists.acceptedAbbreviations` can be the right choice. JSON, hook, and
SARIF carry these keys; text and Markdown omit them.

### Visibility without scoring

`excludeFromScore: true` keeps a rule running and surfaces its findings in
every report, but the findings no longer contribute to the composite or
pillar penalty bucket. Use it when a rule is informational for the team
but you do not want its volume to dominate the grade. `enabled: false`
remains the way to silence a rule entirely.

```yaml
rules:
  docs.missing-phpdoc:
    enabled: true
    excludeFromScore: true
```

See [`ADR-016`](../.goat-flow/learning-loop/decisions/ADR-016-visibility-only-rule-scoring-tier.md)
for the rationale and the failure-mode comparison.

## Compatibility

The shared cross-language expectations are summarized in
[Naming Conventions](naming-conventions.md#shared-contract). PHP intentionally
keeps YAML-only config loading and the legacy `.gruff.yaml` fallback.
