#!/usr/bin/env bash
# Unattended update to the newest release on main. Never interrupts broadcasting.
set -euo pipefail

main() {
    local plugin_dir azuracast_dir release target head previous reported
    plugin_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)
    azuracast_dir=$(cd "$plugin_dir/../.." && pwd -P)
    cd "$plugin_dir"
    [[ $# == 0 ]] || fail 'Usage: bash bin/update.sh (installs the newest release on main).'

    exec 9> .update.lock
    if ! flock -n 9; then
        echo 'Another Sweepers update is running.'
        return 0
    fi
    [[ $(git symbolic-ref --quiet --short HEAD || true) == main ]] || fail 'The checkout must be on branch main.'
    git diff --quiet && git diff --cached --quiet || fail 'Tracked files have local changes; update manually.'

    git fetch --quiet --tags origin '+refs/heads/main:refs/remotes/origin/main'
    release=$(git tag --merged origin/main --list | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1 || true)
    [[ -n "$release" ]] || fail 'No release found on main.'
    target=$(git rev-parse "refs/tags/$release^{commit}")
    head=$(git rev-parse HEAD)
    if [[ "$head" == "$target" && ! -e .update-pending ]]; then
        return 0
    fi

    # A pending marker keeps the version updated from, so an interrupted update is completed next run.
    if [[ -s .update-pending ]]; then
        previous=$(cut -d ' ' -f 1 .update-pending)
    else
        previous=$(installed_version)
    fi
    if [[ "$head" != "$target" ]]; then
        git merge-base --is-ancestor HEAD "$target" ||
            fail "The checkout is not an ancestor of release $release; update manually."
        local check=0
        bash bin/setup.sh --check < /dev/null || check=$?
        if [[ $check == 3 ]]; then
            echo "Release $release is available, but applying it would interrupt broadcasting."
            echo 'Nothing was changed. Update in a terminal: git pull --ff-only origin main && bash bin/setup.sh'
            return 0
        fi
        [[ $check == 0 ]] || fail 'The installation check failed; nothing was changed.'
        printf '%s %s\n' "${previous:-unknown}" "$release" > .update-pending
        echo "Updating Sweepers ${previous:-unknown} to $release..."
        git merge --ff-only --quiet "$target"
    fi

    bash bin/setup.sh < /dev/null
    reported=$(cd "$azuracast_dir" && docker compose exec -T --user azuracast web php -r '
        require "/var/azuracast/www/vendor/autoload.php";
        $installed = Plugin\AzuracastSweepers\Service\Release::installed("/var/azuracast/www/plugins/azuracast-sweepers");
        echo $installed["version"] ?? "unknown", " ", $installed["commit"] ?? "unknown";
    ')
    [[ "$reported" == "$release ${target:0:7}" ]] ||
        fail "AzuraCast reports Sweepers $reported instead of $release ${target:0:7}; setup is retried on the next run."
    rm -f .update-pending
    echo "AzuraCast runs Sweepers $reported."
    restart_notice "$previous" "$release"
}

fail() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

# Reads the release notes of the checkout, like the Settings page does.
installed_version() {
    grep -E '^## [0-9]+\.[0-9]+\.[0-9]+' CHANGELOG.md | grep -iv pending | head -n 1 | cut -d ' ' -f 2 || true
}

restart_notice() {
    local previous=$1 release=$2
    if [[ -z "$previous" || "$previous" == unknown ]]; then
        echo 'Open Sweepers > Settings on each station to check whether broadcasting needs a restart.'
        return
    fi
    if awk -v previous="$previous" '
        /^## [0-9]+\.[0-9]+\.[0-9]+/ { if ($2 == previous) exit; section = 1 }
        section && /AzuraCast Broadcast \(Liquidsoap\) restart:[^A-Za-z]*Required/ { found = 1 }
        END { exit !found }
    ' CHANGELOG.md; then
        echo "AzuraCast Broadcast (Liquidsoap) restart: Required since $previous. Broadcasting was not restarted;"
        echo 'restart it on each station at a suitable time (Sweepers > Settings).'
    else
        echo "AzuraCast Broadcast (Liquidsoap) restart: Not required since $previous."
    fi
}

main "$@"
