---
category: rules
last_reviewed: 2026-12-08
---

# Rule Footguns

## Footgun: HTTP streams populate a local without an assignment

**Status:** active | **Created:** 2026-12-08 | **Evidence:** OBSERVED

The first M107 literal-list guard accepted `$http_response_header`. A loopback HTTP read replaced the array in the calling function.

**Prevention:** Exclude runtime-populated variables from local-value proofs. `src/Rules/Security/LocalAssignmentEvidence.php` (search: "An HTTP stream read can populate this local").

## Footgun: Statement-type additions must extend `StmtChildVisitor`, not individual rules

**Status:** active | **Created:** 2026-05-19 | **Evidence:** OBSERVED

Four rules (`NestingDepthRule`, `CognitiveComplexityRule`, `RedundantVariableRule`, `UnreachableCodeRule`) share `src/Rules/Shared/StmtChildVisitor.php` (search: `childBlocks`) for child-block enumeration. If PHP adds a new control-flow construct (a future statement-form of `match`, an `using`-style block, etc.) and the helper is not updated, all four rules silently miss the new shape — their per-kind logic just never runs on the unknown statement type. The pre-consolidation pattern was to copy a 4-block `instanceof` chain into each rule; the helper exists precisely so that mistake can't be made one rule at a time.

**Evidence:** `src/Rules/Shared/StmtChildVisitor.php` (search: `isControlFlowStmt`) — the supported statement-type set is fixed in one place. `tests/Rule/StmtChildVisitorTest.php` (search: `testControlFlowStatementIsRecognised`) asserts the set, so adding a new statement type without updating the helper fails the test.

**Prevention:** When a new control-flow statement type lands in this codebase, extend `StmtChildVisitor::isControlFlowStmt` and `StmtChildVisitor::childBlocks`, then add a kind constant on `StmtChildBlock` and the matching dispatch in any rule that needs per-kind math. Never re-introduce a per-rule `instanceof Stmt\X || Stmt\Y || ...` chain — the duplication that the helper exists to prevent.

## Footgun: Heuristic rules overmatch nested syntax shapes

**Status:** active | **Created:** 2026-05-11 | **Evidence:** OBSERVED

Rule heuristics that search a whole docblock or AST subtree can attribute nested syntax to the wrong owner. `src/Rules/Docs/MissingParamTagRule.php` (search: `extractParamNames`) must parse the parameter variable from the whole `@param` line because generic PHPDoc types can contain spaces, and descriptive docblocks without tags still need to count as method-contract docs. Before its retirement under [ADR-034](../decisions/ADR-034-rules-wrong-more-often-than-right-are-retired.md), `test-quality.mock-without-expectation` (`~~src/Rules/TestQuality/MockWithoutExpectationRule.php~~`) hit the same AST-subtree trap when deciding whether the assigned expression itself created a mock rather than a nested constructor argument.

**Prevention:** Add regression fixtures for the exact syntax shape that caused the false positive or false negative. For PHPDoc rules, include generics or array shapes with spaces before the parameter variable, plus one-line descriptive docblocks that should require full contract tags. For AST ownership rules, include a fake or value object whose constructor receives a mock/stub so nested mock creation does not get assigned to the outer variable.

## Footgun: Legacy rule IDs can outlive rule semantics

**Status:** active | **Created:** 2026-05-11 | **Evidence:** OBSERVED

`src/Rules/Docs/MissingPhpdocRule.php` (search: `docs.missing-phpdoc`) requires local PHPDoc on every method declaration, including public, protected, private, abstract, accessor, magic, helper, reporter, and interface implementation methods. Before 0.6.0 its name suggested public-only coverage. The old `docs.missing-public-phpdoc` id is now a compatibility alias in `src/Rules/RuleRegistry.php` (search: `RULE_ID_ALIASES`); maintained config and guidance use `docs.missing-phpdoc`. Agents must not infer narrower semantics from a legacy id.

**Prevention:** When changing rule semantics, update `RuleDefinition` names, config comments, docs, tests, and golden fixtures together while preserving rule IDs only when output compatibility requires it. Regression tests should assert representative methods across all visibilities so the compatibility name cannot silently narrow behavior again.

## Footgun: Constructor-promoted properties bypass property-node scans

**Status:** active | **Created:** 2026-05-11 | **Evidence:** OBSERVED

Constructor-promoted properties are represented as `Node\Param` entries with visibility flags on `__construct`, not as `Stmt\Property` declarations. Rules that inspect class properties must check both: `src/Rules/Modernisation/PublicPropertyRule.php` (search: `promotedPropertyFindings`) and `src/Rules/Size/PropertyCountRule.php` (search: `countProperties`) walk `__construct` parameters alongside `Stmt\Property` nodes. Before its retirement under [ADR-034](../decisions/ADR-034-rules-wrong-more-often-than-right-are-retired.md), `dead-code.unused-private-property` (`~~src/Rules/DeadCode/UnusedPrivatePropertyRule.php~~`) originally collected only `Stmt\Property`, leaving promoted private readonly fields invisible to the "written but never read" check.

