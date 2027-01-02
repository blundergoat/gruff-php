# Changelog

Notable user-facing changes to `gruff-php` are listed here.

## Unreleased

### Changed

- Scans reuse the parsed syntax tree, and editor hooks answer capability queries faster. On Linux with pcov enabled, Gruff can restart PHP once with coverage off. This may add a small delay to single-file checks. Set `GRUFF_PHP_NO_RESTART=1` to skip the restart.
- **BREAKING:** `test-quality.discarded-check` now warns by default about PHPUnit constraints that a test discards or uses as booleans.
  A gate that fails on warnings can now fail after upgrading. To opt out, set `rules.test-quality.discarded-check.enabled` to `false`.

## 0.9.0 - 2026-12-30

### Added

- `test-quality.discarded-check` finds PHPUnit `equalTo()` and `identicalTo()` constraints that a test discards or treats as booleans. It's off by default.

### Changed

- **BREAKING:** `docs.missing-phpdoc` is now a warning instead of an error, in production and test code. Undocumented methods and functions no longer fail `--fail-on error`, or `--fail-on-new` on `analyse` and `report`. To keep blocking them, use `--fail-on warning` or set `failOn.analyse: warning`. Either one stops on every warning. A default `analyse` run still fails on them.
- `init` writes a smaller config that picks up new rule defaults when you upgrade. `init --force` keeps your ignored paths and any settings that differ from the defaults, and lists what it removes.
- Text reports say whether the scan finished and how many findings your baseline covers, and list security findings first. Some documentation rules stop at ten examples each. `analyse --format json` lists them all.
- `summary` now uses your project baseline, so totals and grades can change. Its JSON includes the baseline it applied. It exits `2` if the baseline has an old format or comes from another tool. Pass `--no-baseline` for the previous view, or `--baseline PATH` to choose a file.
- `analyse --generate-baseline` exits `2` and keeps the baseline if a narrower scan would drop reviewed findings it didn't check. Repeat the original scan, or pass `--force` to drop them.
- `analyse --generate-baseline` now exits `0` when it accepts every finding. Findings it can't save, such as secrets, can still fail the run.
- `hook --diff -` now reports whole-file findings, such as `size.file-length`, for files the patch adds, renames or copies, so `--fail-on` can stop on them. They stay hidden for files it only edits.
- A file with one class gets one finding instead of two. `docs.missing-file-phpdoc` stays quiet when `docs.missing-class-phpdoc` reports the class, and so does `size.file-length` when `size.class-length` reports it with the same severity. Laravel's framework gets 2,204 fewer findings.
- `complexity.cognitive` and `complexity.nesting-depth` now count closures that go straight into a call, a list or a condition. `complexity.cognitive` counts `match` and `? :` there too. Expect some new findings, and higher numbers on others. Symfony gets 62 more findings from these two rules.
- `waste.unused-import` reports an import when the file only uses the full name, such as `\Shop\Order`.
- `sensitive-data.private-key` also reports password-protected and OpenPGP private keys.
- `size.file-length` skips files that only return an array of values, such as translation tables.
- `test-quality.naming-consistency` no longer checks for mixed `camelCase` and `snake_case` names, because `naming.test-naming-consistency` reports them.
- `waste.commented-out-code` reports a disabled block once, at its first line, instead of once per line.
- `modernisation.readonly-property-candidate` stays quiet when `composer.json` still allows PHP below 8.1. `test-quality.data-provider-annotation` does the same for PHPUnit below 10.
- `summary` and `--diff-base` read one file at a time, as `analyse` does, and use up to eight processes on Linux. On Laravel's framework, `summary` took 6 seconds instead of 27, and its largest process used 190 MB instead of 1.2 GB.
- `--diff-base` now uses the result cache in `.gruff-cache/`.
- A project with many child classes takes a little longer to scan, because Gruff now reads their parent classes.
- Findings that this version no longer reports show up as stale baseline entries. Run `analyse --generate-baseline` to remove them.

### Fixed

- `analyse --generate-baseline` now needs `--force` to replace another Gruff tool's baseline at any path, not only `gruff-baseline.json`. Whether you save or read one, the error names the tool and suggests a separate filename. It used to mistake a newer format for an old PHP baseline and suggest replacing it.
- `analyse --generate-baseline src` now scans `src` and saves to `gruff-baseline.json`. It used to exit `2`, and naming a PHP file replaced that file with the baseline.
- `--diff-base` now includes files marked `export-ignore`, so `--fail-on-new` can report fewer new findings on unchanged code.
- `analyse --diff` and `hook` now check edited lines even when a Git text converter hides them from the displayed patch.
- During a merge conflict, the error from `--diff staged` names the conflicted files. It used to mention only unstaged edits. In a subfolder, conflicts elsewhere in the repository no longer stop the run.
- `--diff unstaged` no longer skips conflicted files when you run it in a subfolder, or files that only one side of the merge added, changed or deleted.
- `hook --report-size-crossings` now compares functions that share a name in the order they appear, and only if both versions have the same number of them.
- `gruff-php --help` now lists Gruff's commands. It used to describe only the `list` command.
- New `.gruff-cache/` folders stay out of `git status`, without changing your project's `.gitignore`. If you already have one, delete it and scan again.
- The text report and the dashboard show commands as `gruff-php ...` instead of `php bin/gruff-php`, which works only in a source checkout.
- A file with thousands of nested arrays or terms no longer ends the scan without a report. Gruff refuses it with a `parse-error` that names the file, and reports the rest.
- Large projects no longer hit PHP's built-in 128 MB memory limit and stop without a report. Gruff raises any limit below 1 GB to 1 GB.
- PHP's own warnings go to the error output. With PHP's built-in settings they used to break the JSON report, for example when Gruff couldn't read a baseline.
- Fixing `phpunit.xml` or adding a README clears that finding on the next run. The result cache used to keep it unless you passed `--no-cache`.
- `--diff-base` with one or more paths no longer reports a missing README as fixed when nothing changed. If the branch deletes the README, that counts as a new problem, not an old one.
- `--diff-base` and `hook --since` no longer leave a folder in the temp directory when the older commit contains a symlink to a folder. With PHP's built-in settings this also broke the JSON report.
- `naming.identifier-quality` no longer reports `$value` beside its key, a name chosen by a parent class or interface, or a word that its method or class type already explains, as in `LogEntry $entry`. Laravel's framework drops from 3,085 findings to 2,020.
- `modernisation.public-property` no longer reports a property that a parent class already lets other code change, because PHP doesn't let a child class restrict it. It also skips properties whose hooks guard every write.
- `modernisation.readonly-property-candidate` no longer suggests `readonly` where a later write, a reference or a clone would make the class fail.
- `test-quality.global-state-mutation` recognises state restored in `finally`, tests in their own process, and PHPUnit's `backupGlobals`.
- `test-quality.naming-consistency` accepts a number with a meaning, such as `testFromRfc4122`, and names that end in the noun "Test". It still reports numbers that only count tests.
- The `test-quality` rules no longer mistake private or protected methods such as `tester()` for tests.
- `test-quality.private-reflection` no longer reports a closure bound to the test's own class, or `newInstanceWithoutConstructor()` on its own.
- `test-quality.exception-type-only` recognises `expectExceptionMessageIs()` and `expectExceptionMessageIsOrContains()`.
- The PHPUnit configuration checks no longer ask for `beStrictAboutTestsThatDoNotTestAnything`, which is on by default. They accept `convertDeprecationsToExceptions` while the project still allows PHPUnit 9.
- `docs.missing-constant-phpdoc` accepts a comment on the constant's own line, such as `LOCALE = 'ru_RU'; // Russian`. `docs.regex-comment` accepts a comment where the pattern is written.
- `naming.class-file-mismatch` accepts names that spell out their folders, such as `SimplePie_Author` in `SimplePie/Author.php`.
- `waste.commented-out-code` accepts example code in a block comment that explains something.
- `waste.empty-method` skips empty private constructors and `__clone()` methods. `test-quality.empty-data-provider` skips abstract providers and those that throw, skip or set `skipWhenEmpty`.
- `docs.missing-throws-tag` recognises that `catch (\Exception)` handles a project's own exceptions.
- `waste.unused-import` ignores letter case, as PHP does for class names.
- `waste.unreachable-code` treats code after a `goto` label as reachable, and accepts `return; yield;`, the usual way to write an empty generator.
- `dead-code.unused-private-constant` stays quiet when the class loads a template with `include` or `require`.
- `docs.missing-readme` accepts `README` in any letter case and with the usual text endings. `docs.todo-density` no longer counts `xxx.xxx.xxx.xxx` as four markers.
- `security.error-suppression` skips `@trigger_error(…, E_USER_DEPRECATED)`, which announces a deprecation and hides no failure.
- `security.silent-catch` recognises an exception that is read behind `isset($error)` after the `try`.
- `sensitive-data.private-key` no longer reports an empty block, a mask such as `...` or `****`, or a placeholder such as `<your key here>`.
- `sensitive-data.api-key-pattern` no longer reports masked keys, which have only `x` or `*` after the prefix. It still reports a key that merely ends in `x`.

