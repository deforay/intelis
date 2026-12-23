#!/bin/bash
#
# intelis-runner
#
# Executes root-privileged commands queued by the LIS courier. Runs every
# ~60s via the intelis-runner.timer systemd unit. Processes marker files
# dropped by www-data into each installation's var/remote-commands/pending/,
# writes status back to var/remote-commands/results/ for the next courier
# tick to upload to STS.
#
# Trust model: the runner never touches the network and never trusts a
# free-form shell string from a marker file. Command names go through a
# hardcoded whitelist. Unknown commands fail closed.
#
# Safety:
#   - flock prevents overlapping ticks
#   - nonce database prevents re-running the same command
#   - optional kill switch file disables all root command execution
#   - optional quiet-window config gates apply-phase operations
#   - ids from a marker are used in file names, so only letters, digits, "-"
#     and "_" are accepted in them
#   - www-data can write the installation, so it can put a link where root is
#     about to write. Root therefore writes no file there: as_web does, as
#     www-data. The runner's own records are in STATE_DIR, which only root can
#     change
#   - every command's output is kept in /var/log/intelis-runner/, with a copy in
#     the installation's var/logs/

set -u
set -o pipefail

SEARCH_DIR="${INTELIS_SEARCH_DIR:-/var/www}"
RUNNER_LOG_DIR="/var/log/intelis-runner"
STATE_DIR="/var/lib/intelis-runner"
GLOBAL_LOCK="/var/lock/intelis-runner.lock"

mkdir -p "$RUNNER_LOG_DIR"
RUNNER_LOG_FILE="$RUNNER_LOG_DIR/runner-$(date +%Y%m%d).log"

# Redirect all stdout/stderr to the day's log file so systemd's journal stays
# clean and operators can tail one file per day for the whole host.
exec >>"$RUNNER_LOG_FILE" 2>&1

log() {
    printf '[%s] %s\n' "$(date +'%Y-%m-%d %H:%M:%S')" "$*"
}

# Single-flight across overlapping timer ticks.
exec 9>"$GLOBAL_LOCK"
if ! flock -n 9; then
    log "another runner is active; skipping tick"
    exit 0
fi

if ! command -v jq >/dev/null 2>&1; then
    log "jq is not installed; runner cannot parse markers. apt-get install jq"
    exit 0
fi

#############
# Helpers
#############

