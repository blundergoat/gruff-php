<?php

declare(strict_types=1);

namespace GruffPhp\Results\Diff;

/**
 * Parses unified diff text into changed paths and new-side line ranges for diff-scoped analysis.
 *
 * Text headers, renames, copies, empty additions and permission-only changes register paths. Added lines and deletion anchors supply ranges.
 * Whole-file deletions keep the old path with an empty range list.
 *
 * With `--diff=-`, incomplete hunks and unfinished file sections are refused before they can select the wrong lines.
 *
 * The resulting scope describes patch locations rather than when findings were introduced.
 */
final readonly class UnifiedDiffParser
{
    /**
     * Collects changed paths and new-side ranges from unified diff text.
     * Additions and delete-only hunk anchors contribute ranges; whole-file deletions keep an empty range list.
     *
     * @param string $diff - Unified diff text; file and rename headers can register paths without hunks.
     * @param bool $destinationsOnly - Omit removed paths when matching the patch to files still on disk.
     *
     * @return array{files: list<string>, lines: array<string, list<ChangedLineRange>>} - Sorted changed paths and their new-side ranges.
     */
    public function parse(string $diff, bool $destinationsOnly = false): array
    {
        $changedFiles = [];
        $changedLines = [];
        $currentFile  = null;
        $oldFile      = null;
        $gitHeader    = '';
        $currentNewLine = null;
        $isCurrentFileDeleted = false;

        // Read file headers and source lines separately so a change such as an added line starting with +++ keeps its actual line number.
        foreach ($this->patchLines($diff, false) as [$line, $inHunk]) {
            // Within a hunk, even a header-shaped line is source content.
            if ($inHunk) {
                $this->consumeHunkBodyLine($line, $currentFile, $currentNewLine, $changedLines);
                continue;
            }
            // A permission-only change or empty new file has no +++ header. Git's file header identifies the destination.
            if (str_starts_with($line, 'diff --git ')) {
                $gitHeader = $line;
                continue;
            }
            // Both names match for a chmod or addition. Matching them together preserves spaces and directory names containing " b/".
            if ((str_starts_with($line, 'new mode ') || str_starts_with($line, 'new file mode '))
                && preg_match('~^diff --git ("?)a/(.+)\1 \1b/\2\1$~D', $gitHeader, $path) === 1) {
                $this->appendChangedFile($this->normaliseHeaderPath($path[1] . $path[2] . $path[1]), $changedFiles, $changedLines);
                continue;
            }
            // A `--- ` line opens a file's diff; note its old path in case the new side turns out to be a deletion.
            if ($this->hasConsumedOldFileHeader($line, $oldFile, $currentNewLine, $isCurrentFileDeleted)) {
                $gitHeader = '';
                // A deletion has no destination, so suppress the fallback to the old path.
                if ($destinationsOnly) {
                    $oldFile = null;
                }
                continue;
            }

            // A `+++ ` line names the file this hunk writes to - the path findings will later hang off.
            if ($this->hasConsumedNewFileHeader(
                line:                 $line,
                oldFile:              $oldFile,
                currentFile:          $currentFile,
                currentNewLine:       $currentNewLine,
                isCurrentFileDeleted: $isCurrentFileDeleted,
                changedFiles:         $changedFiles,
                changedLines:         $changedLines,
            )) {
                continue;
            }

            // A move's source cannot identify the directory containing its destination.
            if ($destinationsOnly && str_starts_with($line, 'rename from ')) {
                continue;
            }
            // An unchanged file can enter the project through a move or copy without a text hunk.
            if ($this->hasConsumedRenameOrCopyHeader($line, $changedFiles, $changedLines)) {
                continue;
            }

            // An `@@` line opens a hunk and tells us which new-file line the additions below begin at.
            if ($this->hasConsumedHunkHeader(
                line:                 $line,
                currentFile:          $currentFile,
                isCurrentFileDeleted: $isCurrentFileDeleted,
                currentNewLine:       $currentNewLine,
                changedLines:         $changedLines,
            )) {
                continue;
            }


        }

        // Sort the files and their range buckets so the changed set is stable run to run and diff-friendly in reports.
        sort($changedFiles, SORT_STRING);
        ksort($changedLines, SORT_STRING);

        return [
            'files' => $changedFiles,
            'lines' => $changedLines,
        ];
    }

    /**
     * Refuses non-empty stdin text that records no change, so an upstream error message piped into `--diff=-` cannot pass as a clean patch.
     *
     * A hunk header after a `---`/`+++` file pair counts as a change.
     * So does a Git metadata line such as `rename to` after a `diff --git` header, which keeps a rename-only patch valid.
     *
     * @param string $diff - Patch text read from stdin.
     *
     * @return void - An empty pipe is a clean diff. Non-empty input must describe a complete change in every file section.
     *
     * @throws DiffException - When the pipe contains an incomplete file section, inconsistent hunk lines, or non-empty text with no change.
     */
    public function assertStdinPatch(string $diff): void
    {
        // A clean `git diff` prints nothing, so an empty pipe means there is no change to check.
        // The character list leaves NUL out, so NUL bytes alone are refused rather than read as an empty patch.
        if (trim($diff, " \t\n\r\v\f") === '') {
            return;
        }

        $hasGitHeader = $hasFilePair = $hasChange = $needsChange = false;
        $awaitingNewPath = false;
        // Verify each file section before a hook or analysis command accepts the piped patch.
        foreach ($this->patchLines($diff, true) as [$line, $inHunk]) {
            // Body line counts have already been checked. Only headers can start the next file.
            if ($inHunk) {
                continue;
            }
            // The old path alone cannot identify which file a changed line belongs to.
            if ($awaitingNewPath) {
                // A missing or blank new path makes this section unusable. Git names deletions with /dev/null.
                if (!str_starts_with($line, '+++ ') || trim(substr($line, 4)) === '') {
                    throw $this->invalidPatch();
                }
                $hasFilePair = true;
                $awaitingNewPath = false;
            } elseif (str_starts_with($line, '+++ ')) {
                // An unpaired new path cannot reuse a previous file's header to select different source.
                throw $this->invalidPatch();
            } elseif (str_starts_with($line, 'diff --git ')) {
                // A later file cannot complete the unfinished change in the previous section.
                if ($needsChange) {
                    throw $this->invalidPatch();
                }
                $hasGitHeader = $needsChange = true;
                $hasFilePair = false;
            } elseif (str_starts_with($line, '--- ')) {
                // Reject a blank old path or an earlier header pair with no change.
                if (($needsChange && $hasFilePair) || trim(substr($line, 4)) === '') {
                    throw $this->invalidPatch();
                }
                $awaitingNewPath = $needsChange = true;
                // Text headers end the metadata section. Only a complete pair and hunk can finish this file.
                $hasGitHeader = false;
                $hasFilePair = false;
            } elseif (str_starts_with($line, '@@')) {
                // A line range without a pair of file headers has no target.
                if (!$hasFilePair) {
                    throw $this->invalidPatch();
                }
                $hasChange = true;
                $needsChange = false;
            } elseif ($hasGitHeader && $this->isGitMetadataChange($line)) {
                $hasChange = true;
                $needsChange = false;
            }
        }
        // A valid first change cannot make a truncated final section usable.
        if (!$hasChange || $needsChange) {
            throw $this->invalidPatch();
        }
    }

    /**
     * Distinguish header lines from hunk content, including added or deleted text that looks like a file header.
     *
     * @param string $diff   - Unified patch supplied by Git or stdin. An empty string selects no changes.
     * @param bool   $strict - Refuse truncated or inconsistent hunks supplied through stdin.
     * @return \Generator<int, array{string, bool}> - Each line and whether it belongs to a hunk. An empty patch yields no lines.
     */
    private function patchLines(string $diff, bool $strict): \Generator
    {
        $oldLinesRemaining = $newLinesRemaining = 0;
        $afterHunk         = false;
        $lines             = preg_split('/\r?\n/', $diff) ?: [];
        // A final line terminator ends the preceding record. An actual blank context line occupies a separate record.
        if (end($lines) === '') {
            array_pop($lines);
        }
        // The advertised line counts distinguish changed source from the next file header.
        foreach ($lines as $line) {
            // Git’s end-of-file marker describes the preceding line and consumes no source line.
            if ($line === '\\ No newline at end of file') {
                continue;
            }
            $prefix = $line[0] ?? '';
            // Until both sides are complete, the next record belongs to this hunk.
            if (max($oldLinesRemaining, $newLinesRemaining) > 0) {
                // A valid body line keeps its source position even when it resembles a patch header.
                if ($this->consumeHunkCounts($line, $oldLinesRemaining, $newLinesRemaining)) {
                    yield [$line, true];
                    continue;
                }
                // Stop a stdin scan if the supplied lines disagree with the advertised counts.
                if ($strict) {
                    throw $this->invalidPatch();
                }
                $oldLinesRemaining = $newLinesRemaining = 0;
            }
            // The optional counts default to one on either side of an @@ header.
            if (preg_match('/^@@ -\d+(?:,(\d+))? \+\d+(?:,(\d+))? @@/', $line, $counts, PREG_UNMATCHED_AS_NULL) === 1) {
                $oldLinesRemaining = (int) ($counts[1] ?? 1);
                $newLinesRemaining = (int) ($counts[2] ?? 1);
                $afterHunk         = true;
            } else {
                $extraBody = $afterHunk && in_array($prefix, [' ', '+', '-'], true) && !str_starts_with($line, '--- ') && $line !== '-- ';
                // A stray body line or malformed hunk header would shift the locations reported for this patch.
                if ($strict && ($extraBody || str_starts_with($line, '@@'))) {
                    throw $this->invalidPatch();
                }
                $afterHunk = false;
            }
            yield [$line, false];
        }
        // A pipe that ends mid-hunk may have omitted changes the user expected the scan to check.
        if ($strict && max($oldLinesRemaining, $newLinesRemaining) > 0) {
            throw $this->invalidPatch();
        }
    }

    /**
     * Consume a record from a hunk and reject an overrun on either side.
     *
     * @param string $line              - Patch record. An empty line in a hunk counts as unchanged context on both sides.
     * @param int    $oldLinesRemaining - Remaining lines from the old file.
     * @param int    $newLinesRemaining - Remaining lines from the new file.
     * @return bool - True when the record fits both declared counts.
     */
    private function consumeHunkCounts(string $line, int &$oldLinesRemaining, int &$newLinesRemaining): bool
    {
        // Git's diff.suppressBlankEmpty omits the space marker on an empty context line.
        $prefix = $line[0] ?? ' ';
        $oldLinesRemaining -= (int) in_array($prefix, ['-', ' '], true);
        $newLinesRemaining -= (int) in_array($prefix, ['+', ' '], true);
        return in_array($prefix, [' ', '+', '-'], true) && min($oldLinesRemaining, $newLinesRemaining) >= 0;
    }

    /**
     * Describe a malformed stdin patch using the diagnostic shared by both CLI commands.
     * @return DiffException - Error reported for unusable stdin input.
     */
    private function invalidPatch(): DiffException
    {
        return new DiffException('Stdin did not contain a unified diff. Pipe the output of git diff, or nothing when there is no change.');
    }

    /**
     * Reports whether one line after a `diff --git` header records a change that can appear without a text hunk.
     *
     * @param string $line - One patch line.
     *
     * @return bool - True for a new, deleted, renamed, copied or mode-changed file, or a binary file.
     */
    private function isGitMetadataChange(string $line): bool
    {
        // Each prefix names a line Git writes for a change that can appear without text hunks.
        foreach (['new file mode ', 'deleted file mode ', 'new mode ', 'rename to ', 'copy to ', 'Binary files '] as $prefix) {
            // One matching prefix is enough to mark the file changed.
            if (str_starts_with($line, $prefix)) {
                return true;
            }
        }

        return $line === 'GIT binary patch';
    }

    /**
     * Handles the `--- ` line that opens a file's diff, stashing the old path so a following
     * `+++ /dev/null` deletion still knows which file the user removed.
     *
     * @param string      $line - Diff line under inspection this iteration.
     * @param string|null $oldFile - Set to the parsed source path, or null when the old side is `/dev/null` (the user is adding a new file).
     * @param int|null    $currentNewLine - Reset to null; null means no hunk is currently being counted.
     * @param bool        $isCurrentFileDeleted - Reset to false; a fresh file is assumed present until its `+++` header proves otherwise.
     *
     * @return bool - true when the line was a `--- ` header and the caller should skip to the next line; false hands it to the next matcher.
     */
    private function hasConsumedOldFileHeader(string $line, ?string &$oldFile, ?int &$currentNewLine, bool &$isCurrentFileDeleted): bool
    {
        // Only `--- ` lines are old-file headers; anything else belongs to a later matcher, so bail out.
        if (!str_starts_with($line, '--- ')) {
            return false;
        }

        $oldFile              = $this->parseOldFilePath($line);
        $currentNewLine       = null;
        $isCurrentFileDeleted = false;

        return true;
    }

    /**
     * Handles the `+++ ` line that names the file a hunk writes to, then registers that file in the
     * changed set so later findings know which path to attach to - even for a pure deletion.
     *
     * @param string                                  $line - Diff line under inspection this iteration.
     * @param string|null                             $oldFile - Old path from the `--- ` header, null for `/dev/null`; cleared here once used.
     * @param string|null                             $currentFile - Set to the file this hunk targets; null only if neither side named a real path.
     * @param int|null                                $currentNewLine - Reset to null until a hunk header starts counting new-file lines.
     * @param bool                                    $isCurrentFileDeleted - Set true for a `/dev/null` destination, a file the user deleted.
     * @param list<string>                            $changedFiles - Changed files collected so far.
     * @param array<string, list<ChangedLineRange>>   $changedLines - Changed ranges keyed by file.
     *
     * @return bool - true when the line was a `+++ ` header and the caller should skip to the next line; false hands it to the next matcher.
     */
    private function hasConsumedNewFileHeader(
        string $line,
        ?string &$oldFile,
        ?string &$currentFile,
        ?int &$currentNewLine,
        bool &$isCurrentFileDeleted,
        array &$changedFiles,
        array &$changedLines,
    ): bool {
        // Only `+++ ` lines are new-file headers; skip out fast so the other matchers get their turn.
        if (!str_starts_with($line, '+++ ')) {
            return false;
        }

        // Prefer the new path, but fall back to the old one when the destination is `/dev/null` - git's
        // way of spelling "the user deleted this file", which we still track, just with no added lines.
        $newFile              = $this->parseNewFilePath($line);
        $currentFile          = $newFile ?? $oldFile;
        $isCurrentFileDeleted = $newFile === null && $oldFile !== null;
        $oldFile              = null;
        $currentNewLine       = null;

        $this->appendChangedFile($currentFile, $changedFiles, $changedLines);

        return true;
    }

    /**
     * Record both paths of a move or the destination of a copy when Git emits metadata without a hunk.
     *
     * @param string                                $line - Diff line under inspection this iteration.
     * @param list<string>                          $changedFiles - Changed files collected so far.
     * @param array<string, list<ChangedLineRange>> $changedLines - Changed ranges keyed by file.
     *
     * @return bool - True when the line supplied a changed path. False leaves it for the next handler.
     */
    private function hasConsumedRenameOrCopyHeader(string $line, array &$changedFiles, array &$changedLines): bool
    {
        // A move touches both names. The original file stays unchanged when the user copies it.
        foreach (['rename from ', 'rename to ', 'copy to '] as $prefix) {
            // Git quotes paths with special characters in the same way for copies and moves.
            if (str_starts_with($line, $prefix)) {
                $this->appendChangedFile($this->normaliseHeaderPath(substr($line, strlen($prefix))), $changedFiles, $changedLines);
                return true;
            }
        }

        return false;
    }

    /**
     * Starts new-side line tracking for a hunk or records its delete-only anchor.
     * Whole-file deletions leave line tracking disabled because they have no new-side lines.
     *
     * @param string $line - Candidate hunk header.
     * @param string|null $currentFile - Active changed-file path; null prevents the header from being consumed.
     * @param bool $isCurrentFileDeleted - Whether the active file was deleted, disabling new-side line tracking.
     * @param int|null $currentNewLine - Receives the new-side start, or null for a deleted file or zero-length new side.
     * @param array<string, list<ChangedLineRange>> $changedLines - Receives an anchor for a non-deleted file's zero-length new side.
     *
     * @return bool - True for a recognized hunk header with a current path; false otherwise.
     */
    private function hasConsumedHunkHeader(
        string $line,
        ?string $currentFile,
        bool $isCurrentFileDeleted,
        ?int &$currentNewLine,
        array &$changedLines,
    ): bool {
        // A hunk with no file header before it is malformed; ignore it rather than attach lines to a null path.
        if ($currentFile === null) {
            return false;
        }

        // The `@@ -a,b +c,d @@` header carries the new-file start line (group 1) and optional length
        // (group 2); a line that doesn't match this shape isn't a hunk header, so leave it for the body consumer.
        if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@/', $line, $matches) !== 1) {
            return false;
        }

        // Start counting new-file lines at the hunk's `+` offset; a deleted file has no new side, so
        // there is nothing to count and line tracking stays null.
        $currentNewLine = $isCurrentFileDeleted ? null : (int)$matches[1];
        $length         = isset($matches[2]) ? (int)$matches[2] : 1;

        // A zero-length new side has no added lines; use its reported offset, clamped to line 1, as the change anchor.

        if (!$isCurrentFileDeleted && $length === 0) {
            $changedLines[$currentFile] = $this->appendChangedLine($changedLines[$currentFile], max(1, (int)$matches[1]));
            $currentNewLine = null;
        }

        return true;
    }

    /**
     * Handles the context, `+`, and `-` lines inside a hunk, advancing the new-file line counter and
     * recording every added line as part of the user's changed region.
     *
     * @param string $line - Diff hunk body line.
     * @param string|null $currentFile - Active destination path; null leaves the line unprocessed.
     * @param int|null $currentNewLine - Current new-side line; null disables body-line processing.
     * @param array<string, list<ChangedLineRange>> $changedLines - Changed ranges keyed by file.
     *
     * @return void - Updates the caller's range map and new-side line counter in place.
     */
    private function consumeHunkBodyLine(string $line, ?string $currentFile, ?int &$currentNewLine, array &$changedLines): void
    {
        // Skip any line we can't place: no active file or hunk, or git's `\ No newline at end of file`
        // marker, which describes the patch itself rather than being a line the user changed.
        if ($currentFile === null || $currentNewLine === null || str_starts_with($line, '\\ No newline')) {
            return;
        }


        if (str_starts_with($line, '+')) {
            $changedLines[$currentFile] = $this->appendChangedLine($changedLines[$currentFile], $currentNewLine);
            $currentNewLine++;

            return;
        }

        // A context line (leading space) also exists on the new side, so advance past it; a `-` deletion
        // has no new-side line, so it alone leaves the counter untouched.
        if (!str_starts_with($line, '-')) {
            $currentNewLine++;
        }
    }

    /**
     * Registers a changed path exactly once and opens an empty range bucket for it, so every file the
     * user touched appears a single time in the changed set no matter how many headers mention it.
     *
     * @param string|null $filePath - Parsed changed path; null leaves both collections unchanged.
     * @param list<string> $changedFiles - Changed files collected so far.
     * @param array<string, list<ChangedLineRange>> $changedLines - Changed ranges keyed by file.
     *
     * @return void - Adds a new path and empty range bucket in place; existing paths retain their ranges.
     */
    private function appendChangedFile(?string $filePath, array &$changedFiles, array &$changedLines): void
    {
        // Ignore `/dev/null` (null) paths and any file already recorded, so a rename or a repeated header
        // can't list the same file twice or wipe the line ranges already collected for it.
        if ($filePath === null || in_array($filePath, $changedFiles, true)) {
            return;
        }

        $changedFiles[]          = $filePath;
        $changedLines[$filePath] = [];
    }

    /**
     * Folds a newly added line into the file's range list, extending or merging with the previous range
     * when they touch, so the user sees tidy spans like 10-14 instead of five separate one-line rows.
     *
     * @param list<ChangedLineRange> $ranges - Ranges accumulated for one changed file; empty when this is the file's first added line.
     * @param int                    $line - New-file line number that changed.
     *
     * @return list<ChangedLineRange> - Ranges with the changed line appended or merged into the last span.
     */
    private function appendChangedLine(array $ranges, int $line): array
    {
        $lastIndex = count($ranges) - 1;
        // Additions arrive in ascending order, so only the most recent range can absorb this line; an
        // empty list (lastIndex below zero) has no range to merge with and falls through to open a new one.
        if ($lastIndex >= 0) {
            $lastRange = $ranges[$lastIndex];

            if ($line >= $lastRange->startLine && $line <= $lastRange->endLine) {
                return $ranges;
            }


            if ($line === $lastRange->endLine + 1) {
                $ranges[$lastIndex] = new ChangedLineRange($lastRange->startLine, $line);
                return array_values($ranges);
            }
        }


        $ranges[] = new ChangedLineRange($line, $line);

        return $ranges;
    }

    /**
     * Extracts the destination path from a `+++ ` header, removing a leading `b/`.
     * `/dev/null` denotes a deleted file and yields null.
     *
     * @param string $line - A `+++ ` header line to decode.
     *
     * @return string|null - Decoded destination path without a leading `b/`, or null for `/dev/null`.
     */
    private function parseNewFilePath(string $line): ?string
    {
        $rawPath = $this->normaliseHeaderPath(substr($line, 4));

        // A `/dev/null` destination means the file was deleted, so there is no current path to attach lines to.
        if ($rawPath === '/dev/null') {
            return null;
        }


        if (str_starts_with($rawPath, 'b/')) {
            return substr($rawPath, 2);
        }

        return $rawPath;
    }

    /**
     * Extracts the source path from a `--- ` header, removing a leading `a/`.
     * `/dev/null` denotes a newly added file and yields null.
     *
     * @param string $line - A `--- ` header line to decode.
     *
     * @return string|null - Decoded source path without a leading `a/`, or null for `/dev/null`.
     */
    private function parseOldFilePath(string $line): ?string
    {
        $rawPath = $this->normaliseHeaderPath(substr($line, 4));

        // A `/dev/null` source means the file is brand new, so there is no previous path to remember.
        if ($rawPath === '/dev/null') {
            return null;
        }


        if (str_starts_with($rawPath, 'a/')) {
            return substr($rawPath, 2);
        }

        return $rawPath;
    }

    /**
     * Cleans up the raw path slice from a diff header so the rest of the parser gets a plain path: it
     * decodes git's C-quoted form (used for non-ASCII names under `core.quotePath`) and strips any
     * trailing tab-separated metadata some patch tools append. Each file-path header parser here uses it.
     *
     * @param string $rawPath - Path slice from a diff header, still possibly C-quoted or tab-suffixed.
     *
     * @return string - Header path with tab metadata removed and surrounding C-quotes decoded; prefixes and absolute paths remain.
     */
    private function normaliseHeaderPath(string $rawPath): string
    {
        $tabIndex = strpos($rawPath, "\t");

        // Some patch formats append `\t<metadata>` after the path; cut at the tab so it never leaks into the filename.
        if ($tabIndex !== false) {
            $rawPath = substr($rawPath, 0, $tabIndex);
        }

        // A double-quoted path is git's escaped form for awkward characters; unwrap it and decode the `\`
        // escapes so the user sees the real filename rather than `\303\251`-style byte sequences.
        if (strlen($rawPath) >= 2 && $rawPath[0] === '"' && $rawPath[strlen($rawPath) - 1] === '"') {
            return stripcslashes(substr($rawPath, 1, -1));
        }

        return $rawPath;
    }
}
