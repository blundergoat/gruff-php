# gruff CLI instructions for coding agents

This file is the quick-start surface for agents that need to inspect a PHP project with gruff. Prefer these commands over inventing flags or parsing human text output.

## What gruff optimises for

You are a coding agent, and a human who didn't write this code has to read, review, and trust it. gruff governs the code you produce so that reviewer can verify it does what was asked — legible enough to read, secure where the eye fails, and tested for real rather than padded with low-signal ceremony. Treat its findings as a checklist for "would a human sign this off?", not as arbitrary style nags.

Doc comments are mandatory even on a private one-liner, and that is deliberate. Coding agents routinely produce code that superficially works while misunderstanding the requirement; stating intent, usage, contract, and failure behaviour in prose gives the reviewer something to check the implementation against. A mismatch between the doc comment and the code is itself a signal the change needs a deeper look — so write the intent, never a restatement of the signature.

## Ground Rules

- Run commands from the repository root unless `--project` is documented for that command.
- Use `php bin/gruff-php analyse ...` in this checkout.
- Default config auto-loads from `.gruff-php.yaml` at the project root when present (legacy `.gruff.yaml` is still accepted when `.gruff-php.yaml` is absent).
- Default baseline auto-loads from `gruff-baseline.json` at the project root when present.
- Full-project analysis is the default. Diff mode is opt-in with `--diff`.
- Git is only required for diff mode. Full-project scans work outside Git worktrees.

## Check Available Commands

```bash
php bin/gruff-php list
php bin/gruff-php analyse --help
php bin/gruff-php report --help
php bin/gruff-php dashboard --help
```

As of this file, supported `analyse` formats are:

```text
text, json, html, markdown, github, hotspot, sarif
```

Rule metadata is discoverable from the registry:

```bash
php bin/gruff-php list-rules
php bin/gruff-php list-rules --format=json
```

## Full Project Scans

Use full-project mode when you need the complete current quality picture for selected paths.

```bash
php bin/gruff-php analyse src --format text --fail-on none
```

Agent-friendly JSON:

```bash
php bin/gruff-php analyse src --format json --fail-on none > /tmp/gruff-full.json
```

PR-comment style Markdown:

```bash
php bin/gruff-php analyse src --format markdown --fail-on none > /tmp/gruff-full.md
```

HTML for manual inspection:

```bash
php bin/gruff-php analyse src --format html --fail-on none > /tmp/gruff-full.html
```

`--fail-on none` keeps the command exit code green while you inspect findings. Use `--fail-on warning` or `--fail-on error` only when you want the scan to gate CI or fail the agent step.

## Diff Scans

Use diff mode when you need findings touching changed lines or changed files. Diff mode still analyses the selected paths, then filters findings to Git changes.

Working tree compared with `HEAD`:

```bash
php bin/gruff-php analyse src --diff --format markdown --fail-on none
```

Staged changes only:

```bash
php bin/gruff-php analyse src --diff=staged --format markdown --fail-on none
```

Unstaged changes only:

```bash
php bin/gruff-php analyse src --diff=unstaged --format markdown --fail-on none
```

Compare the working tree to a base ref:

```bash
php bin/gruff-php analyse src --diff=<base-ref> --format json --fail-on none > /tmp/gruff-diff.json
```

`--diff=<base>` semantics use Git diff filtering against that ref. It is still a changed-line/file filter, not base/current finding subtraction.

While merge conflicts remain, `--diff unstaged` checks each conflicted file in
full. `--diff staged` exits with code 2 and names the files, because Git has no
single staged version of them. Both apply to `analyse` and `hook`.

With `hook --diff -`, whole-file findings such as `size.file-length` appear for
files that the patch adds, renames or copies. They stay hidden for files that it
only edits, because a patch cannot show whether such a finding is new.
`--changed-scope file` shows them for those files too.

## Report size crossings

Check `hook --capabilities` for `supports.sizeBandCrossings` and use the
option in `flags.sizeBandCrossings`. Existing commands keep their behaviour.

```bash
php bin/gruff-php hook --report-size-crossings --diff working-tree --fail-on warning --min-confidence medium .
```

This compares the working tree with `HEAD`. Use `--diff <ref>` to select a
single commit. The hook reports an already oversized method once when
its length moves from below 1.5 times the `size.method-length` limit
to that boundary or above. Both measurements must use the same limit
and match the same declaration in the changed scope. Methods that share a
name in one file are matched in order, but only if both versions have the same
number of them. Otherwise the flag adds no crossing for that name.
The flag keeps crossings that PHP already reports without duplicating them.
Growth within a band adds no finding. First violations follow the usual rules.