**Prevention:** Any rule that scans properties must include promoted constructor parameters in fixtures and treat promoted params as property declarations with an initial write. Also include both declared and promoted property fixtures across visibility boundaries so the rule proves both detection and scope.

## Footgun: Retiring a rule leaves stale count references in five doc artefacts

**Status:** active | **Created:** 2026-05-25 | **Evidence:** ACTUAL_MEASURED
**Decision changed:** Which doc surfaces and prose checks must run after retiring or adding rules before trusting preflight's green Documentation drift check.
**Trigger phase:** ACT
**Caught at:** VERIFY
**Incident count:** 2 | **Latest occurrence:** 2026-11-25

**Prevention:** After retiring or adding rules in `src/Rules/RuleRegistry.php`, run four checks beyond `scripts/preflight-checks.sh`:
1. Check all five count stamps (`README.md` rule catalogue + pillar table, `docs/rules.md` `Summary By Pillar` table + `### <pillar> (N)` headings, and `.goat-flow/architecture.md` prose counts) and verify the `docs/rules.md` pillar table sums to `Total rules:`.
2. Grep `docs/` for every retired rule's option names (not only its backticked rule ID), because orphaned option prose carries no rule ID and bypasses the phantom-rule check.
3. Cross-check prepared `CHANGELOG.md` and `UPGRADING.md` sections against live `php bin/gruff-php list-rules --format=json` to strip superseded intermediate bullets for rules retired later in the same release and to verify exact `defaultEnabled: false` and `falsePositiveShapes` counts.
4. Keep `src/Engine/Config/ConfigMigrator.php` (search: `RETIRED_RULE_IDS`) disjoint from active registered rules.

The rule registry's true count lives only in `src/Rules/RuleRegistry.php` (search: `NAMING_RULE_PRIORITY`) - that constant plus the public registration block - but human-readable counts of the same facts are stamped in five other artefacts that don't auto-update:

```text
README.md                       - quality-table line ("Rule catalogue")
README.md                       - per-pillar tally row    | `naming` | N |
docs/rules.md                   - same pillar tally       | `naming` | N |
docs/rules.md                   - per-pillar section heading  ### `naming` (N)
.goat-flow/architecture.md      - prose count ("exposes N rule ids")
```

PR #6 retired `naming.parameter-type-name`, dropping the registry count from 120 to 119 and the naming-pillar count from 12 to 11. The PR updated the `docs/rules.md` pillar tally but missed the other four stamps. Since then, `scripts/preflight-checks.sh` (search: `Compare every per-pillar table row in the README`) checks `README.md` pillar rows and `docs/rules.md`'s `Total rules:` and `falsePositiveShapes` lines, plus backticked phantom rule IDs.

**Recurrence 2026-11-25:** During the 0.6.0 46-rule retirement (`ADR-034`), preflight's Documentation drift check passed while `docs/rules.md` still listed `test-quality | 19` (summing to 84 instead of 83) alongside four orphaned option paragraphs without backticked rule IDs (`allowedSymbols` under `maintainability`; `stateAdjectiveAllowlist`, `acceptedBooleanNames`, and `includePublicApi` under `naming`), `docs/configuration.md` still described retired Boolean-naming `remediationAction` behaviour, and the prepared `0.6.0` section of `CHANGELOG.md` and `UPGRADING.md` still carried pre-ADR-034 draft bullets for retired rules (`waste.one-line-method`, `modernisation.named-argument-opportunity`, `test-quality.test-method-too-long`, six retired `test-quality.*` opt-in rules) plus a stale `64` medium/low `falsePositiveShapes` count (live count: `42` medium/low, `47` total). Manual cross-checking against `php bin/gruff-php list-rules --format=json` caught and reconciled all of them.

## Footgun: PHPStan rejects prose attached to multiline array-shape tags

**Status:** active | **Created:** 2026-06-01 | **Evidence:** OBSERVED

`docs.return-comment` only needs to know whether an `@return` tag has prose after the type, and
`src/Rules/Docs/PhpdocTagText.php` (search: `returnTagBody`) now reads multiline array-shape tags
through their closing line. That made comments such as `@return array{ ... } - description` clear
the gruff rule, but PHPStan treats the whole structural tag body as type syntax; prose after the
closing `}` produced `phpDoc.parseError` in `src/Cli/Command/ListRulesCommand.php` (search:
`ruleDetailPayload`) and `src/Engine/Source/SourceDiscovery.php` (search: `buildGitDiscoveryRequest`),
which then cascaded into `missingType.iterableValue` and `argument.type` errors.

