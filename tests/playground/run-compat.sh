#!/usr/bin/env bash
#
# Widget Menuizer — WordPress/PHP compatibility test runner.
#
# Runs the Playground smoke test (tests/playground/smoke-test.php) headlessly
# against one or more WordPress + PHP version combos using @wp-playground/cli.
# Only Node 20+ is required; PHP runs as WebAssembly and the DB is SQLite.
#
# Usage:
#   tests/playground/run-compat.sh                 # full matrix (COMBOS below)
#   tests/playground/run-compat.sh <wp> <php>      # single combo, e.g. "latest 8.3"
#   tests/playground/run-compat.sh plugin-check    # Plugin Check against latest WP
#
# Exit code: 0 if every run passed, 1 otherwise (fail-aggregate, not fail-fast).
#
# NOT included in the distributed plugin zip (tests/ is export-ignored).

set -u

# --- Per-plugin configuration. -------------------------------------------------
# The only block that changes when porting this runner to another plugin repo.
PLUGIN_SLUG="widget-menuizer"
CACHE_NAME="menuizer-compat"

# WP x PHP matrix.
#
# "nightly" is the one that earns its keep for the purpose this suite exists:
# catching breakage from a WordPress core update. It tracks trunk, so a failure
# there is a warning weeks before that WordPress reaches anyone's site, while
# there is still time to adapt or open a core ticket. "beta" tracks the current
# release candidate. Everything else is regression cover for versions already in
# the wild.
#
# PHP floor is 7.4, the oldest PHP Playground can run.
COMBOS=(
	"nightly 8.3"
	"beta 8.3"
	"latest 7.4"
	"latest 8.1"
	"latest 8.3"
	"latest 8.4"
	"6.9 7.4"
	"6.9 8.3"
)
# --- End per-plugin configuration. ---------------------------------------------

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BLUEPRINT="$REPO_ROOT/tests/playground/blueprint.json"
PC_BLUEPRINT="$REPO_ROOT/tests/playground/plugin-check-blueprint.json"
MOUNT="$REPO_ROOT:/wordpress/wp-content/plugins/$PLUGIN_SLUG"
PLAYGROUND_CLI="@wp-playground/cli@latest"

# IMPORTANT: do not use the CLI's --wp / --php flags here. They are accepted and
# then silently ignored when a blueprint is supplied, so every run boots the same
# WordPress and PHP and the matrix reports passes it never actually tested
# (asking for wp=6.7/php=7.4 yielded wp=7.0.2/php=8.5.8). The blueprint's
# "preferredVersions" field is the mechanism that genuinely pins both, so each
# combo gets a generated blueprint with the versions baked in.
run_combo() {
	local wp="$1" php="$2"
	echo ""
	echo "=== WordPress ${wp} / PHP ${php} ==="

	# Playground requires a .json extension, and macOS mktemp ignores a suffix
	# template, so build the file inside a temp directory instead.
	local combo_dir combo_bp
	combo_dir="$(mktemp -d)"
	combo_bp="$combo_dir/blueprint.json"
	# The generated blueprint also gets a guard step prepended: preferredVersions
	# falls back silently on a version Playground can't serve, which would fake a
	# pass just as convincingly as the ignored CLI flags did. The guard throws on
	# a mismatch, so the combo fails loudly instead.
	if ! BP_SRC="$BLUEPRINT" BP_WP="$wp" BP_PHP="$php" node -e '
		const fs = require("fs");
		const bp = JSON.parse(fs.readFileSync(process.env.BP_SRC, "utf8"));
		const wp = process.env.BP_WP, php = process.env.BP_PHP;
		bp.preferredVersions = { wp, php };
		const guard = `<?php
			require "/wordpress/wp-load.php";
			$wantWp = ${JSON.stringify(wp)};
			$wantPhp = ${JSON.stringify(php)};
			$gotWp = $GLOBALS["wp_version"];
			$gotPhp = PHP_VERSION;
			// Channel names (latest, nightly, beta, trunk) resolve to whatever is
			// current, so only pinned numeric versions can be checked literally.
			$isChannel = ! preg_match( "/^[0-9]/", $wantWp );
			if ( ! $isChannel && 0 !== strpos( $gotWp, $wantWp ) ) {
				throw new Exception( "VERSION GUARD: asked for WordPress {$wantWp} but booted {$gotWp}" );
			}
			if ( 0 !== strpos( $gotPhp, $wantPhp ) ) {
				throw new Exception( "VERSION GUARD: asked for PHP {$wantPhp} but booted {$gotPhp}" );
			}
			echo "runtime: WordPress {$gotWp} / PHP {$gotPhp}\n";`;
		bp.steps.unshift({ step: "runPHP", code: guard });
		process.stdout.write(JSON.stringify(bp, null, 1));
	' > "$combo_bp"; then
		echo "Could not generate the blueprint for WP ${wp} / PHP ${php}." >&2
		rm -rf "$combo_dir"
		return 1
	fi

	npx --yes "$PLAYGROUND_CLI" run-blueprint \
		--blueprint="$combo_bp" \
		--mount="$MOUNT" \
		--blueprint-may-read-adjacent-files
	local status=$?

	rm -rf "$combo_dir"
	return "$status"
}

