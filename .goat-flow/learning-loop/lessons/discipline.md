---
category: discipline
last_reviewed: 2026-12-25
---

# Discipline

Lessons about honest progress tracking and not cutting corners.

## Lesson: A clean scan of real projects does not prove a new rule safe

**Created:** 2026-12-25
**Decision changed:** Before calling a rule change done, also scan generated extremes: deep nesting, a thousand declarations in one file and malformed project files.
**Trigger phase:** VERIFY

**Prevention:** Generate three kinds of input, and compare the report and the run time with the previous version.

- Code nested 9,600 levels deep, just inside `MAX_NODE_DEPTH` in `src/Engine/Parser/PhpFileParser.php`. Use PHP 8.3 with `pcov`, where every PHP call takes space on the C stack.
- One file with 1,000 properties, imports or classes.
- A `composer.json` with a list where a map belongs.

Walk nodes with plain loops. Recursion through `array_map` takes space on the C stack even without `pcov`.

The first version of the 0.9.0 false-positive change scanned 12 real projects without an error.
Generated files then stopped a whole scan: a parent file with two imports of the same name, and a `psr-4` list without namespaces.
Measured on 2026-12-25, 400 unused imports in one file took 31 s instead of 1.5 s, and 9,000 `if`s inside each other in a constructor crashed PHP.
See `src/Rules/Modernisation/ReadonlyPropertyCandidateRule.php` (search: `writesPerRun`) and `tests/Rule/RulePrecisionTest.php` (search: `testAParentThatCannotBeReadSafelyChangesNothing`).

## Lesson: Read what the family decided before a rule reports less

**Created:** 2026-12-25
**Decision changed:** Before an exception goes into a shared helper, read the recorded decisions and the comments in every caller. An exception for one rule goes into that rule.
**Trigger phase:** SCOPE
**Caught at:** VERIFY

**Prevention:** Search the parent workspace's `FAMILY-CONTRACT.md` and its log of discrepancies for the subject, such as `masked`, and not only for the rule's id.
List the callers of the helper.
Then test values on both sides of the recorded limit, because a test case can be milder than the decision behind it.

The second 0.9.0 change first taught `isLikelyDummyValue` that a value ending in ten or more `X` is masked.
`AwsAccessKeyRule` asks that helper before its own check, which wants a whole body of `X`, as the family had decided on 2026-09-21.
So a key with four real characters and twelve `X` was no longer reported.
The gate, the family suites and 17 real projects showed nothing, because the family's test key ends in only eight `X`.
See `src/Rules/SensitiveData/ApiKeyPatternRule.php` (search: `isMaskedKey`) and `tests/Rule/SensitiveData/SensitiveDataRulesTest.php` (search: `aws_mostly_masked_id`).

## Lesson: A scan that works here can fail with PHP's built-in settings

**Created:** 2026-12-25
**Decision changed:** Before calling a change to scanning or output done, run it once with an empty `php.ini`, on a large project and with every command that scans.
**Trigger phase:** VERIFY

**Prevention:** Put an empty `php.ini` in an empty folder and start gruff-php with `PHPRC=<that folder>`.
Run `analyse`, `summary`, `report` and `analyse --diff-vs=HEAD` on a project with several thousand files.
Each of them must end with a complete report.

The `php.ini` on this machine turns the display of errors off and sets no memory limit.
PHP's built-in values print messages to standard output and stop a program at 128 MB.
So the gate and 17 real projects showed nothing, while a user without a `php.ini` could get broken JSON or no report at all.

The fix for the memory limit was first checked with `analyse` only, and called complete.
With the new limit of 1 GB, `summary` still stopped in 4 of 17 projects and a branch review in 5 of 16, measured on 2026-12-25.
Both kept every file of the project in memory. Since the same day they release each file after its rules have run.
See `bin/gruff-php` (search: `memory_limit`), `src/Cli/Command/StreamedFileScanner.php` (search: `scanAll`) and `tests/Console/ListRulesCliTest.php` (search: `testLowMemoryLimitIsRaised`).
The test for large projects is in `tests/Review/AgentWorkflowCliTest.php` (search: `testProjectLargerThanTheMemoryLimitGetsAReport`).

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