**Prevention:** For multiline precise array shapes, keep the human-facing `@return` tag broad and
described (`@return array - ...` or `@return array|null - ...`), then put the precise shape in a
separate `@phpstan-return array{...}` tag with one complete `key: type` pair per line. Do not put a
description after the closing `}` of an `@return` or `@phpstan-return` array shape; PHPStan reads it
as malformed type syntax, not prose. When composing long PHPStan type aliases, avoid splitting the
alias name from its type body across physical lines; `tests/Mutation/InfectionReportParserTest.php`
(search: `InvalidReportNestedA`) uses smaller intermediate aliases instead.

## Footgun: Member-existence rules must honour PHP's split case rules — methods case-insensitive, properties case-sensitive

**Status:** active | **Created:** 2026-06-04 | **Evidence:** OBSERVED

PHP resolves method names case-insensitively but property names case-sensitively: `method_exists($c, 'RENDER')` is true for a declared `render()`, yet `property_exists($c, 'LABEL')` is false for a declared `$label`. A rule that indexes or looks up member names with a single `strtolower()` for both buckets mis-handles properties. `src/Rules/TestQuality/StaticAnalysisRedundantTestRule.php` (search: `memberCandidate`) originally lowercased both the declaration key and the asserted member, so `assertTrue(property_exists(Foo::class, 'LABEL'))` against a `$label` property — a test that actually fails at runtime — was reported as a static-analysis-redundant candidate, steering users to delete a test that was catching a real case typo.

**Evidence:** PR #8 review (Codex P2, "Preserve property-name case in redundant-test matching"). Reproduction: a fixture with `public string $label` plus `assertTrue(property_exists(Widget::class, 'LABEL'))` was flagged pre-fix and is not flagged post-fix, while `method_exists(Widget::class, 'RENDER')` stays flagged. The fix indexes properties by their declared name (search: `PHP property names are case-sensitive, so index by the declared name as-is`) and keeps methods lowercased (search: `PHP resolves method names case-insensitively`); `memberCandidate` chooses the lookup key by member kind.

**Prevention:** Any rule that matches class members by name must split case handling by kind. Case-insensitive: methods, functions, class/interface/trait/enum names (lowercase both sides). Case-sensitive: properties, class constants, enum cases, variables (compare verbatim). When a member-matching rule lands, add a wrong-case fixture for every case-sensitive member kind it inspects and assert it is NOT matched, so a future single-`strtolower()` shortcut fails the test.

## Footgun: `NodeIndex` enumerates declarations nested in functions and conditionals, not just top-level ones

**Status:** active | **Created:** 2026-06-04 | **Evidence:** OBSERVED

`NodeIndex::nodesOfAny`/`nodesOf` return matches from a full preorder walk of the whole unit — `src/Rules/Shared/NodeIndex.php` (search: `traverse($analysisUnit->statements)`) visits every descendant, so a query for `Stmt\Class_`/`Interface_`/`Trait_`/`Enum_` also returns class-likes declared inside functions, methods, `if` blocks, and other conditionals. PHP does not register those symbols until the enclosing path runs (`class_exists(Foo::class, false)` is false before a nested `class Foo {}` executes), so a rule that treats every indexed declaration as "statically guaranteed to exist" over-claims. `src/Rules/TestQuality/StaticAnalysisRedundantTestRule.php` (search: `topLevelClassLikes`) hit this: a `class` declared inside `if (!class_exists(...)) { ... }` (a common polyfill shape) was treated as proven, so an `assertTrue(class_exists(...))` that genuinely tests the runtime branch was flagged as redundant.

**Evidence:** PR #8 review (Codex P2, "Skip non-top-level declarations for redundant checks"). Reproduction: a conditionally-declared `Conditional` class plus `assertTrue(class_exists(Conditional::class))` was flagged pre-fix and is not flagged post-fix. The fix walks `$analysisUnit->statements` and only collects class-likes at file scope or directly inside a `Stmt\Namespace_` body (search: `topLevelClassLikes`), instead of using the full-AST `NodeIndex` enumeration.

**Prevention:** When a rule needs declarations that PHP registers unconditionally (top-level symbols, "this type definitely exists"), do not enumerate them via `NodeIndex` — it has no scope filter. Collect them from `$analysisUnit->statements` plus each `Stmt\Namespace_::$stmts` directly, which excludes function/method/conditional bodies. `NodeIndex` stays correct for "find every node of this shape anywhere" queries (most rules); the trap is specifically assuming its results are top-level.

## Footgun: Same-class callable-array detection must include `[__CLASS__, 'method']`, not just `$this`/`self::class`/`static::class`/`Class::class`

**Status:** active | **Created:** 2026-06-14 | **Evidence:** OBSERVED

