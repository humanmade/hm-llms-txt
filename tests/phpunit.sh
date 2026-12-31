#!/usr/bin/env bash
#
# Runs the PHPUnit suite in the wp-env test environment (.wp-env.test.json),
# which keeps its own database apart from the development site.
#
# Usage: npm run env:test:start    (once, to start the test environment)
#        npm test                  (single site; skips the ms-required group)
#        npm run test:multisite    (network; skips the ms-excluded group)
#        npm test -- --filter=Some_Test
#
# The test library switches to multisite when WP_MULTISITE=1 is in the
# environment (wordpress-phpunit/includes/bootstrap.php).
#
# PHPUnit 9 exits 0 when the testsuite matches no files, so a suite pointed at
# the wrong directory would pass without running anything. "No tests executed!"
# is treated as a failure.

set -euo pipefail

cd "$(dirname "$0")/.."

MULTISITE=0
ARGS=()

for ARG in "$@"; do
	if [ "$ARG" = "--multisite" ]; then
		MULTISITE=1
	else
		ARGS+=("$ARG")
	fi
done

if [ "$MULTISITE" = "1" ]; then
	RUN=(env WP_MULTISITE=1 vendor/bin/phpunit --exclude-group ms-excluded)
else
	RUN=(vendor/bin/phpunit --exclude-group ms-required)
fi

OUTPUT=$(mktemp)
trap 'rm -f "$OUTPUT"' EXIT

npx @wordpress/env run cli --config=.wp-env.test.json \
	--env-cwd=wp-content/plugins/llms-txt-plugin \
	-- "${RUN[@]}" ${ARGS[@]+"${ARGS[@]}"} | tee "$OUTPUT"

if grep -q 'No tests executed!' "$OUTPUT"; then
	echo "PHPUnit ran no tests. Check the testsuite in phpunit.xml.dist." >&2
	exit 1
fi
