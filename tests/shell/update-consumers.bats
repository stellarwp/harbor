#!/usr/bin/env bats
# cspell:ignore NOSYSTEM openspec

bats_require_minimum_version 1.5.0

SCRIPT="$BATS_TEST_DIRNAME/../../dev_scripts/update-consumers.sh"
BRANCH="chore/bump-harbor-1.7.0"

# Creates a bare repo standing in for a consumer on GitHub, with composer.json
# and composer.lock requiring the given Harbor constraint. A consumer given as
# owner/repo:path gets them in path, and a root composer.json without Harbor.
make_remote() {
	local repo="${1%%:*}" path="." constraint="$2"
	[ "$1" = "$repo" ] || path="${1#*:}"
	local name="${repo//\//-}" work="$TEST_DIR/work/${repo//\//-}"
	rm -rf "$work" "$REMOTES/$name.git"
	git init --quiet -b main "$work"
	mkdir -p "$work/$path"
	[ "$path" = "." ] || printf '{"require-dev":{}}\n' > "$work/composer.json"
	printf '{"require":{"stellarwp/harbor":"%s"}}\n' "$constraint" > "$work/$path/composer.json"
	printf 'locked %s\n' "${constraint#^}" > "$work/$path/composer.lock"
	git -C "$work" add .
	git -C "$work" commit --quiet -m init
	git clone --quiet --bare "$work" "$REMOTES/$name.git"
}

setup() {
	TEST_DIR="$(mktemp -d)"
	REMOTES="$TEST_DIR/remotes"
	export REMOTES
	export STUB_LOG="$TEST_DIR/stub.log"
	touch "$STUB_LOG"

	# Keep the developer's git config (signing, hooks) out of the test.
	export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
	export GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.com
	export GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.com

	mkdir -p "$TEST_DIR/bin" "$REMOTES"

	# gh: clones come from the local bare repos, PR calls are logged.
	cat > "$TEST_DIR/bin/gh" <<'SH'
#!/usr/bin/env bash
echo "gh $*" >> "$STUB_LOG"
case "$1 $2" in
	"auth token") echo fake-token ;;
	"repo clone") git clone --quiet "$REMOTES/${3//\//-}.git" "$4" ;;
	"pr list") echo "${GH_OPEN_PR:-}" ;;
	"pr create") echo "https://github.com/$4/pull/1" ;;
esac
SH

	# composer: `show` finds the versions in PACKAGIST_VERSIONS; `require`
	# writes the requested constraint the way the real one would.
	export PACKAGIST_VERSIONS="1.6.1 1.7.0"
	cat > "$TEST_DIR/bin/composer" <<'SH'
#!/usr/bin/env bash
echo "composer $*" >> "$STUB_LOG"
if [ "$1" = show ]; then
	[[ " $PACKAGIST_VERSIONS " == *" ${*: -1} "* ]]
	exit
fi
[ "$(basename "$PWD")" != "${COMPOSER_FAIL_REPO:-}" ] || { echo "composer failed" >&2; exit 1; }
constraint="${2#*:}"
printf '{"require":{"stellarwp/harbor":"%s"}}\n' "$constraint" > composer.json
printf 'locked %s\n' "${constraint#^}" > composer.lock
SH
	chmod +x "$TEST_DIR/bin/gh" "$TEST_DIR/bin/composer"
	export PATH="$TEST_DIR/bin:$PATH"

	CONSUMERS=(
		impress-org/givewp stellarwp/kadence-blocks stellarwp/kadence-pro stellarwp/kadence-shop-kit
		stellarwp/learndash-core stellarwp/memberdash stellarwp/restrict-content-pro
		the-events-calendar/tec-plugins-monorepo:plugins/packages/tribe-common
	)
	for repo in "${CONSUMERS[@]}"; do
		make_remote "$repo" "^1.6"
	done

	# A Harbor checkout whose origin has tags, for the default version lookup.
	git init --quiet -b main "$TEST_DIR/harbor-work"
	git -C "$TEST_DIR/harbor-work" commit --quiet --allow-empty -m init
	for tag in v1.6.1 v1.7.0 v2.0.0-rc.1; do
		git -C "$TEST_DIR/harbor-work" tag "$tag"
	done
	git clone --quiet --bare "$TEST_DIR/harbor-work" "$TEST_DIR/harbor.git"
	git clone --quiet "$TEST_DIR/harbor.git" "$TEST_DIR/harbor"
	cd "$TEST_DIR/harbor"
}