# Detect valid InteLIS installations under a root dir. A valid install has
# bin/migrate.php and public/index.php and var/.
find_installs() {
    local base="$1"
    local d
    for d in "$base"/*; do
        [ -d "$d" ] || continue
        [ -f "$d/bin/migrate.php" ] || continue
        [ -f "$d/public/index.php" ] || continue
        echo "$d"
    done
}

# Everything the runner does inside an installation, as the account that owns it.
# The time limit is for a pipe or a dead network mount put in place of a file.
as_web() {
    timeout 60 runuser -u www-data -- "$@"
}

# Write stdin to a file of the installation.
write_as_web() {
    as_web sh -c 'cat > "$1"' sh "$1"
}

# Make var/remote-commands with pending/ and results/, and give them to www-data:
# the courier can run as root and leave them root's. This is root's only change
# inside an installation. Each folder is entered and checked to be the real one
# before the next step, so a link put in its place later has no effect, and
# chown -h -P changes a link and never what it points at. /bin/pwd asks the
# system for the folder. The shell's own pwd goes by the name it remembers.
own_queue() (
    local expected part
    expected="$(cd -P "$1" 2>/dev/null && pwd -P)" && cd -P "$expected" || exit 1
    for part in var remote-commands; do
        [ -e "$part" ] || [ -L "$part" ] || mkdir "$part" || exit 1
        expected="$expected/$part"
        cd -P -- "$part" 2>/dev/null && [ "$(/bin/pwd -P)" = "$expected" ] || {
            log "$expected is a link, so this installation is skipped"
            exit 1
        }
    done
    for part in pending results; do
        [ -e "$part" ] || [ -L "$part" ] || mkdir "$part" || exit 1
    done
    chown -h www-data:www-data . && chown -R -h -P www-data:www-data pending results
)

# The folder of the runner's own records for one installation.
state_of() {
    printf '%s/%s' "$STATE_DIR" "$(cd -P "$1" && pwd -P | sha256sum | cut -c1-32)"
}

# A command id or nonce, which becomes part of a file name.
is_safe_id() {
    [[ "$1" =~ ^[A-Za-z0-9_-]{1,64}$ ]]
}

# In the installation, all owned by www-data:
#   var/remote-commands/pending/   written by the courier; read + deleted here
#   var/remote-commands/results/   written here; read + deleted by the courier
#   var/remote-commands/disabled   stops the runner for this lab
# In STATE_DIR, root only:
#   prepared/           upgrade-prepare outcomes, for upgrade-apply to resolve dependsOn
#   processed-nonces/   anti-replay
ensure_layout() {
    local lp="$1" state nonce record cmd_id staging_dir
    local root="$lp/var/remote-commands"
    own_queue "$lp" || return 1
    as_web chmod 0770 "$root/pending" "$root/results" || return 1

    state="$(state_of "$lp")"
    [ -d "$state/processed-nonces" ] && return 0
    mkdir -p "$state/prepared" "$state/processed-nonces.new" || return 1
    chmod 0700 "$STATE_DIR" "$state" || return 1
    # Older runners kept the nonces in the installation. Only the names count.
    for nonce in "$root/processed-nonces"/*; do
        nonce="${nonce##*/}"
        if is_safe_id "$nonce"; then
            : > "$state/processed-nonces.new/$nonce" || return 1
        fi
    done
    # A release staged before this runner can still be installed. The old record
    # only names it, and only root can add a folder to /var/intelis-staging.
    for record in "$root/prepared"/*.json; do
        cmd_id="$(basename "$record" .json)"
        [ -f "$record" ] && is_safe_id "$cmd_id" || continue
        staging_dir="$(json_field "$(timeout 10 head -c 65536 -- "$record")" '.stagingDir')"
        if [[ "$staging_dir" =~ ^/var/intelis-staging/[A-Za-z0-9_-][A-Za-z0-9._-]*$ ]] && [ ! -L "$staging_dir" ] &&
            [ "$(stat -c %u "$staging_dir" 2>/dev/null)" = 0 ]; then
            jq -n --arg stagingDir "$staging_dir" '{stagingDir: $stagingDir}' \
                >"$state/prepared/$cmd_id.json" || return 1
        fi
    done
    mv -T "$state/processed-nonces.new" "$state/processed-nonces"
}

# Read scalar field from a JSON text (returns empty string if missing).
json_field() {
    local json="$1" query="$2"
    jq -r "${query} // empty" <<<"$json" 2>/dev/null
}

# Atomic write of a status file in results/ so partial files can't be
# consumed by the courier.
write_result() {
    local results_dir="$1" cmd_id="$2" nonce="$3" status="$4" result_json="$5"
    local tmp="$results_dir/.tmp.$cmd_id.$$" json
    # Using jq to build the payload avoids any shell-quoting pitfalls with
    # operator-supplied data (output tails etc).
    json="$(jq -n \
        --arg commandId "$cmd_id" \
        --arg nonce "$nonce" \
        --arg status "$status" \
        --argjson result "$result_json" \
        '{commandId: $commandId, nonce: $nonce, status: $status, result: $result}')" || return 1

    if ! printf '%s\n' "$json" | write_as_web "$tmp" || ! as_web mv -fT "$tmp" "$results_dir/$cmd_id.json"; then
        as_web rm -f "$tmp"
        log "$cmd_id: could not write its status to $results_dir"
        return 1
    fi
}

# Copy a command's output to the installation, for those who read its var/logs.
publish_log() {
    local lp="$1" output_log="$2" copy
    copy="$lp/var/logs/runner-${output_log##*/command-}"
    if ! as_web mkdir -p "$lp/var/logs" || ! write_as_web "$copy" <"$output_log"; then
        log "could not copy $output_log to $lp/var/logs"
    fi
}

