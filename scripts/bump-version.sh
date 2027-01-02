#!/usr/bin/env bash
set -euo pipefail

# Update the gruff-php application version and stamp the matching changelog entry.
#
# Usage:
#   scripts/bump-version.sh <new-version> [--release-date YYYY-MM-DD]
#
# Examples:
#   scripts/bump-version.sh 0.1.0
#   scripts/bump-version.sh 0.1.0 --release-date 2026-05-19
#   scripts/bump-version.sh 0.2.0-dev   # post-release dev bump
#
# Behaviour:
#   - Rewrites HookCapabilities::ANALYZER_VERSION in src/Cli/HookCapabilities.php.
#   - Rewrites the README "Current source" stamp and the docs/gruff-cli-summary.md
#     header/JSON-example stamps to the new version.
#   - If the new version is not a prerelease tag and CHANGELOG.md still has an
#     "Unreleased" marker for that version, stamps it with today's date (or
#     --release-date when supplied).
#   - Refuses to overwrite an already-dated changelog heading.
#   - Prints a diff summary on success.
#
# CLI golden fixtures need no regeneration: their version stamps are normalised
# to Application::VERSION at compare time in tests/Console/AnalyseCliTest.php.

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

CAPABILITIES_PHP="src/Cli/HookCapabilities.php"
CHANGELOG="CHANGELOG.md"
README_MD="README.md"
SUMMARY_DOC="docs/gruff-cli-summary.md"

usage() {
  sed -n '3,25p' "$0" | sed 's/^# \{0,1\}//'
  exit "${1:-1}"
}