teardown() {
	rm -rf "$TEST_DIR"
}

remote_file() {
	git -C "$REMOTES/${1//\//-}.git" show "${3:-$BRANCH}:$2"
}

# The branch the script picks for a package path: a readable slug plus a hash
# of the normalized path.
path_branch() {
	printf '%s-%s-%s' "$BRANCH" "$1" "$(printf '%s' "$2" | git hash-object --stdin | cut -c1-8)"
}

@test "rejects a version that is not x.y.z" {
	run "$SCRIPT" 1.7 -y impress-org/givewp
	[ "$status" -eq 1 ]
	[[ "$output" == *"ERROR: '1.7' is not an x.y.z version."* ]]
}

@test "requires -y when there is no TTY" {
	run "$SCRIPT" 1.7.0 impress-org/givewp < /dev/null
	[ "$status" -eq 1 ]
	[[ "$output" == *"Pass -y to proceed."* ]]
}

@test "stops before touching any repo when the version is not on Packagist" {
	export PACKAGIST_VERSIONS="1.6.1"
	run "$SCRIPT" 1.7.0 -y impress-org/givewp
	[ "$status" -eq 1 ]
	[[ "$output" == *"composer can't see stellarwp/harbor 1.7.0 on Packagist yet"* ]]
	run ! grep -q "gh repo clone" "$STUB_LOG"
}

@test "defaults to the newest stable tag on origin" {
	run "$SCRIPT" --dry-run impress-org/givewp
	[ "$status" -eq 0 ]
	[[ "$output" == *"Bump stellarwp/harbor to ^1.7.0"* ]]
}

@test "defaults to every consumer repo" {
	run "$SCRIPT" 1.7.0 --dry-run
	[ "$status" -eq 0 ]
	for repo in "${CONSUMERS[@]}"; do
		[[ "$output" == *"== ${repo%%:*}"* ]]
	done
}

@test "pushes the bump and opens a PR" {
	run "$SCRIPT" v1.7.0 -y impress-org/givewp
	[ "$status" -eq 0 ]
	[[ "$(remote_file impress-org/givewp composer.json)" == *'"^1.7.0"'* ]]
	[[ "$(remote_file impress-org/givewp composer.lock)" == "locked 1.7.0" ]]
	grep -q "gh pr create -R impress-org/givewp --head $BRANCH" "$STUB_LOG"
	[[ "$output" == *"impress-org/givewp: opened https://github.com/impress-org/givewp/pull/1"* ]]
}

@test "lists every repo's result on the workflow summary" {
	export GITHUB_STEP_SUMMARY="$TEST_DIR/summary.md"
	export GH_OPEN_PR="https://github.com/stellarwp/kadence-blocks/pull/9"
	make_remote impress-org/givewp "^1.7.0"
	export COMPOSER_FAIL_REPO=stellarwp-memberdash
	run "$SCRIPT" 1.7.0 -y impress-org/givewp stellarwp/kadence-blocks stellarwp/memberdash
	[ "$status" -eq 1 ]
	grep -qx "| impress-org/givewp | already on 1.7.0 |" "$GITHUB_STEP_SUMMARY"
	grep -qx "| stellarwp/kadence-blocks | refreshed https://github.com/stellarwp/kadence-blocks/pull/9 |" "$GITHUB_STEP_SUMMARY"
	grep -qx "| stellarwp/memberdash | failed |" "$GITHUB_STEP_SUMMARY"
}

@test "refreshes the branch and keeps an open PR" {
	export GH_OPEN_PR="https://github.com/impress-org/givewp/pull/9"
	run "$SCRIPT" 1.7.0 -y impress-org/givewp
	[ "$status" -eq 0 ]
	[[ "$output" == *"refreshed https://github.com/impress-org/givewp/pull/9"* ]]
	[[ "$(remote_file impress-org/givewp composer.json)" == *'"^1.7.0"'* ]]
	run ! grep -q "gh pr create" "$STUB_LOG"
}

@test "does nothing when the repo is already on the version" {
	make_remote impress-org/givewp "^1.7.0"
	run "$SCRIPT" 1.7.0 -y impress-org/givewp
	[ "$status" -eq 0 ]
	[[ "$output" == *"already on 1.7.0, nothing to do."* ]]
	run ! git -C "$REMOTES/impress-org-givewp.git" rev-parse --verify --quiet "$BRANCH"
	run ! grep -q "gh pr" "$STUB_LOG"
}