Use this option without `--baseline` or `--fail-on-new`. Staged, unstaged,
stdin, range and mixed selectors are unsupported. An invalid request or
unusable Git base exits with code 2. A crossing keeps its severity and
confidence. It exits with code 0 by default or 1 when the gate blocks it.

## Ignored Paths

`paths.ignore` is authoritative in every invocation mode, including the explicit-path and diff scans a hook uses: a matching path is excluded from analysis and produces no findings, however it was supplied. `--include-ignored` opts back into Git/default ignores only; it never overrides `paths.ignore`. Every ignored path is reported in the JSON report's `paths.details` (each with `reason`, `source`, and `pattern` when the source has one); `paths.ignoredPaths` is the ordered path projection of those rows.

Ask whether gruff would ignore a path, and why, without running an analysis:

```bash
php bin/gruff-php check-ignore --format json src/App.php legacy/Old.php
```

The JSON `[{ "path", "ignored", "source", "pattern" }]` is the agent contract; exit codes mirror `git check-ignore` (0 = at least one ignored, 1 = none, 2 = error). Use it to drop out-of-scope changed files before calling `analyse`.

## Branch Review / Introduced Findings

Use branch-review mode when you need the answer to "what did this branch make worse?" Load [`gruff-cli-branch-review.md`](./gruff-cli-branch-review.md) for the full agent playbook, including the recommended no-path command.

Quick JSON command from the target project root:

```bash
php /path/to/gruff-php/bin/gruff-php analyse --diff-base=<base-ref> --changed-only --no-config --no-baseline --format=json --fail-on=none > /tmp/gruff-review.json
```

With `--changed-only` and no explicit paths, gruff derives changed files from Git internally. Do not wrap the command in a separate `git diff | mapfile` step unless intentionally forcing a custom path list. Replace `<base-ref>` with the branch or ref you review against.

## Full Project vs Diff

Full project:

- Best for baselines, trend history, rule calibration, and complete audits.
- Reports all findings under the selected paths.
- Can evaluate stale baseline entries.

Diff:

- Best for code review and local branch checks.
- Reports findings on changed lines when line ranges are available.
- Falls back to changed-file filtering for findings without line ranges.
- Requires a Git worktree.
- Does not prove a finding is newly introduced if the same logical issue already existed on the base branch.

Branch review:

- Best for coding-agent review comments.
- Separates `introduced`, `removed`, and `unchanged` findings against a base ref.
- Use `--changed-only` to compare only files changed from the base ref.
- With no explicit paths, derives changed files from Git internally.
- Requires Git, but does not mutate the working tree.
- Project-level rules need full context. No bundled rule currently implements `ProjectRuleInterface` (the project rules were retired), but if a future project rule lands, a zero count for it under `--changed-only` is not proof of cleanliness; run a full-project scan and intersect relevant findings with changed files when those rules matter.

When in doubt, run both:

```bash
php bin/gruff-php analyse src --format json --fail-on none > /tmp/gruff-full.json
php bin/gruff-php analyse src --diff --format json --fail-on none > /tmp/gruff-diff.json
php bin/gruff-php analyse --diff-base=<base-ref> --changed-only --no-config --no-baseline --format json --fail-on none > /tmp/gruff-review.json
```

## Config

Default config:

```bash
.gruff-php.yaml
```

`.gruff.yaml` is still auto-loaded as a legacy fallback when `.gruff-php.yaml`
is absent.

Use an explicit config:

```bash
php bin/gruff-php analyse src --config=.gruff-php.yaml --format json --fail-on none
```

Set one threshold for a metric rule:

```yaml
rules:
    complexity.cognitive:
        enabled: true
        threshold: 30
        severity: error
```

Use `threshold` + `severity` for rules with warning/error metric defaults. Keep `thresholds` for named tuning values such as `maxLiteralLength` or `minWords`.

Tune rule options only with names listed by `list-rules --format=json`. For
example, `size.parameter-count` supports a constructor-specific cap while
leaving ordinary methods/functions/closures on the main threshold:

```yaml
rules:
    size.parameter-count:
        threshold: 10
        severity: error
        options:
            constructorMaxParameters: 0
            promotedConstructorMaxParameters: 25
```

`constructorMaxParameters: 0` means constructors inherit the main threshold.
Set it above zero only when non-exempt constructors should use a separate cap.

Skip config for one run:

```bash
php bin/gruff-php analyse src --no-config --format json --fail-on none
```

Do not combine `--config` and `--no-config`.

## Baselines

Default baseline:

```bash
gruff-baseline.json
```

Apply the default baseline automatically:

```bash
php bin/gruff-php analyse src --format json --fail-on none
```

Skip baseline for one run:

```bash
php bin/gruff-php analyse src --no-baseline --format json --fail-on none
```