`src/Rules/DeadCode/UnusedPrivateMethodRule.php` (search: `CallableReferenceResolver::callableArrayExpressions($node)`) treats a private method as used when it appears in a callable array `[$this, 'm']`, `[self::class, 'm']`, `[static::class, 'm']`, or `[ClassName::class, 'm']`; the same-class target matching now lives in `src/Rules/Shared/CallableReferenceResolver.php` (search: `isSameClassCallableTarget`). The `__CLASS__` magic constant parses to `Node\Scalar\MagicConst\Class_` — NOT an `Expr\ClassConstFetch` — so a `ClassConstFetch`-only check silently misses `[__CLASS__, 'm']`, even though it is semantically identical to `[self::class, 'm']` (both name the defining class). `array(__CLASS__, 'method')` is a common WordPress/static-callback idiom: a final pre-ship scan of the dogfood corpora flagged 10 genuinely-used private methods as unused — 4 in woocommerce, 6 in jetpack, 0 in the Symfony-based shopware/mautic — e.g. `WC_Meta_Box_Product_Data::product_data_tabs_sort()`, used via `uasort( $tabs, array( __CLASS__, 'product_data_tabs_sort' ) )`.

**Evidence:** Fix accepts the `Node\Scalar\MagicConst\Class_` callable target in `src/Rules/Shared/CallableReferenceResolver.php` (search: `MagicConst\Class_`). Regression case at `tests/Fixtures/DeadCode/unused-private-method.php` (search: `comparePromptRowsByType`) is referenced only via `usort($rows, [__CLASS__, 'comparePromptRowsByType'])`; `tests/Rule/DeadCode/DeadCodeRulesTest.php` (search: `comparePromptRowsByType`) asserts it is not flagged, and the file's `assertCount(2)` would become 3 without the fix. `get_class($this)` and `get_called_class()` callable forms produced 0 corpus false positives, so they are deliberately not handled.

**Prevention:** The canonical same-class callable set any callable-aware rule must accept is `[$this, …]`, `[self::class, …]`, `[static::class, …]`, `[ClassName::class, …]` (FQ-compared), and `[__CLASS__, …]`. When adding or reviewing a rule that treats array callables as references (dead-code, first-class-callable, hook detection), include a `[__CLASS__, 'method']` fixture — `MagicConst\Class_` is the easy form to miss because it shares no node type with `Foo::class`.

## Footgun: php-parser node-list properties type as `array<Stmt>` (int|string keys), so PHPStan L10 rejects an `array<int, Stmt>` parameter

**Status:** active | **Created:** 2026-06-14 | **Evidence:** OBSERVED

php-parser declares list properties such as `If_::$stmts`, `ClassMethod::$stmts`, and `Class_::$stmts` as `Stmt[]`, which PHPStan reads as `array<Stmt>` (key type `int|string`), not `array<int, Stmt>`. A rule helper that receives such a property and annotates the parameter `@param array<int, Stmt>` fails PHPStan L10 with `argument.type ... expects array<int, Stmt>, array<Stmt> given`. Observed in the guard-clause classifier change: `src/Rules/Complexity/ComplexityShapeClassifier.php` (search: `isEarlyExitBranch`) was first annotated `array<int, Stmt>` and rejected; `array<Stmt>` cleared it.

**Prevention:** When a rule helper takes a php-parser node-list property (`$node->stmts`, `$node->params`, `$class->items`, …), annotate the parameter `array<Stmt>` / `Stmt[]` — do not narrow the key to `int`. Reserve `array<int, X>` for lists the rule itself builds and re-keys. `composer phpstan` catches the mismatch quickly, but the instinct to write `array<int, …>` for "a list" is the trap.

## Footgun: "Data carrier / value object" detection must classify behaviour by RETURN type, not by parameter presence

**Status:** active | **Created:** 2026-06-14 | **Evidence:** OBSERVED

The size rules treat immutable value objects gently: `src/Rules/Size/PropertyCountRule.php` (search: `isReadonlyDataCarrier`) softens a high property count to advisory for a final readonly data carrier, and `src/Rules/Size/ParameterCountRule.php` (search: `isPromotedValueObjectConstructor`) exempts a final readonly promoted constructor up to a high ceiling. Both answer "value object or behaviour-carrying service?" by walking the class's non-constructor methods. The trap: treating "a method that takes a parameter" as behaviour over-flags genuine value objects, because value objects legitimately expose param-taking methods that only answer questions about their own state - `with*(x): self` copy-withers, `has*(x): bool` / `equals(other): bool` queries, and static `from*(x): self` factories. A first cut used `count($method->params) > 0 || isBehaviourMethod($method)` and mis-classified the project's OWN value objects `Finding`, `AnalysisReport`, and `AnalyseCommandOptions` as services (they expose `hasFindingsAtSeverity(Severity): bool`, `withMutationBudget(?int): self`, etc.), producing 3 `size.parameter-count` errors on a full self-scan.

**Evidence:** Both rules now disqualify only on the RETURN shape via `isBehaviourMethod` (search: `isBehaviourMethod`): a method is a command/behaviour when it returns `void`/`never` or is untyped (`returnType === null`), because a value object's methods always return a value. Fixtures `tests/Fixtures/Size/readonly-service-constructor.php` (a `void` command) and `tests/Fixtures/Size/readonly-carrier-with-behaviour.php` (an untyped method) lock the service shape, while `tests/Fixtures/Size/promoted-payload.php` (a pure DTO) stays exempt. The over-broad params-based check was caught by the full-project self-scan flagging the project's own DTOs, NOT by any unit test.