## 0.8.0 - 2026-12-24

### Added

- `hook --report-size-crossings` checks the Git base and reports each method crossing once.
- JSON analysis reports list the files counted in `paths.analysedFiles` under `paths.extensions.php.paths.scanned`.

### Changed

- **BREAKING:** A source path with a drive prefix or a literal backslash on POSIX can collide with another file in a report. Scans now exit with code `2` and a `report-path` diagnostic. Rename the file or exclude it from the scan. A patch from stdin is refused if a path written in it has a drive prefix or a backslash, even if that file is excluded. `--diff-base` exits with code `2` and a `review-mode-error` if the base revision has such a file, unless it is excluded.
- **BREAKING:** `analyse --generate-baseline` now exits with code `2` with `--diff`, `--since`, `--changed-ranges` or `--changed-only` and leaves the file unchanged. It used to replace the whole baseline with only the findings in the changed code. Save from a run without those options.
- When a scan produces no score, JSON consumers can read `score.evaluatedFiles` and `score.scoredPillars`. These fields replace the old `score.coverage` object on unscored runs.
- `--profile security` now enables security and sensitive-data rules disabled in project settings. CLI exclusions still apply. An empty profile selection exits with code `2`.
- `gruff-php init` leaves `.github/**` available for text checks on workflow YAML and other supported files. `init --force` preserves existing `paths.ignore` entries.

### Fixed

- JSON reports now keep Windows input, config and baseline paths inside the project and show them relative to the project root.
- Diff scans now check source files that Git marks as binary. If a file contains a NUL byte, `analyse` and `hook` report it and exit with code `2`.
- On restricted PHP installations, Git comparisons, reports, dashboard scans and Infection now name the missing PHP function instead of crashing.
- The dashboard now rescans when the config or baseline of a parent or outside project changes, instead of showing the old report.
- Repeated whole-project JSON scans no longer count Gruff's own cache files as skipped inputs.
- The private constant and opt-in private method checks now recognise uses in direct trait consumers in other scanned files.
- PHPDoc checks no longer ask callers to document exceptions that a matching local catch handles.
- Tests can read a public property through reflection without a warning when its class and visibility are clear in the same file.
- `analyse` and `hook` recognise `./` paths in piped patches and skip unrelated files. An empty patch still reports missing operands. JSON analysis reports retain the reasons for configured exclusions.
- Piped Git diffs in nested packages recognise edits in CRLF checkouts when the repository stores LF, stream blob checks, respect `GIT_CEILING_DIRECTORIES`, rebase paths from intermediate subdirectories, and reject malformed modes and binary blocks. They also accept `git format-patch` output whose commit message contains a line such as `rename from the old layout`.
- `analyse --diff -` and `hook --diff -` now exit with code `2` for a reversed Git patch (`git diff -R`). Its line numbers may not match your files. Pipe the patch without `-R`, or swap the two revisions.
- `analyse --diff -` and `hook --diff -` now exit with code `2` if the patch names an added or deleted file without its content, as `git diff -D` does for deletions. Pipe the patch without `-D`. Empty files still pass.
- `analyse --diff -` and `hook --diff -` now exit with code `2` for a patch made with Git's `diff.mnemonicPrefix` setting. It used to pass without reporting anything. Pipe `git diff --src-prefix=a/ --dst-prefix=b/` instead.
- `analyse --generate-baseline` no longer replaces a `gruff-baseline.json` written by another Gruff tool, such as gruff-ts. Choose another file name, or pass `--force` to replace it.
- Scans now skip symlinks to files outside the project, unless you name one. In 0.7.0, a finding in such a file crashed `analyse --format=json`.
- `--diff` and `--since` scans now skip changed symlinks and check the other changed files. If you name a symlink whose target changed, they check the target.
- Each skipped link that Gruff would otherwise read gets a nonfatal `skipped-symlink` diagnostic. `hook --fail-on-diagnostics` exits with code `1` on it.
- Diff scans now keep literal POSIX backslash operands distinct from slash-separated paths.
- `hook --report-size-crossings` now preserves fatal current diagnostics, rejects `^!`, `^@`, and `^-` range shorthands as `usage-error`, and fails closed when `bounded-deep-scan` skips structural analysis.

