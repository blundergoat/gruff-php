# `gruff-php summary`

A compact digest of a scan. Runs the analyser once, aggregates by pillar and rule, and prints a single readable block - **no per-finding spam**.

Use it when:

- The `analyse` text output is too long to read at a glance.
- You're dogfooding new rules and want to see "where is the noise concentrated?" without scrolling.
- A CI step needs a one-glance score breakdown without rendering the full HTML or JSON report.
- You want a small JSON shape to feed into another tool (schema: `gruff.summary.v3`).

## Usage

```bash
php bin/gruff-php summary [paths...] [options]
```

Pass paths to narrow the scan, or omit them to discover files from the project root just like `analyse`.

### Options

| Option | Default | Purpose |
|---|---|---|
| `--config=PATH` | auto-discover `.gruff-php.yaml` (legacy `.gruff.yaml`) | Use a specific config file. |
| `--no-config` | off | Skip the auto-discovered config for this run; built-in defaults only. Cannot combine with `--config`. |
| `--format=text\|json` | `text` | `text` is the human digest, `json` is `gruff.summary.v3` for tooling. |
| `--baseline=PATH` | `gruff-baseline.json` at the project root | Use a specific baseline. |
| `--no-baseline` | off | Include reviewed findings in totals and grades. |
| `--top=N` | `10` | Cap the "Top N rules" and "Top N file offenders" sections. |
| `--deep-scan-budget=LINES:BYTES\|off` | config, else `20000:2000000` | Bound structural analysis of oversized files, or turn the bound off. |
| `--include-ignored` | off | Scan ignored files by using filesystem traversal instead of Git/default ignores. |

## Example - text format

The example output below is captured from the current checkout.

```bash
php bin/gruff-php summary tests/Fixtures/Source/mixed --no-config --top=3
```

```text
gruff-php 0.8.0 summary
Composite: B (89.51 / 100)
Findings: 11 total · 0 error · 5 warning · 6 advisory
Status: complete
Files: 6 checked · 1 skipped · dependency: 1 · list: paths.extensions.php.paths.scanned
Review: 11 active · 0 baselined

Paths     tests/Fixtures/Source/mixed
Config    (none)
Files     6 discovered, 6 parsed, 1 ignored, 0 missing, 0 parse errors
Scope     full-project
Score note Each pillar scores on the density of its weighted findings per evaluated file, on a curve from 50 to 100, so a larger project is not penalised for its size; correlated size and complexity findings on one symbol share a single weight; the composite is the average of applicable pillar scores. Mutation is omitted when no Infection report is supplied.

Pillars
  documentation  F  54.00 findings=6     advisory=6     warning=0     error=0
  naming         F  51.61 findings=5     advisory=0     warning=5     error=0
  size           A 100.00 findings=0     advisory=0     warning=0     error=0
  ...

Top 3 rules by finding count
      5  naming.class-file-mismatch      naming  a=0 w=5 e=0
      4  docs.missing-class-phpdoc       documentation  a=4 w=0 e=0
      1  docs.missing-constant-phpdoc    documentation  a=1 w=0 e=0

Top 3 file offenders
  F   51.03  tests/Fixtures/Source/mixed/nested/beta.php    findings=3    a=2 w=1 e=0
  F   51.22  tests/Fixtures/Source/mixed/alpha.php          findings=2    a=1 w=1 e=0
  F   51.22  tests/Fixtures/Source/mixed/build/ignored.php  findings=2    a=1 w=1 e=0

Baseline  After review, `gruff-php analyse --generate-baseline` records current findings as known debt.
          Use `gruff-php analyse --no-baseline` to audit without a baseline.
```

Pillars are ordered by finding count (loudest first). Enabled pillars with zero findings still appear so you can see which ones are clean; pillars with no enabled rules (such as default-off `maintainability`) are omitted.

