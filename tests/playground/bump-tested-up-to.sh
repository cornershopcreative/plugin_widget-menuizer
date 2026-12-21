#!/usr/bin/env bash
#
# Widget Menuizer — scheduled "Tested up to" bump.
#
# Intended to run from the scheduled latest-wp-compat GitHub Actions workflow
# (.github/workflows/latest-wp-compat.yml). Flow:
#   1. Look up the current stable WordPress version from wordpress.org.
#   2. If readme.txt already lists it as "Tested up to", exit 0 (nothing to do).
#   3. Run the Playground compatibility smoke test against that version.
#   4. If (and only if) it passes, update "Tested up to" in readme.txt, push a
#      chore branch, and open a PR for human review.
#
# Requirements: GH_TOKEN with contents:write and pull-requests:write. The
# workflow passes its own github.token; the push uses the credentials that
# actions/checkout leaves in place. Needs the gh CLI (preinstalled on
# GitHub-hosted runners).
#
# NOT included in the distributed plugin zip (tests/ is export-ignored).

set -euo pipefail

# --- Per-plugin configuration. -------------------------------------------------
TEST_PHP="8.4"
TARGET_BRANCH="master"
BOT_NAME="Menuizer Compat Bot"
BOT_EMAIL="dev@cornershopcreative.com"
# The plugin header has no "Tested up to" line, so only readme.txt is rewritten.
# --- End per-plugin configuration. ---------------------------------------------

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
README="$REPO_ROOT/readme.txt"

# --- 1. Current stable WordPress version. --------------------------------------
LATEST_WP="$(curl -fsS 'https://api.wordpress.org/core/version-check/1.7/' \
	| node -e 'let d="";process.stdin.on("data",c=>d+=c).on("end",()=>{const j=JSON.parse(d);const v=j.offers[0].current.split(".");console.log(v[0]+"."+v[1]);})')"

if [ -z "$LATEST_WP" ]; then
	echo "Could not determine the latest WordPress version." >&2
	exit 1
fi
echo "Latest stable WordPress: $LATEST_WP"

# --- 2. Compare against readme.txt. ---------------------------------------------
CURRENT_TESTED="$(grep -m1 -E '^Tested up to:' "$README" | sed -E 's/^Tested up to:[[:space:]]*//' | tr -d '[:space:]')"
echo "readme.txt Tested up to: $CURRENT_TESTED"

if [ "$CURRENT_TESTED" = "$LATEST_WP" ]; then
	echo "Already tested up to $LATEST_WP - nothing to do."
	exit 0
fi

# --- 3. Prove compatibility before claiming it. ---------------------------------
echo "Running compatibility smoke test against WordPress $LATEST_WP / PHP $TEST_PHP..."
bash "$REPO_ROOT/tests/playground/run-compat.sh" "$LATEST_WP" "$TEST_PHP"

# --- 4. Bump metadata and open a PR. --------------------------------------------
BRANCH="chore/tested-up-to-$LATEST_WP"

sed -i.bak -E "s/^(Tested up to:[[:space:]]*).*/\1$LATEST_WP/" "$README" && rm -f "$README.bak"

if git -C "$REPO_ROOT" diff --quiet -- "$README"; then
	echo "No file changes produced - aborting without a PR." >&2
	exit 1
fi

git -C "$REPO_ROOT" checkout -b "$BRANCH"
git -C "$REPO_ROOT" add "$README"
git -C "$REPO_ROOT" -c user.name="$BOT_NAME" -c user.email="$BOT_EMAIL" \
	commit -m "Mark as tested up to WordPress $LATEST_WP

Automated bump: the Playground compatibility smoke test passed against
WordPress $LATEST_WP on PHP $TEST_PHP."
git -C "$REPO_ROOT" push origin "$BRANCH"

: "${GH_TOKEN:?Set by the latest-wp-compat workflow (github.token)}"

gh pr create \
	--base "$TARGET_BRANCH" \
	--head "$BRANCH" \
	--title "Mark as tested up to WordPress $LATEST_WP" \
	--body "Automated by the scheduled latest-wp-compat workflow. The Playground smoke test passed against WordPress $LATEST_WP on PHP $TEST_PHP.

Please review and merge to update the compatibility metadata."

echo "Opened PR bumping Tested up to $LATEST_WP."