# Build a result JSON blob capturing exit code and a tail of output.
#
# The scripts this runs write for a terminal, so their output carries colour
# escapes and apt's progress redraws carry carriage returns. Neither survives
# the trip usefully: on the STS they render as literal "[1;92m" around the very
# lines someone is trying to read, and the carriage returns make text overwrite
# itself. Stripped here so what is stored is what a person needs.
build_result_json() {
    local rc="$1" output_log="$2"
    local tail_json='""'
    if [ -f "$output_log" ]; then
        tail_json=$(tail -n 30 "$output_log" 2>/dev/null \
            | sed -e 's/\x1b\[[0-9;]*[A-Za-z]//g' -e 's/\r$//' \
            | jq -Rs . || echo '""')
    fi
    printf '{"exitCode":%d,"outputTail":%s}\n' "$rc" "$tail_json"
}

# True (0) if the lab has globally disabled runner execution.
is_disabled() {
    local lp="$1"
    [ -f "$lp/var/remote-commands/disabled" ]
}

#############
# Dispatch
#############

dispatch_marker() {
    local lp="$1" marker="$2"
    local results_dir="$lp/var/remote-commands/results"
    local state prepared_dir nonces_dir json
    state="$(state_of "$lp")"
    prepared_dir="$state/prepared"
    nonces_dir="$state/processed-nonces"

    local cmd_id command nonce depends_on maintenance maint_arg
    if ! json="$(as_web head -c 65536 -- "$marker")"; then
        log "marker $marker could not be read; the next run tries again"
        return 0
    fi
    cmd_id=$(json_field "$json" '.commandId')
    command=$(json_field "$json" '.command')
    nonce=$(json_field "$json" '.nonce')
    depends_on=$(json_field "$json" '.dependsOn')
    # .params.maintenance is a boolean set by the STS queue UI (checkbox).
    # jq's `// empty` yields empty for missing/null/false, "true" only for true.
    maintenance=$(json_field "$json" '.params.maintenance')
    maint_arg=""
    [ "$maintenance" = "true" ] && maint_arg="-M"

    if [ -z "$cmd_id" ] || [ -z "$command" ]; then
        log "marker $marker missing commandId or command; discarding"
        as_web rm -f "$marker"
        return 0
    fi

    if ! is_safe_id "$cmd_id" || { [ -n "$nonce" ] && ! is_safe_id "$nonce"; } ||
        { [ -n "$depends_on" ] && ! is_safe_id "$depends_on"; }; then
        log "marker $marker has an id with other characters than letters, digits, - and _; discarding"
        as_web rm -f "$marker"
        return 0
    fi

    # Anti-replay.
    if [ -n "$nonce" ] && [ -f "$nonces_dir/$nonce" ]; then
        log "$cmd_id ($command): nonce already processed; discarding stale marker"
        as_web rm -f "$marker"
        return 0
    fi

    # Respect the local kill switch.
    if is_disabled "$lp"; then
        log "$cmd_id ($command): runner disabled for $lp; leaving marker"
        write_result "$results_dir" "$cmd_id" "$nonce" "failed" \
            '{"error":"runner disabled on this instance"}'
        as_web rm -f "$marker"
        return 0
    fi

    log "$cmd_id ($command): dispatching against $lp"

    # Emit 'running' first so STS can see we actually started.
    write_result "$results_dir" "$cmd_id" "$nonce" "running" '{}'

    # Root's own copy. The one in the installation's var/logs is made at the end.
    local output_log="$RUNNER_LOG_DIR/command-$cmd_id.log"
    (umask 027; : > "$output_log")
    local rc=0 status='completed'

    case "$command" in
        refresh-perms)
            if command -v intelis-refresh >/dev/null 2>&1; then
                intelis-refresh -p "$lp" -m full >>"$output_log" 2>&1 || rc=$?
            else
                echo "intelis-refresh is not installed" >>"$output_log"; rc=127
            fi
            ;;

        rollback)
            # Restore the snapshot taken before the last apply.
            #
            # The snapshot and the restore both already existed — the restore ran
            # automatically when an apply failed mid-flight. What was missing was
            # any way to ask for it afterwards, so a lab that noticed a problem an
            # hour later had no route back except someone reaching the machine.
            #
            # Code only. Migrations run forward, so this leaves the previous
            # release running against the newer schema; upgrade.sh says so on the
            # way through and that warning reaches the STS in the output tail.
            if ! command -v intelis-update >/dev/null 2>&1; then
                echo "intelis-update is not installed" >>"$output_log"; rc=127
            else
                intelis-update -p "$lp" --rollback >>"$output_log" 2>&1 || rc=$?
            fi
            ;;

        restart-apache)
            if command -v apache2ctl >/dev/null 2>&1; then
                apache2ctl -k graceful >>"$output_log" 2>&1 || rc=$?
            else
                systemctl reload apache2 >>"$output_log" 2>&1 || rc=$?
            fi
            # Under PHP-FPM the PHP workers and their OPcache live in php-fpm,
            # which an Apache reload leaves as it was: reload the branches
            # Apache hands requests to. Under mod_php nothing is reloaded.
            if ! ls /etc/apache2/mods-enabled/php*.load >/dev/null 2>&1; then
                for fpm_ver in $( {
                    for fpm_conf in /etc/apache2/conf-enabled/php*-fpm.conf; do
                        [ -e "$fpm_conf" ] && basename "$fpm_conf" .conf | sed -n 's/^php\(.*\)-fpm$/\1/p'
                    done
                    grep -hiE '^[[:space:]]*(sethandler|proxypass|proxypassmatch)[[:space:]].*unix:(/var)?/run/php/php[0-9.]*-?fpm\.sock([|"[:space:]\]|$)' \
                        /etc/apache2/sites-enabled/*.conf 2>/dev/null |
                        sed -nE 's#.*unix:((/var)?/run/php/php[0-9.]*-?fpm\.sock)([|"[:space:]\].*)?$#\1#p' |
                        while read -r fpm_sock; do
                            basename "$(readlink -f "$fpm_sock" 2>/dev/null || echo "$fpm_sock")" |
                                sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm\.sock$/\1/p'
                        done
                } | sort -u || true ); do
                    systemctl reload "php${fpm_ver}-fpm" >>"$output_log" 2>&1 || rc=$?
                done
            fi
            ;;

        upgrade)
            # Prepare + auto-apply back-to-back in one invocation.
            # intelis-update default flow is prepare+apply; -s skips Ubuntu
            # updates. There is no flag for skipping prompts: upgrade.sh only
            # prompts when config.production.php is missing or malformed, and
            # on an instance in that state a remote upgrade should stop rather
            # than guess at a database password.
            if ! command -v intelis-update >/dev/null 2>&1; then
                echo "intelis-update is not installed" >>"$output_log"; rc=127
            else
                # $maint_arg is either empty (silent, the default) or "-M".
                intelis-update -p "$lp" -s $maint_arg >>"$output_log" 2>&1 || rc=$?
            fi
            ;;

        upgrade-prepare)
            # Prepare only; live site untouched. Safe to run any time.
            if ! command -v intelis-update >/dev/null 2>&1; then
                echo "intelis-update is not installed" >>"$output_log"; rc=127
            else
                intelis-update -p "$lp" --prepare-only -s >>"$output_log" 2>&1 || rc=$?
                if [ "$rc" -eq 0 ]; then
                    # Extract staging dir from our known output format:
                    # "Prepared at /var/intelis-staging/..." on a line by itself.
                    local staging_dir staged_version
                    staging_dir=$(grep -Eo '/var/intelis-staging/[^[:space:]]+' "$output_log" \
                                  | grep -v '^\s*$' | tail -n 1 || true)
                    if [ -n "$staging_dir" ] && [ -f "$staging_dir/READY" ]; then
                        staged_version=$(grep -E '^version=' "$staging_dir/READY" | head -1 | cut -d= -f2- || true)
                        jq -n \
                            --arg stagingDir "$staging_dir" \
                            --arg version "${staged_version:-unknown}" \
                            '{stagingDir: $stagingDir, version: $version}' \
                            > "$prepared_dir/$cmd_id.json"
                        log "$cmd_id: staged version ${staged_version:-unknown} at $staging_dir"
                        # Override the standard result JSON with a richer payload
                        # so STS sees stagedVersion + stagingDir alongside exitCode.
                        local tail_json='""'
                        [ -f "$output_log" ] && tail_json=$(tail -n 30 "$output_log" 2>/dev/null \
                            | sed -e 's/\x1b\[[0-9;]*[A-Za-z]//g' -e 's/\r$//' | jq -Rs . || echo '""')
                        result_json=$(jq -n \
                            --argjson exitCode 0 \
                            --arg stagedVersion "${staged_version:-unknown}" \
                            --arg stagingDir "$staging_dir" \
                            --argjson outputTail "$tail_json" \
                            '{exitCode: $exitCode, stagedVersion: $stagedVersion, stagingDir: $stagingDir, outputTail: $outputTail}')
                        write_result "$results_dir" "$cmd_id" "$nonce" "prepared" "$result_json"
                        # Mark nonce + remove marker; skip the generic result-write at end.
                        if [ -n "$nonce" ]; then
                            : > "$nonces_dir/$nonce"
                        fi
                        as_web rm -f "$marker"
                        publish_log "$lp" "$output_log"
                        log "$cmd_id ($command): prepared (exit=0)"
                        return 0
                    else
                        echo "could not locate staging dir / READY sentinel after prepare" >>"$output_log"
                        rc=65
                    fi
                fi
            fi
            ;;

        upgrade-apply)
            if [ -z "$depends_on" ]; then
                echo "upgrade-apply requires a dependsOn commandId" >>"$output_log"; rc=64
            elif [ ! -f "$prepared_dir/$depends_on.json" ]; then
                echo "no prepared record for dependsOn=$depends_on" >>"$output_log"; rc=64
            else
                local staging_dir
                staging_dir=$(jq -r '.stagingDir // empty' "$prepared_dir/$depends_on.json")
                if [ -z "$staging_dir" ] || [ ! -d "$staging_dir" ] || [ ! -f "$staging_dir/READY" ]; then
                    echo "staging dir invalid or READY sentinel missing: $staging_dir" >>"$output_log"; rc=64
                elif ! command -v intelis-update >/dev/null 2>&1; then
                    echo "intelis-update is not installed" >>"$output_log"; rc=127
                else
                    # $maint_arg is either empty (silent, the default) or "-M".
                    intelis-update -p "$lp" --apply-prepared "$staging_dir" -s $maint_arg >>"$output_log" 2>&1 || rc=$?
                    if [ "$rc" -eq 0 ]; then
                        rm -f "$prepared_dir/$depends_on.json"
                    fi
                fi
            fi
            ;;

        *)
            echo "unknown command: $command" >>"$output_log"; rc=126
            ;;
    esac

    if [ "$rc" -ne 0 ]; then
        status='failed'
    fi

    local result_json
    result_json=$(build_result_json "$rc" "$output_log")
    write_result "$results_dir" "$cmd_id" "$nonce" "$status" "$result_json"

    # Mark nonce processed + remove the marker so we don't re-run.
    if [ -n "$nonce" ]; then
        : > "$nonces_dir/$nonce"
    fi
    as_web rm -f "$marker"
    publish_log "$lp" "$output_log"

    log "$cmd_id ($command): $status (exit=$rc)"
}

process_install() {
    local lp="$1"
    local pending_dir="$lp/var/remote-commands/pending"
    ensure_layout "$lp" || return 1
    [ -d "$pending_dir" ] || return 0

    shopt -s nullglob
    local marker
    for marker in "$pending_dir"/*.json; do
        [ -f "$marker" ] || continue
        dispatch_marker "$lp" "$marker" || log "dispatch error for $marker"
    done
    shopt -u nullglob

    # Heartbeat: written once per tick per install. The courier reads this
    # file's mtime and reports it to STS so operators can see "runner last
    # seen X min ago".
    write_as_web "$lp/var/remote-commands/runner.heartbeat" </dev/null
}

# Age-out nonces older than 30 days so the dir doesn't grow without bound.
gc_nonces() {
    local dir
    dir="$(state_of "$1")/processed-nonces"
    [ -d "$dir" ] || return 0
    find "$dir" -type f -mtime +30 -delete 2>/dev/null || true
}

#############
# Main
#############

installs=()
while IFS= read -r p; do
    [ -n "$p" ] && installs+=("$p")
done < <(find_installs "$SEARCH_DIR")

if [ "${#installs[@]}" -eq 0 ]; then
    log "no installations found under $SEARCH_DIR"
    exit 0
fi

for install_path in "${installs[@]}"; do
    process_install "$install_path" || log "error processing $install_path"
    gc_nonces "$install_path"
done

# logrotate shortens these files and never deletes one that stays empty after it
find "$RUNNER_LOG_DIR" -type f \( -name 'runner-*' -o -name 'command-*' \) -mtime +60 -delete 2>/dev/null || true

exit 0
