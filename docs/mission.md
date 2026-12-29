# gruff-php Mission

> gruff-php exists to make AI-generated code safe for a human to sign off on.

## The problem

When a coding agent writes the code, someone who didn't write it still has to read, review, and trust it before it ships. Two failure modes dominate AI-generated changes:

- The code **superficially works while misunderstanding the requirement** — it compiles, it passes a happy-path test, but it does the wrong thing in a way a quick skim won't catch.
- The tests are **padded with low-signal ceremony** — mocks with no expectations, assertions that restate a literal, snapshots of nothing — so a green run no longer means the behaviour is exercised.

A reviewer cannot catch either of these by reading faster. gruff governs the code so the reviewer has something concrete to check against.

## What gruff optimises for

Every rule and default earns its place by serving one of three verifiability goals:

1. **Legible enough to verify.** Complexity and nesting are capped so a method fits in a reviewer's head, and every method — public or private — must carry an intent-bearing doc comment stating what it is for, what it returns at the edges, and what the caller must satisfy. The comment is a plain-English contract the reviewer checks the implementation against. A doc comment that contradicts the code is a signal the change needs a deeper look — not noise.
2. **Secure where the eye fails.** The `security` and `sensitive-data` pillars catch mistakes that a human reviewer skims past, such as header injection, unsafe XML loading, disabled certificate checks, silently swallowed exceptions, and committed keys or tokens. [Some risks have no check](#what-a-good-grade-does-not-prove).
3. **Tested for real, not padded.** The `test-quality` pillar flags low-signal tests. Its highest-confidence checks gate hard: an empty data provider fails `--fail-on error` out of the box, and the opt-in `test-quality.no-assertions` fails the same gate on assertion-free tests.

## The calibration principle

A gate earns its place only if **the cheapest way for the agent to satisfy it is the genuine improvement, not a cosmetic one.**

- Cognitive complexity and nesting pass this test: the cheapest fix is real simplification (guard clauses, a named sub-step), which is exactly what makes the code more verifiable.
- `test-quality.exception-type-only` passes it: the cheapest fix is a real assertion about the exception.
- "Must have a doc comment" passes it **only if it demands substance** — which is why `docs.missing-phpdoc` asks for intent, not a restatement of the signature. But the rule only sees whether a comment exists, so a cosmetic one passes too. A rule like that is a candidate for lower severity, not a hard gate, and this one reports a warning.

This is also why gruff favours metrics that track human comprehension (cognitive complexity, nesting depth) over pure branch-counting proxies, which can flag a flat, readable guard-chain while waving through genuinely tangled control flow.

## Why doc comments are mandatory, even on a private one-liner

`docs.missing-phpdoc` requires a local doc comment on every method and named function declaration: public, protected, private, abstract, accessor, magic, helper, or interface implementation.
Its id was `docs.missing-public-phpdoc` until that id was retired in 0.6.0, because it read as public-only; the old id still resolves, so a config or flag that names it keeps working.

That is deliberate. Forcing the agent to state intent, usage, contract, and failure behaviour in prose gives the reviewer an independent description to check the implementation against. When the prose and the code disagree, the reviewer has found either a bug or a misunderstanding — which is the whole point. The rule wants content, not boilerplate: a comment that merely restates the signature adds no verifiability. gruff-php can't recognise such a comment, so the reviewer has to.

A missing comment is a warning. It fails a default `analyse` run, which stops on every finding, and `--fail-on warning`, but not `--fail-on error`. [Choose the gate](configuration.md#fail-on) that fits your project.

## How gruff is used

gruff is a CLI that emits findings and an exit code (`--fail-on none|advisory|warning|error`). Wired into a coding agent's loop it becomes a gate:

- as a **pre-commit hook**, so the agent cannot stage code that fails the bar;
- as a **CI check** (`--format github` / `--format sarif`), so a reviewer sees findings inline; or
- as the **agent's own verification step**, so it iterates until the change is something a human can approve.

Because the cheapest way to clear the gate is the genuine fix, the agent is pushed toward producing verifiable code rather than learning to game the metric.

## What a good grade does not prove

A grade measures how many findings the enabled checks report for the number of PHP files, weighted by severity and confidence. An A means that those checks found little. It doesn't prove that the code is secure or correct.

- **Some risks have no check.** gruff-php doesn't look for command injection, reflected XSS, SQL built from strings or unsafe `unserialize()` calls. Use a security scanner for those. It also doesn't report mocks without expectations or assertions that restate a literal, so read the tests as well. Checks for all of these were retired in 0.6.0 and 0.7.0 because too many of their findings were wrong.
- **A disabled check adds nothing to the grade.** `gruff-php list-rules` still lists it, and `rules.<id>.enabled: true` turns it on. A retired check is gone from that list, and no setting brings it back.

## What gruff is not

gruff is heuristic static analysis, not a proof. It does not format code, run your tests, or replace type-aware analysis. Run it **beside** PHPStan, Psalm, PHPUnit, PHP-CS-Fixer/PHPCS, security scanners, and human code review — not instead of them.

## See also

- [`ADR-017`](../.goat-flow/learning-loop/decisions/ADR-017-mission-govern-ai-generated-code.md) — the mission decision and its calibration corollary.
- [`ADR-010`](../.goat-flow/learning-loop/decisions/ADR-010-complexity-and-docs-rubric-default-recalibration.md) — complexity/docs defaults; read through the verifiability lens above.
- [`ADR-004`](../.goat-flow/learning-loop/decisions/ADR-004-public-phpdoc-template.md) — the public-PHPDoc template.
- [Agent instructions](gruff-cli-agent-instructions.md) — the command quick-start for coding agents.
- [README](../README.md) — install, commands, and configuration.