@test "dry run shows the diff without committing, pushing or opening a PR" {
	# A failing pre-commit hook proves the dry run never commits.
	mkdir -p "$TEST_DIR/hooks"
	printf '#!/bin/sh\nexit 1\n' > "$TEST_DIR/hooks/pre-commit"
	chmod +x "$TEST_DIR/hooks/pre-commit"
	export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0="$TEST_DIR/hooks"

	run "$SCRIPT" 1.7.0 --dry-run impress-org/givewp
	[ "$status" -eq 0 ]
	[[ "$output" == *'+{"require":{"stellarwp/harbor":"^1.7.0"}}'* ]]
	[[ "$output" == *"impress-org/givewp: dry run"* ]]
	run ! git -C "$REMOTES/impress-org-givewp.git" rev-parse --verify --quiet "$BRANCH"
	run ! grep -q "gh pr" "$STUB_LOG"
}

@test "keeps going when one repo fails and exits non-zero" {
	export COMPOSER_FAIL_REPO=impress-org-givewp
	run "$SCRIPT" 1.7.0 -y impress-org/givewp stellarwp/kadence-blocks
	[ "$status" -eq 1 ]
	[[ "$output" == *"impress-org/givewp: failed"* ]]
	[[ "$output" == *"stellarwp/kadence-blocks: opened"* ]]
	[[ "$(remote_file stellarwp/kadence-blocks composer.json)" == *'"^1.7.0"'* ]]
}

@test "bumps tribe-common in the TEC monorepo with its branch, title and skip markers" {
	local monorepo=the-events-calendar/tec-plugins-monorepo
	local branch=chore/NO_TASK/bump-harbor-1.7.0 common=plugins/packages/tribe-common
	run "$SCRIPT" 1.7.0 -y "$monorepo:$common"
	[ "$status" -eq 0 ]
	[[ "$(remote_file "$monorepo" "$common/composer.json" "$branch")" == *'"^1.7.0"'* ]]
	[[ "$(remote_file "$monorepo" "$common/composer.lock" "$branch")" == "locked 1.7.0" ]]
	[[ "$(remote_file "$monorepo" composer.json "$branch")" == '{"require-dev":{}}' ]]
	grep -qF "gh pr create -R $monorepo --head $branch --title [NO_TASK] Bump stellarwp/harbor to 1.7.0" "$STUB_LOG"
	grep -qF "[skip-openspec] [skip-changelog]" "$STUB_LOG"
	[[ "$output" == *"$monorepo: opened https://github.com/$monorepo/pull/1"* ]]
}

@test "fails a consumer whose path does not exist" {
	run "$SCRIPT" 1.7.0 -y "impress-org/givewp:no/such/dir"
	[ "$status" -eq 1 ]
	[[ "$output" == *"impress-org/givewp: failed"* ]]
	run ! grep -q "gh pr" "$STUB_LOG"
}

@test "gives two packages in one repo their own branch and PR" {
	local work="$TEST_DIR/work/two-packages"
	git init --quiet -b main "$work"
	for pkg in packages/a packages/b; do
		mkdir -p "$work/$pkg"
		printf '{"require":{"stellarwp/harbor":"^1.6"}}\n' > "$work/$pkg/composer.json"
		printf 'locked 1.6\n' > "$work/$pkg/composer.lock"
	done
	git -C "$work" add .
	git -C "$work" commit --quiet -m init
	rm -rf "$REMOTES/stellarwp-memberdash.git"
	git clone --quiet --bare "$work" "$REMOTES/stellarwp-memberdash.git"

	run "$SCRIPT" 1.7.0 -y stellarwp/memberdash:packages/a stellarwp/memberdash:packages/b
	[ "$status" -eq 0 ]
	local branch_a branch_b
	branch_a="$(path_branch packages-a packages/a)"
	branch_b="$(path_branch packages-b packages/b)"
	[[ "$(remote_file stellarwp/memberdash packages/a/composer.json "$branch_a")" == *'"^1.7.0"'* ]]
	[[ "$(remote_file stellarwp/memberdash packages/b/composer.json "$branch_a")" == *'"^1.6"'* ]]
	[[ "$(remote_file stellarwp/memberdash packages/b/composer.json "$branch_b")" == *'"^1.7.0"'* ]]
	[[ "$(remote_file stellarwp/memberdash packages/a/composer.json "$branch_b")" == *'"^1.6"'* ]]
	grep -qF -- "--head $branch_a --title Bump stellarwp/harbor to 1.7.0 in packages/a" "$STUB_LOG"
	grep -qF -- "--head $branch_b --title Bump stellarwp/harbor to 1.7.0 in packages/b" "$STUB_LOG"
}