## 0.7.0 - 2026-12-12

### Added

- **Two new security rules run by default** - Neither reported findings in Guzzle, phpMyAdmin or Laravel's framework. Set `rules.<id>.enabled: false` to turn one off.
  - `security.jwt-verify-bypass` flags disabled signature checks and warns when a function uses a parsed token beyond logging without a check Gruff recognises. A clean scan doesn't prove the application verified the signature.
  - `security.plaintext-transport-literal` reports an `http://` URL naming a remote host that reaches cURL, a stream read such as `file_get_contents()`, or a Guzzle, Symfony or Laravel HTTP client.
- Gruff suppression comments that name an unknown or retired rule ID now give a `suppression-unknown-rule` warning, including for files a previous scan cached and for each directive in a docblock. The run still passes; `hook --fail-on-diagnostics` exits `1` on it.

### Changed

- **BREAKING: Scans use the project root wherever you run them, so reviewed findings keep their baseline matches** - `analyse`, `report`, `summary`, `hook` and `check-ignore` read that root's config and default `gruff-baseline.json` and report paths from it: run from `src`, `analyse sample.php` reports `src/sample.php` instead of `sample.php`. There was no deprecation window, because the old root gave the same file a different path, and so a different baseline match, in each directory.
  - The root is the project you run in: the nearest directory at or above it that holds `composer.json`, `.git`, `.gruff-php.yaml` or `.gruff.yaml`. For files outside that project, or when you run outside any project, it is the nearest such directory above the files. A directory tree with none of these files keeps the previous root.
  - A baseline generated from a subdirectory with 0.6.0 no longer matches, so its findings come back as new. Run `analyse --generate-baseline` from the project root to replace it, then delete the old file. Paths given to `--config` and `--baseline` still resolve from the directory you run in.
- `security.silent-catch` runs by default and reports empty catch blocks without a reason or a later read of the exception.
- **`security.debug-mode-enabled`, `security.disabled-ssl-verification` and `security.header-injection` are on by default** - They report without a config change, and a baseline generated while they were off does not cover their findings. Guzzle, phpMyAdmin and Laravel's framework report none of them. Set `rules.<id>.enabled: false` to turn one off.
- `size.method-length` counts code lines, including continuations in calls and literals. Guzzle went from 1 finding to 8 at the default limit. Existing baseline entries still match their declarations. Review the new findings before refreshing a baseline with `gruff-php analyse . --generate-baseline`.
- **`analyse` is faster on long files where many method docblocks lack an `@return` or `@param` tag** - In median timings of five runs on one machine, Guzzle (164 files) took 1.68 s instead of 3.13 s and its 10,089-line `tests/Handler/CurlFactoryTest.php` took 0.44 s instead of 1.31 s, with identical findings and output.
- **On Linux, scans of two or more files can use up to eight workers** - In median timings of five runs on a 24-processor machine, the first scan of Laravel's framework (3,230 files) took 2.94 s instead of 13.66 s and phpMyAdmin (1,299 files) took 0.95 s instead of 5.06 s. Output was identical. Peak memory across all processes rose from 310 MiB to 423 MiB on the framework. gruff-php starts one worker per processor `nproc` reports, up to eight. Use `taskset -c 0` or `OMP_NUM_THREADS=1` to keep a scan in one process. Scans on macOS and Windows, diff scans and changed-line scans still use one process. Linux scans fall back to one process when required `pcntl`, `posix` or stream functions are unavailable. Default scans still respect Git ignores when PHP disables `stream_select` or `stream_set_blocking`.

### Removed

- **BREAKING:** Retired `security.dependency-composer-path` and `security.dependency-composer-vcs` after neither had an actionable finding in the release measurement. Run `gruff-php migrate-config --config .gruff-php.yaml --output .gruff-php.0.7.yaml` to remove the retired IDs.
- **BREAKING:** Retired `security.process-command-construction` and `security.reflected-xss` because too many of their findings were wrong: the release measurement judged 23 of 41 and 20 of 34 of their findings right, below the 0.80 floor for security rules. Run the same `migrate-config` command to remove the retired IDs. With the command rule gone, an `exec` call no longer adds a `duplicate` row to `suppressions`.
- **BREAKING:** Retired the opt-in `security.dangerous-function-call`, `security.sql-concatenation` and `security.unsafe-unserialize`: the release measurement judged only 9 of 29, 22 of 47 and 10 of 35 of their findings right. The same `migrate-config` command removes the IDs. gruff-php no longer reports `exec`-family calls, `eval`, SQL built from strings or `unserialize()` calls, and it no longer reads phpcs `WordPress.DB.PreparedSQL` or psalm `@psalm-suppress` comments.

### Fixes

- In symbol scope, editing a method no longer reports findings on untouched class constants, properties or enum cases. Editing a multiline initializer selects its declaration. Names declared together share one scope.
- When enabled, `dead-code.unused-private-method` recognizes private method calls through another object of the same class, including branch assignments, by-reference captures, and local PHPDoc import aliases.
- PHP source containing a NUL byte exits 2 with a `parse-error` diagnostic naming the file.
- Config errors for 0.5 severity maps and retired rule selections show the full command to migrate to a new YAML file.
- Piped patches keep UTF-8 paths and source text intact. `analyse` and `hook` accept either `--diff -` or `--diff=-` and reject incomplete hunks. A refused diff leaves baseline resolution and score history untouched.
- Line-based checks such as `naming.short-variable`, `security.silent-catch` and `docs.missing-param-tag`, and baseline declaration lookups, no longer split lines inside UTF-8 characters such as Cyrillic `х` or `Å`.
- `dead-code.unused-private-constant` no longer reports a private constant that is read in a same-file trait the class uses, in a same-file class using the trait that declares it, through a variable such as `$other::MAX`, or through a literal lookup such as `constant('self::MAX')`. A class that passes a computed name to `constant()`, or uses a trait the rule cannot find in the same file, gets no unused-constant findings.
- `dead-code.unused-private-constant` now reports a private constant that only a nested anonymous class refers to, because PHP does not let the nested class read the outer class's private constants.
- `test-quality.private-reflection` stays quiet for reflection metadata checks and points at the first access, such as `setAccessible(true)` or `getValue()`.
- Short TestDox findings use PHPUnit's title casing and singular wording, and count the words of that title, so digits count as words and a snake_case name is not split at capital letters.
- **A partial scan no longer reports unscanned baseline entries as resolved** - A scan of one file or folder used to count every reviewed finding in the files it did not read as resolved, so pruning the baseline after that scan dropped reviews that still applied. Only a whole-project scan, with no path or a path that resolves to the project root, now counts resolved findings; a scan such as `analyse src` reports 0 resolved. The baseline block's `staleEvaluation` reads `partial-scope` for such a scan; a diff scan keeps `not-evaluated-diff-scope`.
- **Text piped to `--diff=-` that is not a patch now fails the run** - An upstream command that failed and printed an error instead of a diff used to exit `0` with nothing checked. `analyse` and `hook` now exit `2` with a `changed-region` diagnostic. An empty patch and a rename-only patch are still accepted.
- **A staged scan refuses a file that also has unstaged edits** - `--diff=staged` matched the staged line numbers against the file on disk, so after you edited other lines of a staged file without staging them, a finding on the staged lines could move out of range and the check came back clean. It now exits `2` with one `changed-region` diagnostic naming the file, as gruff-go does; stage or stash the other edits, or use `--diff=working-tree`. The hook's `--diff=staged` refuses the same way, and an unstaged edit in a file you did not stage still blocks nothing.