Generate or refresh a baseline deliberately:

```bash
php bin/gruff-php analyse src --generate-baseline --format text --fail-on none
```

Only update `gruff-baseline.json` when accepting known findings is intentional and reviewable.

Baselines use the `gruff.baseline.v3` schema: `occurrences` rows keyed by a
precomputed line-free `identity` digest with the `count` they accept, so
accepted debt keeps matching after unrelated line shifts. Legacy files fail
closed (exit code `2`): migrate a `gruff.baseline.v2` file with
`--migrate-baseline <old> --generate-baseline <new>` after migrating any 0.5
config (or pointing `--config` at the migrated file), and regenerate a
`gruff.baseline.v1` file with `--generate-baseline`, adding `--force` at the
default `gruff-baseline.json`, because `--migrate-baseline` reads only v2. A symbol-bearing
finding's subject is its symbol rather than its message, so rewording a rule
message no longer requires a regenerate.

Read baseline movement to see how debt changed. Every applied-baseline run classifies finding instances into six buckets, exposed in JSON at `baseline.extensions.php.baseline.buckets` and summarised as a one-line "Movement" view in text, markdown, and HTML:

- **new** — instances beyond their row's accepted count (the set a new-findings gate would block);
- **unchanged** — instances matched within a row's accepted count (accepted debt, removed before scoring);
- **absent** — accepted instances with no matching finding this run (resolved/fixed items);
- **collision** — instances whose identity covers more than one declaration (reported, never hidden);
- **notEligible** — sensitive findings, which no baseline row may hide;
- **sensitiveCounted** — sensitive findings the baseline counted by rule rather than stored.

```bash
php bin/gruff-php analyse src --baseline --format json --fail-on none | jq '.baseline.extensions.php.baseline.buckets'
```

Pass `--baseline-include-absent` to list the absent/resolved entries in text, markdown, and HTML output (off by default to keep PR comments short). In diff-scoped runs the absent bucket is reported as zero, because baseline entries outside the diff are not evaluated.

## Output Formats for Agents

Use JSON for post-processing:

```bash
php bin/gruff-php analyse src --format json --fail-on none > /tmp/gruff.json
```

Important JSON fields:

- `schemaVersion`
- `run`
- `summary`
- `findings[]`
- `findings[].ruleId`
- `findings[].file`
- `findings[].line`
- `findings[].symbol`
- `findings[].severity`
- `findings[].fingerprint`
- `diff`
- `baseline`
- `score`
- `extensions.php.topLevel.review` when `--diff-base` is used
- `run.filters` when display filters are used

Use Markdown when posting a short human report:

```bash
php bin/gruff-php analyse src --format markdown --fail-on none > /tmp/gruff.md
```

Use GitHub annotations in Actions:

```bash
php bin/gruff-php analyse src --format github --fail-on warning
```

Use SARIF for GitHub Code Scanning ingestion:

```bash
php bin/gruff-php analyse src --format sarif --fail-on none > /tmp/gruff.sarif
```

## Display Filters and Rule Selection

Display filters (`--min-severity`, `--include-pillar`, `--exclude-pillar`) run after analysis and before rendering. They change report contents, not rule execution, scoring, or baseline generation semantics.

```bash
php bin/gruff-php analyse src --format markdown --fail-on none --min-severity warning
php bin/gruff-php analyse src --format json --fail-on none --include-pillar security,sensitive-data
```

The rule-id flags (`--include-rule`, `--exclude-rule`) select rule execution, matching `hook --include-rule`/`--exclude-rule`: an excluded rule does not run at all, so its findings neither display nor count toward the exit code, scoring, or a generated baseline, and `--include-rule` runs only the named rules.

```bash
php bin/gruff-php analyse src --format json --fail-on none --exclude-rule docs.missing-phpdoc
php bin/gruff-php analyse src --format json --fail-on none --include-rule complexity.cyclomatic
```

## Dashboard

Start the local dashboard:

```bash
php bin/gruff-php dashboard src --host 127.0.0.1 --port 8765
```

Start with diff mode selected:

```bash
php bin/gruff-php dashboard src --diff --host 127.0.0.1 --port 8765
```

The dashboard config field defaults to `.gruff-php.yaml` (or legacy `.gruff.yaml` when present). The scan scope selector maps `whole branch` to full selected-path analysis and `diff only` to `analyse --diff`.

## Exit Codes

- `0`: no diagnostics and no finding at or above the `--fail-on` threshold.
- `1`: findings met the `--fail-on` threshold.
- `2`: setup, config, parse, input, or diagnostic errors.

For exploratory agent runs, prefer:

```bash
--fail-on none
```

For CI gating, choose the policy explicitly:

```bash
--fail-on warning
--fail-on error
```

## Failure Conditions (count gate)

`--fail-on <severity>` is a binary gate. For a count-based policy — "allow N findings at a severity, fail above" — set `failureConditions:` in `.gruff-php.yaml`:

```yaml
failureConditions:
  total: 200
  severityThresholds:
    error: 0
    warning: 5
    advisory: 50
```

"allow N" means the run passes at count ≤ N and fails at count > N; `error: 0` is the legacy "fail on any error". Any threshold that trips — a severity cap or the `total` cap — fails the run. An explicit `--fail-on` flag overrides `failureConditions`; with neither set, the gate is unchanged from before. When the gate trips, the JSON report carries `extensions.php.topLevel.failureReason` (`{thresholdKind, count, cap, message}`) and text/markdown print a one-line `Failed: …`, so CI logs explain *why* without a re-run. Baselined findings are excluded from the count (the gate sees the post-baseline set).

## New-findings-only gate (`--fail-on-new`)

The highest-value hook policy: fail only on the debt a change *introduces*, leaving pre-existing findings visible but non-blocking. Provide a reference point — a committed baseline or a `--diff-base` ref — and enable the gate:

```bash
# Against a committed baseline (existing debt frozen in gruff-baseline.json):
php bin/gruff-php analyse src --baseline --fail-on-new

# Against a base ref, no baseline file (PR-check style):
php bin/gruff-php analyse src --diff-base origin/main --fail-on-new
```

`--fail-on-new` is shorthand for `failureConditions.newFindings.severityThresholds.error: 0`; the YAML form takes the same `severityThresholds`/`total` shape as the total gate:

```yaml
failureConditions:
  severityThresholds: { error: 0 }     # total gate (all findings)
  newFindings:
    severityThresholds: { error: 0 }   # new-findings gate
```

Both forms stop only on new errors. A new warning, such as an undocumented method, passes. To stop on new warnings too, leave out the flag and set `severityThresholds: { error: 0, warning: 0 }` under `newFindings`.

"New" is `baselineNew ∩ branchIntroduced`: the post-baseline set with `--baseline`, the branch-introduced set with `--diff-base`, their intersection with both — never "all findings". The total gate and the new-findings gate are independent (either can fail the run); the new-findings reason wins when both trip and renders as `Failed: N new <severity> finding(s)…` with JSON `extensions.php.topLevel.failureReason.scope: "new"` and the count at `baseline.newFindings`. Enabling the gate with no reference point (no baseline and no `--diff-base`) errors at setup rather than treating every finding as new.

## Config presets (`extends:`)

Instead of hand-maintaining a long `.gruff-php.yaml`, extend a bundled preset and add only your deltas:

```yaml
schemaVersion: gruff-php.config.v0.1
extends: gruff.recommended   # or gruff.starter (lean) / gruff.strict (tighter)
rules:
  complexity.cognitive:
    threshold: 25            # your override on top of the preset
    severity: error          # the shorthand threshold always names its severity
```

- `gruff.recommended` — gruff's default rule set; `extends: gruff.recommended` with no overrides behaves exactly like no config at all.
- `gruff.starter` — the highest-signal pillars only (security, sensitive-data, size, complexity) for first adoption; far fewer findings.
- `gruff.strict` — recommended plus tighter complexity/size thresholds.

`extends:` also accepts a relative or absolute path (`extends: ./shared.gruff-php.yaml`) so a team can share one base. Chains resolve ancestor-first (a child's section overrides the inherited one); cycles, chains deeper than five hops, and unknown preset names fail fast with a clear error. Use `--config <path>` to point at a specific config file.

## Result cache

A run with no project rule active reuses unchanged files' findings across runs from a content-addressed, gitignored `.gruff-cache/`. The cache is automatic and correctness-safe: it keys on file bytes + the resolved rule settings + the gruff version + the project files that rules read (README names, `composer.json` and the PHPUnit config), so any change is a fresh analysis, and a cold cache or `--no-cache` is byte-identical to a cached run. An entry that relied on a parent class in another file also records that file's digest, so editing the parent refreshes its children. A project rule observes every unit in the run, so enabling one bypasses the cache; no bundled rule implements `ProjectRuleInterface` today, so the default rule set is cache-eligible. Pass `--no-cache` to force a fresh analysis of every file. Add `.gruff-cache/` to `.gitignore` (gruff already ignores it during discovery).

## Current Gaps to Avoid Assuming

- `--diff=<base>` is a changed-line/file filter, not a full base/current subtraction engine.
- Packagist publication is release-process work outside this CLI. The package
  itself exposes Composer/local checkout usage through `bin/gruff-php` and
  `vendor/bin/gruff-php`.
