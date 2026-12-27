#!/usr/bin/env bash
# End-to-end workflows between the two stores, through the plugin's real hooks,
# queue, Action Scheduler jobs and WP-CLI commands.
# Called by run.sh: bash tests/integration/workflows.sh "${compose[@]}"
set -euo pipefail
compose=("$@")
if (( ${#compose[@]} == 0 )); then
    echo 'Pass the docker compose command and its project/file arguments.' >&2
    exit 2
fi
workflows=wp-content/plugins/multi-store-sync-for-woocommerce/tests/integration/workflows.php
store=http://target.test
wp() { "${compose[@]}" exec -T "$1" php -d memory_limit=512M /tmp/wp-cli.phar --allow-root "${@:2}"; }
stage() { wp source eval-file "$workflows" "$@"; }
# Run a WP-CLI command on the main store and require a phrase in its output.
expect() {
    local phrase=$1 output
    shift
    output=$(wp source "$@" 2>&1) || { echo "$output" >&2; echo "wp $* failed" >&2; exit 1; }
    grep -qF -- "$phrase" <<< "$output" || { echo "$output" >&2; echo "wp $* did not print: $phrase" >&2; exit 1; }
    echo "ok: wp $*"
}

stage setup
wp target eval-file "$workflows" target-approve-downloads
for name in realtime rules lifecycle failures; do
    stage "$name"
done

# A rejecting store fills the dead letter queue; the CLI brings it back.
expect '"Attempts":"3"' mss dlq list --format=json
expect 'OPEN' mss queue status
stage failures-fix
expect 'Circuit breaker reset' mss stores reset --store="$store"
expect 're-queued for processing' mss dlq retry --yes
expect '0 errors' mss queue process
stage failures-verify
expect 'Total Retried' mss dlq stats

# Each sync type sends only its own fields.
stage types-setup
for type in quantity price_quantity price_quantity_categories full_product; do
    expect 'Queued 1 item(s)' mss sync --sku=MSS-W-TYPES --type="$type" --store="$store"
    expect '1 success, 0 errors' mss queue process
    stage types-verify "$type"
done

for name in verification conflicts orphans orders remote-orders health profiles bulk category-deletion downloadable scheduler stock-verify; do
    stage "$name"
done

# The WP-CLI commands an operator runs.
stage cli-setup
expect target.test mss stores list --format=json
expect 'successful' mss stores test --store="$store"
expect 'Dry run complete' mss sync --all --dry-run
expect '1 links to fix' mss audit-links --store="$store"
expect 'fixed 1 links' mss audit-links --store="$store" --repair
stage cli-link-repaired
expect 'Queued 1 item(s) for 1 product(s)' mss sync --category=mssw-cli-parent --no-children
stage cli-queued parent-only
expect 'Queue cleared' mss queue clear --yes
expect 'Queued 2 item(s) for 2 product(s)' mss sync --category=mssw-cli-parent
stage cli-queued with-children
expect 'Pending' mss queue status
expect '2 success, 0 errors' mss queue process --verbose
stage cli-synced
expect 'MSS-W-CLI-PARENT' mss history --status=success --limit=200 --format=json
expect 'Verification complete' mss verify --store="$store"
expect 'reset to pending' mss queue retry

# Configuration export and import, with and without the API keys.
expect 'API keys were excluded' mss config export --file=/tmp/mssw-config.json
stage config-check /tmp/mssw-config.json redacted
expect 'Configuration exported' mss config export --file=/tmp/mssw-config-keys.json --include-keys
stage config-check /tmp/mssw-config-keys.json keys
stage config-change
expect 'imported successfully' mss config import --file=/tmp/mssw-config.json --yes
stage config-verify redacted
stage config-change
expect 'imported successfully' mss config import --file=/tmp/mssw-config-keys.json --yes
stage config-verify keys
expect 'Cleared' mss dlq clear --yes

# Nothing the plugin scheduled failed along the way.
stage jobs-clean