if [[ $# -eq 1 && ( "$1" == "-h" || "$1" == "--help" ) ]]; then
  usage 0
fi

if [[ $# -lt 1 ]]; then
  usage 1
fi

NEW_VERSION="$1"
shift

RELEASE_DATE=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --release-date)
      [[ $# -ge 2 ]] || { echo "error: --release-date requires a value" >&2; exit 1; }
      RELEASE_DATE="$2"
      shift 2
      ;;
    -h|--help)
      usage 0
      ;;
    *)
      echo "error: unknown argument: $1" >&2
      usage 1
      ;;
  esac
done

if [[ ! "$NEW_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9.]+)?$ ]]; then
  echo "error: version must look like X.Y.Z or X.Y.Z-suffix, got: $NEW_VERSION" >&2
  exit 1
fi

if [[ -n "$RELEASE_DATE" && ! "$RELEASE_DATE" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then
  echo "error: --release-date must be YYYY-MM-DD, got: $RELEASE_DATE" >&2
  exit 1
fi

if [[ ! -f "$CAPABILITIES_PHP" ]]; then
  echo "error: $CAPABILITIES_PHP not found (run from project root)" >&2
  exit 1
fi

# shellcheck disable=SC2016
CURRENT_VERSION="$(php -r '
  $path = $argv[1];
  $body = file_get_contents($path);
  if ($body === false) { exit(1); }
  if (!preg_match("/public const ANALYZER_VERSION = \x27([^\x27]+)\x27;/", $body, $match)) { exit(2); }
  echo $match[1];
' "$CAPABILITIES_PHP")" || {
  echo "error: could not read HookCapabilities::ANALYZER_VERSION from $CAPABILITIES_PHP" >&2
  exit 1
}

IS_PRERELEASE=0
if [[ "$NEW_VERSION" == *-* ]]; then
  IS_PRERELEASE=1
fi

CHANGELOG_STATE=""
STAMP_DATE=""
if [[ -f "$CHANGELOG" && $IS_PRERELEASE -eq 0 ]]; then
  STAMP_DATE="${RELEASE_DATE:-$(date +%Y-%m-%d)}"
  # shellcheck disable=SC2016
  CHANGELOG_STATE="$(php -r '
    $path = $argv[1];
    $ver  = $argv[2];
    $body = file_get_contents($path);
    if ($body === false) { fwrite(STDERR, "read failed\n"); exit(1); }

    $unreleased = "## " . $ver . " - Unreleased";
    if (preg_match("/^" . preg_quote($unreleased, "/") . "[ \t]*$/m", $body)) {
      echo "unreleased";
      exit(0);
    }

    if (preg_match("/^## " . preg_quote($ver, "/") . " - [0-9]{4}-[0-9]{2}-[0-9]{2}[ \t]*$/m", $body)) {
      echo "dated";
      exit(0);
    }

    echo "missing";
  ' "$CHANGELOG" "$NEW_VERSION")"
fi

# Rewrite one documentation version stamp in place, warning when the expected shape is missing.
update_doc_stamp() {
  local doc_path="$1"
  local stamp_pattern="$2"
  local stamp_replacement="$3"
  local stamp_label="$4"

  if [[ ! -f "$doc_path" ]]; then
    echo "warning: $doc_path not found; $stamp_label not updated" >&2
    return 0
  fi

  # shellcheck disable=SC2016
  php -r '
    [$path, $pattern, $replacement, $label] = array_slice($argv, 1);
    $body = file_get_contents($path);
    if ($body === false) { fwrite(STDERR, "warning: could not read " . $path . "\n"); exit(0); }
    $updated = preg_replace($pattern, $replacement, $body, 1, $count);
    if ($updated === null || $count !== 1) {
      fwrite(STDERR, "warning: " . $label . " not found in " . $path . "; update it manually\n");
      exit(0);
    }
    if ($body === $updated) { exit(0); }
    if (file_put_contents($path, $updated) === false) { fwrite(STDERR, "warning: could not write " . $path . "\n"); exit(0); }
    echo "Updated " . $label . "\n";
  ' "$doc_path" "$stamp_pattern" "$stamp_replacement" "$stamp_label"
}

if [[ "$CURRENT_VERSION" == "$NEW_VERSION" ]]; then
  echo "HookCapabilities::ANALYZER_VERSION is already $NEW_VERSION; nothing to do."
else
  # shellcheck disable=SC2016
  php -r '
    $path = $argv[1];
    $new  = $argv[2];
    $body = file_get_contents($path);
    if ($body === false) { fwrite(STDERR, "read failed\n"); exit(1); }
    $updated = preg_replace(
      "/(public const ANALYZER_VERSION = )\x27[^\x27]+\x27;/",
      "$1\x27" . $new . "\x27;",
      $body,
      1,
      $count
    );
    if ($updated === null) { fwrite(STDERR, "VERSION replacement failed\n"); exit(1); }
    if ($count !== 1) { fwrite(STDERR, "VERSION constant not found\n"); exit(1); }
    if (file_put_contents($path, $updated) === false) { fwrite(STDERR, "write failed\n"); exit(1); }
  ' "$CAPABILITIES_PHP" "$NEW_VERSION"
  echo "Updated HookCapabilities::ANALYZER_VERSION: $CURRENT_VERSION -> $NEW_VERSION"
fi

# Keep every user-visible version stamp in lockstep with HookCapabilities::ANALYZER_VERSION.
# shellcheck disable=SC2016
update_doc_stamp "$README_MD" '/\| Current source \| `[^`]+` \|/' "| Current source | \`$NEW_VERSION\` |" 'README current-source stamp'
update_doc_stamp "$SUMMARY_DOC" '/^gruff-php \S+ summary$/m' "gruff-php $NEW_VERSION summary" 'summary doc header stamp'
update_doc_stamp "$SUMMARY_DOC" '/"version": "[^"]+"/' "\"version\": \"$NEW_VERSION\"" 'summary doc JSON example stamp'

if [[ -n "$CHANGELOG_STATE" ]]; then
  if [[ "$CHANGELOG_STATE" == "unreleased" ]]; then
    # shellcheck disable=SC2016
    php -r '
      $path  = $argv[1];
      $ver   = $argv[2];
      $date  = $argv[3];
      $body  = file_get_contents($path);
      if ($body === false) { fwrite(STDERR, "read failed\n"); exit(1); }
      $body  = preg_replace(
        "/^## " . preg_quote($ver, "/") . " - Unreleased[ \t]*$/m",
        "## $ver - $date",
        $body,
        1,
        $count
      );
      if ($body === null) { fwrite(STDERR, "changelog replacement failed\n"); exit(1); }
      if ($count !== 1) { fwrite(STDERR, "changelog heading not stamped\n"); exit(1); }
      if (file_put_contents($path, $body) === false) { fwrite(STDERR, "write failed\n"); exit(1); }
    ' "$CHANGELOG" "$NEW_VERSION" "$STAMP_DATE"
    echo "Stamped CHANGELOG entry: ## $NEW_VERSION - $STAMP_DATE"
  elif [[ "$CHANGELOG_STATE" == "dated" ]]; then
    echo "CHANGELOG already has a dated entry for $NEW_VERSION; left untouched."
  else
    echo "warning: no '## $NEW_VERSION - Unreleased' heading found in $CHANGELOG" >&2
    echo "         add the entry manually before tagging." >&2
  fi
fi

echo
echo "Next steps:"
echo "  composer validate --strict"
echo "  composer check"
echo "  composer test   # CLI goldens self-normalise to Application::VERSION; no regeneration needed"
echo "  bash scripts/preflight-checks.sh --release-version $NEW_VERSION   # verifies README/summary-doc stamps"
echo "  git diff $CAPABILITIES_PHP $CHANGELOG $README_MD $SUMMARY_DOC"
