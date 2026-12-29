<?php

declare(strict_types=1);

namespace GruffPhp\Results\Diff;

/**
 * Parses unified diff text into changed paths and new-side line ranges for diff-scoped analysis.
 *
 * Text headers, binary edits, renames, copies, empty additions and permission changes register paths.
 * Added lines and deletion anchors supply ranges.
 * Whole-file deletions keep the old path with no ranges unless the caller requests destinations only.
 *
 * With `--diff=-`, incomplete hunks and unfinished file sections are refused before they can select the wrong lines.
 *
 * A finding inside the selected lines may predate the change.
 */
final readonly class UnifiedDiffParser
{
    // With --no-prefix Git repeats the literal path, including unquoted spaces and any leading a/ or b/ directory.
    private const PREFIXLESS_SAME_PATH = '~^diff --git (.+) \1$~D';
    // `git diff -R` swaps `a/` and `b/`, or the letters that diff.mnemonicPrefix writes.
    private const REVERSED_PREFIXES = '~^diff --git "?(?:b/.* "?a|w/.* "?[ico]|i/.* "?c|2/.* "?1)/~';

    /**
     * Collects changed paths and new-side ranges from unified diff text.
     * A hunk that only removes lines still has an anchor in the surviving file. A deleted file has no new lines to anchor.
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
            // Git can omit the +++ header. Keep the section header until we know whether a destination survives.
            if (str_starts_with($line, 'diff --git ')) {
                $gitHeader = $line;
                continue;
            }
            if (str_starts_with($line, 'deleted file mode ')) {
                $gitHeader = '';
                continue;
            }
            $destination = $this->metadataDestination($gitHeader, $line);
            if ($destination !== null) {
                $this->appendChangedFile($destination, $changedFiles, $changedLines);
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
            // An unchanged file can enter the project through a move or copy without a text hunk. Outside a Git section these words are prose.
            if ($gitHeader !== '' && $this->hasConsumedRenameOrCopyHeader($line, $changedFiles, $changedLines)) {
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
     * Lists the paths where a patch adds a file, or renames or copies one to, even when it also edits that file.
     * These paths had no whole-file finding before the patch, so the hook can report one as new.
     *
     * @param string $patch - Unified diff text that `assertStdinPatch()` has accepted.
     *
     * @return list<string> - Destination paths in patch order, empty when the patch only edits or deletes files.
     */
    public function introducedFiles(string $patch): array
    {
        $introduced  = [];
        $gitHeader   = '';
        $isAddedFile = false;
        // Only the headers describe where a file came from. A line inside a hunk is source text, whatever it looks like.
        foreach ($this->patchLines($patch, false) as [$line, $inHunk]) {
            if ($inHunk) {
                continue;
            }
            if (str_starts_with($line, 'diff --git ')) {
                $gitHeader = $line;
            } elseif (str_starts_with($line, 'new file mode ')) {
                $introduced[] = $this->metadataDestination($gitHeader, $line);
            } elseif ($gitHeader !== '' && (str_starts_with($line, 'rename to ') || str_starts_with($line, 'copy to '))) {
                $introduced[] = $this->normaliseHeaderPath(substr($line, strpos($line, ' to ') + 4));
            } elseif (str_starts_with($line, '--- ')) {
                $gitHeader   = '';
                $isAddedFile = $this->parseOldFilePath($line) === null;
            } elseif ($isAddedFile && str_starts_with($line, '+++ ')) {
                $introduced[] = $this->parseNewFilePath($line);
            }
        }

        return array_values(array_unique(array_filter($introduced, static fn(?string $path): bool => $path !== null)));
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
     * @throws DiffException - When the patch contains unsafe paths, incomplete sections, inconsistent hunks or non-blank text with no change.
     */
    public function assertStdinPatch(string $diff): void
    {
        // A clean `git diff` prints nothing, so an empty pipe means there is no change to check.
        // The character list leaves NUL out, so NUL bytes alone are refused rather than read as an empty patch.
        if (trim($diff, " \t\n\r\v\f") === '') {
            return;
        }

        $state = [
            'hasGitHeader'     => false,
            'hasFilePair'      => false,
            'hasChange'        => false,
            'needsChange'      => false,
            'awaitingNewPath'  => false,
            'pendingContent'   => null,
        ];
        $expected = $reversedHeader = null;
        // Verify each file section before a hook or analysis command accepts the piped patch.
        foreach ($this->patchLines($diff, true) as [$line, $inHunk]) {
            // Body line counts have already been checked. Only headers can start the next file.
            if ($inHunk) {
                continue;
            }
            if ($state['hasGitHeader']) {
                $expected = $this->nextMetadataHeader($line, $expected);
            }
            $this->validateStdinHeaderLine($line, $state);
            $reversedHeader = $this->pendingReversedHeader($line, $reversedHeader);
        }
        if ($reversedHeader !== null) {
            throw $this->reversedPatch();
        }
        // A valid first change cannot make a truncated final section usable.
        if ($expected !== null || !$state['hasChange'] || $state['needsChange'] || $state['awaitingNewPath']) {
            throw $this->invalidPatch();
        }
    }

    /**
     * Holds a header with reversed prefixes until its section proves a real move, such as one from `b/` to `a/`.
     * Only a real move repeats the full destination in `rename to` or `copy to`. Git never writes its own prefixes there.
     *
     * @param string $line - Current header or metadata line.
     * @param string|null $pending - Header still waiting for that proof, or null.
     * @return string|null - Header still waiting after this line, or null.
     * @throws DiffException - When a text diff or the next file starts before the proof.
     */
    private function pendingReversedHeader(string $line, ?string $pending): ?string
    {
        $startsFile = str_starts_with($line, 'diff --git ');
        if ($pending !== null && ($startsFile || str_starts_with($line, '--- '))) {
            throw $this->reversedPatch();
        }
        if ($startsFile) {
            // With --no-prefix an edit repeats one path, and a folder such as `b/my a/` can look like two prefixes.
            $isReversed = preg_match(self::REVERSED_PREFIXES, $line) === 1 && preg_match(self::PREFIXLESS_SAME_PATH, $line) !== 1;

            return $isReversed ? $line : null;
        }
        // Captures the destination of a rename or copy, exactly as Git wrote it.
        $isMove = preg_match('/^(?:rename|copy) to (.+)$/D', $line, $move) === 1 && str_ends_with((string) $pending, ' ' . $move[1]);

        return $isMove ? null : $pending;
    }

    /**
     * Explains why a reversed patch cannot be checked and how to pipe a usable one.
     *
     * @return DiffException - Error for a patch that `git diff -R` wrote.
     */
    private function reversedPatch(): DiffException
    {
        return new DiffException('Stdin patch is reversed; pipe git diff --src-prefix=a/ --dst-prefix=b/ without -R, or swap the two revisions.');
    }

    /**
     * Git writes mode changes, renames and copies in adjacent pairs before any text hunks.
     *
     * @param string $line - Current Git header.
     * @param string|null $expected - Required second prefix, or null outside a pair.
     * @return string|null - Required prefix on the next line, or null when the pair is complete.
     * @throws DiffException - If a pair is incomplete or mismatched.
     */
    private function nextMetadataHeader(string $line, ?string $expected): ?string
    {
        if ($expected !== null) {
            if (!str_starts_with($line, $expected) || $line === $expected) {
                throw $this->invalidPatch();
            }
            if ($expected === 'new mode ' && !$this->isValidGitMode(substr($line, strlen($expected)))) {
                throw $this->invalidPatch();
            }

            return null;
        }
        foreach (['old mode ' => 'new mode ', 'rename from ' => 'rename to ', 'copy from ' => 'copy to '] as $first => $second) {
            if (str_starts_with($line, $second) || $line === $first) {
                throw $this->invalidPatch();
            }
            if (str_starts_with($line, $first)) {
                if ($first === 'old mode ' && !$this->isValidGitMode(substr($line, strlen($first)))) {
                    throw $this->invalidPatch();
                }

                return $second;
            }
        }

        return null;
    }

    /**
     * Reports whether a Git mode metadata value is a six-digit octal file mode.
     *
     * @param string $modeValue - Substring after `old mode `, `new mode `, `new file mode `, or `deleted file mode `.
     *
     * @return bool - True only for valid six-digit octal modes such as `100644` or `100755`.
     */
    private function isValidGitMode(string $modeValue): bool
    {
        // Git writes file permissions as exactly six octal digits (e.g. 100644, 100755, 120000).
        return preg_match('/^[0-7]{6}$/D', $modeValue) === 1;
    }

    /**
     * Validates one non-hunk header or metadata line inside `assertStdinPatch`, enforcing section completeness, path safety, and prefix rules.
     *
     * @param string $line - Header or metadata line outside hunk bodies.
     * @param array{
     *     hasGitHeader: bool,
     *     hasFilePair: bool,
     *     hasChange: bool,
     *     needsChange: bool,
     *     awaitingNewPath: bool,
     *     pendingContent: 'addition'|'deletion'|'edit'|null
     * } $state - Mutable validation flags tracked across header lines.
     *
     * @return void - Mutates `$state` flags in place.
     * @throws DiffException - When a section is incomplete, uses unmapped mnemonic prefixes, or names an outside path.
     */
    private function validateStdinHeaderLine(string $line, array &$state): void
    {
        // An old-path header must be followed immediately by a non-blank new path so hunks attach to a real destination.
        if ($state['awaitingNewPath']) {
            if (!str_starts_with($line, '+++ ') || trim(substr($line, 4)) === '') {
                throw $this->invalidPatch();
            }
            $this->assertSafeStdinHeaderPath(substr($line, 4), 'b/');
            $state['hasFilePair'] = true;
            $state['awaitingNewPath'] = false;
            return;
        }
        // An unpaired `+++ ` cannot borrow an earlier file's header to redirect findings to another path.
        if (str_starts_with($line, '+++ ')) {
            throw $this->invalidPatch();
        }
        if (str_starts_with($line, 'diff --git ')) {
            // Starting another file cannot finish an incomplete section from the previous file.
            if ($state['needsChange']) {
                throw $this->invalidPatch();
            }
            $this->assertSafeStdinGitHeader($line);
            $state['hasGitHeader'] = $state['needsChange'] = true;
            $state['hasFilePair'] = false;
            $state['pendingContent'] = null;
            return;
        }
        if (str_starts_with($line, '--- ')) {
            // Reject a blank old path or a prior header pair that ended without any hunk.
            if (($state['needsChange'] && $state['hasFilePair']) || trim(substr($line, 4)) === '') {
                throw $this->invalidPatch();
            }
            $this->assertSafeStdinHeaderPath(substr($line, 4), 'a/');
            $state['awaitingNewPath'] = $state['needsChange'] = true;
            $state['hasGitHeader'] = $state['hasFilePair'] = false;
            return;
        }
        if (str_starts_with($line, '@@')) {
            // A hunk without a preceding file-header pair has no destination file to report findings against.
            if (!$state['hasFilePair']) {
                throw $this->invalidPatch();
            }
            $state['hasChange'] = true;
            $state['needsChange'] = false;
            $state['pendingContent'] = null;
            return;
        }
        if ($state['hasGitHeader']) {
            $this->validateStdinGitMetadataLine($line, $state);
            return;
        }
        $hasFile = $state['needsChange'] || $state['hasChange'];
        // A rename, copy, or binary patch marker outside a Git section would bypass header validation.
        // Before the first file, a commit message can still say "rename from the old layout".
        if ($line === 'GIT binary patch' || ($hasFile && preg_match('/^(?:rename|copy) (?:to|from) /', $line) === 1)) {
            throw $this->invalidPatch();
        }
    }

    /**
     * Validates a Git metadata or `index` line inside an open `diff --git` section on stdin.
     *
     * @param string $line - Non-hunk Git metadata line.
     * @param array{
     *     hasGitHeader: bool,
     *     hasFilePair: bool,
     *     hasChange: bool,
     *     needsChange: bool,
     *     awaitingNewPath: bool,
     *     pendingContent: 'addition'|'deletion'|'edit'|null
     * } $state - Mutable validation flags updated when metadata promises or completes a file change.
     *
     * @return void - Mutates `$state` flags in place.
     * @throws DiffException - When a file mode is invalid or a rename or copy path escapes the project root.
     */
    private function validateStdinGitMetadataLine(string $line, array &$state): void
    {
        $indexNeedsContent = $this->indexNeedsContent($line, $state['pendingContent']);
        if ($indexNeedsContent === false) {
            $state['pendingContent'] = null;
            $state['needsChange'] = false;
            return;
        }
        if ($indexNeedsContent === true || $this->similarityNeedsContentDiff($line)) {
            $state['pendingContent'] = 'edit';
            $state['needsChange'] = true;
            return;
        }
        foreach (['rename from ', 'rename to ', 'copy from ', 'copy to '] as $prefix) {
            if (str_starts_with($line, $prefix)) {
                $this->assertSafeStdinHeaderPath(substr($line, strlen($prefix)));
                break;
            }
        }
        foreach (['new file mode ' => 'addition', 'deleted file mode ' => 'deletion'] as $modePrefix => $change) {
            if (!str_starts_with($line, $modePrefix)) {
                continue;
            }
            if (!$this->isValidGitMode(substr($line, strlen($modePrefix)))) {
                throw $this->invalidPatch();
            }
            $state['pendingContent'] = $state['pendingContent'] === null ? $change : 'edit';
        }
        if ($this->isGitMetadataChange($line)) {
            if ($this->isBinaryMarker($line)) {
                $state['pendingContent'] = null;
            }
            $state['hasChange'] = true;
            $state['needsChange'] = $state['pendingContent'] !== null;
        }
    }

    /**
     * Reports whether a Git similarity or dissimilarity metadata header implies a following content diff.
     *
     * @param string $line - Non-hunk header line inside a Git file section.
     *
     * @return bool - True for `dissimilarity index` or `similarity index <N>%` below 100%.
     */
    private function similarityNeedsContentDiff(string $line): bool
    {
        if (str_starts_with($line, 'dissimilarity index ')) {
            return true;
        }
        if (!str_starts_with($line, 'similarity index ')) {
            return false;
        }
        $pctText = rtrim(trim(substr($line, strlen('similarity index '))), '%');

        return !ctype_digit($pctText) || (int) $pctText < 100;
    }

    /**
     * Checks whether a Git index line still requires a hunk or binary marker.
     * An empty file needs neither, but the zero ID must be on the side where the file is absent.
     *
     * @param string $line - Non-hunk header line inside a Git file section.
     * @param string|null $pendingContent - The change still awaiting content, or null when no earlier header requires it.
     *
     * @return bool|null - True for a required diff, false for a proven empty file change, null to keep the current state.
     */
    private function indexNeedsContent(string $line, ?string $pendingContent): ?bool
    {
        if (!str_starts_with($line, 'index ')) {
            return null;
        }
        // Git abbreviates both IDs to at least four digits, including the all-zero side.
        if (preg_match('/^index ([0-9a-f]{4,})\.\.([0-9a-f]{4,})(?: [0-7]{6})?$/', $line, $blobs) !== 1) {
            // An index cut off inside either ID or before the mode still needs a hunk or binary marker.
            return $pendingContent !== null || preg_match('/^index [0-9a-f]*\.{0,2}[0-9a-f]* ?$/', $line) === 1 ? true : null;
        }
        // Only the absent side of an addition or deletion can be all zeroes.
        if ($pendingContent === 'addition' && trim($blobs[1], '0') === '') {
            $presentBlobId = $blobs[2];
        } elseif ($pendingContent === 'deletion' && trim($blobs[2], '0') === '') {
            $presentBlobId = $blobs[1];
        } else {
            return $pendingContent !== null || $blobs[1] !== $blobs[2] ? true : null;
        }

        return !str_starts_with(hash('sha1', "blob 0\0"), $presentBlobId) && !str_starts_with(hash('sha256', "blob 0\0"), $presentBlobId);
    }

    /**
     * Rejects unmapped `diff.mnemonicPrefix` headers and escaping path tokens on a `diff --git` line read from stdin.
     *
     * @param string $line - Full `diff --git ...` header line.
     *
     * @return void - Succeeds when the header uses safe project-relative paths without mnemonic prefixes.
     * @throws DiffException - When the header uses mnemonic prefix pairs or names a path outside the project.
     */
    private function assertSafeStdinGitHeader(string $line): void
    {
        $mnemonicPairs = ['c:i' => true, 'i:w' => true, 'c:w' => true, 'o:w' => true, '1:2' => true];
        // Same-path headers capture optional surrounding quotes and both prefixes so spaces in filenames stay intact.
        if (preg_match('~^diff --git ("?)(\w)/(.+)\1 \1(\w)/\3\1$~D', $line, $same) === 1) {
            if (isset($mnemonicPairs[$same[2] . ':' . $same[4]])) {
                throw new DiffException("Stdin patch uses Git's mnemonic path prefixes (diff.mnemonicPrefix); pipe git diff --src-prefix=a/ --dst-prefix=b/ instead.");
            }
            if ($same[2] === 'a' && $same[4] === 'b') {
                $this->assertSafeStdinHeaderPath($same[1] . $same[3] . $same[1]);
                return;
            }
        }
        if (preg_match(self::PREFIXLESS_SAME_PATH, $line, $same) === 1) {
            $this->assertSafeStdinHeaderPath($same[1]);
            return;
        }
        $tail = trim(substr($line, strlen('diff --git ')));
        $tokens = $this->splitGitHeaderTokens($tail);
        if (count($tokens) === 2) {
            $oldDecoded = $this->normaliseHeaderPath($tokens[0]);
            $newDecoded = $this->normaliseHeaderPath($tokens[1]);
            if (strlen($oldDecoded) >= 3 && strlen($newDecoded) >= 3 && $oldDecoded[1] === '/' && $newDecoded[1] === '/'
                && isset($mnemonicPairs[$oldDecoded[0] . ':' . $newDecoded[0]])) {
                throw new DiffException("Stdin patch uses Git's mnemonic path prefixes (diff.mnemonicPrefix); pipe git diff --src-prefix=a/ --dst-prefix=b/ instead.");
            }
            $this->assertSafeStdinHeaderPath($tokens[0], 'a/');
            $this->assertSafeStdinHeaderPath($tokens[1], 'b/');
            return;
        }
        // A destination can itself contain " b/". Rename and copy metadata supply the exact names separately.
        $destinationSeparator = strpos($tail, ' b/');
        if ($destinationSeparator !== false) {
            $this->assertSafeStdinHeaderPath(substr($tail, 0, $destinationSeparator), 'a/');
            $this->assertSafeStdinHeaderPath(substr($tail, $destinationSeparator + 1), 'b/');
            return;
        }
        // A diff --git line with fewer than two valid paths is truncated.
        if (count($tokens) < 2) {
            throw $this->invalidPatch();
        }
    }

    /**
     * Splits C-quoted or space-delimited tokens from the tail of a `diff --git` line (stopping once more than two tokens are found).
     *
     * @param string $tail - Trimmed substring following `diff --git `.
     *
     * @return list<string> - Extracted raw path tokens; a third token signals an unquoted space-bearing header.
     */
    private function splitGitHeaderTokens(string $tail): array
    {
        $tokens = [];
        $cursor = 0;
        $length = strlen($tail);
        while ($cursor < $length && count($tokens) < 3) {
            while ($cursor < $length && $tail[$cursor] === ' ') {
                $cursor++;
            }
            if ($cursor >= $length) {
                break;
            }
            if ($tail[$cursor] !== '"') {
                $space = strpos($tail, ' ', $cursor);
                $end = $space === false ? $length : $space;
                $tokens[] = substr($tail, $cursor, $end - $cursor);
                $cursor = $end;
                continue;
            }
            $start = $cursor;
            $cursor++;
            while ($cursor < $length) {
                if ($tail[$cursor] === '\\') {
                    $cursor += 2;
                    continue;
                }
                if ($tail[$cursor] === '"') {
                    $cursor++;
                    break;
                }
                $cursor++;
            }
            $tokens[] = substr($tail, $start, $cursor - $start);
        }

        return $tokens;
    }

    /**
     * Rejects a stdin diff header path that escapes the project root via parent traversal, absolute prefix, drive letter, or NUL byte.
     *
     * @param string $rawPath - Raw path text from a diff header (possibly C-quoted or tab-suffixed).
     * @param string $stripPrefix - Optional leading Git prefix (`a/` or `b/`) to remove before checking safety.
     *
     * @return void - Returns cleanly for `/dev/null` or a safe relative path inside the project root.
     * @throws DiffException - When the path escapes the project root or is absolute.
     */
    private function assertSafeStdinHeaderPath(string $rawPath, string $stripPrefix = ''): void
    {
        $decoded = $this->normaliseHeaderPath($rawPath, $stripPrefix);
        // Check the marker before stripping a Git prefix too. Otherwise `b//dev/null` could pass as a deletion.
        if ($decoded === '/dev/null' && $this->normaliseHeaderPath($rawPath) === '/dev/null') {
            return;
        }
        $normalized = rtrim($decoded, '/');
        $segments = explode('/', $normalized);
        $hasDrive = strlen($normalized) >= 2 && ctype_alpha($normalized[0]) && $normalized[1] === ':';
        // Reject paths that escape the project root so unreadable scopes fail closed instead of scanning zero files.
        if (str_contains($decoded, '\\') || $normalized === '' || $normalized === '.' || strpbrk($normalized, "\0\r\n") !== false
            || str_starts_with($normalized, '/') || $hasDrive || in_array('..', $segments, true)) {
            throw new DiffException(sprintf('Stdin patch contains a path outside the project: %s', $decoded));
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
        for ($index = 0, $count = count($lines); $index < $count; $index++) {
            $line = $lines[$index];
            // Git’s end-of-file marker describes the preceding line and consumes no source line.
            if ($line === '\\ No newline at end of file') {
                continue;
            }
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
            // File headers and email signatures can follow a hunk even though both start with a minus.
            $extraBody = $afterHunk && in_array($line[0] ?? '', [' ', '+', '-'], true) && !str_starts_with($line, '--- ') && $line !== '-- ';
            if ($strict && $extraBody) {
                throw $this->invalidPatch();
            }
            $afterHunk = str_starts_with($line, '@@');
            if ($afterHunk) {
                [$oldLinesRemaining, $newLinesRemaining] = $this->hunkCounts($line, $strict);
            }
            if ($strict && $line === 'GIT binary patch') {
                $index = $this->binaryPatchEnd($lines, $index + 1);
            }
            yield [$line, false];
        }
        // A pipe that ends mid-hunk may have omitted changes the user expected the scan to check.
        if ($strict && max($oldLinesRemaining, $newLinesRemaining) > 0) {
            throw $this->invalidPatch();
        }
    }

    /**
     * Read both sides of a hunk. A line number of zero can only describe an empty side.
     *
     * @param string $line - Header beginning with @@.
     * @param bool $strict - Reject malformed headers on stdin.
     * @return array{int, int} - Old and new line counts.
     * @throws DiffException - When a supplied range is malformed or starts before line one.
     */
    private function hunkCounts(string $line, bool $strict): array
    {
        // Each range contains a start position and an optional count that defaults to one.
        if (preg_match('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $line, $counts, PREG_UNMATCHED_AS_NULL) !== 1) {
            if ($strict) {
                throw $this->invalidPatch();
            }

            return [0, 0];
        }
        $old = (int) ($counts[2] ?? 1);
        $new = (int) ($counts[4] ?? 1);
        if ($strict && (((int) $counts[1] === 0 && $old > 0) || ((int) $counts[3] === 0 && $new > 0))) {
            throw $this->invalidPatch();
        }

        return [$old, $new];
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
     * Git may include a reverse block immediately after the forward block.
     *
     * @param array<int, string> $lines - Patch records without line terminators.
     * @param int $start - First record after the binary marker.
     * @return int - Last record of the binary patch.
     * @throws DiffException - When either block is incomplete.
     */
    private function binaryPatchEnd(array $lines, int $start): int
    {
        $end = $this->binaryBlockEnd($lines, $start);
        // Both block types can appear in either direction, at most once each (forward + optional reverse).
        if (preg_match('/^(?:literal|delta) /', $lines[$end + 1] ?? '') === 1) {
            $end = $this->binaryBlockEnd($lines, $end + 1);
        }
        if (preg_match('/^(?:literal|delta) /', $lines[$end + 1] ?? '') === 1) {
            throw $this->invalidPatch();
        }

        return $end;
    }

    /**
     * Validate a binary block without applying it to the working tree.
     *
     * @param array<int, string> $lines - Patch records without line terminators.
     * @param int $start - Index of the literal or delta header.
     * @return int - Index of the terminating blank line.
     * @throws DiffException - If the block lacks a length, encoded data or terminator.
     */
    private function binaryBlockEnd(array $lines, int $start): int
    {
        // Git declares the uncompressed byte count before the encoded rows.
        if (preg_match('/^(?:literal|delta) [0-9]+$/D', $lines[$start] ?? '') !== 1) {
            throw $this->invalidPatch();
        }
        $end = $start + 1;
        // Each row has a length letter whose encoded group count must match its declared byte length.
        while ($this->isValidBinaryRow($lines[$end] ?? '')) {
            $end++;
        }
        if ($end === $start + 1 || ($lines[$end] ?? null) !== '') {
            throw $this->invalidPatch();
        }

        return $end;
    }

    /**
     * Reports whether a Git base85 binary row has the exact character length required by its leading byte-count marker.
     *
     * @param string $encodedLine - One encoded line inside a `GIT binary patch` block.
     *
     * @return bool - True when the row matches Git's base85 framing and exact length formula.
     */
    private function isValidBinaryRow(string $encodedLine): bool
    {
        // A Git base85 line starts with a byte-count letter followed by one or more five-character printable groups.
        if (preg_match('/^[A-Za-z](?:[!-~]{5})+$/D', $encodedLine) !== 1) {
            return false;
        }
        $markerCode = ord($encodedLine[0]);
        $bytes = $markerCode <= 90 ? $markerCode - 64 : $markerCode - 96 + 26;

        return strlen($encodedLine) === 1 + (intdiv($bytes + 3, 4) * 5);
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
        foreach (['new file mode ', 'deleted file mode ', 'new mode ', 'rename to ', 'copy to '] as $prefix) {
            // One matching prefix is enough to mark the file changed.
            if (str_starts_with($line, $prefix)) {
                return true;
            }
        }

        return $this->isBinaryMarker($line);
    }

    /**
     * Select a file even when Git has no text hunks. Binary edits still need parsing so a NUL byte can invalidate the scan.
     *
     * @param string $gitHeader - Active Git header, empty after a deletion or a text header.
     * @param string $line - Current line outside a hunk.
     * @return string|null - The surviving path, or null when another header must supply it.
     */
    private function metadataDestination(string $gitHeader, string $line): ?string
    {
        if (!str_starts_with($line, 'new mode ') && !str_starts_with($line, 'new file mode ') && !$this->isBinaryMarker($line)) {
            return null;
        }
        // Matching both paths preserves spaces and directory names containing " b/". Renames and copies have their own headers.
        if (preg_match('~^diff --git ("?)a/(.+)\1 \1b/\2\1$~D', $gitHeader, $path) === 1) {
            return $this->normaliseHeaderPath($path[1] . $path[2] . $path[1]);
        }
        return preg_match(self::PREFIXLESS_SAME_PATH, $gitHeader, $path) === 1 ? $this->normaliseHeaderPath($path[1]) : null;
    }

    /**
     * @param string $line - Git metadata outside a text hunk.
     * @return bool - True for a binary difference notice or the start of an encoded binary patch.
     */
    private function isBinaryMarker(string $line): bool
    {
        return $line === 'GIT binary patch'
            || (str_starts_with($line, 'Binary files ') && str_contains($line, ' and ') && str_ends_with($line, ' differ'));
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
        $rawPath = $this->normaliseHeaderPath(substr($line, 4), 'b/');

        if ($rawPath === '/dev/null') {
            return null;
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
        $rawPath = $this->normaliseHeaderPath(substr($line, 4), 'a/');

        if ($rawPath === '/dev/null') {
            return null;
        }

        return $rawPath;
    }

    /**
     * Decodes a Git or unified patch path for matching against discovery.
     * Strip tab-separated metadata before decoding so an escaped tab inside a quoted filename survives.
     *
     * @param string $rawPath - Path slice from a diff header, still possibly C-quoted or tab-suffixed.
     * @param string $stripPrefix - Optional Git prefix to remove after decoding.
     *
     * @return string - Decoded path without leading dot segments or a timestamp.
     */
    private function normaliseHeaderPath(string $rawPath, string $stripPrefix = ''): string
    {
        $tabIndex = strpos($rawPath, "\t");

        if ($tabIndex !== false) {
            $rawPath = substr($rawPath, 0, $tabIndex);
        }

        // Git can quote a non-ASCII name using octal bytes, for example `\303\251` for é.
        if (strlen($rawPath) >= 2 && $rawPath[0] === '"' && $rawPath[strlen($rawPath) - 1] === '"') {
            $rawPath = stripcslashes(substr($rawPath, 1, -1));
        }

        if ($stripPrefix !== '' && str_starts_with($rawPath, $stripPrefix)) {
            $rawPath = substr($rawPath, strlen($stripPrefix));
        }
        // Discovery and line filtering share project-relative keys, including for plain unified patches.
        while (str_starts_with($rawPath, './')) {
            $rawPath = substr($rawPath, 2);
        }

        return $rawPath;
    }
}