**Prevention:** Any "is this a value object / data carrier?" heuristic must classify behaviour by what a method RETURNS (a command returns nothing or is untyped), never by whether it takes a parameter. Add a fixture for a value object with a param-taking query/wither/factory method and assert it stays exempt, plus a void/untyped-command fixture that does not. Accept the inherent limit: a service whose methods all return typed values is shape-indistinguishable from a value object and stays exempt - that is a deliberate non-guess, not a bug.

## Footgun: Size rules report zero, not an error, if they run after their unit is released

**Status:** active | **Created:** 2026-08-12 | **Evidence:** OBSERVED
**Decision changed:** Whether a new caller may reuse an `AnalysisUnit` after analysis, and where a size rule may be invoked.
**Trigger phase:** ACT

`src/Engine/Parser/AnalysisUnit.php` (search: `Remove parent-child cycles before dropping the statements`) clears `source`, `statements`, and `tokens` to cut a measured 4-5GB peak on large scans. `src/Rules/Size/SubstantiveLineCounter.php` (search: `public static function evictUnit`) drops its cached line prefix beside that release. Both release sites, `src/Rules/RuleRegistry.php` (search: `$canReleaseUnits`) and `src/Cli/Command/StreamedFileScanner.php` (search: `SubstantiveLineCounter::evictUnit`), evict then release inside the analysis loop. After that point `SubstantiveLineCounter::countAll()` recomputes from an empty source and returns `0`. It does not throw and does not signal staleness, so `size.file-length` and `size.class-length` would silently find nothing rather than fail loudly.

**Evidence:** `tests/Rule/Size/SubstantiveLineCounterTest.php` (search: `testEvictsCachedPrefixBeforeUnitRelease`) pins the zero as expected behaviour: it evicts, releases, then asserts `countAll()` returns `0`. The trap is currently unreachable, and that is a property of the call sites rather than of the counter: `src/Cli/Command/BranchReviewBuilder.php` (search: `$baseRegistry->analyse`) re-analyses base units but omits `shouldReleaseUnitsAfterAnalysis`, which defaults to `false`, and also passes `$projectUnits`, which independently forces `$canReleaseUnits` to `false`. `SubstantiveLineCounter` is consumed only by `src/Rules/Size/FileLengthRule.php` and `src/Rules/Size/ClassLengthRule.php`, both per-unit rules that run before the eviction in the same iteration.

**Prevention:** Before adding a caller that reuses `$sources->analysisUnits` after `RuleRegistry::analyse()`, confirm whether that call released them. Never pass units through a second size-rule pass without re-parsing. If a future caller genuinely needs post-release counting, make the counter fail loudly on a released unit rather than returning `0`; a zero here is indistinguishable from a genuinely empty file.

## Footgun: Built-in `naming.abbreviation-allowlist` exemptions must stay disjoint from the sixteen-word init seed

**Status:** active | **Created:** 2026-11-25 | **Evidence:** OBSERVED
**Decision changed:** Which short words may be added to `AbbreviationAllowlistRule::BUILT_IN_NON_ABBREVIATIONS` without breaking family replace-not-merge semantics.
**Trigger phase:** ACT
**Caught at:** VERIFY
**hallucination-risk:** high

**Prevention:** Keep `src/Rules/Naming/AbbreviationAllowlistRule.php` (search: `BUILT_IN_NON_ABBREVIATIONS`) strictly disjoint from the sixteen ratified terms in `src/Engine/Config/AnalysisConfig.php` (search: `DEFAULT_ACCEPTED_ABBREVIATIONS`). Preserve the disjointness invariant in `tests/Rule/Naming/NamingRuleConfigurationTest.php` (search: `testBuiltInNonAbbreviationsStayDisjointFromRatifiedSixteenSeed`) and verify `gruff-spec` `conformance-bootstrap` after any allowlist change.

`FAMILY-CONTRACT.md` section 8 requires `allowlists.acceptedAbbreviations` to replace the 16-word default seed rather than merge with it, and `gruff-spec` (`conformance-bootstrap`) tests that contract by omitting a seeded word (`rx`) and asserting that it reports. Adding any seeded word (such as `age`, `app`, `db`, `fs`, `id`, `io`, `key`, `log`, `max`, `min`, `now`, `raw`, `rx`, `tx`, `ui`, or `url`) to `BUILT_IN_NON_ABBREVIATIONS` unconditionally silences that word even when a project replaces `acceptedAbbreviations`, masking replace-not-merge and breaking cross-port conformance.

