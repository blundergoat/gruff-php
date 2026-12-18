---
category: discipline
last_reviewed: 2026-12-19
---

# Discipline

Lessons about honest progress tracking and not cutting corners.

## Lesson: Check whether the parser resolved a declaration before reading its qualified name

**Created:** 2026-12-19
**Decision changed:** Use `isset` or `??` before reading `ClassLike::$namespacedName` in a rule. Keep uncertain visibility unresolved.
**Trigger phase:** VERIFY

`src/Engine/Parser/PhpFileParser.php` runs `NameResolver`. The inline parser in `tests/Rule/Security/SecurityRulesTest.php` only connects parents.
The full registry failed in `testXmlPropertyReceiversUseTypedAndAssignedEvidence` because a named class still had an uninitialized typed property.
The nullsafe operator tried to read it before checking for null.

**Prevention:** Check both parser paths when adding a lookup such as the class index in `src/Rules/TestQuality/PrivateReflectionRule.php`.
Run `vendor/bin/phpunit tests/Rule` to exercise inline fixtures outside the changed rule's own tests.

## Lesson: name test files for the contract they exercise

**Created:** 2026-12-06
**Decision changed:** Choose a test filename from its assertions and a fixture name from the input its consumer needs.
**Trigger phase:** SCOPE
**Caught at:** VERIFY

The PHPUnit scoring class and its filename carried a plan number. It checks properties such as scale invariance. See `tests/Scoring/ScoringContractTest.php` (search: `testScaleIsNotAnAutomaticPenalty`).

**Prevention:** Inspect tracked and untracked filenames for plan numbers, including names followed by a capital letter. Trace each rename through test discovery and workspace citations. Check fixture inputs with `git ls-files --error-unmatch` and `git check-ignore -v` before claiming a clean-checkout pass.

## Lesson: Tick task checkboxes the moment the item is done, never in a batch at the end

**Created:** 2026-05-31

**Trigger:** Working a `.goat-flow/plans/` milestone (or any file with `- [ ]` items) across multiple steps.

**Do:** The instant a checklist item is genuinely done and verified, flip its `- [ ]` to `- [x]` in the *same* edit that finishes the work. A ticked box must be a fact that was true when you ticked it.

**Never:** Leave the boxes unticked and lean on a `Status: complete` + Close-out section instead, then retro-tick in bulk (`sed 's/- \[ \]/- [x]/g'`). A blanket tick cannot tell *done* from *deferred*, so it marks deferred work complete — a false-completion claim, the exact failure gruff-php exists to prevent.

**When you defer or skip an item:** leave it `- [ ]` and say why on the line or in a Deferred note. Unchecked is honest; a wrong check is a lie. When unsure whether an item is truly done, leave it unchecked.

**What this cost (2026-05-31):** Finished M06–M15 marking only Status + Close-out, every box left unticked. Asked to tick them, I blanket-`sed`-ticked — which falsely marked M09's deferred config-subcommand + `extendsChain` items and M13's deferred FP-guard fixtures as done, and I had to detect and hand-revert them. Ticking as I went would have made the bulk pass unnecessary and impossible to get wrong.
