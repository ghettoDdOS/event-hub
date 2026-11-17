#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
report="$(mktemp)"
trap 'rm -f "$report"' EXIT
status=0
vendor/bin/phpstan analyse --no-progress --error-format=json tests/Fixtures/tooling/InvalidType.php > "$report" || status=$?
[[ "$status" == 1 ]] || { echo "Expected PHPStan type failure, got $status." >&2; exit 1; }
php -r '$report = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR); if (($report["totals"]["file_errors"] ?? 0) < 1 || ($report["totals"]["errors"] ?? 0) !== 0) { exit(1); }' "$report"
status=0
vendor/bin/php-cs-fixer fix --dry-run --diff --using-cache=no tests/Fixtures/tooling/InvalidStyle.php || status=$?
[[ "$status" == 8 ]] || { echo "Expected CS Fixer style failure, got $status." >&2; exit 1; }
printf 'Negative tooling fixtures rejected as expected.\n'