# Plugin Check runs strict: this plugin is hosted on wordpress.org, so the full
# repo-submission check set applies. Any finding of type ERROR fails the build;
# warnings are printed but don't gate.
#
# It checks the *distributable*, built with `git archive` so .gitattributes
# export-ignore rules apply — that's exactly the tree wordpress.org receives, and
# it keeps development-only files (tests/, CI config, dotfiles) from tripping
# checks like hidden_files on code that never ships.
run_plugin_check() {
	echo "=== Plugin Check (latest WordPress) ===" >&2

	# wp-cli isn't bundled with Playground; cache the phar and mount it in.
	local cache_dir="${COMPAT_CACHE_DIR:-$HOME/.cache/$CACHE_NAME}"
	mkdir -p "$cache_dir"
	if [ ! -f "$cache_dir/wp-cli.phar" ]; then
		curl -fsSL -o "$cache_dir/wp-cli.phar" \
			https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
	fi

	# Build the distributable from HEAD.
	if ! git -C "$REPO_ROOT" diff --quiet HEAD 2>/dev/null; then
		echo "Note: the working tree has uncommitted changes; Plugin Check runs against HEAD." >&2
	fi
	local stage
	stage="$(mktemp -d)"
	trap 'rm -rf "$stage"' RETURN
	mkdir -p "$stage/$PLUGIN_SLUG"
	if ! git -C "$REPO_ROOT" archive HEAD | tar -x -C "$stage/$PLUGIN_SLUG"; then
		echo "Could not build the distributable with git archive." >&2
		return 1
	fi

	local report status
	report="$(npx --yes "$PLAYGROUND_CLI" php \
		--blueprint="$PC_BLUEPRINT" \
		--mount="$stage/$PLUGIN_SLUG:/wordpress/wp-content/plugins/$PLUGIN_SLUG" \
		--mount="$cache_dir:/wp-cli" \
		--wp=latest \
		--quiet \
		-- /wp-cli/wp-cli.phar --path=/wordpress plugin check "$PLUGIN_SLUG" \
		--format=json)"
	status=$?

	# Emit the raw report on stdout so callers can capture it as an artifact.
	printf '%s\n' "$report"

	# A finished run prints "FILE: ..." blocks (findings) or a "Success:" line
	# (no findings). Anything else means Plugin Check never ran to the end, for
	# example a php.wasm crash, so it must not be reported as a clean pass.
	if ! printf '%s' "$report" | grep -qE '^(FILE:|Success:)'; then
		echo "Plugin Check did not complete (Playground exit status $status); no report to parse." >&2
		return 2
	fi

	# `plugin check --format=json` prints one JSON array per file, each preceded
	# by a "FILE: <path>" line, with PHP deprecation noise interleaved. Pull out
	# the arrays and gate on ERROR-severity findings only.
	printf '%s' "$report" | node -e '
		let d = "";
		process.stdin.on("data", c => d += c).on("end", () => {
			const lines = d.split("\n");
			const rows = [];
			let file = "(unknown)";
			for (const line of lines) {
				const m = line.match(/^FILE:\s*(.+)$/);
				if (m) { file = m[1].trim(); continue; }
				const t = line.trim();
				if (!t.startsWith("[")) continue;
				try {
					for (const r of JSON.parse(t)) rows.push({ ...r, file });
				} catch (e) { /* not a findings array; ignore */ }
			}
			const errors = rows.filter(r => String(r.type).toUpperCase() === "ERROR");
			const warnings = rows.filter(r => String(r.type).toUpperCase() === "WARNING");
			console.error(`Plugin Check: ${errors.length} error(s), ${warnings.length} warning(s).`);
			for (const e of errors) {
				console.error(`  ERROR  ${e.file}:${e.line}  ${e.code}  ${e.message}`);
			}
			process.exit(errors.length > 0 ? 1 : 0);
		});
	'
}

case "${1:-matrix}" in
	plugin-check)
		run_plugin_check
		exit $?
		;;
	matrix)
		declare -a results=()
		failed=0
		for combo in "${COMBOS[@]}"; do
			read -r wp php <<< "$combo"
			if run_combo "$wp" "$php"; then
				results+=("PASS  WP ${wp}  PHP ${php}")
			else
				results+=("FAIL  WP ${wp}  PHP ${php}")
				failed=1
			fi
		done
		echo ""
		echo "=== Compatibility matrix summary ==="
		printf '%s\n' "${results[@]}"
		exit "$failed"
		;;
	*)
		if [ $# -lt 2 ]; then
			echo "Usage: $0 [<wp-version> <php-version> | plugin-check]" >&2
			exit 2
		fi
		if run_combo "$1" "$2"; then
			echo "PASS  WP $1  PHP $2"
			exit 0
		else
			echo "FAIL  WP $1  PHP $2"
			exit 1
		fi
		;;
esac