**Evidence:** Verified 2026-11-24 against `src/Engine/Config/AnalysisConfig.php` (search: `DEFAULT_ACCEPTED_ABBREVIATIONS`), `src/Rules/Naming/AbbreviationAllowlistRule.php` (search: `BUILT_IN_NON_ABBREVIATIONS`), and `tests/Rule/Naming/NamingRuleConfigurationTest.php` (search: `testAbbreviationAllowlistExemptsPlainEnglishWordsAndUniversalTechTerms`), with `gruff-spec --suite conformance-bootstrap --port php` exiting `0`.

## Resolved Entries

## Footgun: Fixing a shell warning can expose its merged duplicate

**Status:** resolved | **Created:** 2026-12-08 | **Evidence:** ACTUAL_MEASURED
**Decision changed:** Replay both shell rules together before accepting a precision fix for either one.
**Trigger phase:** SCOPE
**Caught at:** VERIFY
**Incident count:** 2 | **Latest occurrence:** 2026-12-08

**Prevention:** Enable `security.process-command-construction` and `security.dangerous-function-call` in the same CLI scan. Compare both rule IDs at each affected sink after the finding filter runs.

The M103 replay removed the command-construction finding for Symfony's `Terminal::hasSttyAvailable`, where a ternary selects one of two literal redirect destinations. The same call then appeared under `security.dangerous-function-call`. At gruff-php `fee6ec4`, `InlineSuppressionFilter` removed the broader warning only while a matching command-construction finding existed, and `InlineSuppressionCliTest` exercised the merged result.

**Recurrence 2026-12-08:** The first M107 integer replay exposed the broader warning at HealthKit's `killProcess` after the specific warning cleared. At gruff-php `fee6ec4`, `DangerousFunctionCallRule` required proof of both numeric argument positions before suppressing that warning.

**Update 2026-12-11:** 0.7.0 deletes both shell rules and gruff-php's section 13c pair, so `src/Engine/Analysis/InlineSuppressionFilter.php` (search: `merges nothing`) merges no finding. The trap returns only if section 13c gains a new gruff-php pair.

## Footgun: Conservative member scopes can hide concrete public waste

**Status:** resolved | **Created:** 2026-05-11 | **Resolved:** 2026-10-14 | **Evidence:** OBSERVED

`waste.unused-parameter` (`~~src/Rules/Waste/UnusedParameterRule.php~~`) originally checked standalone functions and private methods only, so a concrete public method could carry an ignored parameter without any finding. The same rule also counted direct `unset($detailed)` as a parameter use even though it is only a placeholder/silencer, not a read of the argument.

**Resolution:**

- [ADR-034](../decisions/ADR-034-rules-wrong-more-often-than-right-are-retired.md) retired `waste.unused-parameter` after the 0.7.0 precision measurement found it right on 6 of 25 judged findings (external interface/event/hook signatures look identical to owned public methods without cross-file symbol resolution).
- Kept as a design record: for waste/dead-code rules, make the conservative boundary explicit in tests, treat direct `unset($param)` as non-use when the question is whether the method consumes the argument, and use finding columns or metadata when multiple same-line findings can share a fingerprint.

## Footgun: naming.boolean-prefix requires the prefix at the start of the identifier

**Status:** resolved | **Created:** 2026-05-24 | **Resolved:** 2026-10-14 | **Evidence:** OBSERVED

`naming.boolean-prefix` (`~~src/Rules/Naming/BooleanPrefixRule.php~~`) checked that bool-returning methods, bool parameters, and bool properties *begin* with one of the configured prefixes (`is`, `has`, `can`, `should`, `will`). Names that merely contained a prefix later in the identifier (`projectHasConfig`, `$forceShould`) still failed.

**Resolution:**

- [ADR-034](../decisions/ADR-034-rules-wrong-more-often-than-right-are-retired.md) retired `naming.boolean-prefix` after the 0.7.0 precision measurement found it right on 8 of 25 judged findings.

## Footgun: PHPStan/Psalm array-shape exemptions need a "concrete sibling" gate, not "any nested mixed"

**Status:** resolved | **Created:** 2026-05-27 | **Resolved:** 2026-10-14 | **Evidence:** OBSERVED

`modernisation.phpdoc-mixed-overuse` (`~~src/Rules/Modernisation/PhpDocMixedOveruseRule.php~~`) exempted `array{...}` shapes that named at least one sibling field with a non-mixed type. The naive form — "any nested mixed inside any parametric type is fine" — silently exempted `array<string|int, mixed>`, `Collection<mixed>`, and `array{value: mixed}`.

**Resolution:**

- [ADR-034](../decisions/ADR-034-rules-wrong-more-often-than-right-are-retired.md) retired `modernisation.phpdoc-mixed-overuse` after the 0.7.0 precision measurement found it right on 6 of 25 judged findings.
- Kept as a design record: when extending a type-shape exemption beyond a single canonical form, write the counter-fixture first for every loose shape and split nested type strings with a depth-aware delimiter walker rather than `explode(',', ...)`.