## 0.6.0 - 2026-11-29

Upgrading from `0.5.x`: every machine-readable contract changes at once, so all five gruff ports share one shape. [`UPGRADING.md`](UPGRADING.md) covers each migration and the way back: pin `0.5.*` and keep your pre-upgrade config and baseline.

### Breaking changes

- **BREAKING: machine JSON moves to `gruff.analysis.v3` and `gruff.summary.v3`** - Read `findings[].file`, `score.composite.{score,grade}`, `paths`, `summary.suppressedFindings`, `diff.filteredFindings`, and `extensions.php.topLevel` (PHP-only data). `summary --format json` is the analysis document minus `findings`. There is no v2 writer or deprecation window.
- **BREAKING: agent hooks move to `gruff.hook.v2`** - `run` and `suppressions` become required keys, and exits are `0` (clean), `1` (`--fail-on`, `--fail-on-new`, or `--fail-on-diagnostics` met), or `2` (could not run). v1-key readers keep working; strict validators need updating.
- **BREAKING: baselines move to `gruff.baseline.v3`, and SARIF fingerprints use the same identity** - Entries match by rule, path, and symbol (or normalised message) against a counted budget, so line shifts no longer reopen them, nor do reworded messages on findings with a symbol, and same-named declarations stay distinct. Migrate a 0.5 (`gruff.baseline.v2`) file once with `gruff-php analyse --migrate-baseline <old> --generate-baseline <new>` after migrating the config; regenerate a `gruff.baseline.v1` file with `--generate-baseline <path> --force`. Sensitive-data findings can't be baselined and get no SARIF `partialFingerprints`. Code-scanning alerts close and reopen once, and `gruffStableIdentity` is removed.
- **BREAKING: scores use finding density, and grades can be `null`** - Pillars score findings per evaluated file, so a codebase duplicated 4x no longer drops from `79.70` to `70.00`. Only static pillars with an enabled rule score, so `maintainability` no longer shows a synthetic `100`, and a run that evaluates nothing reports `null`. Penalties drop the `4x` and `5x` multipliers (one high-confidence error is `12`, not `48`). Grade bands are unchanged.
- **BREAKING: exit gates move from `minimumSeverity:` to `failOn:`** - A per-command `minimumSeverity:` map exits `2`; `failOn` takes `analyse`, `report`, and `dashboard`. `minimumSeverity` becomes one display floor (`advisory`, `warning`, or `error`) that changes neither exit codes nor scores.
- **BREAKING: `allowlists.secretPreviews` is removed** - A config that sets it exits `2`. Sensitive findings always show a fixed redaction marker, and `migrate-config` drops the key.
- **BREAKING: `list-rules --format json` publishes `thresholds` as a named map** - Such as `{"maxLines": 100}`; untuned rules omit it. `.gruff-php.yaml` keys are unchanged.
- **BREAKING: size and complexity findings report in two bands** - In every `size.*` rule and `complexity.cognitive`, `complexity.cyclomatic`, and `complexity.nesting-depth`, a unit over its limit but under `1.5x` it gets an advisory notice, so `--fail-on warning` and `--fail-on error` no longer fail on it. Messages are unchanged, so baselines keep matching.
- **BREAKING: 46 low-precision rules are removed** - Each was right less than half the time on real PHP code, so it was retired rather than tuned:
  - **Dead code, docs, size, waste (7):** `dead-code.unused-private-property` (1/23), `docs.stale-param-tag` (10/37), `size.average-method-length` (17/40), `waste.empty-class` (0/25), `waste.one-line-method` (0/23), `waste.redundant-variable` (3/25), `waste.unused-parameter` (6/23).
  - **Modernisation and naming (12):** `modernisation.constructor-promotion-candidate` (0/35), `modernisation.first-class-callable-candidate` (2/18), `modernisation.forbidden-global-access` (8/23), `modernisation.match-expression-candidate` (0/28), `modernisation.mixed-type-overuse` (5/30), `modernisation.named-argument-opportunity` (1/29), `modernisation.phpdoc-mixed-overuse` (3/35), `naming.boolean-prefix` (3/24), `naming.generic-method` (8/24), `naming.hungarian-notation` (2/23), `naming.negative-boolean` (0/22), `naming.suffix-hungarian` (1/24).
  - **Security and sensitive data (11):** `security.dependency-composer-unpinned` (1/22), `security.github-actions-risky-workflow` (8/24), `security.insecure-random` (5/25), `security.path-traversal-file-access` (2/10), `security.sensitive-data-logging` (7/25), `security.variable-include` (4/24), `security.weak-crypto` (8/25), `sensitive-data.hardcoded-env-value` (4/18), `sensitive-data.high-entropy-string` (9/25), `sensitive-data.phi-pattern` (4/9), `sensitive-data.url-credentials` (0/11). The built-in lockfile skip goes with `sensitive-data.high-entropy-string`.
  - **Test quality (16):** `test-quality.conditional-logic` (5/25), `test-quality.eager-test` (0/25), `test-quality.excessive-mocking` (9/25), `test-quality.extends-production-class` (0/22), `test-quality.magic-number-assertion` (0/25), `test-quality.mock-only-test` (0/25), `test-quality.mock-without-expectation` (0/25), `test-quality.multiple-aaa-cycles` (0/25), `test-quality.mystery-guest` (6/23), `test-quality.setup-bloat` (7/25), `test-quality.skipped-without-reason` (3/25), `test-quality.sleep-in-test` (6/25), `test-quality.tautological-type-assertion` (12/25), `test-quality.test-method-too-long` (0/25), `test-quality.trivial-assertion` (10/25), `test-quality.unused-mock` (5/13).
  - `migrate-config` strips these IDs. Leftover `rules:` entries only warn, but a retired ID in `sensitiveExclusions`, `selection.excludeRules`, or `--exclude-rule` exits `2`. Baseline rows for them resolve as `absent`.
