#!/usr/bin/env bash
set -euo pipefail
source_dir=$(cd "$(dirname "$0")/.." && pwd -P)
work=$(mktemp -d /tmp/sweepers-update-test.XXXXXX)
trap 'rm -rf "$work"' EXIT
export TEST_ROOT="$work/azuracast"
plugin="$TEST_ROOT/plugins/azuracast-sweepers"
upstream="$work/upstream"
mkdir -p "$TEST_ROOT" "$work/bin" "$upstream/bin"
git_test() { git -C "$1" -c user.name=test -c user.email=test@example.invalid "${@:2}"; }

cp "$source_dir/bin/update.sh" "$upstream/bin/update.sh"
cat > "$upstream/bin/setup.sh" <<'SH'
#!/usr/bin/env bash
printf '%s\n' "${1:-apply}" >> "$TEST_ROOT/setup-calls"
if [[ "${1:-}" == --check ]]; then exit "${TEST_CHECK:-0}"; fi
[[ -z "${TEST_SETUP_FAILS:-}" ]]
SH
release() {
    printf '# Release notes\n\n## %s - 2026-01-0%s\n\n### Update notes\n\n- **AzuraCast Broadcast (Liquidsoap) restart: %s**\n\n%s' \
        "$1" "$2" "$3" "$(sed -n '3,$p' "$upstream/CHANGELOG.md" 2>/dev/null)" > "$upstream/CHANGELOG.md.new"
    mv "$upstream/CHANGELOG.md.new" "$upstream/CHANGELOG.md"
    git -C "$upstream" add -A
    git_test "$upstream" commit -qm "Release $1"
    git_test "$upstream" tag -a "$1" -m "Release $1"
}
git -C "$upstream" init -q -b main
release 1.0.0 1 'Not required'
git clone -q --branch main "$upstream" "$plugin"

cat > "$work/bin/docker" <<'SH'
#!/usr/bin/env bash
set -eu
[[ "$*" == *'exec -T --user azuracast web php'* ]] || exit 1
plugin="$TEST_ROOT/plugins/azuracast-sweepers"
version=$(grep -m1 -E '^## [0-9]' "$plugin/CHANGELOG.md" | cut -d ' ' -f 2)
printf '%s %s' "${TEST_REPORT:-$version}" "$(git -C "$plugin" rev-parse --short=7 HEAD)"
SH
chmod +x "$work/bin/docker"
export PATH="$work/bin:$PATH"
update() { bash "$plugin/bin/update.sh" > "$work/result" 2>&1; }

bash -n "$source_dir/bin/update.sh"
update
[[ ! -s "$work/result" && ! -e "$TEST_ROOT/setup-calls" ]]

release 1.1.0 2 'Required'
release 1.1.1 3 'Not required'
printf 'unreleased\n' > "$upstream/unreleased"
git -C "$upstream" add -A
git_test "$upstream" commit -qm 'Unreleased work'
before=$(git -C "$plugin" rev-parse HEAD)

TEST_CHECK=3 update
grep -q 'would interrupt broadcasting' "$work/result"
[[ $(git -C "$plugin" rev-parse HEAD) == "$before" && ! -e "$plugin/.update-pending" ]]
! grep -qx apply "$TEST_ROOT/setup-calls"

if TEST_SETUP_FAILS=1 update; then echo 'Failed setup unexpectedly reported success' >&2; exit 1; fi
[[ $(git -C "$plugin" rev-parse HEAD) == $(git -C "$upstream" rev-parse '1.1.1^{commit}') ]]
[[ $(cat "$plugin/.update-pending") == '1.0.0 1.1.1' ]]

if TEST_REPORT=1.0.0 update; then echo 'Stale running version unexpectedly accepted' >&2; exit 1; fi
grep -q 'AzuraCast reports Sweepers 1.0.0' "$work/result"
[[ -e "$plugin/.update-pending" ]]

: > "$TEST_ROOT/setup-calls"
update
grep -q "AzuraCast runs Sweepers 1.1.1 $(git -C "$upstream" rev-parse --short=7 '1.1.1^{commit}')" "$work/result"
grep -q 'restart: Required since 1.0.0' "$work/result"
[[ ! -e "$plugin/.update-pending" && ! -e "$plugin/unreleased" ]]
grep -qx apply "$TEST_ROOT/setup-calls"
! grep -qx -- --check "$TEST_ROOT/setup-calls"

: > "$TEST_ROOT/setup-calls"
update
[[ ! -s "$work/result" && ! -s "$TEST_ROOT/setup-calls" ]]

release 1.1.2 4 'Not required'
printf 'local\n' >> "$plugin/CHANGELOG.md"
if update; then echo 'Local changes unexpectedly accepted' >&2; exit 1; fi
grep -q 'local changes' "$work/result"
git -C "$plugin" checkout -q CHANGELOG.md
update
grep -q 'restart: Not required since 1.1.1' "$work/result"
printf 'Unattended update checks passed (mocked setup and Docker; no station restarted).\n'