## Footgun: Vendored code under `src/Vendor/` evades the vendor filter

**Status:** resolved | **Created:** 2026-05-11 | **Resolved:** 2026-06-10 | **Evidence:** OBSERVED

`design.single-implementor-interface` excluded files whose displayPath started with `vendor/` by default, matching the Composer convention. Some projects vendor third-party libraries by copying them into `src/Vendor/...` instead of relying on Composer (observed in external dogfood: `src/Vendor/LayerShifter/...`, `src/Vendor/phpdocx/...`). Those copies live under `src/` and the rule treated them as project code, flagging genuinely external interfaces as if they were internal. Three of seven full-project findings in that target were these vendored copies (43% false-positive rate before configuration).

**Resolution:**

- [ADR-026](../decisions/ADR-026-retire-project-rules.md) retired `design.single-implementor-interface`, the only rule that could hit this. No bundled rule implements `ProjectRuleInterface` today, so the trap has no live trigger.
- Kept as a design record: for any future `ProjectRuleInterface` rule, a hard-coded `vendor/` prefix is not a sufficient vendor filter. Give the rule an `additionalExcludedPaths` entry in its `defaultOptions` so a project can declare its own vendoring convention in `.gruff-php.yaml`, and name that option in the rule's remediation text so users see the escape hatch at the finding site. Do not extend a rule's hard-coded vendor list with project-specific paths; configuration is the right escape hatch.

## Footgun: Documentation could trip the raw `size.class-length` budget

**Status:** resolved | **Created:** 2026-07-04 | **Resolved:** 2026-08-05 | **Evidence:** OBSERVED

Before the 2026-08-05 size-family ratification, `size.class-length` counted raw class-span lines. Comments, docblocks, and blank lines therefore consumed the project threshold even when executable code did not change. A comments-only pass triggered the 800-line cap in two configuration classes.

**Resolution:**

- `src/Rules/Size/ClassLengthRule.php` (search: `SubstantiveLineCounter::countRange`) now excludes blank and comment-only lines from class length.
- `.goat-flow/learning-loop/decisions/ADR-012-size-rule-line-counting-metric.md` (search: `Amendment (2026-08-05, family ratification)`) records the superseding decision.
- `.gruff-php.yaml` (search: `size.class-length`) retains the project threshold of 800 at error severity.

**Prevention:** Check the live metric in `ClassLengthRule::analyse` before applying historical line-count guidance. Documentation no longer consumes the class-length budget; substantive code still does.


## Footgun: Project rules need full project context, not `--changed-only`

**Status:** resolved | **Created:** 2026-05-11 | **Resolved:** 2026-05-16 | **Evidence:** OBSERVED

`design.single-implementor-interface` is a `ProjectRuleInterface` (M31, see `.goat-flow/learning-loop/decisions/ADR-003-project-rule-seam.md`). It can only count implementations and external type-hint usages from the units it actually receives. Under the old `gruff-php analyse --diff-vs=<base> --changed-only` path, the unit list was the diff's changed files, not the full project. A single-implementor interface whose implementor was in an unchanged file disappeared from the project rule's view, so the rule emitted zero findings on the diff even though a full-project scan would flag the interface. Observed during M31 dogfood: gruff scanned with `--diff-vs=deploy --changed-only` on an external healthcare target branch reported `0` design.single-implementor-interface findings; a full `src` scan on the same branch reported 7.

**Resolution:** `src/Cli/Command/AnalyseCommand.php` (search: `projectContextUnits`) now loads full current/base project context for enabled project rules in changed-only branch review mode, while `src/Rules/RuleRegistry.php` (search: `$projectUnits ?? $units`) keeps file-scoped rules on the narrowed unit list. The reported findings are still filtered back to changed files. `tests/Rule/RuleRegistryTest.php` (search: `testProjectRuleAccumulatorSeamObservesFullProjectContext`) locks the mechanism: an enabled project rule still receives the full project context even when the narrowed unit list is a single changed file.

**Prevention:** Keep any future `ProjectRuleInterface` tests paired with a `--diff-vs --changed-only` review fixture where the changed file depends on unchanged project context. Do not route project-level rules through a changed-file-only unit list unless the rule explicitly documents partial-context semantics.

## Footgun: Project-config rules fire on single-file scans of production code

**Status:** resolved | **Created:** 2026-05-11 | **Resolved:** 2026-05-11 | **Evidence:** OBSERVED

Rules that inspect project-level config files (`test-quality.phpunit-deprecations-not-fatal`, `test-quality.phpunit-strict-flags-missing`, `test-quality.phpunit-coverage-source-missing`) walk `$context->projectRoot` to discover `phpunit.xml.dist`, dedup per root, and emit a finding once per project. The unit being scanned was previously ignored - so `gruff-php analyse src/App/Foo.php` (a single production file with no test file in scope) still produced two warnings against `phpunit.xml.dist`. Targeting a production file should not surface test-config quality opinions.