- **BREAKING: 18 rules are now off by default** - Each had too few findings to prove its precision or fell short on unseen code: `complexity.maintainability-index` (8/14), `complexity.halstead-volume` (10/18), `dead-code.unused-private-method` (4/38), `security.dangerous-function-call` (3/6), `security.debug-mode-enabled` (3 remaining after repair), `security.dependency-composer-path` (0/2), `security.dependency-composer-vcs` (0/2 actionable), `security.disabled-ssl-verification` (1/1, rest unresolved), `security.header-injection` (9 remaining after repair), `security.silent-catch` (13/25 after repair), `security.sql-concatenation` (4/11), `security.unsafe-unserialize` (2/8), `sensitive-data.database-url-password` (0/9), `sensitive-data.pii-test-fixture` (35/47 after repair), `test-quality.loop-assertion-without-message` (<70% floor), `test-quality.no-assertions` (<70% floor), `test-quality.sut-not-called` (28/50 unresolved), and `test-quality.test-longer-than-sut` (50/50 unresolved). Set `rules.<id>.enabled: true` to turn one on; explicit `enabled: true` settings from an earlier `init` keep working.
- **BREAKING: 7 rules recalibrate confidence to measured precision** - `high` starts at `0.85` and `medium` at `0.70`: `complexity.cognitive` (high -> low), `complexity.maintainability-index` (medium -> low), `docs.bare-phpdoc-tags` (medium -> high), `docs.missing-property-phpdoc` (medium -> high), `naming.class-file-mismatch` (high -> medium), `naming.identifier-quality` (medium -> low), and `security.error-suppression` (high -> medium). The 4 rules leaving `high` now publish `falsePositiveShapes`.
- **BREAKING: `docs.missing-public-phpdoc` is renamed `docs.missing-phpdoc`** - It checks every method, whatever its visibility. Reports emit the new ID; config, CLI flags, and `--migrate-baseline` still accept the old one, and `migrate-config` renames it.
- **BREAKING: more documentation checks are on by default** - `docs.param-comment` is enabled, `docs.missing-phpdoc` checks named functions, and `docs.missing-param-tag` and `docs.return-comment` check bound closures and arrow functions. Set `rules.docs.param-comment.enabled: false` or `rules.<id>.options.everyCallable: false` for the earlier scope.
- **BREAKING: empty or unreadable `--changed-ranges` exits `2`** - `--changed-ranges=` used to fall back to a whole-tree scan. `analyse` and `hook` now exit `2` with one `changed-region` diagnostic.
- **BREAKING: vendored, built, and minified files are skipped even when tracked** - Directories named `vendor`, `vendors`, `third_party`, `third-party`, `bower_components`, or `dist` at any depth, and `.min.*` files; pass `--include-ignored` or name the file to scan one. Outside Git, a `.gitignore` disables the fallback ignores without applying its own patterns, so use `paths.ignore`. Lockfiles are no longer skipped by name.

### Scoring and rule precision

- **`naming.abbreviation-allowlist` ignores common short words and tech terms** - Words such as `row`, `sum`, and `tax` and terms such as `api`, `sql`, and `xml` no longer need `allowlists.acceptedAbbreviations`. Domain terms such as `dob`, `dto`, and `utc` still report.
- **47 rules publish `falsePositiveShapes`** - That includes all 42 `medium` and `low` rules, each shape with a mitigation in `list-rules`.
- **Flat dispatch, early-exit guards, and attributes count for less** - `complexity.cyclomatic` counts a `switch` or `match` as one decision, `complexity.cognitive` adds no nesting penalty for early-exit guards, and `size.file-length` and `size.class-length` skip attribute-only lines.
- **Documentation rules report fewer duplicates** - A tags-only docblock reports once, inherited contracts (including `#[\Override]`) satisfy `docs.missing-return-tag` and `docs.missing-param-tag`, and one leading comment covers a run of constants or properties (`options.acceptLineComments` lets properties use line comments).
- **Naming advice points at valid fixes** - `naming.class-file-mismatch` suggests a class rename only for StudlyCaps filenames, and `naming.identifier-quality` points to `ignoredNames`.
- **Security and sensitive-data detectors skip safe and sample code** - `security.debug-mode-enabled`, `security.header-injection`, `security.process-command-construction`, `security.reflected-xss`, `security.silent-catch`, `sensitive-data.pii-test-fixture`, and `waste.commented-out-code` stop flagging escaped sinks such as `escapeshellarg()` and `esc_html()`, literal commands, and explained code, at the measured cost of three true positives. Twenty vendor sample credentials and masked AWS keys stay quiet, and a placeholder such as `test` must start a token, so `latest` no longer hides a secret.
- **Duplicate tests group, and assertion checks see more frameworks** - `test-quality.repeated-structure-missing-data-provider` reports one finding per group of 3+ matching tests (`groupFindings: false` restores the old output), and `test-quality.no-assertions` recognises Prophecy, Symfony, Doctrine, and Laravel expectations.

### Configuration, suppressions, and bounded scans

- **`gruff-php migrate-config` writes a 0.6 version of a 0.5 config** - It moves `minimumSeverity:` maps to `failOn:`, drops `allowlists.secretPreviews`, strips 55 retired rule IDs, and renames `docs.missing-public-phpdoc`, without touching the original.
- **New `sensitiveExclusions:` section** - Accept a reviewed sensitive-data finding by hand with an exact `rule`, a project-relative `path`, and a required `reason`. Wildcards, globs, and text or value matchers exit `2`. Both `analyse` and `summary` report each entry and what it hid under `suppressions`.
- **Security and sensitive-data rules skip test paths** - Every one except `sensitive-data.pii-test-fixture` skips `test`, `tests`, `__tests__`, `spec`, `testdata`, `fixtures`, and `examples` paths and `*Test.php` files, and each skip is listed in `suppressions`. **Deliberate trade-off: a real vulnerability or credential committed under those paths is no longer reported.**
- **Some `phpcs` and `psalm` suppression comments are honoured** - Bare `phpcs:ignore`, `WordPress.PHP.NoSilencedErrors`, `WordPress.DB.PreparedSQL`, and psalm's `ForbiddenCode`, on the reported line or alone above it; `@phpstan-ignore` and `phpcs:disable` are not. An exec call caught by both `security.dangerous-function-call` and `security.process-command-construction` now reports once.
- **Bounded deep scans for oversized PHP files** - Files over `20,000` lines or `2,000,000` bytes get raw-text checks only and a `bounded-deep-scan` diagnostic; tune with `deepScanBudget` or `--deep-scan-budget`.

### CLI

