#!/usr/bin/env bash
# Run Infection with the edited unit tests selected by the shared mutation runner.
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# The runner uses the wrapper's name in the help text it prints for this mode.
MUTATION_SCRIPT_NAME="$(basename "$0")"
export MUTATION_SCRIPT_NAME
exec "$SCRIPT_DIR/mutation-test-full.sh" --diff "$@"
