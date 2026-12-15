#!/usr/bin/env bash
# cspell:ignore openspec
#
# Opens a PR on each consumer plugin bumping its stellarwp/harbor requirement
# to a released version. Run it from the Update Consumers workflow
# (.github/workflows/update-consumers.yml) or locally.
#
# Usage:
#   composer release:update-consumers -- [version] [-y] [--dry-run] [owner/repo[:path] ...]
#   dev_scripts/update-consumers.sh [version] [-y] [--dry-run] [owner/repo[:path] ...]
#     version     Release version, with or without a leading "v". Defaults to
#                 the newest tag on origin.
#     -y, --yes   Skip the confirmation prompt (required when there is no TTY).
#     --dry-run   Clone and run composer, then show the diff instead of
#                 pushing it or opening a PR. Needs no confirmation.
#     owner/repo  Consumer repos to update. Defaults to CONSUMERS below.
#                 Add :path when composer.json is not at the repo root.
#
# Each repo gets a chore/bump-harbor-<version> branch (in the TEC monorepo,
# chore/NO_TASK/bump-harbor-<version>) cut from its default branch with
# composer.json and composer.lock updated, and a PR against the default
# branch. A :path target adds the path and a short hash of it to the branch
# name, so two packages in one repo get two PRs; tribe-common in the TEC
# monorepo keeps the plain name.
# Re-running refreshes the branch and keeps the open PR.
#
# Requirements: gh (authenticated with push access to every consumer repo),
# composer, git.

set -euo pipefail

# The Events Calendar and Event Tickets consume Harbor through tribe-common,
# which lives in the TEC monorepo; the tribe-common repo is a mirror the
# monorepo writes to, so the PR goes to the monorepo. Keep this in sync with
# the "Plugins with Harbor" table in README.md.
TEC_MONOREPO="the-events-calendar/tec-plugins-monorepo"
TEC_COMMON="${TEC_MONOREPO}:plugins/packages/tribe-common"
CONSUMERS=(
	impress-org/givewp
	stellarwp/kadence-blocks
	stellarwp/kadence-pro
	stellarwp/kadence-shop-kit
	stellarwp/learndash-core
	stellarwp/memberdash
	stellarwp/restrict-content-pro
	"$TEC_COMMON"
)

PKG="stellarwp/harbor"