- **New `--min-confidence` exit gate** - On `analyse`, `report`, and `hook`, findings below `low`, `medium`, or `high` stay in the report but can't trip `--fail-on`.
- **`--diff-base` replaces `--diff-vs`** - `--diff-vs` still works on `analyse` and `report` but warns.
- **Display-only selectors** - `--show-rule`, `--hide-rule`, `--show-pillar`, and `--hide-pillar` change what a report shows, never the score or exit code.
- **`--scan-timeout` is accepted for cross-port compatibility** - It enforces no deadline.

### Fixes and security

- **Security: Symfony releases with known advisories can no longer be installed** - `symfony/yaml` requires `6.4.50`, `7.4.23`, or `8.1.11` (YAML parser denial of service: CVE-2026-123792, CVE-2026-109413, CVE-2026-45304, CVE-2026-45305, CVE-2026-45133), and `symfony/process` requires `6.4.33`, `7.4.5`, or `8.0.5` (argument escaping: CVE-2026-24739, CVE-2024-51736). Projects pinned to Symfony 7.0 to 7.3 need 7.4 first.
- **Fixed: installs resolve cleanly on PHP 8.3+.**
- **Fixed: config-less projects no longer pick up gruff-php's own config** when run from a gruff-php source checkout.
- **Fixed: hooks honour changed scopes and exit `2` on any fatal diagnostic**, such as a missing operand or a file that doesn't parse.
- **Fixed: the result cache resets when analyser source changes** - Hashing the analyser's 289 PHP files (~3.1 MB) costs a median 2.1 ms, and cached `analyse` counts no longer drift from `--no-cache` (previously 3,255 vs 3,203 on this repository).
- **Fixed: relative paths resolve from where you run the command** - `analyse`, `summary`, and `report` resolve operands, `--config`, `--baseline`, and `--generate-baseline` from there, not the project root.
- **Fixed: text `summary` exits `2` on fatal scan errors**, matching JSON `summary` and `analyse`.

### Known limitations

- **Closure, arrow-function, and anonymous-class identities still move with lines** - A finding inside an unnamed closure or arrow function, or on an anonymous class itself, carries that declaration's line in its symbol (such as `closure@31`), so adding lines above it reports the finding as new. Methods of an anonymous class are unaffected.
- **No family regression suite yet for procedural SQL and shell sinks** - Handling of `mysqli_query` and `shell_exec` in `security.sql-concatenation` and `security.process-command-construction` ships without one.
- **A clean self-scan isn't zero false positives** - Negative fixtures and corpora measure false-positive rates.

## 0.5.2 - 2026-08-16

0.5.2 counts only substantive lines in `size.file-length` and `size.class-length`, so blank and comment-only lines stop consuming a file's or class's budget, and it teaches the security rules to read named arguments, procedural SQL drivers, and `proc_open()` argument vectors. Prophecy expectations, promoted-property docs, and `summary`'s secret allowlist shed false positives, while public mutable promotions start reporting. Empty scans carry a non-fatal `empty-analysis` diagnostic and no score instead of a full-marks grade. Four rule options ship alongside self-documenting `init` output, and the agent hooks close four parser bypasses and a batch-boundary gap. No rule IDs, severities, thresholds, scoring, `gruff.analysis.v2`, or `--fail-on` behaviour changed; both size rules emit new identities and several rules gain rows, so the baseline impact is noted below.

- **File and class lengths count substantive lines** - Blank and comment-only lines are free; thresholds stay unchanged and messages name the metric.
- **Regenerate size baselines** - Accepted size findings resurface; run `vendor/bin/gruff-php analyse --generate-baseline --fail-on none`.
- **SARIF size identities change** - Both size rules emit new `gruffStableIdentity` values because their messages changed.
- **Refresh class-length hook baselines** - `size.class-length` gets a new hook identity; `size.file-length` stays matched.
- **Named arguments resolve at global sinks** - Rules read `header(header: $x)` like `header($x)`; method and constructor sinks stay positional.
- **Named guards still count as guards** - `simplexml_load_string(data: $xml, options: LIBXML_NONET)` reads as protected rather than unguarded.
- **`sqlsrv_query` accepts both parameter spellings** - Microsoft documents `tsql`, the bundled stub says `sql`; either resolves the query slot.
- **Procedural SQL sinks are covered** - Query text reaches the procedural drivers through one unambiguous same-scope assignment.
- **`proc_open()` argv arrays stay safe** - A direct argument vector is not shell text unless its first item launches a shell with a command flag.
- **Security baselines gain rows, not identities** - Existing messages and identities hold; review or baseline new procedural and named-argument rows.
- **Public-property checks cover promotion** - Readonly classes stay quiet; public mutable promotions now report and may add baseline findings.
- **Prophecy expectations stay configured** - Native promises, predictions, and asserted `reveal()` values no longer look like bare mocks.
- **Prophecy baselines shed false positives** - Obsolete groups disappear; remaining messages and `gruffStableIdentity` values stay stable.
- **Empty scans are unscored** - `analyse` emits `empty-analysis` and omits the score and branch-review delta when no PHP files are discovered.
- **Empty scans preserve exit policy** - The diagnostic is non-fatal, so zero-file runs still exit 0 without changing `--fail-on` behavior.
- **Empty-scan baselines are unchanged** - The diagnostic is not a finding, so it creates no `gruffStableIdentity` or baseline entry.
- **Promoted constructor docs stop duplicating** - Missing tags use `docs.missing-param-tag`, absent docblocks `docs.missing-public-phpdoc`.
- **Four rule options added** - Tune generic names, property line comments, dangerous functions, and intentional public-state classes.
- **Generated config explains its rules** - `init` writes each rule's description as its comment; size rules now name substantive-line counting.
- **Agent-hook parsers close bypasses** - Curl form headers, xargs flags, escaped filenames, and mixed-case env prefixes stop hiding protected paths.
- **Agent-hook batch scanning closes a gap** - Files past the first batch boundary are scanned, so a late protected path is not skipped.
- **`summary` applies the secret allowlist** - Vetted `allowlists.secretPreviews` findings no longer inflate its counts, grade, or rule table.

## 0.5.1 - 2026-07-20

0.5.1 removes the documented false-positive shapes while retaining their counterexamples: multiline regex ownership, exact named callback boundaries, clear Boolean state/proposition names, and short bounded pattern families gain conservative matching, while abbreviation and named-argument advisories gain machine-readable decision context. Rule IDs, severities, thresholds, scoring, `gruff.analysis.v2`, and `--fail-on` behaviour are unchanged. The bounded-group overflow message is deliberately more precise; its baseline impact is noted below.

