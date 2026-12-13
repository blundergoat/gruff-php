# ADR-035: Method length counts code lines

**Status:** Accepted
**Date:** 2026-12-05

## Decision

`size.method-length` measures the declaration span with `SubstantiveLineCounter::countRange`. Continuations in calls and literals count. Blank lines, comment-only lines and attribute-only lines are free. This supersedes the method-length metric in [ADR-012](ADR-012-size-rule-line-counting-metric.md).

## Context

The operator chose code-line measurement for 0.7.0 in answer 20 on 2026-12-04. The family rule is recorded in FAMILY-CONTRACT.md §12 under `Function length in PHP and Python (0.7.0 M33)`. Guzzle now has eight method-length findings at the default limit, up from one under the statement count.

## Consequences

The threshold and band formula still apply to the new count. A longer measurement can change the report hash or move an advisory into the upper band. An existing baseline matches the declaration through `BaselineIdentity::subject`. `size.average-method-length` is retired. The maintainability index still uses its own logical statement count.