`summary` applies any configured [`sensitiveExclusions`](configuration.md#sensitive-exclusions), so its counts and grade match `analyse` over the same tree. When a run suppresses findings, a final line prints the total in the same format `analyse` uses:

```text
Suppressed findings: 1 via sensitiveExclusions[0] sensitive-data.aws-access-key: 1 (Synthetic key used by the scanner fixtures; not a live credential.)
```

`gruff.summary.v3` publishes a top-level `suppressions` array with one `{index, rule, paths, symbol?, reason, suppressed}` row per configured `sensitiveExclusions` entry (including entries that matched nothing), followed by `source: "built-in"`, `inline`, and `duplicate` rows (see [Output formats](output-formats.md)). That keeps `summary --format json` aligned with the text total.

## Example - JSON format

```bash
php bin/gruff-php summary tests/Fixtures/Source/mixed --no-config --format=json --top=5
```

```json
{
  "schemaVersion": "gruff.summary.v3",
  "tool": { "name": "gruff-php", "version": "0.8.0" },
  "run": {
    "failOn": "none",
    "format": "json",
    "inputs": ["tests/Fixtures/Source/mixed"],
    "projectRoot": "."
  },
  "summary": {
    "analysedFiles": 6,
    "discoveredFiles": 6,
    "parsedFiles": 6,
    "skippedFiles": 1,
    "ignoredPaths": 1,
    "missingPaths": 0,
    "parseErrors": 0,
    "diagnostics": 0,
    "exitCode": 0,
    "findings": { "advisory": 6, "warning": 5, "error": 0, "total": 11 },
    "findingsByPillar": { "documentation": 6, "naming": 5 }
  },
  "score": {
    "composite": { "score": 89.51, "grade": "B" },
    "clusters": [],
    "ruleAttribution": [
      { "ruleId": "docs.missing-class-phpdoc", "findings": 4, "weight": 4 },
      ...
    ],
    "evaluatedFiles": 5,
    "scoredPillars": ["size", "complexity", "dead-code", "naming", "documentation", "modernisation", "security", "sensitive-data", "test-quality"],
    "pillars": [
      { "pillar": "size", "applicable": true, "score": 100, "grade": "A", "findings": 0, "advisory": 0, "warning": 0, "error": 0, "penalty": 0 },
      ...
    ],
    "topOffenders": [
      { "file": "tests/Fixtures/Source/mixed/nested/beta.php", "score": 51.03, "grade": "F", "findings": 3, "advisory": 2, "warning": 1, "error": 0, "penalty": 4.75 },
      ...
    ],
    "complexityDistribution": { "1-5": 0, "6-10": 0, "11-15": 0, "16-20": 0, "21+": 0 },
    "scope": "full-project",
    "explanation": "Each pillar scores on the density of its weighted findings per evaluated file, ..."
  },
  "diagnostics": [],
  "paths": {
    "analysedFiles": 6,
    "details": [
      { "path": "tests/Fixtures/Source/mixed/vendor/ignored.php", "reason": "dependency", "source": "default", "pattern": "vendor" }
    ],
    "ignoredPaths": ["tests/Fixtures/Source/mixed/vendor/ignored.php"],
    "missingPaths": []
  },
  "suppressions": []
}
```

`summary --format json` is the exact findings-free projection of the
corresponding `analyse` document: only the top-level `findings` array is
removed. [Output Formats](output-formats.md) owns the envelope's shape. The
schema is versioned for the public package: new top-level keys may be added in
a compatible release, and existing keys should not be renamed or change shape
without bumping the schema version.

## What this is *not*

- Use `analyse` for individual findings, remediation hints, diffs, mutation analysis and HTML. Use `analyse` (with `--min-severity`, `--include-rule`, etc.) when you need full findings.
- Not faster scanning - it runs the full rule registry. The "speed" is in reading the output, not the scan.
- Not dashboard-server cached - every invocation rescans. Pipe it into a script if you want repeated lookups.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | Summary printed successfully. |
| `1` | Reserved for future "failure on threshold" support if added. Today the command never returns `1`. |
| `2` | Usage error or fatal scan failure: bad `--format`, non-integer `--top`, `--config` combined with `--no-config`, config load failure, an incompatible baseline or parse errors (in both text and JSON modes). |

`summary` deliberately does **not** honour `--fail-on`. It is a read-only digest; use `analyse --fail-on=warning` if you want CI to fail on the same data.

## See also

- [`gruff-cli-agent-instructions.md`](gruff-cli-agent-instructions.md) - for agents wrapping the CLI.
- [`gruff-cli-branch-review.md`](gruff-cli-branch-review.md) - diff-aware review workflow.
- [`README.md`](../README.md) - main project overview.
- [`src/Cli/Command/SummaryCommand.php`](../src/Cli/Command/SummaryCommand.php) - source of truth.