@test "turns a package path into a valid branch name" {
	local work="$TEST_DIR/work/dotted"
	git init --quiet -b main "$work"
	mkdir -p "$work/packages/a"
	printf '{"require":{"stellarwp/harbor":"^1.6"}}\n' > "$work/packages/a/composer.json"
	printf 'locked 1.6\n' > "$work/packages/a/composer.lock"
	git -C "$work" add .
	git -C "$work" commit --quiet -m init
	rm -rf "$REMOTES/stellarwp-memberdash.git"
	git clone --quiet --bare "$work" "$REMOTES/stellarwp-memberdash.git"

	run "$SCRIPT" 1.7.0 -y "stellarwp/memberdash:./packages/a/."
	[ "$status" -eq 0 ]
	[[ "$(remote_file stellarwp/memberdash packages/a/composer.json "$(path_branch packages-a packages/a)")" == *'"^1.7.0"'* ]]
	grep -qF -- "--title Bump stellarwp/harbor to 1.7.0 in packages/a " "$STUB_LOG"
}

@test "keeps the TEC monorepo branch for tribe-common written with a trailing slash" {
	local monorepo=the-events-calendar/tec-plugins-monorepo common=plugins/packages/tribe-common
	run "$SCRIPT" 1.7.0 -y "$monorepo:$common/"
	[ "$status" -eq 0 ]
	[[ "$(remote_file "$monorepo" "$common/composer.json" chore/NO_TASK/bump-harbor-1.7.0)" == *'"^1.7.0"'* ]]
}

@test "gives paths that slug alike their own branches" {
	local work="$TEST_DIR/work/alike"
	git init --quiet -b main "$work"
	for pkg in packages/a-b packages/a/b; do
		mkdir -p "$work/$pkg"
		printf '{"require":{"stellarwp/harbor":"^1.6"}}\n' > "$work/$pkg/composer.json"
		printf 'locked 1.6\n' > "$work/$pkg/composer.lock"
	done
	git -C "$work" add .
	git -C "$work" commit --quiet -m init
	rm -rf "$REMOTES/stellarwp-memberdash.git"
	git clone --quiet --bare "$work" "$REMOTES/stellarwp-memberdash.git"

	run "$SCRIPT" 1.7.0 -y stellarwp/memberdash:packages/a-b stellarwp/memberdash:packages/a/b
	[ "$status" -eq 0 ]
	local branch_dash branch_slash
	branch_dash="$(path_branch packages-a-b packages/a-b)"
	branch_slash="$(path_branch packages-a-b packages/a/b)"
	[ "$branch_dash" != "$branch_slash" ]
	[[ "$(remote_file stellarwp/memberdash packages/a-b/composer.json "$branch_dash")" == *'"^1.7.0"'* ]]
	[[ "$(remote_file stellarwp/memberdash packages/a/b/composer.json "$branch_dash")" == *'"^1.6"'* ]]
	[[ "$(remote_file stellarwp/memberdash packages/a/b/composer.json "$branch_slash")" == *'"^1.7.0"'* ]]
	[[ "$(remote_file stellarwp/memberdash packages/a-b/composer.json "$branch_slash")" == *'"^1.6"'* ]]
}

@test "keeps the plain TEC branch only for the tribe-common path itself" {
	local monorepo=the-events-calendar/tec-plugins-monorepo
	make_remote "$monorepo:plugins/packages-tribe/common" "^1.6"
	run "$SCRIPT" 1.7.0 -y "$monorepo:plugins/packages-tribe/common"
	[ "$status" -eq 0 ]
	run ! git -C "$REMOTES/${monorepo//\//-}.git" rev-parse --verify --quiet chore/NO_TASK/bump-harbor-1.7.0
	local branch="chore/NO_TASK/bump-harbor-1.7.0-plugins-packages-tribe-common-$(printf '%s' plugins/packages-tribe/common | git hash-object --stdin | cut -c1-8)"
	[[ "$(remote_file "$monorepo" plugins/packages-tribe/common/composer.json "$branch")" == *'"^1.7.0"'* ]]
}