- **Regex comments follow their statement** - `docs.regex-comment` supports multiline and contiguous calls; review baseline groups after upgrading.
- **Named callbacks stay named** - One-line checks exempt proven same-class callables; allow others with `options.allowedSymbols`.
- **Boolean names use word boundaries** - State suffixes and `requires` propositions pass; tune vocabularies or disable public API checks.
- **Constructor and abbreviation advice is quieter** - Named-argument advice skips constructors; `dto` and `utc` are accepted by default.
- **Findings classify remediation** - JSON, hook, and SARIF label fixes `APPLY` or `CONSIDER`; `CONFIGURE` remains reserved.
- **Pattern-family comments stay bounded** - Pattern or regex comments cover five contiguous constants; message changes may alter baselines.

## 0.5.0 - 2026-07-03

0.5.0 makes gruff's identities line-stable — baselines, branch review, and SARIF all stop churning when unrelated edits shift line numbers — sharpens eight rules against false positives and evasion gaps, brings `report` up to `analyse`'s workflow surface, and makes release version bumps drift-proof.

- **BREAKING: Baselines use `gruff.baseline.v2` groups** - Match file/rule/message counts; regenerate with `analyse --generate-baseline`.
- **BREAKING: Security profiles reject out-of-profile includes** - Remove the profile or include only security and sensitive-data rule IDs.
- **SARIF adds a stable partial fingerprint** - `gruffStableIdentity` keeps alerts open across unrelated line shifts.
- **Branch review tolerates line shifts** - Symbol-less findings use file/rule/message identity; duplicate occurrences still count separately.
- **Machine output survives invalid UTF-8** - JSON-based formats substitute bad bytes; valid finding hashes remain unchanged.
- **Security taint follows `.=` assignment** - Concatenated request data reaches shared security sinks; clean reassignment clears taint.
- **Unsafe XML loading requires an XML receiver** - Proven XML objects report; unrelated `open`, `load`, or `xml` calls stay silent.
- **Unsafe archive extraction tracks uploaded sources** - Request-controlled archives report with fixed destinations; entry names remain unproved.
- **Opaque dotted tokens no longer evade secret checks** - Only JWT-shaped literals are delegated; routes, versions, domains, and paths stay exempt.
- **Cognitive complexity counts `match`** - It scores the construct plus nested arms; affected message-keyed baselines may need regeneration.
- **Unused private methods respect dynamic dispatch** - Computed same-class calls suppress advice; foreign dynamic calls do not.
- **Throws docs stay in their own scope** - Throws in nested functions, closures, and anonymous classes no longer affect the outer method.
- **Negative Boolean names cover snake_case** - Whole-word `no_` and `not_` names report; prefixes inside words remain exempt.
- **Trend deltas compare like scopes** - Full-project and changed-scope histories stay separate; old entries remain readable.
- **`report` supports analyse workflows** - It forwards profile, changed-scope, new-finding, cache, Infection, and runtime options.
- **Version bumps update every stamp** - The bump script and preflight cover README and CLI summaries; golden tests derive the version.

## 0.4.1 - 2026-06-13

0.4.1 focuses on rule-rubric precision: fewer false positives and fewer over-severe findings without disabling the rules that catch real maintainability problems.

- **BREAKING: Removed `modernisation.enum-candidate`** - Constant-only classes no longer receive enum migration advice; findings disappear.
- **Rule rubrics are tighter** - Docs, naming, size, complexity, modernisation, and dead-code checks avoid known false-positive shapes.
- **Constant PHPDoc is configurable** - Meaningful comments pass by default; API constants can require PHPDoc globally or by path.
- **`report` rejects unknown rule IDs** - Invalid include/exclude filters exit 2 before prompting, writing config, or analysing.
- **Internal namespaces are consolidated** - Public CLI, config, schemas, and baselines stay stable; direct internal imports must be updated.

## 0.4.0 - 2026-06-11

0.4.0 retires the project rules whose whole-project analysis made per-edit feedback slow and whose verified false-positive rates made their findings untrustworthy on framework code. With no project rules left, the per-file result cache introduced in 0.3.0 now engages on every default run, and single-file scans no longer pay whole-project cost. Eight per-unit rules also gained precision fixes for mechanical misfires.

- **BEHAVIOUR CHANGE: Rule filters control execution** - Excluded rules do not run or score; unknown IDs are usage errors.
- **BREAKING: Removed `dead-code.unused-internal-{class,constant,function}`** - Delete their config; findings disappear.
- **BREAKING: Removed `design.single-implementor-interface`** - 45-100% false-positive rates: extension-point interfaces read as single-implementor.
- **Removed-rule config remains valid** - Unknown IDs under `rules:` warn and are ignored; `selection:` still rejects them.
- **Per-file cache is on by default** - Warm framework scans fell from 33–82s to 1.8–5.0s; the cap rose to 32,768 entries.
- **Single-file `analyse`/`hook` is no longer O(project)** - One-file scans dropped from 13-31s to under 0.1s on real framework repos.
- **Several rules misfire less** - Test bases, snake_case Boolean names, closure params, and superglobal writes receive intended handling.
- **Security checks exempt proven-safe shapes** - Variable includes accept fixed paths; SQL checks handle prepared queries and safe identifiers.
- **Sensitive-data checks skip safe fixtures** - Identifier literals, reserved-domain emails, and marked synthetic addresses are exempt.
- **Piped config-less runs no longer hang or write config** - The init prompt appears only in human-facing TTY output.

## 0.3.1 - 2026-06-09

0.3.1 adds the `gruff.hook.v1` agent-hook contract (`gruff-php hook --format json`) for editor and coding-agent integrations, plus one conservative test-quality rule, fixes Symfony YAML route and changed-region accounting edges in project-wide dead-code analysis, and moves the headline numbers to the top of text reports. No breaking changes; JSON schemas, config format, and baselines are unchanged.

- **Agent hooks emit `gruff.hook.v1` JSON** - Hooks report normalized, stable findings and support baseline, diff, and since comparisons.
- **Hook symbol scope is fairer** - Changed-range hooks omit file/project findings unless new against the baseline or diff base.
- **Changed symbol scope drops untouched aggregates** - Use `--changed-scope=file` to retain file/class aggregates for changed files.
- **Added `test-quality.static-analysis-redundant-test`** - Advisory findings flag tests that only restate same-file declarations.
- **Symfony YAML controllers count as live** - Internal FQCN controllers in `_controller` or `controller:` routes no longer look unused.
- **Suppression counts use changed files** - `suppressedCount` matches changed-file findings and also appears in `diff` JSON.
- **Text reports lead with score and findings** - `analyse` and `summary` show totals first and name the subcommand.

## 0.3.0 - 2026-05-31