VERSION=""
ASSUME_YES=""
DRY_RUN=""
REPOS=()
for arg in "$@"; do
	case "$arg" in
		-y|--yes) ASSUME_YES=1 ;;
		--dry-run) DRY_RUN=1 ;;
		-*) echo "ERROR: unknown flag '$arg'"; exit 1 ;;
		*/*) REPOS+=("$arg") ;;
		*)
			[ -z "$VERSION" ] || { echo "ERROR: unexpected argument '$arg'"; exit 1; }
			VERSION="$arg"
			;;
	esac
done
[ ${#REPOS[@]} -gt 0 ] || REPOS=("${CONSUMERS[@]}")

command -v gh >/dev/null || { echo "ERROR: gh CLI is required."; exit 1; }
command -v composer >/dev/null || { echo "ERROR: composer is required."; exit 1; }

if [ -z "$VERSION" ]; then
	VERSION="$(git ls-remote --tags --refs origin 'v*' | sed 's|.*refs/tags/||' | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -1)"
fi
VERSION="${VERSION#v}"
if ! [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
	echo "ERROR: '$VERSION' is not an x.y.z version."
	exit 1
fi

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# Packagist's CDN can serve composer metadata without a new release for up to
# 15 minutes after it's tagged, and composer fails in every repo until it
# catches up. Ask composer itself, from an empty directory, before starting.
if ! composer show --all --working-dir="$TMP" "$PKG" "$VERSION" >/dev/null 2>&1; then
	echo "ERROR: composer can't see ${PKG} ${VERSION} on Packagist yet. New releases can take up to 15 minutes. Try again shortly."
	exit 1
fi

BRANCH="chore/bump-harbor-${VERSION}"
TITLE="Bump ${PKG} to ${VERSION}"

echo "Bump ${PKG} to ^${VERSION} in:"
printf '  • %s\n' "${REPOS[@]}"

if [ -z "$ASSUME_YES" ] && [ -z "$DRY_RUN" ]; then
	[ -t 0 ] || { echo "ERROR: no TTY for confirmation. Pass -y to proceed."; exit 1; }
	read -rp "Proceed? [y/N] " REPLY
	[[ "$REPLY" == [Yy]* ]] || { echo "Aborted."; exit 0; }
fi

# Lets composer read private VCS repositories (e.g. Kadence's prophecy-*
# packages) with the same auth gh uses.
COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$(gh auth token)\"}}"
export COMPOSER_AUTH

# One "repo|result" line per repo, written from the child shells below.
RESULTS="$TMP/results"
touch "$RESULTS"
record() {
	echo "$1|$2" >> "$RESULTS"
}

BODY="Updates \`${PKG}\` to [v${VERSION}](https://github.com/stellarwp/harbor/releases/tag/v${VERSION}).

Only \`composer.json\` and \`composer.lock\` change. Run \`composer install\` to pull in the new version.

Opened by Harbor's update-consumers script."

# Drops empty and "." components, so "./packages//a/." becomes "packages/a"
# and the repo root becomes "".
normalize_path() {
	local part out=""
	local -a parts=()
	[ -z "$1" ] || IFS=/ read -ra parts <<< "$1"
	for part in ${parts[@]+"${parts[@]}"}; do
		[ -z "$part" ] || [ "$part" = "." ] || out="${out:+$out/}$part"
	done
	printf '%s' "$out"
}

# A branch-name part for a package path that git accepts and no other path
# shares: the path's letters and digits joined by dashes, for people, then a
# hash of the path, since "packages/a-b" and "packages/a/b" read the same.
path_branch_part() {
	local slug hash
	slug="$(printf '%s' "$1" | tr -cs 'A-Za-z0-9' '-' | sed 's/^-//; s/-$//')"
	hash="$(printf '%s' "$1" | git hash-object --stdin | cut -c1-8)"
	printf '%s' "${slug:+$slug-}${hash}"
}

update_repo() {
	local target="$1" repo="${1%%:*}" path="" suffix="" dir branch title="$TITLE" body="$BODY"
	[ "$target" = "$repo" ] || path="$(normalize_path "${target#*:}")"

	# A package path gets its own branch and PR, so two packages in one repo
	# never overwrite each other's pending bump. tribe-common in the TEC
	# monorepo keeps the plain name its manual bumps use.
	if [ -n "$path" ] && [ "${repo}:${path}" != "$TEC_COMMON" ]; then
		suffix="-$(path_branch_part "$path")"
		title="${TITLE} in ${path}"
	fi
	[ -n "$path" ] || path="."
	branch="${BRANCH}${suffix}"

	# Its own clone too, even when another target shares the repo.
	dir="$(mktemp -d "$TMP/clone.XXXXXX")/${repo//\//-}"

	# The TEC monorepo names branches and titles PRs by ticket, and asks for an
	# OpenSpec plan and a changelog entry on every plugin change; a dependency
	# bump has no ticket, so it opts out of both the way its manual bumps do.
	if [ "$repo" = "$TEC_MONOREPO" ]; then
		branch="chore/NO_TASK/bump-harbor-${VERSION}${suffix}"
		title="[NO_TASK] ${title}"
		body="${BODY}

No OpenSpec change and no changelog entry: a dependency bump with no ticket. [skip-openspec] [skip-changelog]"
	fi

	gh repo clone "$repo" "$dir" -- --depth 1 --quiet
	cd "$dir"
	git checkout --quiet -B "$branch"
	cd "$path"

	# -w lets Harbor's own dependencies move with it. The runner's PHP may not
	# match the plugin's, so missing extensions and PHP upper bounds (old dev
	# tools like phpunit 7) are ignored. PHP minimums are still checked, against
	# config.platform.php where the plugin sets it.
	composer require "${PKG}:^${VERSION}" -w \
		--no-install --no-scripts --no-audit --no-interaction \
		--ignore-platform-req='ext-*' --ignore-platform-req='php+'

	git add composer.json composer.lock
	if git diff --cached --quiet; then
		echo "${repo}: already on ${VERSION}, nothing to do."
		record "$repo" "already on ${VERSION}"
		return 0
	fi

	if [ -n "$DRY_RUN" ]; then
		git --no-pager diff --cached -- composer.json composer.lock
		echo "${repo}: dry run, not pushing or opening a PR."
		record "$repo" "dry run"
		return 0
	fi

	git commit --quiet -m "chore: bump ${PKG} to ${VERSION}"
	git push --quiet --force -u origin "$branch"

	local pr
	pr="$(gh pr list -R "$repo" --head "$branch" --state open --json url -q '.[0].url')"
	if [ -n "$pr" ]; then
		echo "${repo}: refreshed ${pr}"
		record "$repo" "refreshed ${pr}"
	else
		pr="$(gh pr create -R "$repo" --head "$branch" \
			--title "$title" --body "$body")"
		echo "${repo}: opened ${pr}"
		record "$repo" "opened ${pr}"
	fi
}

FAILED=()
for target in "${REPOS[@]}"; do
	repo="${target%%:*}"
	echo ""
	echo "== ${repo}"
	# Child shell so one failing repo does not stop the rest. Not `( … ) || …`:
	# that form silently disables errexit inside the child shell.
	set +e
	( set -e; update_repo "$target" )
	status=$?
	set -e
	if [ $status -ne 0 ]; then
		FAILED+=("$repo")
		record "$repo" "failed"
	fi
done

echo ""
echo "Results:"
while IFS='|' read -r repo result; do
	echo "  • ${repo}: ${result}"
done < "$RESULTS"

# Shows the same list on the workflow run's summary page.
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
	{
		echo "### ${PKG} ${VERSION}"
		echo ""
		echo "| Repo | Result |"
		echo "| --- | --- |"
		while IFS='|' read -r repo result; do
			echo "| ${repo} | ${result} |"
		done < "$RESULTS"
	} >> "$GITHUB_STEP_SUMMARY"
fi

[ ${#FAILED[@]} -eq 0 ] || exit 1