**Prevention:** Project-config rules now gate their first emission on "at least one unit in this run looks like a PHPUnit test file" (via `TestQualityNodeHelper::looksLikePhpUnitTestFile()` - matches `/tests/`, `/Tests/`, basename ending `Test.php` or `TestCase.php`). When extending a `RuleInterface` rule to inspect project-level state, the rule must look at the unit being analysed (or aggregate per-unit data through a `ProjectRuleInterface` instead) before emitting at the project level - otherwise the rule emits regardless of scope and adds noise to narrow scans. Reuse `TestQualityNodeHelper::looksLikePhpUnitTestFile()` for any future PHPUnit-config rule; do not duplicate the path heuristic.

## Footgun: Lockfiles tripped sensitive-data rules with 100% false-positive rate

**Status:** resolved | **Created:** 2026-05-11 | **Resolved:** 2026-05-11 | **Evidence:** OBSERVED

Until `SourceDiscovery::IGNORED_FILENAMES` was added, well-known lockfiles with `.json` or `.yaml` extensions (`package-lock.json`, `npm-shrinkwrap.json`, `pnpm-lock.yaml`) were classified as text units and scanned by every rule implementing `SourceTextRuleInterface`. On an external healthcare target branch diff this produced 1441 `sensitive-data.high-entropy-string` findings on npm integrity hashes (`sha512-aBc...` base64 SHA-512 digests), with literally zero true positives. The rule had no way to distinguish machine-generated lockfile metadata from a real secret in a JSON config.

**Prevention:** Lockfile filenames are now hard-coded in `SourceDiscovery::IGNORED_FILENAMES` and treated like the `vendor/` directory: skipped during traversal, skipped when passed as an explicit path, and overridable only with `--include-ignored`. When adding a new `SourceTextRuleInterface` rule in the future, audit which file types it will match against the project state of a realistic open-source PHP project (Symfony, Laravel) and confirm that lockfiles, `.po`/`.mo` translation files, dist bundles, and similar machine-generated text artefacts either fall outside the rule's regex or are already filtered by source discovery. If a new false-positive class surfaces on a class of file, prefer extending `IGNORED_FILENAMES` over carving file-type exceptions into individual rules.

## Footgun: Readonly-property walker missed array-write mutation on `$this->prop[…]`

**Status:** resolved | **Created:** 2026-05-27 | **Resolved:** 2026-05-27 | **Evidence:** OBSERVED

`src/Rules/Modernisation/ReadonlyPropertyCandidateRule.php` (search: `lateAssignments`) called `ModernisationNodeHelper::propertyFetchName($assign->var)` directly. For `$this->messages[] = $x`, `$this->messages['k'] = $x`, and `unset($this->messages['k'])`, the AST shape is `Expr\ArrayDimFetch` wrapping the `$this` `PropertyFetch` (or `Stmt\Unset_` entirely outside the `Expr\Assign::class` set), so the helper returned null and the rule treated the property as never mutated late — emitting a readonly candidacy finding even though applying the suggested `readonly` modifier would crash at runtime on the very next array-write. Reviewer cited a real-world hit on a Symfony 6.4 `ChatAssistantSession::appendUserMessage()`-style class.

**Evidence:** External reviewer report, section 2 (local gruff-php improvement feedback). Reproduction: a final class with `private array $messages;`, constructor `$this->messages = []`, and `$this->messages[] = $x` in a later method produced a readonly candidate finding pre-fix and produces zero findings post-fix.

**Resolution:** `lateAssignments` now walks `Expr\ArrayDimFetch` chains down to the underlying expression via `recordPropertyMutation()` before consulting the helper, AND iterates `Stmt\Unset_` nodes separately so `unset($this->prop['k'])` is treated as the same kind of post-constructor mutation. The shared helper (`ModernisationNodeHelper::propertyFetchName`/`isThisPropertyFetch`) stays untouched because only one rule needs the walk today; expanding the helper to do it would change the behaviour of every consumer for no current benefit.

**Prevention:** When a modernisation rule reasons about "this property mutates after the constructor", it must check every AST shape that PHP allows to mutate the container without textually mentioning the property: plain `Expr\Assign` whose LHS is a `PropertyFetch`, `Expr\Assign` whose LHS is one-or-more `ArrayDimFetch` wrapping a `PropertyFetch`, and `Stmt\Unset_` whose arg list contains the same shape. `Expr\AssignOp::*` (compound assigns like `$this->count += 1`) is `Expr\AssignOp::class`, not `Expr\Assign::class`, and the same nodeFinder query would miss it — when a future rule needs compound-assign awareness, extend `recordPropertyMutation()` to be called from the `AssignOp` walker as well. The fixture lives at `tests/Fixtures/Modernisation/non-candidates.php` `MessageInboxFixture` covering all three sub-cases. Pass-by-reference detection (`func(&$this->prop)`) is deliberately deferred; see the Deferred section of the archived 0.2.0 M01 plan.