0.3.0 focuses on agent-friendly CI: scan only changed code, respect ignored paths everywhere, and fail on newly introduced debt instead of old baseline debt. It also removes noisy complexity/design checks and tightens the rules that support human review of AI-written code.

- **Changed-code scanning** - `analyse` filters to edited ranges or symbols; JSON reports how many older findings were suppressed.
- **Ignore handling is stricter** - `paths.ignore` covers explicit files and changed scans; `check-ignore` explains matches.
- **Baseline reporting is clearer** - Output separates new, unchanged, and resolved findings to show debt movement.
- **Count-based gates** - `failureConditions:` can gate total or severity counts; `--fail-on` remains supported.
- **New-findings gate** - `--fail-on-new` fails only on findings introduced by the current change. It requires a baseline, `--diff-vs`, or both.
- **Incremental cache** - `.gruff-cache/` reuses unchanged-file findings; project-wide analysis bypasses it.
- **Config presets** - `extends: gruff.recommended`, `gruff.starter`, or `gruff.strict` can replace most local config boilerplate.
- **BREAKING: Removed `complexity.npath`** - Delete its config and regenerate baselines; clearer complexity rules remain.
- **BREAKING: Removed synthetic `design.god-method` findings** - Component findings remain; remove stale baseline entries.
- **Fairer scoring** - Correlated size and complexity findings share one penalty but remain individually visible.
- **Boolean-name allowlist** - `naming.boolean-prefix` can now accept intentional names like `valid()` without forcing a public API rename.
- **Complexity rules recalibrated** - Halstead and maintainability are advisory; cognitive/nesting tighten; cyclomatic stays warning.
- **Fake-test rules are stricter** - Tests with no real assertion, no subject call, or tautological type assertions now fail at error level.
- **Config supports `advisory`** - Rule severity overrides now accept `advisory`.
- **More dead-code checks** - gruff can now flag unused private constants and unused project-owned internal classes, functions, and constants.
- **More secret checks** - Detects GCP service-account keys and HTTP(S) URL credentials while reporters redact raw values.
- **Mission documented** - README, docs, agent instructions, and ADR-017 now state the project goal: help humans verify AI-written code.
- **PHPDoc mixed rule relaxed** - Nullable JSON bags such as `array<string, mixed>|null` no longer trigger `phpdoc-mixed-overuse`.
- **Internal cleanup** - Large command and analysis classes were split up. CLI behaviour and output schemas are unchanged.
- **`docs.return-comment` changed meaning** - `@return` tags need a real description; regenerate affected baselines.
- **`docs.missing-param-tag` covers more methods** - Documented private/protected methods and functions now require tags.

## 0.2.0 - 2026-05-28

0.2.0 makes CI policy more explicit, adds rule triage help, and introduces several breaking config/schema changes.

- **BREAKING: `schemaVersion:` is required** - Add `schemaVersion: gruff-php.config.v0.1` to `.gruff-php.yaml`, or run `gruff-php init --force`.
- **BREAKING: `analyse --fail-on` defaults to advisory** - Use `--fail-on error` or set `minimumSeverity.analyse: error` to restore it.
- **BREAKING: JSON schemas moved to v2** - `summary` and `analyse` now emit v2 schemas and singular severity count keys. Update JSON consumers.
- **BREAKING: Removed `naming.parameter-type-name`** - Delete any config for this rule. Findings disappear automatically.
- **BREAKING: `waste.one-line-method` defaults tightened** - Most projects see fewer findings. Pin the old options only if you need the old behaviour.
- **Per-command severity config** - `minimumSeverity:` lets config set fail thresholds for `analyse`, `report`, and `dashboard`.
- **Visibility-only rules** - `excludeFromScore: true` keeps a rule visible in reports without affecting scores.
- **Rule triage help** - `list-rules <id>` shows options, escapes, and false-positive notes; text reports point to `summary`.
- **Stable finding identity** - JSON adds a line-shift-resistant `stableIdentity` field for external diff tooling.
- **Fewer mixed-type false positives** - Precise `array{...}` PHPDoc shapes with useful sibling fields no longer trip `phpdoc-mixed-overuse`.
- **Cleaner first run** - `init` now seeds common abbreviations, reports are easier to scan, and rule messages point at config escape hatches.
- **Bug fixes** - Fixed report/dashboard fail-threshold loading, abbreviation defaults, and `@param-out` / `@param-immutable` handling.
- **Regression tests** - Added coverage for fail-threshold parsing, precedence, report hints, and new accessors.

## 0.1.3 - 2026-05-24

Patch release for Composer installs.

- **Installed binary fixed** - `vendor/bin/gruff-php` now finds Composer's generated autoload path in consuming projects.
- **Packaging regression test** - Tests now cover installing and running `vendor/bin/gruff-php init` from a throwaway project.

## 0.1.2 - 2026-05-24

Harness and documentation maintenance for goat-flow 1.7.0.

- **Agent instructions updated** - Codex and Claude docs now use the packaged goat-flow audit CLI and list the real project quality surface.
- **Security references cleaned up** - Old goat-security stubs now redirect to the current identity/data and supply-chain/CICD references.
- **Architecture docs refreshed** - Code map and architecture docs now cover the current CLI and local workflow.
- **Hook fixtures fixed** - Dangerous-command hook tests now use the real fixture repository name.
- **Symfony YAML range widened** - Runtime support now matches the other Symfony components: `^6.4 || ^7.0 || ^8.0`.

## 0.1.1 - 2026-05-24

Onboarding-focused follow-up to 0.1.0.

- **`init` command added** - `gruff-php init` creates `.gruff-php.yaml`, preserves ignore patterns with `--force`, and supports `--project-root`.
- **Missing-config prompt** - TTY runs can offer to create config before scanning.
- **More test-quality rules enabled** - New default advisory rules catch common weak-test patterns.
- **Baseline guidance added** - `summary` now points users to baseline generation and no-baseline audit modes.
- **Dependency audit added** - Composer audit now runs in `composer check` and CI.
- **Docs expanded** - README and docs now cover rules, CI, config, output formats, dashboard, naming, and release process.

## 0.1.0 - 2026-05-23

First public release.

- **120 rules** - Covers size, complexity, maintainability, dead code, naming, docs, modernisation, security, sensitive data, tests, and design.
- **Five commands** - `analyse`, `summary`, `report`, `dashboard`, and `list-rules`.
- **Seven output formats** - `text`, `json`, `html`, `markdown`, `github`, `hotspot`, and `sarif`.
- **Strict YAML config** - `.gruff-php.yaml` supports baselines, branch review, mutation analysis, and dashboard settings.
- **PHP 8.3 and MIT** - Minimum runtime is PHP 8.3.0; license is MIT.
