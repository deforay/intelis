#!/bin/bash

# To use this script:
# sudo wget -O /usr/local/bin/intelis-update https://raw.githubusercontent.com/deforay/intelis/master/scripts/upgrade.sh && sudo chmod +x /usr/local/bin/intelis-update
# sudo intelis-update
#
# After each upgrade that updates an instance, intelis-update replaces itself
# with the latest copy from GitHub, so the wget above is needed only once.
#
# Options:
#   -p PATH            Specify the LIS installation path (e.g., -p /var/www/intelis)
#   -A                 Auto-detect and update ALL intelis installations in /var/www
#   -i                 Interactive instance selection (use with -A to pick specific instances)
#   -s                 Skip Ubuntu system updates
#   -P, --prepare-only Run only the prepare phase: download + extract + validate into a
#                      staging directory, print the path, and exit 0. Safe to run
#                      anytime; no downtime, no apply.
#   -a, --apply-prepared <dir>
#                      Skip prepare and apply from an existing staging dir (must contain
#                      a READY sentinel). Ubuntu package updates are implicitly skipped
#                      in this mode since system_prep was presumably already done during
#                      the prepare invocation. MySQL/PHP/Apache checks still run.
#   -k, --keep-snapshots N
#                      Number of rollback snapshot generations to retain under
#                      /var/intelis-rollback/ (default: 3). Older snapshots are
#                      pruned after a successful apply run.
#   -R, --rollback     Restore the most recent pre-upgrade snapshot and stop.
#                      Code only: migrations run forward, so the restored release
#                      runs against the newer schema. Nothing else is performed.
#   -N, --no-snapshot  Skip the pre-upgrade rollback snapshot entirely. The
#                      snapshot hardlinks the whole install tree, which on a box
#                      with a very large or slow disk can cost more wall-clock
#                      than the rest of the upgrade put together. Without it a
#                      failed apply cannot be reverted with --rollback, so use it
#                      only where the instance is backed up by other means.
#                      Can be made the permanent default for one machine with
#                      SKIP_ROLLBACK_SNAPSHOT=yes in /etc/intelis/upgrade.conf.
#                      Deliberately NOT -S: -s already means "skip Ubuntu
#                      updates", both are booleans, and either one typed for the
#                      other parses cleanly and silently does the wrong thing —
#                      a full apt run nobody wanted, or an upgrade with no way
#                      back.
#
#   -M, --maintenance  Show a 503 "upgrade in progress" page to users during the
#                      apply window. Default is silent (no page shown), which is
#                      usually fine because most upgrades are small PHP/template
#                      changes that users don't notice. Use this flag when the
#                      upgrade changes composer.lock or runs DB migrations.
#
#   --fpm              Move this server from mod_php to PHP-FPM before the
#                      upgrade. Every site Apache serves is tested before and
#                      after the switch; if any of them stops working, Apache
#                      goes back to mod_php and the upgrade carries on there.
#                      Without --fpm the server keeps how it runs PHP now.
#
#   --php VERSION      Move this server to PHP VERSION (8.4 or 8.5) before the
#                      upgrade. It is the whole server: every site Apache
#                      serves moves with it. The sites are tested after the
#                      move. If they stop working, the server goes back to the
#                      PHP it ran, and the upgrade carries on there. Without
#                      --php an upgrade keeps PHP 8.4 or 8.5 as it is.
#
#   --prepare-only and --apply-prepared are mutually exclusive.
#
# Examples:
#   sudo intelis-update                          # Interactive single instance (prepare+apply)
#   sudo intelis-update -p /var/www/intelis      # Specific path
#   sudo intelis-update -A                       # Update all instances in /var/www
#   sudo intelis-update -A -i                    # Detect instances, pick which to update
#   sudo intelis-update --prepare-only           # Stage the update now; apply later
#   sudo intelis-update --apply-prepared /var/intelis-staging/20260422-120000-1234
#   sudo intelis-update -p /var/www/intelis --no-snapshot   # skip the rollback snapshot
#   sudo intelis-update --php 8.5                # move the server to PHP 8.5, then upgrade
#
# Run straight from the network, without installing it first:
#   sudo bash -c "$(wget -qO- https://intelis.app/up)"          # options go after the quotes
#   wget -qO- https://intelis.app/up | sudo bash -s -- -N -p /var/www/intelis
#
# A bare `... | sudo bash` has nowhere to put options: everything after `bash` is
# read as the script's own arguments only when `-s --` is there to say so. That
# is the case /etc/intelis/upgrade.conf exists for — a machine that always wants
# --no-snapshot can say so once in the file and then be upgraded by any of these
# forms without anyone having to remember a flag.

# Check if running as root
if [ "$EUID" -ne 0 ]; then
    echo "This script needs administrator rights. Run it again with sudo in front, for example: sudo intelis update"
    exit 1
fi

# One upgrade at a time. A second run copies files and rebuilds vendor/ under
# the first one's migrations, and the first then dies with an error that names
# neither run (seen on a production STS with two SSH sessions open). The lock
# is on fd 9 and goes with the process, so a killed run never leaves it behind;
# the jobs this script leaves running in the background close fd 9 so they do
# not hold it after the script ends.
UPGRADE_LOCK_FILE="/run/intelis-upgrade.lock"
exec 9>>"$UPGRADE_LOCK_FILE"
if ! flock -n 9; then
    _lock_holder=$(cat "$UPGRADE_LOCK_FILE" 2>/dev/null)
    echo "Another InteLIS upgrade is already running${_lock_holder:+ (${_lock_holder})}."
    echo "Wait for it to finish, then run this again."
    exit 1
fi
: >"$UPGRADE_LOCK_FILE"
echo "pid $$, started $(date +'%Y-%m-%d %H:%M:%S')" >>"$UPGRADE_LOCK_FILE"

# Download and update shared-functions.sh
# >>> intelis-loader: identical in every script, kept so by bin/build/check-shell-loaders.php
#
# The commit the scripts are downloaded from. raw.githubusercontent.com caches a
# branch URL for 5 minutes and ignores any query string, so a script fetched
# just after a push could be paired with the previous shared-functions.sh. A
# commit URL never changes, so every file fetched through it matches. The commit
# is read from GitHub's git endpoint (what `git ls-remote` uses), exported so
# the scripts this one starts use the same commit, and falls back to the branch
# name when GitHub cannot be reached.
intelis_resolve_scripts_ref() {
    [[ "${INTELIS_SCRIPTS_REF:-}" =~ ^[0-9a-f]{40}$ ]] && return 0
    local url="https://github.com/deforay/intelis.git/info/refs?service=git-upload-pack" sha=""
    if command -v curl >/dev/null 2>&1; then
        sha="$(curl -fsS --connect-timeout 5 --max-time 10 "$url" 2>/dev/null | grep -ao '[0-9a-f]\{40\} refs/heads/master' | head -n 1 | cut -c1-40 || true)"
    elif command -v wget >/dev/null 2>&1; then
        sha="$(wget -q -T 10 --max-redirect=0 -O - "$url" 2>/dev/null | grep -ao '[0-9a-f]\{40\} refs/heads/master' | head -n 1 | cut -c1-40 || true)"
    fi
    if [[ "$sha" =~ ^[0-9a-f]{40}$ ]]; then
        INTELIS_SCRIPTS_REF="$sha"
    else
        INTELIS_SCRIPTS_REF="master"
    fi
    export INTELIS_SCRIPTS_REF
}

# Stop when the shared-functions.sh just loaded is older than this script. That
# happens when the download failed and an old copy was left on the machine.
intelis_require_shared_fn_version() {
    local need="$1" have="${SHARED_FN_VERSION:-0}"
    [ "$have" -ge "$need" ] 2>/dev/null && return 0
    echo "shared-functions.sh at ${SHARED_FN_PATH:-/usr/local/lib/intelis/shared-functions.sh} is version ${have}. This script needs version ${need} or newer."
    echo "Check this machine's internet connection, then run the same command again. Nothing has been changed."
    exit 1
}
# Root sources shared-functions.sh, so it loads only a copy no other account
# could have changed: a regular file, not a link, owned by root and writable by
# root alone, in a folder that is the same. A sticky folder such as /tmp is
# accepted, as no other account can replace a file in it. It only looks: the
# doctor calls it in a mode that changes nothing. Every loader writes the copy
# through mktemp, so root's own copy is never group-writable. Run as any other
# account, a script runs with that account's rights alone, so there is nothing
# to check. Returns 1 when the copy is the problem, 2 when its folder is.
intelis_shared_fn_trusted() {
    local f="$1" dir bad
    [ "${EUID:-$(id -u)}" -eq 0 ] || return 0
    dir="$(dirname "$f")"
    [ ! -L "$dir" ] || return 2
    bad="$(find "$dir" -maxdepth 0 \( ! -user 0 -o \( ! -perm -1000 \( -perm -g+w -o -perm -o+w \) \) \) -print 2>/dev/null)" || return 2
    [ -z "$bad" ] || return 2
    { [ -f "$f" ] && [ ! -L "$f" ]; } || return 1
    bad="$(find "$f" -maxdepth 0 \( ! -user 0 -o -perm -g+w -o -perm -o+w \) -print 2>/dev/null)" || return 1
    [ -z "$bad" ]
}

# Stops a script before it loads a copy intelis_shared_fn_trusted refuses, and
# says what to fix: the copy, or the folder it is kept in.
intelis_require_trusted_shared_fn() {
    local rc=0 dir
    intelis_shared_fn_trusted "$1" || rc=$?
    [ "$rc" -eq 0 ] && return 0
    dir="$(dirname "$1")"
    if [ "$rc" -eq 2 ] && [ -L "$dir" ]; then
        echo "$dir is a link, so shared-functions.sh was not loaded from it: whoever controls where it points controls what root runs."
        echo "Replace the link with a folder of root's, then run the same command again with the internet connected:"
        echo "  sudo rm $dir && sudo mkdir -m 0755 $dir"
    elif [ "$rc" -eq 2 ]; then
        echo "$dir could have been changed by an account other than root, so shared-functions.sh was not loaded from it."
        echo "Make it root's, then run the same command again with the internet connected:"
        echo "  sudo chown root:root $dir && sudo chmod 0755 $dir"
    else
        echo "shared-functions.sh at $1 could have been changed by an account other than root, so it was not loaded."
        echo "Remove it, then run the same command again with the internet connected: sudo rm -f $1"
    fi
    exit 1
}
# <<< intelis-loader
intelis_resolve_scripts_ref

SHARED_FN_PATH="/usr/local/lib/intelis/shared-functions.sh"
SHARED_FN_URL="https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF}/scripts/shared-functions.sh"

mkdir -p "$(dirname "$SHARED_FN_PATH")"
# Root sources what is kept here: writable by root alone, whatever the umask
chmod go-w "$(dirname "$SHARED_FN_PATH")" 2>/dev/null || true

# wget on a normal Ubuntu box, curl where wget is absent. The official PHP
# images ship curl and not wget, so a Docker instance failed here on line one of
# every upgrade — including one triggered remotely from the STS, where the whole
# failure an operator saw was "wget: command not found".
if command -v wget >/dev/null 2>&1; then
    download_to() { wget -q -O "$1" "$2"; }
elif command -v curl >/dev/null 2>&1; then
    download_to() { curl -fsSL -o "$1" "$2"; }
else
    download_to() { return 1; }
fi

# Download to a temporary file and swap it in only once it looks like the real
# thing.
#
# Both `wget -O` and `curl -o` truncate the destination before the transfer
# starts, so downloading straight onto the installed copy destroys it the moment
# the network hiccups. The "do we still have one?" check below then finds a file
# that exists, is zero bytes, and sources without complaint — leaving every
# function undefined while the script walks on regardless.
#
# That reached a lab. A momentary blip against raw.githubusercontent.com emptied
# the file, and the operator was carried past a failed system check to an
# interactive "which instances do you want to update?" prompt, as root, with
# nothing defined behind it. The same command succeeded on the next attempt,
# which is precisely why it must not depend on the first one working.
fetch_shared_fn() {
    local dest="$1" url="$2" tmp
    tmp="$(mktemp "${dest}.XXXXXX" 2>/dev/null)" || return 1
    if download_to "$tmp" "$url" && [ -s "$tmp" ] && grep -q '^prepare_system()' "$tmp"; then
        mv -f "$tmp" "$dest"
        return 0
    fi
    rm -f "$tmp"
    return 1
}

if fetch_shared_fn "$SHARED_FN_PATH" "$SHARED_FN_URL"; then
    chmod +x "$SHARED_FN_PATH"
    echo "Downloaded shared-functions.sh."
else
    echo "Failed to download shared-functions.sh."
    if [ ! -f "$SHARED_FN_PATH" ]; then
        echo "shared-functions.sh missing. Cannot proceed."
        exit 1
    fi
    echo "Continuing with the copy already on this machine."
fi

intelis_require_trusted_shared_fn "$SHARED_FN_PATH"
# Source the shared functions
source "$SHARED_FN_PATH"
intelis_require_shared_fn_version 88

# Existing is not the same as usable: a copy left truncated by an older version
# of this script, or one that fails to parse, gets sourced without a murmur.
# Asking for a function it is known to define turns "everything is mysteriously
# not a command" into one clear line, before anything runs as root.
if ! declare -F prepare_system >/dev/null 2>&1; then
    echo "shared-functions.sh at $SHARED_FN_PATH is unusable (truncated or corrupt)."
    echo "Delete it and run this again: sudo rm -f $SHARED_FN_PATH"
    exit 1
fi

# Usable is not the same as current. A new upgrade.sh once ran against an old
# shared-functions.sh and died on "wait_with_progress: command not found" at the
# very end of an upgrade that had otherwise succeeded. Both files now come from
# the same commit (intelis_resolve_scripts_ref), and the
# intelis_require_shared_fn_version line above stops here, before anything is
# touched, when only an older copy was available.

# Belt-and-suspenders: whatever happens — normal completion, an ERR-trap abort, or
# an explicit early exit — make sure MySQL is running before we leave. The MySQL
# config rewrite restarts the server and can occasionally leave it down (a bad/
# removed option, OOM, or a package upgrade restarting it badly), and the LIS is
# useless without the DB. ensure_mysql_running is a no-op when MySQL is already up.
on_exit_restore_mysql() {
    local rc=$?
    trap - EXIT ERR
    ensure_mysql_running "/etc/mysql/mysql.conf.d/mysqld.cnf" || true
    exit "$rc"
}
trap on_exit_restore_mysql EXIT


prepare_system


DEFAULT_LIS_PATH_INTELIS="/var/www/intelis"
LEGACY_LIS_PATH_VLSM="/var/www/vlsm"

resolve_lis_path() {
    local provided="$1"

    # If user provided (-p or prompt) → always use that
    if [ -n "$provided" ]; then
        echo "$(to_absolute_path "$provided")"
        return 0
    fi

    # Otherwise: prefer new default, else fallback to legacy
    if [ -d "$DEFAULT_LIS_PATH_INTELIS" ]; then
        echo "$DEFAULT_LIS_PATH_INTELIS"
    elif [ -d "$LEGACY_LIS_PATH_VLSM" ]; then
        echo "$LEGACY_LIS_PATH_VLSM"
    else
        # Neither exists — still return new default, validation will catch it
        echo "$DEFAULT_LIS_PATH_INTELIS"
    fi
}

# Detect all valid intelis installations in a directory
detect_intelis_installations() {
    local search_dir="${1:-/var/www}"
    local found_paths=()

    for dir in "$search_dir"/*/; do
        [ -d "$dir" ] || continue
        # Remove trailing slash for cleaner paths
        dir="${dir%/}"
        # Skip the copies setup keeps when it replaces an installation
        # (<folder>-YYYYMMDD-HHMMSS). They look like installations and point at
        # the live database, so -A would upgrade them and run their
        # migrations against it.
        if [[ "$(basename "$dir")" =~ -[0-9]{8}-[0-9]{6}$ ]]; then
            continue
        fi
        if is_valid_application_path "$dir"; then
            found_paths+=("$dir")
        fi
    done

    printf '%s\n' "${found_paths[@]}"
}

# Initialize flags
skip_ubuntu_updates=false
rollback_only=false

# Declared here rather than beside the snapshot helpers: rollback mode runs
# early, before any system work, and needs to know where to look.
ROLLBACK_BASE_DIR="/var/intelis-rollback"

# Per-machine upgrade preferences. Some boxes have a disk slow enough that
# hardlinking the install tree costs more than every other phase combined, and
# an operator should not have to remember a flag on every run to avoid it.
# Only the keys read below are honoured; anything else in the file is ignored.
UPGRADE_CONF_FILE="/etc/intelis/upgrade.conf"
skip_snapshot=false
if [ -f "$UPGRADE_CONF_FILE" ]; then
    _conf_skip=$(grep -E '^[[:space:]]*SKIP_ROLLBACK_SNAPSHOT[[:space:]]*=' "$UPGRADE_CONF_FILE" 2>/dev/null |
        tail -n1 | cut -d= -f2- | tr -d '"'"'"' \t\r' | tr '[:upper:]' '[:lower:]')
    case "$_conf_skip" in
        yes | true | 1) skip_snapshot=true ;;
    esac
    unset _conf_skip
fi
auto_detect=false
interactive_select=false
prepare_only=false
apply_prepared_dir=""
# Maintenance mode is OFF by default — most upgrades are small enough that users
# notice nothing. Pass --maintenance / -M to show a 503 page during the apply
# window (recommended when the upgrade changes composer.lock or runs migrations).
show_maintenance=false
lis_path=""
declare -a lis_paths=()

log_file="/tmp/intelis-upgrade-$(date +'%Y%m%d-%H%M%S').log"

# Wall clock for the whole run, taken before anything is fetched or built so the
# total covers the download and staging an operator is also waiting through, not
# just the per-instance work.
upgrade_started_at=$(date +%s)

# --fpm: move the server from mod_php to PHP-FPM. Long option only.
move_to_fpm=false

# --php VERSION: move the server to that PHP. Long option only.
requested_php_version=""

# Pre-process long options into short equivalents so getopts can handle them.
# Supported long options:
#   --prepare-only        -> -P
#   --apply-prepared DIR  -> -a DIR
#   --rollback            -> -R
#   --no-snapshot         -> -N
declare -a _rewritten_args=()
while [ $# -gt 0 ]; do
    case "$1" in
        --prepare-only)
            _rewritten_args+=("-P")
            shift
            ;;
        --rollback)
            _rewritten_args+=("-R")
            shift
            ;;
        --no-snapshot | --skip-snapshot)
            _rewritten_args+=("-N")
            shift
            ;;
        --apply-prepared)
            _rewritten_args+=("-a")
            if [ $# -lt 2 ]; then
                echo "Error: --apply-prepared requires a directory argument" >&2
                exit 2
            fi
            _rewritten_args+=("$2")
            shift 2
            ;;
        --apply-prepared=*)
            _rewritten_args+=("-a")
            _rewritten_args+=("${1#--apply-prepared=}")
            shift
            ;;
        --keep-snapshots)
            _rewritten_args+=("-k")
            if [ $# -lt 2 ]; then
                echo "Error: --keep-snapshots requires a number argument" >&2
                exit 2
            fi
            _rewritten_args+=("$2")
            shift 2
            ;;
        --keep-snapshots=*)
            _rewritten_args+=("-k")
            _rewritten_args+=("${1#--keep-snapshots=}")
            shift
            ;;
        --maintenance)
            _rewritten_args+=("-M")
            shift
            ;;
        --fpm)
            move_to_fpm=true
            shift
            ;;
        --php | --php=*)
            if [ "$1" = "--php" ]; then
                if [ $# -lt 2 ]; then
                    echo "Error: --php needs a version, for example: --php 8.5" >&2
                    exit 2
                fi
                requested_php_version="$2"
                shift 2
            else
                requested_php_version="${1#--php=}"
                shift
            fi
            if [[ ! "$requested_php_version" =~ ^8\.[45]$ ]]; then
                echo "Error: --php takes 8.4 or 8.5 (got '${requested_php_version}')." >&2
                exit 2
            fi
            ;;
        --)
            _rewritten_args+=("$@")
            break
            ;;
        *)
            _rewritten_args+=("$1")
            shift
            ;;
    esac
done
set -- "${_rewritten_args[@]}"

# Parse command-line options
while getopts ":sAiPp:a:k:MRN" opt; do
    case $opt in
    s) skip_ubuntu_updates=true ;;
    A) auto_detect=true ;;
    i) interactive_select=true ;;
    p) lis_path="$OPTARG" ;;
    P) prepare_only=true ;;
    a) apply_prepared_dir="$OPTARG" ;;
    k)
        if ! [[ "$OPTARG" =~ ^[0-9]+$ ]]; then
            echo "Error: --keep-snapshots must be a non-negative integer (got '${OPTARG}')" >&2
            exit 2
        fi
        ROLLBACK_KEEP="$OPTARG"
        ;;
    M) show_maintenance=true ;;
    R) rollback_only=true ;;
    N) skip_snapshot=true ;;
    \?)
        # Say so rather than continuing with an option the caller believed was
        # doing something. The runner passed -b for years — documented in this
        # header as the non-interactive flag, never implemented, silently
        # dropped on every remote upgrade.
        echo "Error: unknown option -${OPTARG}" >&2
        exit 2
        ;;
    :)
        echo "Error: option -${OPTARG} requires a value" >&2
        exit 2
        ;;
    esac
done

# Mutually exclusive check
if [ "$prepare_only" = true ] && [ -n "$apply_prepared_dir" ]; then
    echo "Error: --prepare-only and --apply-prepared are mutually exclusive." >&2
    exit 2
fi

if [ "$rollback_only" = true ] && [ -n "$requested_php_version" ]; then
    echo "Error: --php does not work with --rollback. A rollback restores the code only." >&2
    exit 2
fi

# --apply-prepared implies skipping Ubuntu system updates (system_prep already ran
# during the prepare invocation). MySQL/PHP/Apache checks still execute.
if [ -n "$apply_prepared_dir" ]; then
    skip_ubuntu_updates=true
fi

# Error trap
trap 'error_handling "${BASH_COMMAND}" "$LINENO" "$?"' ERR

# Function to update configuration
update_configuration() {
    local mysql_root_password=""

    print warning "The database settings in ${config_file} are missing. Setup needs them again."
    ui_note "Enter the MySQL root password for this machine." \
        "If you do not know it, ask the person who installed InteLIS."
    # Asked once: this password already exists and is being recalled. Checked
    # against MySQL straight away, so a typo is re-asked here instead of
    # failing at the database check later. `mysqladmin ping` cannot do this
    # check, because it exits 0 on a wrong password.
    while :; do
        if ! ask_password mysql_root_password "MySQL root password" ""; then
            mysql_root_password=""
            print warning "No terminal to ask on. Continuing without a MySQL password."
            break
        fi
        if ! mysqladmin ping >/dev/null 2>&1; then
            print info "MySQL is not running, so the password is checked at the database step."
            break
        fi
        if mysql -u root -p"$mysql_root_password" -e 'SELECT 1' >/dev/null 2>&1; then
            print success "MySQL accepted the password."
            break
        fi
        print error "MySQL rejected this password. Type it again."
    done

    # Escape password for sed replacement and PHP single-quoted strings
    escaped_mysql_root_password=$(escape_php_string_for_sed "${mysql_root_password}")

    # Update database configurations in config.production.php
    as_web_user sed -i "s|\$systemConfig\['database'\]\['host'\]\s*=.*|\$systemConfig['database']['host'] = 'localhost';|" "${config_file}"
    as_web_user sed -i "s|\$systemConfig\['database'\]\['username'\]\s*=.*|\$systemConfig['database']['username'] = 'root';|" "${config_file}"
    as_web_user sed -i "s|\$systemConfig\['database'\]\['password'\]\s*=.*|\$systemConfig['database']['password'] = '$escaped_mysql_root_password';|" "${config_file}"

    # Prompt for Remote STS URL
    ui_note "The STS is the central server this lab sends its results to." \
        "Type its full address, starting with https://" \
        "If you do not know it, ask the national programme." \
        "To set up syncing later, leave it blank and press enter."
    ask_text remote_sts_url "" "STS address" "" "https://sts.example.org"
    remote_sts_url="${remote_sts_url%/}"
    if [ -n "$remote_sts_url" ] && [[ "$remote_sts_url" != http://* && "$remote_sts_url" != https://* ]]; then
        remote_sts_url="https://${remote_sts_url}"
        print info "Using ${remote_sts_url}"
    fi

    # Update config.production.php with Remote STS URL if provided
    if [ -z "$remote_sts_url" ]; then
        print info "No STS address given. Syncing is not set up."
    else
        as_web_user sed -i "s|\$systemConfig\['remoteURL'\]\s*=\s*'.*';|\$systemConfig['remoteURL'] = '$remote_sts_url';|" "${config_file}"

        # A machine that resolves its own STS to itself will sync to itself and
        # report success while nothing leaves the building. That is exactly what
        # a wrong answer at setup's domain prompt produces, so check for it here
        # too — this is the point at which the STS address is actually known.
        _sts_host="$(normalize_hostname_input "$remote_sts_url")"
        if [ -n "$_sts_host" ] && hosts_file_shadows "$_sts_host"; then
            print error "/etc/hosts points ${_sts_host} at this machine."
            print error "Syncing cannot work. This machine sends its results to itself."
            print info "Remove the '${_sts_host}' line from /etc/hosts, then run: intelis check"
            log_action "STS host ${_sts_host} is shadowed by /etc/hosts"
        fi
        unset _sts_host
    fi

    print success "Saved the database settings in ${config_file}."
}

ensure_cache_di_true() {
    local file="$1"
    [ -f "$file" ] || { echo "config not found: $file" >&2; return 1; }

    # Ask PHP what the current value is (or if it's missing)
    local state
    # As www-data, which can change this file: root must not run what is in it
    # shellcheck disable=SC2016
    state=$(as_web_user php -r '
        $c = require $argv[1];
        if (!is_array($c)) { echo "ERR"; exit(0); }
        if (!isset($c["system"]["cache_di"])) { echo "MISSING"; exit(0); }
        echo $c["system"]["cache_di"] ? "TRUE" : "FALSE";
    ' "$file" 2>/dev/null)

    case "$state" in
        TRUE)
            echo "cache_di already true"
            ;;
        FALSE)
            echo "Setting cache_di=true (was false)"
            as_web_user cp "$file" "$file.bak.$(date +%Y%m%d%H%M%S)"
            # Flip only the specific assignment; tolerate whitespace
            as_web_user sed -i -E -e "s|(\['system'\]\['cache_di'\]\s*=\s*)false\s*;|\1true;|g" \
                -e "s|('cache_di'\s*=>\s*)false|\1true|" "$file"
            ;;
        MISSING)
            echo "Adding cache_di=true (missing)"
            as_web_user cp "$file" "$file.bak.$(date +%Y%m%d%H%M%S)"
            # Insert just before 'return $systemConfig;'. If not found, append.
            # shellcheck disable=SC2016
            as_web_user sh -c 'awk -v ins="$2" "$3" "$1" >"$1.tmp" && mv "$1.tmp" "$1"' sh "$file" \
                "\$systemConfig['system']['cache_di'] = true;" '
                BEGIN{done=0}
                /^[[:space:]]*return[[:space:]]+\$systemConfig[[:space:]]*;/{ if(!done){print ins; done=1} }
                { print }
                END{ if(!done) print ins }
            '
            ;;
        *)
            echo "Could not evaluate config via PHP; skipping change" >&2
            return 2
            ;;
    esac
}


# Relocate a legacy top-level directory into var/. If source doesn't exist →
# silently skip, which is the case on every instance that has already been
# migrated by an earlier upgrade.
#
# Source and destination are both inside the install, so they are on the same
# filesystem in every deployment we ship: a rename is then O(1) regardless of
# how many files are underneath, where the copy-then-delete this used to always
# do is O(files) twice over. On a lab with a large audit-trail that was the
# difference between an instant migration and half an hour of the upgrade. The
# rsync path is kept for the cases rename genuinely cannot handle — a
# destination that already has content, or a bind-mount / separate volume under
# var/ — and detected by letting mv fail rather than by guessing at device ids.
move_dir_fully() {
    local src="$1"
    local dst="$2"

    [ -d "$src" ] || return 0  # silently skip if missing

    # Its place in the installation, for own_inside
    local rel="${dst#"${lis_path%/}"/}"

    # The new name leads back to the old folder: there is one copy, and it stays.
    local src_real dst_real
    src_real="$(readlink -f "$src")"
    dst_real="$(readlink -f "$dst" 2>/dev/null || true)"
    case "${dst_real}/" in "${src_real}/"*) return 0 ;; esac

    # A link, there or just below: the operator's, or one www-data put there. It
    # stays a link, and only www-data writes through it.
    if [ -L "$dst" ] || [ -L "$(dirname "$dst")" ] ||
        [ -n "$(find "$dst" -maxdepth 2 -type l -print 2>/dev/null | head -n 1)" ]; then
        if [ "$(basename "$dst")" != audit-trail ] &&
            (cd / && runuser -u www-data -- rsync -a --keep-dirlinks "$src"/ "$dst"/) >/dev/null 2>&1; then
            rm -rf "$src"
        else
            print warning "Part of ${src} could not be moved to ${dst}. Nothing was lost. The next update tries again."
            log_action "Left ${src} in place: ${dst} has a link, and www-data could not copy to it"
        fi
        return 0
    fi

    local renamed=false
    if [ ! -e "$dst" ]; then
        mkdir -p "$(dirname "$dst")"
        if mv -T "$src" "$dst" 2>/dev/null; then
            renamed=true
        fi
    fi

    if [ "$renamed" = false ]; then
        mkdir -p "$dst"
        if [ "$(basename "$dst")" = audit-trail ]; then
            # History is never overwritten or dropped. What the new folder lacks
            # is added to it, and the old folder is kept beside it.
            if [ -n "$(find "$src" -type f ! -name .gitkeep ! -name .hgkeep -print -quit)" ]; then
                own_inside "$lis_path" once "$rel" 2>/dev/null
                if ! audit_trail_add "$src" "$dst" >/dev/null 2>&1 ||
                    ! mv -T "$src" "${dst}-older-copy-$(date +%Y%m%d-%H%M%S)"; then
                    print warning "Part of the audit trail is still in ${src}. Nothing was lost. The next update tries again."
                    log_action "Audit trail left in ${src}: it could not be moved to ${dst}"
                    return 0
                fi
            fi
        else
            # Copy everything safely (preserve perms/ownerships)
            if ! rsync -a "$src"/ "$dst"/ >/dev/null 2>&1; then
                print warning "Part of ${src} could not be moved to ${dst}. Nothing was lost. The next update tries again."
                log_action "Left ${src} in place: it could not be copied to ${dst}"
                return 0
            fi
        fi
        # Remove the original directory entirely
        rm -rf "$src"
    fi

    # Ensure destination stays tracked
    own_inside "$lis_path" once "$rel" 2>/dev/null
    as_web_user touch "$dst/.hgkeep" 2>/dev/null || true

    # Only fix up ownership on the tree we actually copied. A rename preserves
    # every inode's owner and mode untouched, so walking it would be a second
    # full pass over the same audit-trail the rename just avoided — and the
    # files were already www-data's, because the running app is what wrote them.
    if [ "$renamed" = false ]; then
        own_inside "$lis_path" recursive "$rel" 2>/dev/null
        as_web_user chmod -R u=rwX,g=rX,o= "$dst" 2>/dev/null || true
    else
        as_web_user chmod u=rwX,g=rX,o= "$dst" 2>/dev/null || true
    fi
}



# Save the current trap settings
current_trap=$(trap -p ERR)

# Disable the error trap temporarily
trap - ERR

# Handle path resolution based on mode
if [ "$auto_detect" = true ]; then
    # Warn if -p was also specified
    if [ -n "$lis_path" ]; then
        print warning "-A is set, so -p ${lis_path} is ignored."
    fi
    # Auto-detect mode: scan /var/www for all valid installations
    print info "Looking for InteLIS installations in /var/www..."
    mapfile -t detected_paths < <(detect_intelis_installations /var/www)

    if [ ${#detected_paths[@]} -eq 0 ]; then
        print error "No InteLIS installation found in /var/www."
        print info "If InteLIS is in another folder, run: sudo intelis update -p <folder>"
        log_action "Auto-detect found no valid installations"
        exit 1
    fi

    echo ""
    print info "Found ${#detected_paths[@]} installation(s):"

    if [ "$interactive_select" = true ]; then
        # ask_multi lists the instances itself — numbered when it is asking in
        # plain text, as a checklist where gum is installed — so printing them
        # here as well would show the same list twice.
        mapfile -t lis_paths < <(ask_multi "Which instances should be updated?" "${detected_paths[@]}")

        if [ ${#lis_paths[@]} -eq 0 ]; then
            print error "No installation was selected. Run the upgrade again and select at least one."
            exit 1
        fi
    else
        for i in "${!detected_paths[@]}"; do
            echo "  $((i + 1))) ${detected_paths[$i]}"
        done
        echo ""
        # Non-interactive: use all detected instances
        lis_paths=("${detected_paths[@]}")
    fi

    print info "Updating ${#lis_paths[@]} installation(s):"
    for p in "${lis_paths[@]}"; do
        print info "  - $p"
    done
    log_action "Selected ${#lis_paths[@]} installations for update: ${lis_paths[*]}"
elif [ -n "$lis_path" ]; then
    # Single path provided via -p flag
    lis_path="$(resolve_lis_path "$lis_path")"
    if ! is_valid_application_path "$lis_path"; then
        print error "${lis_path} is not an InteLIS installation."
        print info "An InteLIS installation has configs/config.production.php and a public folder."
        print info "Check the folder, then run the upgrade again."
        log_action "Invalid LIS path specified: $lis_path"
        exit 1
    fi
    lis_paths=("$lis_path")
    print info "Updating InteLIS in ${lis_path}"
    log_action "LIS path is set to ${lis_path}"
else
    # Interactive prompt for path. The old prompt timed out after 60 seconds
    # and took the default, so an operator who looked away came back to a
    # decision already made. A wrong folder is now re-asked with the fix named.
    # With no terminal, ask_text returns the default straight away, as before.
    _default_lis_path="$(resolve_lis_path "")"
    ui_note "The folder where InteLIS is installed on this machine." \
        "To keep the suggested folder, press enter." \
        "To use another folder, type its full path."
    while :; do
        ask_text lis_path "$_default_lis_path" "Installation folder" "" "$_default_lis_path"
        lis_path="$(resolve_lis_path "$lis_path")"
        is_valid_application_path "$lis_path" && break
        print error "${lis_path} is not an InteLIS installation."
        print info "An InteLIS installation has configs/config.production.php and a public folder."
        if ! ui_interactive; then
            log_action "Invalid LIS path specified: $lis_path"
            exit 1
        fi
        mapfile -t _found_paths < <(detect_intelis_installations /var/www)
        if [ ${#_found_paths[@]} -gt 0 ]; then
            print info "InteLIS is installed in: ${_found_paths[*]}"
        fi
        log_action "Invalid LIS path entered: $lis_path"
    done
    unset _default_lis_path _found_paths
    lis_paths=("$lis_path")
    print info "Updating InteLIS in ${lis_path}"
    log_action "LIS path is set to ${lis_path}"
fi

# A lab closed by "intelis move" now lives on another machine. An update would
# start its scheduled jobs again, and the same lab would sync from two places.
declare -a open_paths=()
for p in "${lis_paths[@]}"; do
    if lab_is_moving "$p"; then
        print warning "${p} is closed because the lab moved to another machine, so it is not updated."
        print info "To use it on this machine again, run: sudo intelis move --cancel"
        log_action "Skipped ${p}: closed for a move"
    else
        open_paths+=("$p")
    fi
done
[ ${#open_paths[@]} -gt 0 ] || exit 1
lis_paths=("${open_paths[@]}")

# For single-instance mode, set lis_path for backward compatibility with existing code
if [ ${#lis_paths[@]} -eq 1 ]; then
    lis_path="${lis_paths[0]}"
fi

# Restore the previous error trap
eval "$current_trap"

# Paths excluded from rollback snapshot/restore. User-data and ephemeral dirs
# aren't touched by the apply phase, so snapshotting them just burns stat()
# time on big installs — and restoring with --delete over them would nuke
# uploads created between snapshot and failure.
#
# The legacy pre-var/ locations are excluded for the same reason var/ is. On an
# instance that has not been migrated yet they hold exactly the same content —
# an audit-trail is one file per sample, so a long-running lab has hundreds of
# thousands of them — and hardlinking that tree was costing more wall-clock than
# every other phase of the upgrade combined. The apply phase never rewrites
# their contents; it relocates the directories, and the data itself lands under
# var/, which a restore leaves alone either way.
ROLLBACK_EXCLUDES=(
    --exclude 'public/temporary/'
    --exclude 'public/files/'
    --exclude 'public/uploads/'
    --exclude 'var/'
    --exclude 'vendor/'
    --exclude 'logs/'
    --exclude 'audit-trail/'
    --exclude 'cache/'
    --exclude 'metadata/'
)

# create_rollback_snapshot — hardlink snapshot of $lp. Echoes snapshot path on
# stdout; all informational output goes to stderr so callers can capture cleanly.
create_rollback_snapshot() {
    local lp="$1"
    local ts="$2"   # shared timestamp so snapshots for same run cluster together
    local snap_dir="${ROLLBACK_BASE_DIR}/${ts}/$(basename "$lp")"

    # Opted out for this run (-N) or permanently for this machine
    # (SKIP_ROLLBACK_SNAPSHOT in /etc/intelis/upgrade.conf). Say so loudly:
    # without a snapshot a failed apply cannot be reverted with --rollback, and
    # an operator reading the log later should not have to guess why there is
    # nothing to restore.
    if [ "${skip_snapshot:-false}" = true ]; then
        print warning "No rollback snapshot (--no-snapshot). If the upgrade fails, it cannot be undone." >&2
        log_action "Rollback snapshot skipped for ${lp} (--no-snapshot)"
        return 0
    fi
    mkdir -p "$snap_dir" >&2

    # --link-dest makes this near-zero-disk: unchanged files become hardlinks.
    #
    # But a hardlink cannot cross a filesystem, and when it can't rsync does not
    # fail — it silently copies the bytes instead. That is the difference between
    # a snapshot that costs seconds and nothing, and one that costs half an hour
    # and a full duplicate of the install every time an upgrade runs. Nothing
    # said so, which is how an instance ends up with several GB of rollback
    # snapshots and an operator with no idea which phase to look at.
    local snap_dev live_dev
    snap_dev=$(stat -c %d "${ROLLBACK_BASE_DIR}" 2>/dev/null || echo "")
    live_dev=$(stat -c %d "$lp" 2>/dev/null || echo "")
    if [ -n "$snap_dev" ] && [ -n "$live_dev" ] && [ "$snap_dev" != "$live_dev" ]; then
        print warning "${ROLLBACK_BASE_DIR} is on a different filesystem than ${lp}." >&2
        print warning "  Snapshots cannot be hardlinked across it, so this is a full copy of the install" >&2
        print warning "  on every upgrade. Skip it with --no-snapshot, or set SKIP_ROLLBACK_SNAPSHOT=yes" >&2
        print warning "  in ${UPGRADE_CONF_FILE} to make that permanent on this machine." >&2
        log_action "Rollback snapshot for ${lp} is a cross-filesystem copy (no hardlinks possible)"
    fi

    if rsync -a "${ROLLBACK_EXCLUDES[@]}" --link-dest="$lp" "$lp/" "$snap_dir/" >/dev/null 2>&1; then
        print info "Rollback snapshot created at ${snap_dir}" >&2
        echo "$snap_dir"
        return 0
    fi
    print warning "Could not take a rollback snapshot of ${lp}. Continuing. If the upgrade fails, it cannot be undone." >&2
    return 1
}

# restore_rollback_snapshot — rsync a snapshot back over lis_path. Uses --delete
# so files added by the failed apply get removed. Excludes must match the
# snapshot so --delete doesn't wipe user-data dirs that were never snapshotted.
restore_rollback_snapshot() {
    local lp="$1"
    local snap="$2"
    if [ -z "$snap" ] || [ ! -d "$snap" ]; then
        print error "No usable snapshot to restore for ${lp}"
        return 1
    fi
    print warning "Restoring ${lp} from snapshot ${snap}"
    log_action "Restoring ${lp} from rollback snapshot ${snap}"
    rsync -a --delete "${ROLLBACK_EXCLUDES[@]}" "$snap/" "$lp/" >/dev/null 2>&1 || {
        print error "Rollback rsync failed for ${lp}"
        return 1
    }
    chown -R www-data:www-data "$lp" 2>/dev/null || true

    # vendor/ is excluded from snapshot to save disk/stat time. Rebuild it from
    # the restored (old) composer.lock so PHP autoloading matches the rolled-back
    # code. Wipe first so leftover new-version packages can't shadow old ones.
    if [ -f "${lp}/composer.lock" ]; then
        print info "Rebuilding vendor/ from snapshot composer.lock..."
        rm -rf "${lp}/vendor"
        if (cd "$lp" && wwwdata_composer install --no-scripts --prefer-dist --no-dev --no-interaction); then
            (cd "$lp" && wwwdata_composer dump-autoload -o --no-interaction) || true
            chown -R www-data:www-data "${lp}/vendor" 2>/dev/null || true
            print success "vendor/ rebuilt from snapshot composer.lock"
        else
            print error "composer install failed during rollback; vendor/ is missing"
            log_action "Rollback composer install failed for ${lp}"
            return 1
        fi
    fi

    print success "Rollback complete for ${lp}"
    return 0
}

# prune_rollback_snapshots — delete all but the ROLLBACK_KEEP most recent
# timestamped snapshot dirs under ROLLBACK_BASE_DIR. Called after a successful
# apply run so operators still have the latest N generations (including the
# one just created) available for manual recovery.
prune_rollback_snapshots() {
    local keep="${ROLLBACK_KEEP:-3}"
    [ -d "$ROLLBACK_BASE_DIR" ] || return 0

    local -a snap_dirs=()
    local d
    while IFS= read -r d; do
        [ -d "$d" ] || continue
        local base
        base="$(basename "$d")"
        # Only prune dirs matching the timestamp format used by apply_run_ts
        [[ "$base" =~ ^[0-9]{8}-[0-9]{6}$ ]] || continue
        snap_dirs+=("$d")
    done < <(find "$ROLLBACK_BASE_DIR" -mindepth 1 -maxdepth 1 -type d 2>/dev/null | sort -r)

    local total="${#snap_dirs[@]}"
    if [ "$total" -le "$keep" ]; then
        return 0
    fi

    local pruned=0
    local i
    for (( i=keep; i<total; i++ )); do
        if rm -rf "${snap_dirs[$i]}" 2>/dev/null; then
            pruned=$((pruned + 1))
        fi
    done

    if [ "$pruned" -gt 0 ]; then
        print info "Pruned ${pruned} old rollback snapshot(s); kept the ${keep} most recent"
        log_action "Pruned ${pruned} rollback snapshots under ${ROLLBACK_BASE_DIR} (kept ${keep})"
    fi
}

# prune_staging_dirs — delete staging directories left behind by earlier runs.
#
# prepare_phase makes a fresh /var/intelis-staging/<timestamp>-<pid> on every
# invocation and nothing has ever removed one. Each holds an extracted master
# tree plus an extracted vendor — roughly 1.2GB — so a lab that has upgraded a
# dozen times is carrying a dozen copies of releases it stopped running months
# ago, on the same disk the preflight then refuses to start on for want of 2GB.
#
# The most recent is kept because --prepare-only exists precisely so that an
# operator can stage now and apply later, and this runs at the end of a run that
# may have been exactly that. The one this run is using is never removed.
prune_staging_dirs() {
    local keep="${STAGING_KEEP:-1}"
    [ -d "$STAGING_BASE_DIR" ] || return 0

    # The release this run applies is never removed: with --apply-prepared it
    # need not be the newest, and root's commands are refreshed from it later.
    # It still counts toward the ones kept.
    local active=""
    [ -n "${staging_dir:-}" ] && active="$(cd "$staging_dir" 2>/dev/null && pwd -P)"

    local -a stage_dirs=()
    local d base
    while IFS= read -r d; do
        [ -d "$d" ] || continue
        base="$(basename "$d")"
        # Only the <YYYYmmdd-HHMMSS>-<pid> layout prepare_phase creates. Anything
        # else under here was put there by a person, and is theirs to remove.
        [[ "$base" =~ ^[0-9]{8}-[0-9]{6}-[0-9]+$ ]] || continue
        stage_dirs+=("$d")
    done < <(find "$STAGING_BASE_DIR" -mindepth 1 -maxdepth 1 -type d 2>/dev/null | sort -r)

    local total="${#stage_dirs[@]}"
    [ "$total" -gt "$keep" ] || return 0

    local pruned=0 freed_kb=0 kb i
    for (( i=keep; i<total; i++ )); do
        [ -n "$active" ] && [ "$(cd "${stage_dirs[$i]}" 2>/dev/null && pwd -P)" = "$active" ] && continue
        kb=$(du -sk "${stage_dirs[$i]}" 2>/dev/null | awk '{print $1}')
        if rm -rf "${stage_dirs[$i]}" 2>/dev/null; then
            pruned=$((pruned + 1))
            [[ "$kb" =~ ^[0-9]+$ ]] && freed_kb=$((freed_kb + kb))
        fi
    done

    if [ "$pruned" -gt 0 ]; then
        print info "Pruned ${pruned} old staging dir(s) under ${STAGING_BASE_DIR}, freeing $((freed_kb / 1024))MB"
        log_action "Pruned ${pruned} staging dirs under ${STAGING_BASE_DIR} (freed ${freed_kb}KB, kept ${keep})"
    fi
}

# --- Rollback mode -----------------------------------------------------------
#
# Restores the most recent snapshot taken before an apply. The machinery already
# existed and ran automatically when an apply failed; it had no way to be asked
# for afterwards, so a lab that discovered a problem an hour later had no route
# back short of a site visit and a manual rsync.
#
# What this does NOT undo is the database. Migrations run forward only — of 62
# migration files, 3 have anything resembling a down path — so restoring the
# code puts the previous release against a schema it has already been migrated
# past. That is usually survivable and occasionally not, which is why this says
# so out loud rather than presenting itself as an undo button.
if [ "$rollback_only" = true ]; then
    print header "Rollback"

    for lp in "${lis_paths[@]}"; do
        latest_snap=""
        if [ -d "$ROLLBACK_BASE_DIR" ]; then
            latest_snap=$(find "$ROLLBACK_BASE_DIR" -mindepth 2 -maxdepth 2 -type d \
                -name "$(basename "$lp")" 2>/dev/null | sort -r | head -1)
        fi

        if [ -z "$latest_snap" ]; then
            print error "No rollback snapshot found for ${lp} under ${ROLLBACK_BASE_DIR}"
            print info  "An upgrade takes a snapshot before it changes files. No upgrade has run here yet, so there is nothing to go back to."
            exit 1
        fi

        print info "Most recent snapshot: ${latest_snap}"
        print warning "The database is NOT rolled back. Migrations only run forward, so the"
        print warning "restored code runs against the newer database structure."

        if restore_rollback_snapshot "$lp" "$latest_snap"; then
            restart_service apache >/dev/null 2>&1 || true
            print success "Rolled back ${lp}"
            log_action "Manual rollback of ${lp} from ${latest_snap}"
        else
            print error "Rollback failed for ${lp}"
            log_action "Manual rollback FAILED for ${lp}"
            exit 1
        fi
    done

    exit 0
fi


# Check for MySQL
if ! command -v mysql &>/dev/null; then
    print error "MySQL is not installed. Install InteLIS with the setup script first."
    log_action "MySQL is not installed. Please first run the setup script."
    exit 1
fi

# Clean up vim swap files and setup MySQL config (use first instance for config)
first_lis_path="${lis_paths[0]}"

# tick_while_running <message> <pid> — a spinner with elapsed time for a step
# that would otherwise print nothing, so a slow step is visibly slow instead of
# looking hung. It only watches: the caller still waits on the pid, so the exit
# status is not lost (wait_with_progress reaps it and throws it away). Prints
# nothing when stdout is not a terminal.
tick_while_running() {
    local message="$1" pid="$2" started frames='|/-\' i=0
    [ -t 1 ] || return 0
    started=$(date +%s)
    while kill -0 "$pid" 2>/dev/null; do
        printf '\r  %s %s  %s' "${frames:$i:1}" "$message" "$(format_duration $(( $(date +%s) - started )))"
        i=$(( (i + 1) % 4 ))
        sleep 0.5
    done
    printf '\r\033[K'
}

# capture_with_ticker <message> <command...> — run a command whose output is
# kept for the log, not shown, with the tick_while_running line on screen.
# Captured in $(...) instead, a PHP switch printed nothing for minutes while
# apt installed a dozen packages, and the operator could not tell it from a
# hang. Sets captured_out to the command's stdout and stderr and returns its
# exit status. stdin is /dev/null: under `curl ... | bash` stdin is the rest of
# this script. The command runs in a process group of its own, and Ctrl-C ends
# the whole group. A background command ignores the terminal's SIGINT, and
# killing only its pid left the apt-get it started holding the dpkg lock.
capture_with_ticker() {
    local message="$1" out_file pid rc=0
    shift
    captured_out=""
    if ! out_file=$(mktemp); then
        captured_out=$("$@" 2>&1 </dev/null) || rc=$?
        return "$rc"
    fi
    # perl-base is on every Ubuntu machine, and setsid(1) is not on a Mac.
    # exec keeps the pid, so the pid is also the id of the group.
    # The trap is set before the command starts. A Ctrl-C that comes after the
    # fork and before pid=$! finds the command in $!, which is new by then.
    # Before perl has made the group, the pid alone is the whole command.
    local last_bg="${!:-}"
    pid=""
    trap 'if [ -z "$pid" ] && [ "${!:-}" != "$last_bg" ]; then pid=$!; fi
        if [ -n "$pid" ]; then kill -TERM -- -"$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null; fi
        rm -f "$out_file"; trap - INT; kill -INT $$' INT
    perl -e 'setpgrp(0, 0); exec { $ARGV[0] } @ARGV or die "$ARGV[0]: $!\n"' -- "$@" \
        </dev/null >"$out_file" 2>&1 &
    pid=$!
    tick_while_running "$message" "$pid"
    wait "$pid" || rc=$?
    trap - INT
    captured_out=$(cat "$out_file")
    rm -f "$out_file"
    return "$rc"
}

# links_the_release_would_replace <release> <install> — rsync patterns, each ended
# by NUL, for the links in the install at a path the release also has. rsync would
# put a real folder in place of each, and the app would lose sight of the data on
# the other disk. The names are www-data's to choose, so they are never evaluated.
links_the_release_would_replace() {
    local release="${1%/}" lp="${2%/}" rel
    (cd "$release" && find . -mindepth 1 -print0) | while IFS= read -r -d '' rel; do
        rel="${rel#./}"
        [ -L "${lp}/${rel}" ] || continue
        case "/$rel" in */.*) continue ;; esac
        # rsync reads \ as an escape only next to a wildcard
        case "$rel" in *[[*?]*) rel="$(printf '%s' "$rel" | sed 's/[][*?\\]/\\&/g')" ;; esac
        printf '/%s\0' "$rel"
    done
}

# add_release_files_to_link <release> <install> <pattern> — what the release has in
# a linked folder, such as the templates in public/files, goes to the other disk.
# As www-data: root must not write where a link points.
add_release_files_to_link() {
    local release="${1%/}" lp="${2%/}" rel="${3#/}"
    # Back from an rsync pattern to the name
    case "$rel" in *[[*?]*) rel="$(printf '%s' "$rel" | sed 's/\\\(.\)/\1/g')" ;; esac
    [ -d "${release}/${rel}" ] || return 0
    if ! (cd / && tar -C "${release}/${rel}" -cf - . |
        runuser -u www-data -- tar -C "${lp}/${rel}" -xf - --no-same-owner --no-overwrite-dir --keep-directory-symlink) >/dev/null 2>&1; then
        print warning "The release's own files could not all be copied to ${lp}/${rel}."
        log_action "Could not copy the release's files to the linked folder ${lp}/${rel}"
    fi
}

# reset_app_cache <install> — as www-data, which can write a linked cache folder
# too. Root removes what is left only when the folder is in the install itself.
reset_app_cache() {
    local lp="${1%/}"
    (cd / && runuser -u www-data -- sh -c 'mkdir -p "$1"; rm -rf "$1/file_cache" "$1/CompiledContainer.php"' \
        sh "${lp}/var/cache") >/dev/null 2>&1
    (
        real="$(cd "$lp" && /bin/pwd -P)/var/cache"
        cd "${lp}/var/cache" && [ "$(/bin/pwd -P)" = "$real" ] && rm -rf ./file_cache ./CompiledContainer.php
    ) >/dev/null 2>&1
    own_inside "$lp" recursive var/cache 2>/dev/null
    return 0
}

# code_tree_prune_args <install> — `find` arguments that skip the data trees of
# an install: everything app_heavy_dirs lists, plus var/, vendor/, .git and
# node_modules. The upgrade never ships a file into any of them, so a walk
# looking for code-level things has no reason to enter them, and on a mature
# lab they are nearly every file on the disk. Use as
#   find "$p" \( "${args[@]}" -false \) -prune -o <tests>
# and never with -delete, which implies -depth and silently disables -prune.
code_tree_prune_args() {
    local lp="${1%/}" d
    while IFS= read -r d; do
        printf '%s\n' -path "$d" -o
    done < <(app_heavy_dirs "$lp"; printf '%s\n' "$lp/var" "$lp/vendor" "$lp/.git" "$lp/node_modules")
}

# Swap files are left by someone editing code, so only code is walked. Unpruned,
# this stat-ed every audit-trail file of every instance with nothing on screen,
# which on a slow disk looked exactly like a hang right after "Will update".
for p in "${lis_paths[@]}"; do
    mapfile -t prune_args < <(code_tree_prune_args "$p")
    find "$p" \( "${prune_args[@]}" -false \) -prune \
        -o -name ".*.swp" -type f -exec rm -f {} + 2>/dev/null &
    tick_while_running "Removing stale editor swap files in ${p}" $!
    wait $! || true
done
setup_mysql_config "${first_lis_path}/configs/config.production.php" && print info "MySQL config ready"

MYSQL_CONFIG_FILE="/etc/mysql/mysql.conf.d/mysqld.cnf"
backup_timestamp=$(date +%Y%m%d%H%M%S)
# Calculate total system memory in MB
total_mem_kb=$(grep MemTotal /proc/meminfo | awk '{print $2}')
total_mem_mb=$((total_mem_kb / 1024))
total_mem_gb=$((total_mem_mb / 1024))

# InnoDB buffer pool size in MB for a machine with this much RAM in MB.
# These are not dedicated DB servers. Apache, PHP, and the cron jobs of every
# instance on the machine share it, so we avoid innodb_dedicated_server (about
# 75% of RAM) and take half the RAM at most. We always leave the larger of
# 1536 MB and 35% of RAM to the rest. With 1024 MB left, a 2 GB machine with
# several instances ran out of memory each time their cron jobs started
# together, and the kernel killed mysqld.
mysql_buffer_pool_mb() {
    local total_mb="$1" pool reserve max instances
    pool=$((total_mb * 50 / 100))
    reserve=$((total_mb * 35 / 100))
    if [ "$reserve" -lt 1536 ]; then reserve=1536; fi
    max=$((total_mb - reserve))
    if [ "$pool" -gt "$max" ]; then pool=$max; fi
    # MySQL rounds the pool up to a whole number of 128 MB chunks per buffer
    # pool instance, which would eat into the reserve. Round down first. With
    # 16 instances a 2304 MB pool became 4096 MB.
    instances="$(mysql_buffer_pool_instances "$pool")"
    pool=$((pool / (128 * instances) * 128 * instances))
    # Never below MySQL's own default of 128 MB.
    if [ "$pool" -lt 128 ]; then pool=128; fi
    echo "$pool"
}

# Buffer pool instances for a pool of this many MB: one per GB at most, as a
# power of two, and no more than 8, MySQL 8's own default for a pool of 1 GB
# or more. MySQL uses one instance for a pool under 1 GB whatever is set.
mysql_buffer_pool_instances() {
    local pool_mb="$1" instances=1
    while [ $((instances * 2 * 1024)) -le "$pool_mb" ] && [ "$instances" -lt 8 ]; do
        instances=$((instances * 2))
    done
    echo "$instances"
}

buffer_pool_mb="$(mysql_buffer_pool_mb "$total_mem_mb")"
buffer_pool_size="${buffer_pool_mb}M"
buffer_pool_instances="$(mysql_buffer_pool_instances "$buffer_pool_mb")"

# Calculate other memory-related settings
# Scale these settings based on available memory
if [ $total_mem_gb -lt 8 ]; then
    # Low memory server
    join_buffer="1M"
    sort_buffer="2M"
    read_rnd_buffer="2M"
    read_buffer="1M"
    tmp_table="32M"
    max_heap="32M"
    log_file_size="256M"
    log_buffer="8M"
elif [ $total_mem_gb -lt 16 ]; then
    # Medium memory server
    join_buffer="2M"
    sort_buffer="2M"
    read_rnd_buffer="4M"
    read_buffer="1M"
    tmp_table="64M"
    max_heap="64M"
    log_file_size="512M"
    log_buffer="16M"
elif [ $total_mem_gb -lt 32 ]; then
    # High memory server
    join_buffer="4M"
    sort_buffer="4M"
    read_rnd_buffer="8M"
    read_buffer="2M"
    tmp_table="128M"
    max_heap="128M"
    log_file_size="1G"
    log_buffer="32M"
else
    # Very high memory server
    join_buffer="8M"
    sort_buffer="8M"
    read_rnd_buffer="16M"
    read_buffer="4M"
    tmp_table="256M"
    max_heap="256M"
    log_file_size="2G"
    log_buffer="64M"
fi

# Calculate max connections based on memory
# A rough estimate: 1GB = 100 connections
max_connections=$((total_mem_gb * 100))
# Cap maximum connections at 1000 for safety
if [ $max_connections -gt 1000 ]; then
    max_connections=1000
fi

# Calculate I/O capacity based on storage type
# Check if we're using SSD
if [ -d "/sys/block" ]; then
    # Detect if there's an SSD in the system
    ssd_detected=false
    for device in /sys/block/*/queue/rotational; do
        if [ -e "$device" ] && [ "$(cat "$device")" = "0" ]; then
            ssd_detected=true
            break
        fi
    done

    if [ "$ssd_detected" = true ]; then
        io_capacity=2000  # Higher for SSD
    else
        io_capacity=500   # Lower for HDD
    fi
else
    # Default value if we can't detect
    io_capacity=1000
fi

# Create directory for slow query logs
mkdir -p /var/log/mysql
touch /var/log/mysql/mysql-slow.log
chown mysql:mysql /var/log/mysql/mysql-slow.log

# Detect MySQL version for version-specific settings
mysql_version=$(mysql -V | grep -oP '\d+\.\d+' | head -1 | tr -d '\n')
print info "MySQL version detected: ${mysql_version}"

# Determine appropriate collation based on MySQL version
if [[ $(echo "$mysql_version >= 8.0" | bc -l) -eq 1 ]]; then
    # MySQL 8.0+ supports the newer and better utf8mb4_0900_ai_ci collation
    mysql_collation="utf8mb4_0900_ai_ci"
    print info "Using MySQL 8.0+ optimized collation: utf8mb4_0900_ai_ci"
else
    # For MySQL 5.x, use the older utf8mb4_unicode_ci collation
    mysql_collation="utf8mb4_unicode_ci"
    print info "Using MySQL 5.x compatible collation: utf8mb4_unicode_ci"
fi

# --- define what we want ---
declare -A mysql_settings=(
    ["sql_mode"]=""
    ["innodb_strict_mode"]="0"
    ["character-set-server"]="utf8mb4"
    ["collation-server"]="${mysql_collation}"
    ["max_connect_errors"]="10000"
    ["innodb_buffer_pool_size"]="${buffer_pool_size}"
    ["innodb_file_per_table"]="1"
    ["innodb_flush_method"]="O_DIRECT"
    ["innodb_log_file_size"]="${log_file_size}"
    ["innodb_log_buffer_size"]="${log_buffer}"
    ["innodb_flush_log_at_trx_commit"]="2"
    ["innodb_io_capacity"]="${io_capacity}"
    ["join_buffer_size"]="${join_buffer}"
    ["sort_buffer_size"]="${sort_buffer}"
    ["read_rnd_buffer_size"]="${read_rnd_buffer}"
    ["read_buffer_size"]="${read_buffer}"
    ["tmp_table_size"]="${tmp_table}"
    ["max_heap_table_size"]="${max_heap}"
    ["max_connections"]="${max_connections}"
    ["thread_cache_size"]="16"
    ["slow_query_log"]="1"
    ["slow_query_log_file"]="/var/log/mysql/mysql-slow.log"
    ["long_query_time"]="2"
)

# default_authentication_plugin was deprecated in MySQL 8.0.34 and REMOVED in 8.4.
# Leaving it in the config makes mysqld on 8.4+ refuse to start ("unknown variable"),
# a common reason MySQL "goes away" after an upgrade. Only set it where it's valid;
# on 8.4+ scrub any stale entry left by an earlier run so it can't keep mysqld down.
if [[ $(echo "$mysql_version < 8.4" | bc -l) -eq 1 ]]; then
    mysql_settings["default_authentication_plugin"]="mysql_native_password"
elif grep -qE "^[[:space:]]*default_authentication_plugin[[:space:]]*=" "$MYSQL_CONFIG_FILE"; then
    sed -i "/^[[:space:]]*default_authentication_plugin[[:space:]]*=.*/s/^/#/" "$MYSQL_CONFIG_FILE"
    print info "Commented out removed option 'default_authentication_plugin' (MySQL ${mysql_version})"
fi

# MySQL version-specific settings
if [[ $(echo "$mysql_version < 8.0" | bc -l) -eq 1 ]]; then
    # MySQL 5.x settings
    mysql_settings["query_cache_type"]="0"
    mysql_settings["query_cache_size"]="0"

    # Additional settings for large workloads in MySQL 5.x
    mysql_settings["innodb_buffer_pool_instances"]="${buffer_pool_instances}"
    mysql_settings["innodb_read_io_threads"]="8"
    mysql_settings["innodb_write_io_threads"]="8"
else
    # MySQL 8.0+ settings (query cache is removed in 8.0+).
    # Do NOT enable innodb_dedicated_server: it assumes the whole box is the DB
    # server and sizes the buffer pool to ~75% of RAM, which OOM-kills mysqld on
    # these shared LAMP boxes. We size innodb_buffer_pool_size explicitly instead,
    # so scrub any innodb_dedicated_server left by an earlier run (otherwise it
    # overrides our explicit sizing and keeps over-allocating).
    if grep -qE "^[[:space:]]*innodb_dedicated_server[[:space:]]*=" "$MYSQL_CONFIG_FILE"; then
        sed -i "/^[[:space:]]*innodb_dedicated_server[[:space:]]*=.*/s/^/#/" "$MYSQL_CONFIG_FILE"
        print info "Disabled innodb_dedicated_server (sizing buffer pool explicitly to avoid OOM)"
    fi

    # Additional settings for large workloads in MySQL 8.0+
    # The pool was rounded for this many instances: see mysql_buffer_pool_mb.
    mysql_settings["innodb_buffer_pool_instances"]="${buffer_pool_instances}"
    mysql_settings["innodb_read_io_threads"]="16"
    mysql_settings["innodb_write_io_threads"]="16"
    mysql_settings["innodb_adaptive_hash_index"]="1"

    # Performance schema settings for monitoring
    mysql_settings["performance_schema"]="1"
    mysql_settings["performance_schema_max_table_instances"]="1000"
fi

print info "RAM detected: ${total_mem_gb}GB - Configuring MySQL with buffer pool: ${buffer_pool_size}"

# Wait for mysqld's socket to come back after a (re)start. A freshly restarted
# server can take a few seconds to recreate its unix socket; connecting in that
# window fails with "No such file or directory". `mysqladmin ping` reports the
# server alive even on auth errors, so it's a pure reachability probe and needs
# no credentials.
wait_for_mysql() {
    local tries="${1:-30}" i
    for ((i = 1; i <= tries; i++)); do
        if mysqladmin ping --silent >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    return 1
}

# --- work out what has to change, without touching the file yet ---
#
# Only the [mysqld] section counts. A copy of the setting sitting in some other
# section is not the server's value however much it looks like one, and reading
# it as though it were is how a stranded [client] copy would convince this that
# the tuning is already in place while the server runs on defaults.
mysql_settings_to_write=()
for setting in "${!mysql_settings[@]}"; do
    if current_value="$(mysql_cnf_get_option "$MYSQL_CONFIG_FILE" mysqld "$setting")"; then
        [ "$current_value" = "${mysql_settings[$setting]}" ] && continue
    fi
    mysql_settings_to_write+=("$setting")
done

if [ ${#mysql_settings_to_write[@]} -gt 0 ]; then
    print info "Changes needed. Backing up and updating MySQL config..."
    cp "$MYSQL_CONFIG_FILE" "${MYSQL_CONFIG_FILE}.bak.${backup_timestamp}"

    # Written into the [mysqld] section rather than appended to the end of the
    # file: appending is only correct while the last heading happens to be
    # [mysqld], and where it is not, the whole block lands under [client], where
    # the server ignores it and every client refuses to start.
    mysql_new_lines="$(mktemp)"
    for setting in "${mysql_settings_to_write[@]}"; do
        mysql_cnf_comment_option "$MYSQL_CONFIG_FILE" "$setting"
        printf '%s = %s\n' "$setting" "${mysql_settings[$setting]}" >>"$mysql_new_lines"
    done

    if ! mysql_cnf_insert_mysqld_options "$MYSQL_CONFIG_FILE" "$mysql_new_lines"; then
        print error "Failed to write MySQL settings. Restoring backup and exiting..."
        cp "${MYSQL_CONFIG_FILE}.bak.${backup_timestamp}" "$MYSQL_CONFIG_FILE"
        rm -f "$mysql_new_lines"
        exit 1
    fi
    rm -f "$mysql_new_lines"

    print info "Restarting MySQL service to apply changes..."
    restart_service mysql || {
        print error "Failed to restart MySQL. Restoring backup and exiting..."
        mv "${MYSQL_CONFIG_FILE}.bak.${backup_timestamp}" "$MYSQL_CONFIG_FILE"
        restart_service mysql
        exit 1
    }

    # Don't proceed into the instance loop until the socket is back, or the
    # first instance's DB steps race the restart and fail with ENOENT.
    if ! wait_for_mysql 30; then
        print error "MySQL did not become reachable after restart. Aborting."
        # The config this script just wrote is the prime suspect at this point,
        # so capture the evidence before exiting (the EXIT trap's
        # ensure_mysql_running will still try to restore the previous cnf).
        mysql_diagnostics || true
        exit 1
    fi

    print success "MySQL configuration updated successfully."

else
    print success "MySQL configuration already correct. No changes needed."
fi

# --- Prune old MySQL config backups, but KEEP the most recent one ---
# The newest backup is retained so the end-of-run recovery (ensure_mysql_running)
# can restore a known-good config if MySQL disappears later in the run (e.g. an
# apt upgrade restarts it into a bad state).
mysql_cnf_dir="$(dirname "$MYSQL_CONFIG_FILE")"
mysql_cnf_base="$(basename "$MYSQL_CONFIG_FILE")"
newest_cnf_bak="$(ls -1t "${mysql_cnf_dir}/${mysql_cnf_base}".bak.* 2>/dev/null | head -1)"
if [ -n "$newest_cnf_bak" ]; then
    find "$mysql_cnf_dir" -maxdepth 1 -type f -name "${mysql_cnf_base}.bak.*" \
        ! -name "$(basename "$newest_cnf_bak")" -exec rm -f {} \;
    print info "Pruned old MySQL config backups; kept newest for recovery: $(basename "$newest_cnf_bak")"
else
    print info "No MySQL config backups to prune."
fi

print info "Applying SET PERSIST sql_mode='' to override MySQL defaults..."

# Determine which password to use (use first instance's config for multi-instance)
if [ -n "$mysql_root_password" ]; then
    mysql_pw="$mysql_root_password"
    print info "Using the MySQL root password you entered."
elif [ -f "${first_lis_path}/configs/config.production.php" ]; then
    mysql_pw=$(extract_mysql_password_from_config "${first_lis_path}/configs/config.production.php")
    print info "Using the MySQL root password from config.production.php."
else
    print error "No MySQL root password was entered, and config.production.php does not exist."
    print info "Check that the installation folder is correct, then run the upgrade again."
    exit 1
fi

if [ -z "$mysql_pw" ]; then
    print warning "The config file has no MySQL root password."
    # Asked once, not twice: this password already exists and is being recalled,
    # and MySQL rejects a wrong one moments later anyway. The `read -sp` this
    # replaces read from stdin, so a run whose stdin was not the terminal — the
    # remote command plane, or a piped invocation — silently swallowed a line of
    # whatever was there and used it as the password.
    if ! ask_password mysql_pw "MySQL root password" ""; then
        mysql_pw=""
        print info "No terminal to ask on. Continuing without it."
    fi
fi

if persist_result=$(MYSQL_PWD="${mysql_pw}" mysql -u root -e "SET PERSIST sql_mode = '';" 2>&1); then
    persist_status=0
else
    persist_status=$?
fi

if [ $persist_status -eq 0 ]; then
    print success "Successfully persisted sql_mode=''"
    log_action "Applied SET PERSIST sql_mode = '';"
else
    print warning "SET PERSIST failed: $persist_result"
    log_action "SET PERSIST sql_mode failed: $persist_result"
fi

chmod 644 "$MYSQL_CONFIG_FILE"


# Check for Apache
if ! command -v apache2ctl &>/dev/null; then
    print error "Apache is not installed. Install InteLIS with the setup script first."
    log_action "Apache is not installed. Please first run the setup script."
    exit 1
fi

# Check for PHP
if ! command -v php &>/dev/null; then
    print error "PHP is not installed. Install InteLIS with the setup script first."
    log_action "PHP is not installed. Please first run the setup script."
    exit 1
fi

# Determine the target PHP version. A box that already runs a PHP the app
# supports (8.4 or 8.5) keeps it: an upgrade never changes the PHP version of
# a working install unless --php asks for it. Any other PHP moves to the
# default, 8.5.
php_version=$(php -v | head -n 1 | grep -oP 'PHP \K([0-9]+\.[0-9]+)')
desired_php_version="$(default_php_version_for_os)"

if [ -n "$requested_php_version" ]; then
    desired_php_version="$requested_php_version"
elif [[ "${php_version}" == "8.4" || "${php_version}" == "8.5" ]]; then
    desired_php_version="${php_version}"
fi

# Download and install switch-php script
ensure_path
ensure_switch_php

# --php asks for the whole server, so Apache's PHP counts as well as the php
# command: the two can be on different branches. A failed move goes back to
# the branch Apache ran, which is what the sites were working on.
previous_php_version="${php_version}"
# A site that names its own PHP-FPM socket keeps that PHP whatever
# switch-php does, because switch-php does not read the sites. Such a server
# cannot be moved as a whole, so --php leaves it alone.
if [ -n "$requested_php_version" ] && sites_name_own_php_socket; then
    print warning "The sites on this server name their own PHP-FPM sockets, so --php cannot move them. Change those sites by hand. The upgrade carries on as it does without --php."
    log_action "--php ${requested_php_version} skipped: sites name their own PHP-FPM sockets"
    requested_php_version=""
    desired_php_version="$(default_php_version_for_os)"
    if [[ "${php_version}" == "8.4" || "${php_version}" == "8.5" ]]; then
        desired_php_version="${php_version}"
    fi
fi
# The PHP that switch-php itself sets for Apache: the enabled mod_php, else
# the enabled php<ver>-fpm conf. Sockets the sites name are not switch-php's
# and are never the branch to go back to.
web_php_version="$(for f in /etc/apache2/mods-enabled/php*.load /etc/apache2/conf-enabled/php*-fpm.conf; do
    [ -e "$f" ] && basename "$f" | sed -nE 's/^php([0-9]+\.[0-9]+)(\.load|-fpm\.conf)$/\1/p'
done | head -n 1)"
if [ -n "$requested_php_version" ] && [ -n "$web_php_version" ]; then
    previous_php_version="${web_php_version}"
fi
needs_php_switch=false
if [[ "${php_version}" != "${desired_php_version}" ]]; then
    needs_php_switch=true
elif [ -n "$requested_php_version" ] && apache_php_branches | grep -qvx "${desired_php_version}"; then
    needs_php_switch=true
fi

# The server runs the version asked for when the php command and every PHP
# Apache runs are on it, Apache runs a PHP at all, and Apache is running.
server_runs_php() {
    systemctl is-active --quiet apache2 &&
        [ "$(current_php_branch)" = "$1" ] &&
        [ -n "$(apache_php_branches)" ] &&
        ! apache_php_branches | grep -qvx "$1"
}

if [ "$needs_php_switch" = true ]; then
    if [ "${previous_php_version}" = "${php_version}" ]; then
        print info "Current PHP version is ${php_version}. Switching to PHP ${desired_php_version}."
    else
        print info "The php command runs PHP ${php_version} and Apache runs PHP ${previous_php_version}. Switching the server to PHP ${desired_php_version}."
    fi
    switch_failed=false

    # Switch to the target PHP
    # WHY: switch-php can exit non-zero even after doing useful work; don't let the ERR trap abort the upgrade.
    previous_err_trap="$(trap -p ERR || true)"
    trap - ERR
    capture_with_ticker "Switching to PHP ${desired_php_version}" switch-php "${desired_php_version}" --fast
    switch_rc=$?
    switch_out="${captured_out}"
    if [ "$switch_rc" -ne 0 ]; then
        print warning "switch-php --fast failed; retrying without --fast."
        log_action "switch-php --fast failed: ${switch_out}"
        capture_with_ticker "Switching to PHP ${desired_php_version}" switch-php "${desired_php_version}"
        switch_rc=$?
        switch_out="${captured_out}"
        if [ "$switch_rc" -ne 0 ]; then
            switch_failed=true
            print warning "Failed to switch to PHP ${desired_php_version}: ${switch_out}"
            log_action "switch-php failed: ${switch_out}"
        fi
    fi

    # --php was asked for, so the sites must still work on the new PHP. Under
    # PHP-FPM, switch-php goes back to the previous PHP itself when they do
    # not. Under mod_php it only warns when the test page fails, and it stops
    # with an error when Apache does not restart, after the php command has
    # already moved. The previous PHP is still installed, so both cases are
    # switched back here.
    if [ -n "$requested_php_version" ] && [ "$(php_web_handler)" != "fpm" ] &&
        [ "${previous_php_version}" != "${desired_php_version}" ] &&
        { [ "$switch_failed" = true ] || grep -q 'PHP verification: FAILED' <<<"${switch_out}"; }; then
        print warning "The sites did not run PHP ${desired_php_version}. Going back to PHP ${previous_php_version}."
        log_action "--php ${desired_php_version}: switch failed or sites failed the test page; going back to ${previous_php_version}"
        if ! capture_with_ticker "Going back to PHP ${previous_php_version}" switch-php "${previous_php_version}"; then
            log_action "switch-php ${previous_php_version} failed: ${captured_out}"
        fi
    fi
    if [ -n "${previous_err_trap}" ]; then
        eval "${previous_err_trap}"
    fi

    # Carry on with the PHP the server runs now, which is not the one asked
    # for when the switch failed. Every later step installs extensions and
    # runs Composer for this version.
    actual_php_version="$(current_php_branch)"
    if server_runs_php "${desired_php_version}"; then
        print success "The server now runs PHP ${desired_php_version}."
        log_action "Switched PHP ${php_version} -> ${desired_php_version}"
    else
        if ! systemctl is-active --quiet apache2; then
            print error "Apache is not running. Check: sudo systemctl status apache2"
            log_action "Apache not running after the PHP switch"
        fi
        print warning "The server does not run PHP ${desired_php_version}: the php command is ${actual_php_version}, and Apache runs $(apache_php_branches | paste -sd, - | sed 's/,/, /g' | grep . || echo 'no PHP'). The upgrade carries on with PHP ${actual_php_version}. Details: ${log_file}"
        log_action "PHP switch to ${desired_php_version} failed; server runs ${actual_php_version}: ${switch_out}"
        desired_php_version="${actual_php_version}"
    fi
else
    print success "PHP version is already ${desired_php_version}."
fi

php_version="${desired_php_version}"

# --fpm: move Apache to PHP-FPM. This covers every site on the server, not
# only InteLIS, so switch-php tests each site before and after and goes back
# to mod_php when one fails. The upgrade then carries on in whichever mode
# Apache runs. Without --fpm nothing here runs, and switch-php above kept the
# mode the server already had.
if [ "$move_to_fpm" = true ]; then
    if [ "$(php_web_handler)" = "fpm" ]; then
        print success "Apache already runs PHP through PHP-FPM."
    elif ! switch_php_supports_fpm; then
        print error "The switch-php on this server cannot move Apache to PHP-FPM, and a newer one could not be downloaded. Apache stays on mod_php."
        log_action "--fpm skipped: switch-php lacks the FPM switch"
    else
        print header "Moving Apache to PHP-FPM"
        previous_err_trap="$(trap -p ERR || true)"
        trap - ERR
        if switch-php "${desired_php_version}" --fpm; then
            print success "Apache now runs PHP ${desired_php_version} through PHP-FPM."
            log_action "Moved Apache to PHP-FPM ${desired_php_version}"
        else
            print warning "Apache could not move to PHP-FPM and runs PHP as $(php_web_handler). The messages above say which site failed. The upgrade carries on."
            log_action "--fpm failed; Apache runs PHP as $(php_web_handler)"
        fi
        if [ -n "${previous_err_trap}" ]; then
            eval "${previous_err_trap}"
        fi
    fi
fi

# # --- Ensure SQLite extensions (pdo_sqlite + sqlite3) are present ---
# need_sqlite_fix=false
# php -m | grep -qi '^pdo_sqlite$' || need_sqlite_fix=true
# php -m | grep -qi '^sqlite3$'    || need_sqlite_fix=true

# if [ "$need_sqlite_fix" = true ]; then
#     print info "SQLite PHP extensions missing. Installing for PHP ${desired_php_version}..."

#     # First try your switcher (it installs the common extensions for that PHP)
#     if command -v switch-php >/dev/null 2>&1; then
#         switch-php "${desired_php_version}" || true
#     fi

#     # Re-check; if still missing, install the distro package that provides both
#     php -m | grep -qi '^pdo_sqlite$' && php -m | grep -qi '^sqlite3$' || {
#         apt-get update -y
#         apt-get install -y "php${desired_php_version}-sqlite3" || apt-get install -y php-sqlite3
#         # Enable for all SAPIs we care about
#         phpenmod -v "${desired_php_version}" -s ALL sqlite3 2>/dev/null || phpenmod sqlite3 2>/dev/null || true
#     }

#     # Final verification
#     if php -m | grep -qi '^pdo_sqlite$' && php -m | grep -qi '^sqlite3$'; then
#         print success "SQLite extensions are installed and enabled."
#     else
#         print error "Failed to install/enable SQLite extensions for PHP ${desired_php_version}."
#         #exit 1
#     fi

#     # Reload Apache so mod_php picks up the module
#     apache2ctl -k graceful || systemctl reload apache2 || systemctl restart apache2
#     else
#     print success "SQLite extensions already present."
# fi


# Ensure OPCache is installed and enabled
ensure_opcache

# Ensure Composer is installed
ensure_composer

# WHY: Older global Composer versions can emit PHP deprecations or fail newer package flows.
# Keep Composer current during upgrade, but do not block the entire upgrade if self-update fails.
# It runs from /, because an older Composer runs code from the vendor/ folder of
# the project it starts in, and an instance folder belongs to www-data.
print info "Updating Composer if a newer version is available..."
if (cd / && COMPOSER_ALLOW_SUPERUSER=1 composer self-update --stable --clean-backups); then
    print success "Composer is up to date."
else
    print warning "Composer self-update failed. Continuing with the existing Composer version."
fi

# Configure PHP INI settings (uses shared function)
configure_php_ini "${php_version}"

# Compress the JSON answers labs pull from this server (uses shared function)
configure_apache_compression

# Send page files faster (uses shared function)
enable_brotli_and_http2

# Validate Apache config and reload to apply the PHP INI, compression and module changes
if apache2ctl -t; then
    grep -q '^ServerName localhost$' /etc/apache2/conf-available/servername.conf 2>/dev/null || \
        { echo 'ServerName localhost' >/etc/apache2/conf-available/servername.conf && a2enconf -q servername; }

    systemctl reload apache2 || systemctl restart apache2
    # PHP-FPM reads php.ini only when it starts or reloads.
    reload_php_fpm || true
else
    print warning "The Apache configuration test failed, so Apache was NOT reloaded."
    print info "To see the problem, run: sudo apache2ctl configtest. After fixing it, run: sudo systemctl reload apache2"
fi

# Check for Composer
if ! command -v composer &>/dev/null; then
    echo "Composer is not installed. Install InteLIS with the setup script first."
    log_action "Composer is not installed. Please first run the setup script."
    exit 1
fi

# Proceed with the rest of the script if all checks pass

print success "All system checks passed. Continuing with the update..."

# Update Ubuntu Packages
if [ "$skip_ubuntu_updates" = false ]; then
    print header "Updating Ubuntu packages"
    export DEBIAN_FRONTEND=noninteractive
    export NEEDRESTART_SUSPEND=1

    apt-get update --allow-releaseinfo-change
    apt-get -o Dpkg::Options::="--force-confdef" \
        -o Dpkg::Options::="--force-confold" \
        upgrade -y

    # Apache comes from packages.sury.org. This also retires the frozen ondrej
    # PPA, which this step used to add.
    sury_rc=0
    use_sury_repo apache2 || sury_rc=$?
    if [ "$sury_rc" -eq 0 ]; then
        apt-get update --allow-releaseinfo-change
        apt-get install --only-upgrade -y apache2
    elif [ "$sury_rc" -eq 2 ]; then
        print warning "Could not add packages.sury.org for Apache. Apache stays on its current packages."
    fi

    print info "Configuring any partially installed packages..."
    export DEBIAN_FRONTEND=noninteractive
    dpkg --configure -a

    # Clean up
    apt-get -y autoremove
    apt-get -y autoclean

    print info "Installing basic packages..."
    apt-get install -y build-essential software-properties-common gnupg apt-transport-https ca-certificates lsb-release wget vim zip unzip curl acl snapd rsync git gdebi net-tools sed mawk magic-wormhole openssh-server libsodium-dev mosh pigz gnupg
fi

# PHP security floor. Runs even with -s / --apply-prepared, which skip the apt
# step above: the new code refuses to run on an older PHP patch release (every
# page answers HTTP 500), so stop here, before any instance is touched, if PHP
# cannot be brought up to it.
if ! ensure_php_security_floor; then
    print error "Upgrade stopped. No instance was changed. Update PHP with apt, then run the upgrade again."
    log_action "Upgrade aborted: PHP below security floor"
    exit 1
fi

# SSH is a convenience for remote support, not something the LIS needs, so this
# whole block is best-effort: the unit is called ssh on Debian/Ubuntu and sshd on
# RHEL-alikes, and it is absent entirely when openssh-server was never installed
# (e.g. -s / --apply-prepared skips the package step, or a container image).
ssh_unit=""
for candidate in ssh sshd; do
    if systemctl list-unit-files "${candidate}.service" 2>/dev/null | grep -q "^${candidate}.service"; then
        ssh_unit="$candidate"
        break
    fi
done

if [ -z "$ssh_unit" ]; then
    print warning "No ssh/sshd service unit found (openssh-server is most likely not installed). Skipping."
else
    if ! systemctl is-enabled "$ssh_unit" >/dev/null 2>&1; then
        print info "Enabling SSH service..."
        if systemctl enable "$ssh_unit" >/dev/null 2>&1; then
            print success "SSH service enabled."
        else
            print warning "Could not enable the SSH service. Continuing."
        fi
    else
        print success "SSH service is already enabled."
    fi

    if ! systemctl is-active "$ssh_unit" >/dev/null 2>&1; then
        print info "Starting SSH service..."
        if systemctl start "$ssh_unit" >/dev/null 2>&1; then
            print success "SSH service started."
        else
            print warning "Could not start the SSH service. Continuing."
        fi
    else
        print success "SSH service is already running."
    fi
fi

log_action "Ubuntu packages updated/installed."

# Set initial log permissions for all instances
for p in "${lis_paths[@]}"; do
    set_permissions "$p/var/logs" "full" "async" "$p"
done

# ---------------------------------------------------------------------------
# Phase split helpers: prepare_phase, maintenance mode, rollback snapshot.
# prepare_phase() downloads + extracts + validates into a staging dir and is
# safe to run with the live LIS still serving traffic.
# ---------------------------------------------------------------------------

VENDOR_TARBALL_URL="https://github.com/deforay/intelis/releases/download/vendor-latest/vendor.tar.gz"
VENDOR_TARBALL_SHA256_URL="https://github.com/deforay/intelis/releases/download/vendor-latest/vendor.tar.gz.sha256"

# MASTER_GIT_URL, MASTER_TARBALL_URL, INTELIS_SRC_DIR (the persistent shallow
# mirror), run_git, and fetch_master_tree now live in shared-functions.sh so
# setup.sh and this prepare phase acquire the master tree identically.

STAGING_BASE_DIR="/var/intelis-staging"

# Default number of rollback snapshot generations to retain. Override with
# --keep-snapshots N. Older snapshots are pruned after a successful apply run.
ROLLBACK_KEEP="${ROLLBACK_KEEP:-3}"

# prepare_phase — download + extract + verify the master tarball, then the
# vendor tarball ONLY if at least one target instance actually needs it (its
# vendor/ is missing/incomplete, or its committed composer.lock differs from the
# new master's). Vendor contents are fully determined by composer.lock, so when
# every instance is already in sync we skip the (large) vendor download and the
# apply phase's per-instance "composer install" fallback becomes a fast no-op.
# All network I/O still happens here (live + retryable), keeping the apply window
# offline-safe — which matters for unattended / remote-triggered upgrades.
# Runs inline in the caller's shell (NOT a $(...) capture) so every progress line
# prints live to the terminal "by construction" — the staging dir is handed back
# via the PREPARED_STAGING_DIR global, not stdout.
prepare_phase() {
    local staging_dir="${STAGING_BASE_DIR}/$(date +%Y%m%d-%H%M%S)-$$"

    # Disk-space preflight. Staging + extracted master + extracted vendor
    # weighs roughly 1.2GB today; require 2GB free to leave headroom for
    # verification and simultaneous master+vendor extraction. Fail here
    # with a clear message instead of getting halfway through a download
    # and running out mid-extract.
    # Writable by root alone, whatever the umask: root runs scripts from here.
    # Readable by www-data, which copies the vendor files.
    mkdir -p "$STAGING_BASE_DIR" && chmod 0755 "$STAGING_BASE_DIR"
    local free_mb
    free_mb=$(df -Pm "$STAGING_BASE_DIR" | awk 'NR==2 {print $4}')
    if [ -n "$free_mb" ] && [ "$free_mb" -lt 2048 ]; then
        print error "Insufficient free space at ${STAGING_BASE_DIR}: ${free_mb}MB free, need at least 2GB."
        log_action "Prepare aborted — only ${free_mb}MB free at ${STAGING_BASE_DIR}"
        return 1
    fi

    mkdir -p "$staging_dir" && chmod 0755 "$staging_dir"
    # Publish the dir to the caller immediately so that even a mid-prepare failure
    # leaves it pointing at the staging dir (READY is dropped only on success, so
    # the caller still treats an incomplete run as a failure — see its check).
    PREPARED_STAGING_DIR="$staging_dir"

    print header "Prepare: staging update at ${staging_dir}"
    log_action "Prepare phase starting at ${staging_dir}"

    local master_log="${staging_dir}/master.log"
    local vendor_log="${staging_dir}/vendor.log"
    local master_extract_dir="${staging_dir}/intelis-master"
    local vendor_tar="${staging_dir}/vendor.tar.gz"
    local vendor_sha256="${staging_dir}/vendor.tar.gz.sha256"
    local vendor_extract_dir="${staging_dir}/vendor"
    # The vendor worker runs in a backgrounded subshell, so it hands its
    # download time back through a file rather than a variable. Splitting the
    # download from the extract is the difference between blaming the link and
    # blaming the disk, which is the whole point of the breakdown.
    local vendor_dl_secs_file="${staging_dir}/.vendor-download-secs"

    # ---- master worker ----
    # Acquisition (shallow mirror + delta fetch, clone fallback, tarball fallback,
    # VERSION.txt stamp) lives in shared-functions.sh's fetch_master_tree so
    # setup.sh and this prepare phase stay identical. master_extract_dir's parent
    # is $staging_dir, so the helper's tarball fallback (master.tar.gz beside the
    # extract dir) lands in $staging_dir as well.
    _prepare_master_worker() {
        set -e
        fetch_master_tree "$master_extract_dir"
    }

    # ---- vendor worker ----
    _prepare_vendor_worker() {
        set -e
        # If vendor release isn't published we silently accept — apply_phase
        # will fall back to composer install.
        if ! curl --output /dev/null --silent --head --fail "$VENDOR_TARBALL_URL"; then
            echo "vendor: release URL not available; apply phase will composer install instead"
            return 0
        fi
        if [ -d "$vendor_extract_dir" ] && [ -d "$vendor_extract_dir/composer" ]; then
            echo "vendor: already extracted, skipping"
            return 0
        fi
        if [ ! -f "$vendor_tar" ] || [ ! -f "$vendor_sha256" ]; then
            local _dl_started
            _dl_started=$(date +%s)
            echo "vendor: downloading tarball"
            download_file "$vendor_tar" "$VENDOR_TARBALL_URL" "vendor: downloading tarball"
            echo "vendor: downloading checksum"
            download_file "$vendor_sha256" "$VENDOR_TARBALL_SHA256_URL" "vendor: downloading checksum"
            echo $(( $(date +%s) - _dl_started )) > "$vendor_dl_secs_file"
        else
            echo "vendor: tarball + checksum already present"
        fi
        echo "vendor: verifying checksum"
        # Compare the hash alone: the published file names the tarball without the staging path.
        local expected
        expected=$(awk '{print $1}' "$vendor_sha256")
        local actual
        actual=$(sha256sum "$vendor_tar" | awk '{print $1}')
        if [ "$expected" != "$actual" ]; then
            echo "vendor: checksum mismatch (expected $expected, got $actual)" >&2
            return 1
        fi
        echo "vendor: extracting"
        rm -rf "$vendor_extract_dir"
        mkdir -p "$vendor_extract_dir"
        # vendor.tar.gz typically expands into a vendor/ directory; we want
        # the *contents* inside $vendor_extract_dir so apply can rsync directly.
        local tmp_extract="${staging_dir}/.vendor-extract"
        rm -rf "$tmp_extract"
        mkdir -p "$tmp_extract"
        tar -xzf "$vendor_tar" -C "$tmp_extract"
        if [ -d "$tmp_extract/vendor" ]; then
            rsync -a "$tmp_extract/vendor/" "$vendor_extract_dir/"
        else
            rsync -a "$tmp_extract/" "$vendor_extract_dir/"
        fi
        rm -rf "$tmp_extract"
        echo "vendor: ready"
    }

    # ---- Step 1: master first ----
    # Vendor is gated on master's composer.lock, so master must land before we
    # can decide whether any instance actually needs a fresh vendor tarball.
    #
    # The worker's own progress goes to $master_log (it runs in a backgrounded
    # subshell), so announce the acquisition mode here on the terminal — without
    # this the section is silent. This is a prediction of the path the worker
    # will take; the exact outcome (incl. any fallback) lands in $master_log and
    # is confirmed by the "Master ready" line below.
    if command -v git >/dev/null 2>&1 && [ -d "$INTELIS_SRC_DIR/.git" ]; then
        print info "Updating the source mirror. Only changed files are downloaded..."
    elif command -v git >/dev/null 2>&1; then
        print info "Downloading the source mirror for the first time. Later upgrades download only changed files..."
    else
        print info "Downloading master tarball (git unavailable)..."
    fi
    # Downloads are timed like every other step. They are the single biggest
    # cost of a run on a slow link, and until now the breakdown at the end of
    # the run did not account for them at all -- it started at the rollback
    # snapshot, by which point the long wait had already happened. Recorded
    # once per run, not per instance, since one download serves them all.
    local _prelude_note="" _step_started
    [ "${#lis_paths[@]}" -gt 1 ] && _prelude_note=" (all instances)"

    _step_started=$(date +%s)
    ( _prepare_master_worker ) >"$master_log" 2>&1 &
    local master_pid=$!

    local master_status=0
    tick_while_running "Fetching source" "$master_pid"
    wait "$master_pid" || master_status=$?
    local master_elapsed=$(( $(date +%s) - _step_started ))
    phase_record "source download${_prelude_note}" "$master_elapsed"

    if [ "$master_status" -ne 0 ]; then
        print error "Master download/extract failed. See ${master_log}"
        log_action "Prepare: master failed (status $master_status)"
        return 1
    fi
    print success "Master ready at ${master_extract_dir} ($(format_duration "$master_elapsed"))"

    # ---- Step 2: decide whether any instance needs a fresh vendor ----
    # vendor/ is fully determined by composer.lock, so the precise "outdated"
    # signal is: vendor/ absent or incomplete, OR the instance's committed
    # composer.lock differs from the new master's lock. We inspect each target
    # instance's CURRENT on-disk state (apply hasn't rsync'd master over them
    # yet), so this compares old-vs-new exactly. First mismatch wins — we only
    # need one outdated instance to justify the download, and a single staged
    # vendor is reused across every instance in the apply phase.
    local master_lock_fp=""
    if [ -f "$master_extract_dir/composer.lock" ]; then
        master_lock_fp=$(lock_fingerprint "$master_extract_dir/composer.lock")
    fi

    local vendor_needed=false
    local _gate_reason=""
    if [ -z "$master_lock_fp" ]; then
        # No lock in master (unexpected) — be safe and fetch vendor.
        vendor_needed=true
        _gate_reason="master tarball has no composer.lock"
    else
        local _lp _inst_lock_fp
        for _lp in "${lis_paths[@]}"; do
            if [ ! -d "${_lp}/vendor" ] || [ ! -d "${_lp}/vendor/composer" ]; then
                vendor_needed=true
                _gate_reason="${_lp}: vendor/ missing or incomplete"
                break
            fi
            _inst_lock_fp=""
            [ -f "${_lp}/composer.lock" ] && _inst_lock_fp=$(lock_fingerprint "${_lp}/composer.lock")
            if [ "$_inst_lock_fp" != "$master_lock_fp" ]; then
                vendor_needed=true
                _gate_reason="${_lp}: dependencies differ from new master"
                break
            fi
        done
    fi

    # ---- Step 3: download vendor only if needed ----
    local vendor_status=0
    if [ "$vendor_needed" = true ]; then
        print info "Vendor download needed (${_gate_reason}); fetching vendor tarball"
        log_action "Prepare: vendor needed (${_gate_reason})"
        _step_started=$(date +%s)
        ( _prepare_vendor_worker ) >"$vendor_log" 2>&1 &
        local vendor_pid=$!
        tick_while_running "Fetching vendor" "$vendor_pid"
        wait "$vendor_pid" || vendor_status=$?
        local vendor_elapsed=$(( $(date +%s) - _step_started ))
        local vendor_dl_secs=0
        if [ -f "$vendor_dl_secs_file" ]; then
            vendor_dl_secs=$(head -n1 "$vendor_dl_secs_file" | tr -cd '0-9')
            [ -n "$vendor_dl_secs" ] || vendor_dl_secs=0
            [ "$vendor_dl_secs" -le "$vendor_elapsed" ] || vendor_dl_secs="$vendor_elapsed"
        fi
        phase_record "vendor download${_prelude_note}" "$vendor_dl_secs"
        phase_record "vendor unpack${_prelude_note}" "$(( vendor_elapsed - vendor_dl_secs ))"
        log_action "Prepare: vendor took $(format_duration "$vendor_elapsed") ($(format_duration "$vendor_dl_secs") downloading)"

        if [ "$vendor_status" -ne 0 ]; then
            print error "Vendor download/extract failed. See ${vendor_log}"
            log_action "Prepare: vendor failed (status $vendor_status)"
            return 1
        fi
        if [ -d "$vendor_extract_dir" ] && [ -d "$vendor_extract_dir/composer" ]; then
            print success "Vendor ready at ${vendor_extract_dir} ($(format_duration "$vendor_elapsed"))"
        else
            print warning "Vendor staging not populated; apply will fall back to composer install"
        fi
    else
        print success "All installations already have the right vendor packages. Skipping the vendor download."
        log_action "Prepare: vendor skipped — all instances in sync with master composer.lock"
    fi

    # Sanity-check composer.json
    if command -v composer >/dev/null 2>&1; then
        if ! (cd "$master_extract_dir" && COMPOSER_ALLOW_SUPERUSER=1 composer validate --no-check-publish --no-check-all --no-interaction >/dev/null 2>&1); then
            print warning "composer validate flagged issues in staged composer.json (continuing)"
            log_action "Prepare: composer validate flagged issues (non-fatal)"
        fi
    fi

    # Capture version for the READY sentinel.
    local staged_version="unknown"
    if [ -f "$master_extract_dir/VERSION" ]; then
        staged_version=$(head -n1 "$master_extract_dir/VERSION" | tr -d '\r\n')
    elif [ -f "$master_extract_dir/composer.json" ] && command -v php >/dev/null 2>&1; then
        staged_version=$(php -r "
            \$c = json_decode(file_get_contents('$master_extract_dir/composer.json'), true);
            echo (\$c['version'] ?? 'unknown');
        " 2>/dev/null || echo "unknown")
    fi
    [ -n "$staged_version" ] || staged_version="unknown"

    # Drop READY sentinel last.
    printf 'version=%s\nprepared_at=%s\n' "$staged_version" "$(date -Iseconds)" > "$staging_dir/READY"

    print success "Staging ready (version ${staged_version})"
    log_action "Prepare phase complete at ${staging_dir} (version ${staged_version})"

    # Path already published to the caller via PREPARED_STAGING_DIR (set right
    # after the staging dir was created); READY above is what flips this run from
    # "in progress" to "done" in the caller's eyes.
    return 0
}

# maintenance_conf_path — echoes the Apache conf path for a given lis_path.
maintenance_conf_path() {
    local lp="$1"
    echo "/etc/apache2/conf-available/intelis-maintenance-$(basename "$lp").conf"
}

# enable_maintenance_mode — install + enable an Apache conf that serves 503 for
# all requests into this instance while the apply runs. Best-effort; falls back
# to a .maintenance marker file under public/ if Apache can't be configured.
# No-op unless --maintenance / -M was passed; most upgrades are small and silent.
enable_maintenance_mode() {
    local lp="$1"
    if [ "${show_maintenance:-false}" != "true" ]; then
        return 0
    fi
    local conf_file
    conf_file=$(maintenance_conf_path "$lp")
    local conf_basename
    conf_basename=$(basename "$conf_file" .conf)
    local doc_root="${lp}/public"

    # A static page next to the app, because PHP and the database may both be
    # mid-change while it shows. It says what is happening, when it started and
    # when to stop waiting, in the card style of the database-down page. French
    # is chosen by the browser's language, since nothing else can be read here.
    local maint_page="${doc_root}/.intelis-maintenance.html"
    local started_at
    started_at="$(date '+%Y-%m-%d %H:%M')"
    # By www-data: a link of its own at this name must not lead root elsewhere
    own_inside "$lp" once public 2>/dev/null
    as_web_user rm -f "$maint_page" "${doc_root}/.maintenance" 2>/dev/null || true
    as_web_user tee "$maint_page" >/dev/null <<'HTML'
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="15">
<title>Upgrade in progress</title>
<style>
:root { --bg:#eef2f7; --card:#fff; --ink:#1f2937; --muted:#6b7280; --accent:#2563eb; --line:#e5e7eb; --top:#eff6ff; }
* { box-sizing:border-box; }
body { font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; background:var(--bg); color:var(--ink); margin:0;
  min-height:100vh; display:flex; align-items:center; justify-content:center; padding:1.5rem; line-height:1.55; }
.card { background:var(--card); width:100%; max-width:720px; border-radius:16px; box-shadow:0 10px 40px rgba(15,23,42,.12); overflow:hidden; }
.top { display:flex; align-items:center; gap:14px; padding:28px 32px; background:var(--top); border-bottom:1px solid var(--line); }
.spin { flex:0 0 auto; width:40px; height:40px; border-radius:50%; border:4px solid #bfdbfe; border-top-color:var(--accent); animation:spin 1s linear infinite; }
@keyframes spin { to { transform:rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation:none; } }
h1 { font-size:1.3rem; margin:0; color:#1e3a8a; }
.body { padding:28px 32px 32px; }
.facts { margin:0 0 22px; padding:12px 16px; background:#f8fafc; border:1px solid var(--line); border-radius:10px; }
.facts strong { white-space:nowrap; }
h2 { font-size:.8rem; text-transform:uppercase; letter-spacing:.06em; color:var(--muted); margin:0 0 12px; }
ol { margin:0 0 24px; padding-left:1.3rem; }
li { margin:0 0 10px; }
code { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; background:#f1f5f9; border:1px solid var(--line);
  border-radius:6px; padding:6px 12px; display:block; width:fit-content; margin:8px 0; }
a.btn { display:inline-block; color:var(--accent); border:1px solid var(--line); border-radius:9px; padding:10px 18px;
  text-decoration:none; font-weight:600; }
[hidden] { display:none !important; }
</style></head>
<body>
<div class="card">
  <div class="top"><div class="spin" aria-hidden="true"></div>
    <h1 data-en="InteLIS is being updated" data-fr="InteLIS est en cours de mise à jour">InteLIS is being updated</h1></div>
  <div class="body">
    <div id="en" lang="en">
      <p>An update is being installed on this server. InteLIS opens again by itself when it finishes. Most updates take a few minutes.</p>
      <p class="facts">Update started: <strong>__STARTED_AT__</strong> (server time). This page checks again every 15 seconds.</p>
      <h2>What to do</h2>
      <ol>
        <li>Wait. Nothing needs to be done while the update runs.</li>
        <li>Do not restart or switch off the server until InteLIS opens again.</li>
        <li>If this page is still here 30 minutes after the start time, the update may have stopped. Ask the person who looks after the InteLIS server to run this command on it:
          <code>sudo intelis doctor</code> It takes the site out of update mode and says what to do next.</li>
      </ol>
      <a class="btn" href="https://deforay.github.io/intelis/guides/site-will-not-open/" target="_blank" rel="noopener">Troubleshooting guide</a>
    </div>
    <div id="fr" lang="fr" hidden>
      <p>Une mise à jour est en cours d'installation sur ce serveur. InteLIS se rouvre de lui-même à la fin. La plupart des mises à jour prennent quelques minutes.</p>
      <p class="facts">Début de la mise à jour : <strong>__STARTED_AT__</strong> (heure du serveur). Cette page se recharge toutes les 15 secondes.</p>
      <h2>Que faire</h2>
      <ol>
        <li>Attendez. Rien n'est à faire pendant la mise à jour.</li>
        <li>Ne redémarrez pas et n'éteignez pas le serveur avant qu'InteLIS se rouvre.</li>
        <li>Si cette page est toujours là 30 minutes après l'heure de début, la mise à jour s'est peut-être arrêtée. Demandez à la personne qui s'occupe du serveur InteLIS d'y exécuter cette commande :
          <code>sudo intelis doctor</code> Elle sort le site du mode mise à jour et indique la suite.</li>
      </ol>
      <a class="btn" href="https://deforay.github.io/intelis/fr/guides/site-will-not-open/" target="_blank" rel="noopener">Guide de dépannage</a>
    </div>
  </div>
</div>
<script>
if ((navigator.language || '').toLowerCase().indexOf('fr') === 0) {
  document.documentElement.lang = 'fr';
  document.getElementById('en').hidden = true;
  document.getElementById('fr').hidden = false;
  var h = document.querySelector('h1'); h.textContent = h.getAttribute('data-fr');
  document.title = 'Mise à jour en cours';
}
</script>
</body></html>
HTML
    as_web_user sed -i "s/__STARTED_AT__/${started_at}/g" "$maint_page" 2>/dev/null || true

    if command -v a2enconf >/dev/null 2>&1 && [ -d /etc/apache2/conf-available ]; then
        cat > "$conf_file" <<EOF
# Auto-generated by intelis-update — Apache maintenance drop-in for ${lp}
# Matches requests under the docroot ${doc_root} and returns 503 until the
# apply phase finishes and disables this conf.
<Directory "${doc_root}">
    ErrorDocument 503 /.intelis-maintenance.html
    RewriteEngine On
    # Let the static maintenance page itself through so we don't 503 our own 503 page
    RewriteCond %{REQUEST_URI} !^/\.intelis-maintenance\.html$
    RewriteRule ^ - [R=503,L]
    Header always set Retry-After "120"
    Header always set Cache-Control "no-store"
</Directory>
EOF
        a2enconf -q "$conf_basename" >/dev/null 2>&1 || true
        # Best-effort reload; if it fails we still proceed — the marker file is a backstop.
        if apache2ctl -t >/dev/null 2>&1; then
            apache2ctl -k graceful >/dev/null 2>&1 9>&- || systemctl reload apache2 >/dev/null 2>&1 || true
            print info "Maintenance mode enabled (Apache 503) for ${lp}"
        else
            print warning "Apache config test failed; maintenance conf left disabled for ${lp}"
            a2disconf -q "$conf_basename" >/dev/null 2>&1 || true
        fi
    else
        print warning "a2enconf not available; skipping Apache-level maintenance mode for ${lp}"
    fi

    # Also drop a simple marker file as a cheap backstop for app-level checks.
    as_web_user touch "${doc_root}/.maintenance" 2>/dev/null || true
    return 0
}

# disable_maintenance_mode — undo what enable_maintenance_mode did.
# No-op unless --maintenance / -M was passed. Also removes any stale marker file
# from a prior interrupted run so users aren't left looking at a 503 forever.
disable_maintenance_mode() {
    local lp="$1"
    # Always remove marker files in case a previous run left them behind.
    rm -f "${lp}/public/.maintenance" "${lp}/public/.intelis-maintenance.html" 2>/dev/null || true
    if [ "${show_maintenance:-false}" != "true" ]; then
        return 0
    fi
    local conf_file
    conf_file=$(maintenance_conf_path "$lp")
    local conf_basename
    conf_basename=$(basename "$conf_file" .conf)

    if command -v a2disconf >/dev/null 2>&1; then
        a2disconf -q "$conf_basename" >/dev/null 2>&1 || true
    fi
    if [ -f "$conf_file" ]; then
        rm -f "$conf_file"
    fi
    rm -f "${lp}/public/.maintenance" 2>/dev/null || true
    rm -f "${lp}/public/.intelis-maintenance.html" 2>/dev/null || true

    if command -v apache2ctl >/dev/null 2>&1 && apache2ctl -t >/dev/null 2>&1; then
        apache2ctl -k graceful >/dev/null 2>&1 9>&- || systemctl reload apache2 >/dev/null 2>&1 || true
    fi
    print info "Maintenance mode disabled for ${lp}"
}


# smoke_check — cheap post-apply sanity check. Prefers a smoke.php endpoint if
# present, otherwise checks that public/index.php parses.
smoke_check() {
    local lp="$1"
    if [ -f "${lp}/public/smoke.php" ] && command -v curl >/dev/null 2>&1; then
        local code
        code=$(curl -fsS -o /dev/null -w "%{http_code}" "http://localhost/smoke.php" 2>/dev/null || echo "000")
        if [ "$code" = "200" ]; then
            return 0
        fi
        print warning "Smoke HTTP check returned ${code}; falling back to PHP lint"
    fi
    if [ -f "${lp}/public/index.php" ]; then
        if php -l "${lp}/public/index.php" >/dev/null 2>&1; then
            return 0
        fi
        print error "Smoke check: public/index.php failed PHP lint"
        return 1
    fi
    print warning "Smoke check: no public/index.php to lint; skipping"
    return 0
}

# ---------------------------------------------------------------------------
# Resolve staging dir: either validate the caller-supplied one, or run the
# prepare phase now. prepare_only exits here.
# ---------------------------------------------------------------------------
if [ -n "$apply_prepared_dir" ]; then
    # Normalise to absolute path
    if [ "${apply_prepared_dir:0:1}" != "/" ]; then
        apply_prepared_dir="$(pwd)/${apply_prepared_dir}"
    fi
    if [ ! -d "$apply_prepared_dir" ]; then
        print error "--apply-prepared dir does not exist: ${apply_prepared_dir}"
        exit 1
    fi
    if [ ! -f "${apply_prepared_dir}/READY" ]; then
        print error "Staging dir ${apply_prepared_dir} is missing the READY sentinel. Aborting."
        exit 1
    fi
    if [ ! -d "${apply_prepared_dir}/intelis-master" ] || [ ! -f "${apply_prepared_dir}/intelis-master/composer.json" ]; then
        print error "Staging dir ${apply_prepared_dir} is missing intelis-master/ contents. Aborting."
        exit 1
    fi
    staging_dir="$apply_prepared_dir"
    print info "Applying from pre-prepared staging dir: ${staging_dir}"
    log_action "Applying from pre-prepared staging dir: ${staging_dir}"
else
    print header "Downloading LIS"
    # Run prepare_phase INLINE (not in $(...)) so its progress prints live to the
    # terminal — the section would otherwise look frozen during the download. It
    # hands the staging dir back via the PREPARED_STAGING_DIR global and does its
    # own error reporting (with log file paths). Suspend the generic ERR trap so a
    # network failure surfaces as a friendly message instead of a stack-trace-ish
    # "Error on or near line N".
    previous_err_trap="$(trap -p ERR || true)"
    trap - ERR
    prepare_rc=0
    PREPARED_STAGING_DIR=""
    prepare_phase || prepare_rc=$?
    staging_dir="$PREPARED_STAGING_DIR"
    if [ -n "${previous_err_trap}" ]; then
        eval "${previous_err_trap}"
    fi

    if [ "${prepare_rc}" -ne 0 ] || [ -z "$staging_dir" ] || [ ! -f "${staging_dir}/READY" ]; then
        echo
        print error "Could not download the LIS update package."
        print info "This is almost always a network problem on this server."
        print info "Things to check:"
        print info "  • Is this machine online?  ping -c2 codeload.github.com"
        print info "  • Can it reach GitHub?   curl -IL https://codeload.github.com/deforay/intelis/tar.gz/refs/heads/master"
        print info "  • Does a proxy or firewall block outgoing HTTPS?"
        if [ -n "$staging_dir" ] && [ -d "$staging_dir" ]; then
            print info ""
            print info "Detailed logs (while staging is kept):"
            [ -f "${staging_dir}/master.log" ] && print info "  ${staging_dir}/master.log"
            [ -f "${staging_dir}/vendor.log" ] && print info "  ${staging_dir}/vendor.log"
        fi
        print info ""
        print info "When the network works, run the upgrade again: sudo intelis update"
        log_action "Prepare phase failed (rc=${prepare_rc}) - update aborted; likely network issue"
        # Keep the staging dir so the user can inspect the logs. A later rerun
        # creates a new timestamped staging dir and prune_staging_dirs clears
        # the older ones once an upgrade gets all the way through.
        exit 1
    fi

    if [ "$prepare_only" = true ]; then
        echo
        # Nothing else in this mode will print the download timings, so do it
        # here; phase_report falls back to the whole-run steps when no instance
        # steps were recorded.
        phase_report
        echo
        print success "Prepared at ${staging_dir}"
        echo "Apply later with: sudo intelis-update --apply-prepared ${staging_dir}"
        log_action "Prepare-only mode complete at ${staging_dir}"
        exit 0
    fi
fi

# temp_dir points at the extracted master tree, matching the old contract that
# upgrade_instance() expects ($temp_dir/intelis-master/ is the source root).
temp_dir="$staging_dir"

print success "LIS package ready for deployment to ${#lis_paths[@]} instance(s)."

# Track which instances were updated for summary
declare -a updated_instances=()
# Background permission jobs, one per updated instance, waited on before the
# post-upgrade check so it reports settled ownership rather than a moving target.
declare -a permission_pids=()
declare -a failed_instances=()
# Instances whose scheduled tasks could not be added, named again at the very end.
declare -a instances_without_cron=()
# Per-instance commit-to-commit change, keyed by lis_path (set in upgrade_instance).
declare -A instance_commit_change=()
# How long each instance took, keyed by lis_path. Recorded for failures too --
# knowing an instance died forty minutes in, rather than immediately, is most of
# the diagnosis on a machine none of us can log in to.
declare -A instance_seconds=()
# Why each failed instance failed, keyed by lis_path, repeated at the very end of
# the run. The error itself is printed hundreds of lines earlier, and a lab sends
# a screenshot of the last screen -- which until now said only "Failed".
declare -A instance_failure_reason=()
# The last lines of the failing step's own output, keyed by lis_path, printed
# under the reason so the screenshot carries the actual error.
declare -A instance_failure_detail=()

# Shared timestamp for rollback snapshots across all instances in this run.
apply_run_ts="$(date +%Y%m%d-%H%M%S)"

# Function to upgrade a single instance
upgrade_instance() {
    local lis_path="$1"
    local instance_num="$2"
    local total_instances="$3"
    local temp_dir="$4"

    print header "Upgrading instance ${instance_num}/${total_instances}: ${lis_path}"
    log_action "Starting upgrade for instance: ${lis_path}"

    # --- Capture the commit SHA this instance is on BEFORE we overwrite its
    # files. fetch_master_tree stamps VERSION.txt with the master commit SHA and
    # the apply rsync copies it into each instance, so the VERSION.txt already on
    # disk is the SHA of the version currently running here. The new SHA is the
    # one staged this run. Reported at the end of the instance update so operators
    # can see exactly which commit-to-commit jump happened. Unknown ("first run
    # before this feature existed", or no network to resolve the SHA) is handled
    # gracefully in the report.
    local _old_sha="" _new_sha=""
    [ -f "${lis_path}/VERSION.txt" ] && _old_sha=$(head -n1 "${lis_path}/VERSION.txt" | tr -d '\r\n')
    [ -f "${temp_dir}/intelis-master/VERSION.txt" ] && _new_sha=$(head -n1 "${temp_dir}/intelis-master/VERSION.txt" | tr -d '\r\n')

    phase_mark "rollback snapshot"
    # --- Rollback snapshot (before any destructive change) ---
    local _snapshot_dir=""
    _snapshot_dir="$(create_rollback_snapshot "$lis_path" "$apply_run_ts" || true)"

    # --- Maintenance mode (503 via Apache) ---
    enable_maintenance_mode "$lis_path"

    # migrate.php rewrites this on every run, but an attempt that fails before
    # reaching it (the database check, composer) would otherwise have a previous
    # run's migration error reported at the end as this one's.
    rm -f "${lis_path}/var/logs/migrate-last-failure.txt"

    # Helper: called on any failure below. Disables maintenance and restores snapshot.
    _apply_failure() {
        local reason="$1"
        instance_failure_reason["$lis_path"]="$reason"
        print error "Apply failed for ${lis_path}: ${reason}"
        log_action "Apply failed for ${lis_path}: ${reason}"
        if [ -n "$_snapshot_dir" ]; then
            restore_rollback_snapshot "$lis_path" "$_snapshot_dir" || true
        fi
        disable_maintenance_mode "$lis_path"
    }

    # Like _apply_failure but WITHOUT restoring the snapshot — the new files stay
    # in place for debugging, and maintenance mode is left ON (503). Used for
    # DB-step failures: the instance can't safely serve traffic against an
    # un-migrated schema, so keep it dark and surface the failure loudly rather
    # than reverting code or (worse) declaring success.
    _apply_failure_no_rollback() {
        local reason="$1"
        instance_failure_reason["$lis_path"]="$reason"
        print error "Apply failed for ${lis_path}: ${reason}"
        if [ "${show_maintenance:-false}" = "true" ]; then
            print error "  The site stays in MAINTENANCE mode (503) until the problem is fixed. The code is NOT rolled back."
            log_action "Apply failed (no rollback) for ${lis_path}: ${reason}; left in maintenance mode"
        else
            print error "  The code is NOT rolled back. Fix the problem above, then run: sudo intelis update"
            log_action "Apply failed (no rollback) for ${lis_path}: ${reason}"
        fi
    }

    # Remove old run-once directory
    if [ -d "${lis_path}/run-once" ]; then
        rm -rf "${lis_path}/run-once"
    fi

    # A folder the operator linked to another disk, such as backups, stays a link.
    local link
    local -a keep_links=()
    while IFS= read -r -d '' link; do
        keep_links+=("--exclude=${link}")
    done < <(links_the_release_would_replace "$temp_dir/intelis-master" "$lis_path")
    if [ "${#keep_links[@]}" -gt 0 ]; then
        print info "Preserving ${#keep_links[@]} symlinks."
    fi

    # Rsync from temp to this instance.
    #
    # NOT --inplace, for two reasons that both matter here.
    #
    # The rollback snapshot taken moments ago is a tree of hardlinks to these
    # very inodes. --inplace writes new content THROUGH the inode, so every file
    # the upgrade actually changed had its snapshot copy rewritten along with it
    # — the snapshot ended up holding the new release, and --rollback restored
    # the thing it was supposed to undo. Unchanged files matched either way,
    # which is why this looked like it worked. rsync's default writes a temp
    # file and renames it, giving the live tree a new inode and leaving the
    # snapshot pointing at the old one.
    #
    # It is also what makes the swap atomic. --inplace leaves a window where a
    # PHP file on a live instance is half old and half new, and Apache is still
    # serving during the sync unless --maintenance was passed.
    #
    # --no-owner --no-group: the downloaded tree belongs to root, and -a alone
    # gave every folder and unchanged file in the install that owner. The
    # ownership pass afterwards skips what is inside backups/, var/track-api/,
    # public/files/ and the other large folders, so the folders git tracks
    # there (backups/config, backups/db, var/track-api/requests, ...) stayed
    # root's, and a backup run as www-data failed until the ACL pass caught up.
    # Now existing folders and unchanged files keep their owner. New and
    # changed files are root's until the ownership pass, as before.
    phase_mark "code sync"
    rsync -a --no-owner --no-group --whole-file "${keep_links[@]}" --info=progress2 \
        "$temp_dir/intelis-master/" "$lis_path/" &
    local rsync_pid=$!
    spinner "${rsync_pid}"
    wait ${rsync_pid}
    local rsync_status=$?

    if [ $rsync_status -ne 0 ]; then
        log_action "Error during rsync operation. Path was: $lis_path"
        _apply_failure "master rsync failed"
        return 1
    fi

    for link in "${keep_links[@]}"; do
        add_release_files_to_link "$temp_dir/intelis-master" "$lis_path" "${link#--exclude=}"
    done

    print success "Files copied to ${lis_path}."
    log_action "Files copied to ${lis_path}."

    # Migrate directories to var/ structure
    phase_mark "directory migrations"
    print info "Migrating directories to var/ structure..."

    # Ensure var/* root exists
    mkdir -p "${lis_path}/var" 2>/dev/null || true
    own_inside "$lis_path" top var 2>/dev/null

    # Define directories to migrate
    declare -A dir_migrations=(
        ["${lis_path}/logs"]="logs"
        ["${lis_path}/audit-trail"]="audit-trail"
        ["${lis_path}/cache"]="cache"
        ["${lis_path}/metadata"]="metadata"
        ["${lis_path}/public/uploads/track-api"]="track-api"
    )

    declare -a dir_migration_pids=()
    declare -A dir_migration_labels=()

    # Migrate each directory with progress indication
    for src_dir in "${!dir_migrations[@]}"; do
        local dest_name="${dir_migrations[$src_dir]}"
        local dest_dir="${lis_path}/var/${dest_name}"

        if [ -d "$src_dir" ]; then
            (
                move_dir_fully "$src_dir" "$dest_dir"
            ) &
            local migration_pid=$!
            dir_migration_pids+=("${migration_pid}")
            dir_migration_labels["${migration_pid}"]="${dest_name}"
        fi
    done

    # Set proper permissions.
    #
    # Its own phase, not part of "directory migrations". This runs synchronously
    # and walks the whole install, so on a large instance it is most of the time
    # between the two marks — and reporting it under the migrations label sent
    # everyone reading the summary at move_dir_fully, which on an instance that
    # was migrated years ago does nothing at all.
    phase_mark "permission pass (acl)"
    set_permissions "${lis_path}" "quick" "sync"

    phase_mark "directory migrations"

    # Make intelis command globally accessible (only for first instance)
    if [ "$instance_num" -eq 1 ]; then
        print info "Setting up intelis command..."
        # From the staging copy, which only root can write: the
        # installation is writable by www-data since the permission pass.
        install_intelis_command "${lis_path}" "${temp_dir}/intelis-master/intelis" || true
    fi

    # Check for config.production.php and its content
    local config_file="${lis_path}/configs/config.production.php"
    local dist_config_file="${lis_path}/configs/config.production.dist.php"

    [ ! -f "${config_file}" ] || hand_over_config "${config_file}"
    if [ -f "${config_file}" ]; then
        if ! grep -q "\$systemConfig\['database'\]\['host'\]" "${config_file}"; then
            as_web_user mv "${config_file}" "${config_file}_backup_$(date +%Y%m%d_%H%M%S)"
            as_web_user cp "${dist_config_file}" "${config_file}"
            update_configuration
        fi
    else
        if [ -f "${dist_config_file}" ]; then
            as_web_user cp "${dist_config_file}" "${config_file}"
            update_configuration
        fi
    fi

    # Check if the cache_di setting is set to true
    ensure_cache_di_true "${config_file}"

    # Run Composer Install as www-data
    phase_mark "vendor install"
    print info "Running composer operations..."
    cd "${lis_path}"

    # Finish the background directory migrations before touching var/ ownership
    # so the reset below can't race a move_dir_fully still writing into var/.
    # Use spinner() per migration so a large audit-trail/cache copy shows live
    # progress instead of a silent multi-minute stall at "Running composer
    # operations..." (spinner() does the wait itself and prints dots while it
    # runs).
    if [ "${#dir_migration_pids[@]}" -gt 0 ]; then
        print info "Finishing directory migrations to var/ (large audit-trail/cache can take a while)..."
        for pid in "${dir_migration_pids[@]}"; do
            local _mig_label="${dir_migration_labels[$pid]:-directory}"
            spinner "$pid" "Migrating ${_mig_label} to var/${_mig_label}..." || true
        done
        dir_migration_pids=()
    fi

    # Everything below — composer install/post-update and the run-once scripts —
    # runs as www-data. post-update's purge-cache clears var/cache via
    # FilesystemAdapter::doClear(), which returns FALSE if a single entry can't
    # be unlinked. Instances upgraded by older (root-run) versions left
    # root-owned files/subdirs under var/cache, which www-data can't remove, so
    # clear() fails and aborts the whole post-update (migrations never run).
    # Drop the regenerable cache as root, then hand only var/cache to www-data:
    # the rest of var/ (logs, audit-trail, metadata) is already www-data-owned
    # via move_dir_fully + the set_permissions quick-sync above + the running
    # app, so a recursive chown over all of var/ — which can be a huge,
    # unbounded audit-trail — is wasted work on every upgrade.
    reset_app_cache "$lis_path"

    # Ensure composer files are writable by www-data before running composer commands
    own_inside "$lis_path" once composer.json composer.lock

    # Make sure the CLI PHP Composer uses has phar (and friends) before we call it —
    # a phar blacklist here otherwise aborts Composer with a cryptic error.
    if ! ensure_php_cli_extensions "${php_version:-$(default_php_version_for_os)}"; then
        print error "Aborting: required PHP CLI extensions are unavailable for Composer."
        exit 1
    fi

    wwwdata_composer config process-timeout 30000 --no-interaction
    wwwdata_composer clear-cache --no-interaction

    # Install vendor from the pre-staged directory if available; otherwise fall
    # back to composer install. Prepare phase already downloaded + verified the
    # vendor tarball into "$temp_dir/vendor/" (if the release was published).
    local staged_vendor="${temp_dir}/vendor"
    if [ -d "$staged_vendor" ] && [ -d "$staged_vendor/composer" ]; then
        print info "Installing dependencies from staged vendor directory..."
        # www-data copies it, once it can read the staged files and owns the
        # installed ones. With --delete, root would empty the folder a link
        # named vendor leads to.
        local vendor_copy=""
        if [ "$(dirname "$temp_dir")" = "$STAGING_BASE_DIR" ]; then
            chmod a+rx "$STAGING_BASE_DIR" "$temp_dir" 2>/dev/null || true
        elif ! as_web_user test -x "$staged_vendor/composer" 2>/dev/null; then
            # Prepared in a private folder, which stays private
            mkdir -p "$STAGING_BASE_DIR" && chmod 0755 "$STAGING_BASE_DIR"
            vendor_copy="$(mktemp -d "${STAGING_BASE_DIR}/vendor-XXXXXX")" && chmod 0755 "$vendor_copy" &&
                rsync -a "$staged_vendor/" "$vendor_copy/vendor/" && staged_vendor="${vendor_copy}/vendor"
        fi
        chmod -R a+rX "$staged_vendor" 2>/dev/null || true
        own_inside "$lis_path" once .
        own_inside "$lis_path" recursive vendor
        as_web_user rsync -a --delete --chmod=755 "$staged_vendor/" "${lis_path}/vendor/" &
        local vendor_sync_pid=$!
        spinner "${vendor_sync_pid}"
        if ! wait ${vendor_sync_pid}; then
            print warning "Not all of the staged vendor files could be copied. Composer downloads them all again."
            # Composer trusts this list, not the files: without it, none count as there
            as_web_user rm -f "${lis_path}/vendor/composer/installed.json" 2>/dev/null || true
            log_action "Staged vendor files were not all copied to ${lis_path}/vendor"
        fi
        [ -z "$vendor_copy" ] || rm -rf "$vendor_copy"

        # Reconcile the staged vendor against this instance's composer.lock. The
        # staged dir seeds vendor/ (so there's little/nothing to download), but
        # we still run install — no scripts, no autoloader (dump-autoload runs
        # below) — so a vendor-latest release that lags master's lock can't leave
        # the instance with mismatched dependencies. A fast no-op when they match.
        print info "Reconciling staged vendor against composer.lock..."
        wwwdata_composer install --no-scripts --no-autoloader --prefer-dist --no-dev --no-interaction
    else
        # --no-scripts: the only composer event script is install-hooks, a
        # git-clone-only convenience that has no business printing in prod output.
        print info "Staged vendor not available; running composer install..."
        wwwdata_composer install --no-scripts --prefer-dist --no-dev --no-interaction
    fi

    wwwdata_composer dump-autoload -o --no-interaction
    print success "Composer operations completed."

    # Database connectivity, migrations and repairs. These mutate the schema, so
    # a failure here means the instance is NOT safely upgraded — surface it
    # instead of falling through to a "success" report (the old code ignored
    # every exit code and declared success even when migrations never ran).
    #
    # Connectivity is retried with backoff: during multi-instance runs MySQL can
    # be briefly unreachable just after a config reload / restart (socket being
    # recreated), and a transient blip shouldn't fail a healthy instance. Probe
    # as www-data so we exercise the same credentials/socket the migrations use.
    phase_mark "database check"
    print info "Checking database connectivity..."
    local db_ok=0 db_try db_probe_out=""
    for db_try in 1 2 3 4 5; do
        # Probe the default profile (the instance's own database) rather than
        # --all: --all also walks the optional interfacing profile, and a second
        # database that is absent or misconfigured is no reason to refuse to
        # upgrade the main one. It is checked separately, as a warning, below.
        if db_probe_out=$(sudo -u www-data php "${lis_path}/vendor/bin/db-tools" db:test 2>&1); then
            db_ok=1
            break
        fi

        # Only a server that is genuinely down is worth waiting out. If mysqld is
        # answering, the probe failed for a reason no amount of backoff will fix
        # (bad credentials, a fatal while db-tools.php boots the app), and five
        # rounds of sleeping only delay the message that explains it.
        if mysqladmin ping --silent >/dev/null 2>&1; then
            print warning "MySQL is answering, so the failure is not a transient blip; skipping the remaining retries."
            break
        fi

        print warning "Database not reachable (attempt ${db_try}/5); retrying in $((db_try * 3))s..."
        sleep $((db_try * 3))
    done

    # Self-heal one known-bad state: instances installed before the sanitizer fix
    # have an HTML-escaped database password in their config (mko)(*&^ stored as
    # mko)(*&amp;^), which MySQL rejects on every connection. The repair only
    # fires when the stored password fails and the decoded one is proven to work.
    if [ "$db_ok" -ne 1 ] && repair_html_escaped_db_password "${lis_path}/configs/config.production.php"; then
        if db_probe_out=$(sudo -u www-data php "${lis_path}/vendor/bin/db-tools" db:test 2>&1); then
            db_ok=1
        fi
    fi

    if [ "$db_ok" -ne 1 ]; then
        # The probe's own output is the only thing that says WHY. Swallowing it
        # (as this used to) leaves the operator with "not reachable" and nothing
        # to act on, which is useless on a machine we cannot log in to.
        print error "Database connectivity probe failed. Its output was:"
        printf '%s\n' "$db_probe_out" | tail -n 20
        if mysqladmin ping --silent >/dev/null 2>&1; then
            print info "MySQL itself is running, so the server is not the problem. The probe reads"
            print info "  ${lis_path}/db-tools.php, which boots the application, so wrong credentials in"
            print info "  configs/config.production.php and any fatal during bootstrap (root-owned"
            print info "  var/cache is the usual one) surface here as well."
        else
            # The server is gone. Say why, rather than leaving the operator to
            # guess on a machine none of us can log in to.
            print error "MySQL is not answering. Collecting diagnostics..."
            mysql_diagnostics || true
        fi
        instance_failure_detail["$lis_path"]=$(printf '%s\n' "$db_probe_out" | grep -v '^[[:space:]]*$' | tail -n 15)
        _apply_failure_no_rollback "database connectivity check failed"
        return 1
    fi

    # Secondary profiles are informational only: the interfacing database is
    # optional, often lives on another machine, and must never hold up the
    # upgrade of the instance that is actually being updated.
    if ! sudo -u www-data php "${lis_path}/vendor/bin/db-tools" db:test --all >/dev/null 2>&1; then
        print warning "The interfacing database is not reachable. The main database works, so the upgrade continues."
    fi

    # Hold scheduled tasks for the duration of post-update. They keep opening
    # transactions on the very form tables the audit-trigger step runs DDL
    # against, and a DDL that has to queue for its metadata lock drags every
    # later read of that table into the queue with it. cron.sh honours this
    # marker and expires it on its own after 30 minutes, so an interrupted
    # upgrade cannot leave an instance with cron silently switched off.
    pause_cron "${lis_path}"

    phase_mark "migrations"
    print info "Running database migrations..."
    # Keep a copy of the output: a step that dies outright (a PHP fatal, a
    # killed process) leaves no migrate-last-failure.txt, and its error has
    # long scrolled away by the time the summary is on screen. Overwritten on
    # every run, so it never grows. tee runs as www-data: var/logs is the app's
    # directory, and a root tee would follow a symlink planted there.
    local post_update_log="${lis_path}/var/logs/post-update-last.log"
    local post_update_rc
    wwwdata_composer post-update 2>&1 | sudo -u www-data tee "$post_update_log"
    post_update_rc=${PIPESTATUS[0]}
    if [ "$post_update_rc" -ne 0 ]; then
        resume_cron "${lis_path}"
        instance_failure_detail["$lis_path"]=$(sudo -u www-data sed -E 's/\x1b\[[0-9;]*[A-Za-z]//g' "$post_update_log" |
            grep -v '^[[:space:]]*$' | tail -n 15)
        _apply_failure_no_rollback "database migrations (composer post-update) failed (exit ${post_update_rc})"
        return 1
    fi

    resume_cron "${lis_path}"

    # Directory migrations are already awaited before the composer step above
    # (so the var/ ownership reset can't race them). This is a safety net in
    # case any pid remains.
    if [ "${#dir_migration_pids[@]}" -gt 0 ]; then
        for pid in "${dir_migration_pids[@]}"; do
            wait "$pid" 2>/dev/null || true
        done
    fi

    phase_mark "run-once scripts"
    # Run run-once scripts.
    #
    # Each script self-guards against re-execution (ledger-based ones via
    # s_run_once_scripts_log; prune-legacy-audit-tables via its own
    # global_config flag) and signals its outcome through its EXIT CODE, so we
    # print a single summary line at the end — proof the run-once machinery is
    # alive — without re-announcing every no-op. Already-applied scripts stay
    # completely silent individually; a script that actually runs prints its own
    # progress. Exit-code contract:
    #   0  -> ran this upgrade
    #   3  -> already applied on this instance (silent skip)
    #   *  -> hard failure (surfaced as a warning; details in the app log)
    if [ -d "${lis_path}/run-once" ]; then
        local run_once_scripts=("${lis_path}/run-once/"*.php)
        if [ -e "${run_once_scripts[0]}" ]; then
            local run_once_total=${#run_once_scripts[@]}
            local run_once_ran=0
            local run_once_skipped=0
            local run_once_failed=0
            local run_once_bg=0
            local run_once_bg_running=0
            local run_once_bg_notes=()
            local run_once_bg_queue=()
            local run_once_logdir="${lis_path}/var/logs"
            own_inside "$lis_path" once var var/logs 2>/dev/null
            as_web_user mkdir -p "$run_once_logdir" 2>/dev/null || true
            # Ask once which background scripts still have work, so finished ones
            # are neither launched nor named. If the check fails, fall back to
            # launching them all; each still skips itself when already done.
            local bg_pending bg_check_ok=1
            # As www-data, like the web server and cron: the install tree is
            # writable by that account, so PHP from it never runs as root.
            bg_pending=$(sudo -u www-data php "${lis_path}/bin/run-once-pending.php" 2>/dev/null) || bg_check_ok=0
            for script_path in "${run_once_scripts[@]}"; do
                local script_name
                script_name=$(basename "$script_path")
                # Scripts tagged "@run-once-background" are launched detached so a
                # long migration (e.g. archiving 100K+ legacy audit rows) never
                # blocks the upgrade — not even for the time it takes PHP to boot.
                # They own their own concurrency + skip logic, so we fire and
                # forget and never wait on their exit code.
                if grep -q '@run-once-background' "$script_path"; then
                    if [ "$bg_check_ok" -eq 1 ]; then
                        if printf '%s\n' "$bg_pending" | grep -qxF "running ${script_name}"; then
                            run_once_bg_running=$((run_once_bg_running + 1))
                            run_once_bg_notes+=("${script_name}: still running from an earlier launch")
                            continue
                        fi
                        if ! printf '%s\n' "$bg_pending" | grep -qxF "launch ${script_name}"; then
                            run_once_skipped=$((run_once_skipped + 1))
                            continue
                        fi
                    fi
                    run_once_bg_queue+=("$script_path")
                    continue
                fi
                sudo -u www-data php "$script_path"
                local run_once_rc=$?
                case "$run_once_rc" in
                    0)
                        run_once_ran=$((run_once_ran + 1))
                        print success "Ran run-once script: ${script_name}"
                        ;;
                    3) run_once_skipped=$((run_once_skipped + 1)) ;;
                    *)
                        run_once_failed=$((run_once_failed + 1))
                        print warning "run-once script ${script_name} exited with status ${run_once_rc}"
                        ;;
                esac
            done
            # Background scripts start only once the foreground ones are done. Launched
            # in the middle of the loop, they wrote to form_vl while the scripts after
            # them were still writing to it: one lab lost a foreground and a background
            # script to the same deadlock in a single upgrade.
            for script_path in "${run_once_bg_queue[@]}"; do
                local script_name bg_log
                script_name=$(basename "$script_path")
                bg_log="${run_once_logdir}/${script_name%.php}-$(date +%Y%m%d-%H%M%S).log"
                # www-data opens the log as well: root would write through a link
                as_web_user touch "$bg_log" 2>/dev/null || bg_log=/dev/null
                # shellcheck disable=SC2016
                nohup sudo -u www-data sh -c 'exec php "$1" >>"$2" 2>&1' sh "$script_path" "$bg_log" >/dev/null 2>&1 9>&- &
                run_once_bg=$((run_once_bg + 1))
                run_once_bg_notes+=("${script_name}: started in background, log ${bg_log}")
            done
            local run_once_summary="Run-once: ${run_once_ran} ran, ${run_once_skipped} already applied"
            if [ "$run_once_bg" -gt 0 ]; then
                run_once_summary="${run_once_summary}, ${run_once_bg} launched in background"
            fi
            if [ "$run_once_bg_running" -gt 0 ]; then
                run_once_summary="${run_once_summary}, ${run_once_bg_running} still running"
            fi
            if [ "$run_once_failed" -gt 0 ]; then
                print warning "${run_once_summary}, ${run_once_failed} failed (of ${run_once_total} script(s))."
            else
                print success "${run_once_summary} (of ${run_once_total} script(s))."
            fi
            # Name only the background scripts that have work, under the summary.
            if [ "${#run_once_bg_notes[@]}" -gt 0 ]; then
                ui_note "${run_once_bg_notes[@]}"
            fi
        fi
    fi

    # Cleanup
    if [ -f "${lis_path}/startup.php" ]; then
        sudo rm "${lis_path}/startup.php"
        as_web_user touch "${lis_path}/startup.php"
    fi

    if [ -f "${lis_path}/var/cache/CompiledContainer.php" ]; then
        sudo rm "${lis_path}/var/cache/CompiledContainer.php"
    fi

    if [ -f "${lis_path}/public/test.php" ]; then
        sudo rm "${lis_path}/public/test.php"
    fi

    phase_mark "cron + smoke check"
    # Cron job setup
    setup_intelis_cron "${lis_path}" || instances_without_cron+=("${lis_path}")

    # Smoke check BEFORE we disable maintenance so users never see a broken app.
    if ! smoke_check "${lis_path}"; then
        _apply_failure "smoke check failed"
        return 1
    fi

    # Apply succeeded — remove maintenance mode.
    disable_maintenance_mode "${lis_path}"

    # Set final permissions in background. The PID is kept rather than disowned
    # so the post-upgrade check at the end of the run can tell whether the pass
    # is still going and say so next to its ownership lines — it does not wait
    # on it: everything that check probes was already fixed by the quick-sync
    # ACL pass during apply.
    #
    # INTELIS_SHARED_FN_FRESH stops intelis-refresh re-downloading the shared
    # functions: this run fetched that exact file before anything else ran, and
    # repeating the round trip inside a job whose output is discarded is how a
    # stalled link turns into a silent multi-minute wait at the end of an
    # otherwise finished upgrade.
    #
    # The subshell ignores SIGINT deliberately. It is in this script's process
    # group, so a Ctrl+C anywhere later in the run would reach it too and take
    # the ownership pass down part-way through a tree it was halfway to fixing —
    # the one outcome worse than either finishing it or never starting it.
    # Ignoring the interrupt lets the pass run to completion in the background
    # whatever happens to the rest of the script.
    (trap '' INT
        INTELIS_SHARED_FN_FRESH=1 intelis-refresh -p "${lis_path}" -m full >/dev/null 2>&1 &&
            chown_app_tree "${lis_path}" || true) 9>&- &
    permission_pids+=("$!")

    # --- Report which commit-to-commit jump this update made ---
    local _change_summary=""
    if [ -n "$_old_sha" ] && [ -n "$_new_sha" ]; then
        if [ "$_old_sha" = "$_new_sha" ]; then
            _change_summary="commit ${_new_sha:0:12} (no code change — already current)"
            print info "Already at commit ${_new_sha:0:12} (no code change)."
        else
            _change_summary="${_old_sha:0:12} -> ${_new_sha:0:12}"
            print success "Updated commit ${_old_sha:0:12} -> ${_new_sha:0:12}"
            print info "  Compare: https://github.com/deforay/intelis/compare/${_old_sha}...${_new_sha}"
        fi
    elif [ -n "$_new_sha" ]; then
        _change_summary="now at ${_new_sha:0:12} (previous commit unknown)"
        print info "Now at commit ${_new_sha:0:12} (previous commit not recorded)."
    else
        _change_summary="commit unknown (no VERSION.txt)"
        print info "Commit SHA not available for this update (no VERSION.txt stamped)."
    fi
    instance_commit_change["${lis_path}"]="${_change_summary}"
    log_action "Instance ${lis_path} commit change: ${_change_summary}"

    print success "Instance ${lis_path} updated successfully."
    log_action "Instance ${lis_path} update complete."

    return 0
}

# Download and setup intelis-refresh script (once)
download_file "/usr/local/bin/intelis-refresh" "https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF:-master}/scripts/refresh.sh"
chmod +x /usr/local/bin/intelis-refresh

# Make sure the update command is installed for next time. Instances upgraded by
# running a downloaded copy of this script directly — the documented route until
# setup.sh started installing it — never gained the command, so every one of
# their updates began by fetching this file again by hand.
#
# Only when absent, which is also what keeps this safe: bash reads a script as
# it executes it, so overwriting the file currently being run would corrupt the
# rest of this run. If we are running as /usr/local/bin/intelis-update then it
# exists, and this does nothing.
if [ ! -x /usr/local/bin/intelis-update ]; then
    download_file "/usr/local/bin/intelis-update" "https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF:-master}/scripts/upgrade.sh"
    chmod +x /usr/local/bin/intelis-update
    print success "Update command installed. Next time, run: sudo intelis update"
fi

# Install or refresh the remote command runner (root-owned, systemd-timed).
# Idempotent — the installer overwrites the binary + unit files and reloads
# systemd. If any lab doesn't want remote commands, it can simply set
# global_config.remote_commands_enabled = 'no' (or leave it unset, the default);
# the courier then never drops markers and the runner is a 60s no-op.
#
# Best-effort: if the first lis_path doesn't contain the installer files yet
# (e.g. fresh install mid-upgrade), we skip gracefully. A subsequent upgrade
# will finish the install.
# Process each instance
total_instances=${#lis_paths[@]}

# Initialize status tracking
declare -a instance_statuses
for i in "${!lis_paths[@]}"; do
    instance_statuses[$i]="pending"
done

# Show initial status board for multi-instance runs
if [ "$total_instances" -gt 1 ]; then
    print_instance_status lis_paths instance_statuses
fi

for i in "${!lis_paths[@]}"; do
    # Mark current as running and show updated board
    if [ "$total_instances" -gt 1 ]; then
        instance_statuses[$i]="running"
        print_instance_status lis_paths instance_statuses
    fi

    instance_started_at=$(date +%s)
    phase_reset

    if upgrade_instance "${lis_paths[$i]}" "$((i+1))" "$total_instances" "$temp_dir"; then
        updated_instances+=("${lis_paths[$i]}")
        instance_statuses[$i]="done"
    else
        failed_instances+=("${lis_paths[$i]}")
        instance_statuses[$i]="failed"
    fi

    instance_seconds["${lis_paths[$i]}"]=$(( $(date +%s) - instance_started_at ))
    log_action "Instance ${lis_paths[$i]} took $(format_duration "${instance_seconds[${lis_paths[$i]}]}")"

    # Printed for a failed instance too: how far it got, and how long that took,
    # is the part of a failure report worth having.
    phase_report

    # Show status after completion
    if [ "$total_instances" -gt 1 ]; then
        print_instance_status lis_paths instance_statuses
    fi
done

# Prune old rollback snapshots, keeping the N most recent (including this run's),
# and the staging dirs of runs that have already finished.
prune_rollback_snapshots
prune_staging_dirs

# Legacy paths from the pre-refactor script — remove if they happen to exist
# (e.g. an older in-flight run crashed before cleanup).
[ -f master.tar.gz ] && rm master.tar.gz
[ -f "/tmp/vendor.tar.gz" ] && rm /tmp/vendor.tar.gz
[ -f "/tmp/vendor.tar.gz.sha256" ] && rm /tmp/vendor.tar.gz.sha256
true  # absorb nonzero exit from the tests above

# Reload Apache so the code that just landed is what gets served (mod_php, and
# opcache on instances running with validate_timestamps=0). Guarded by an `if`
# so a failed reload reports instead of tripping the ERR trap. PHP-FPM is not
# reloaded here: its OPcache picks up the new code through the self-heal in
# bootstrap.php, the same as mod_php's, and a reload would only wait on the
# requests that are running.
print header "Reloading Apache"
if apache2ctl -k graceful >/dev/null 2>&1 9>&- || systemctl reload apache2 >/dev/null 2>&1 || systemctl restart apache2 >/dev/null 2>&1; then
    print success "Apache reloaded."
    log_action "Apache reloaded after instance updates"
else
    print warning "Could not reload Apache. Reload it with: sudo systemctl reload apache2"
    log_action "Apache reload failed after instance updates"
fi

# Print summary
print header "Upgrade Summary"
if [ ${#updated_instances[@]} -gt 0 ]; then
    print success "Successfully updated ${#updated_instances[@]} instance(s):"
    # The list items are printed rather than passed through print, which stamps
    # every line with "Info:" or "Error:". Under a heading that has already said
    # how many succeeded and how many failed, the stamp is repeated on every row
    # and pushes the path — the part being read — to the right. The tick and the
    # cross carry the same meaning in a fraction of the width.
    for p in "${updated_instances[@]}"; do
        _took=""
        [ -n "${instance_seconds[$p]:-}" ] && _took="  ($(format_duration "${instance_seconds[$p]}"))"
        if [ -n "${instance_commit_change[$p]:-}" ]; then
            printf '   \033[1;92m✓\033[0m %s  \033[2m[%s]\033[0m%s\n' \
                "$p" "${instance_commit_change[$p]}" "$_took"
        else
            printf '   \033[1;92m✓\033[0m %s%s\n' "$p" "$_took"
        fi
    done
fi
if [ ${#failed_instances[@]} -gt 0 ]; then
    print error "Failed to update ${#failed_instances[@]} instance(s):"
    for p in "${failed_instances[@]}"; do
        _took=""
        [ -n "${instance_seconds[$p]:-}" ] && _took="  (after $(format_duration "${instance_seconds[$p]}"))"
        printf '   \033[1;91m✗\033[0m %s%s\n' "$p" "$_took"
    done
fi

# Installed from the code that has just arrived, not the code being replaced.
#
# This used to run before the instances were updated, so install-runner.sh read
# the previous release's systemd unit and installed that. A change to the unit
# therefore landed in the tree on one upgrade and only took effect on the next
# — which meant a unit that could not start stayed broken through an upgrade
# that contained its fix, and nothing said so.
#
# From the release staged for this run, never from an instance: an instance
# belongs to the web server's account, so a script root ran from it could be
# changed by anything that runs as the web app. The staged copy is root's
# alone, which root_only_tree checks before anything in it runs. The resolved
# path is both checked and used: a link on the way could be pointed elsewhere
# between the check and the run.
#
# The off-machine backup runner, for the same reason and from the same code.
# /usr/local/bin/intelis-backup.sh is generated by remote-backup.sh on the day
# backups are configured, and until now nothing ever rewrote it. A lab therefore
# kept running whatever runner it was first given: improvements to it shipped in
# release after release and reached nobody, because the only thing that installs
# one is a hand re-run of `intelis backup setup`, and nobody re-runs setup on
# something that is working. --refresh-runner asks no questions and does nothing
# at all where no backup is configured.
#
# Both runners only when an instance runs the release: a failed one was rolled
# back. The repair, backup and restore commands whether or not one did: they
# are what a failed upgrade is recovered with.
# Usage: refresh_from_release <staging dir> <instances updated> [backup config]
refresh_from_release() {
    local release_scripts="${1:+$1/intelis-master/scripts}" updated="${2:-0}"
    local backup_conf="${3:-/etc/intelis/backup.conf}" runner_installer backup_setup
    if [ -n "$release_scripts" ] && ! release_scripts="$(cd "$release_scripts" 2>/dev/null && pwd -P)"; then
        release_scripts=""
    fi
    if [ -z "$release_scripts" ] || ! root_only_tree "$release_scripts"; then
        print warning "The release's scripts at ${release_scripts:-(none)} are not root's alone, so the remote command runner, the backup runner and the repair commands were not refreshed."
        log_action "Skipped refreshing root's commands: ${release_scripts:-no staging dir} is not root-only"
        return 0
    fi

    runner_installer="${release_scripts}/install-runner.sh"
    if [ "$updated" -gt 0 ] && [ -f "$runner_installer" ]; then
        print header "Installing remote command runner"
        if bash "$runner_installer" --source-dir "$release_scripts" >>"$log_file" 2>&1; then
            print success "Remote command runner installed / refreshed."
            log_action "intelis-runner installed via $runner_installer"
        else
            print warning "Could not install the remote command runner. The upgrade continues. Details: $log_file"
            log_action "intelis-runner install failed"
        fi
    else
        log_action "Skipping runner install (no instance updated, or no installer at $runner_installer)"
    fi

    backup_setup="${release_scripts}/remote-backup.sh"
    if [ "$updated" -gt 0 ] && [ -f "$backup_setup" ] && [ -f "$backup_conf" ]; then
        if bash "$backup_setup" --refresh-runner >>"$log_file" 2>&1; then
            print success "Backup runner refreshed."
            log_action "backup runner refreshed via $backup_setup"
        else
            print warning "Could not refresh the backup runner. The existing one still works. Details: $log_file"
            log_action "backup runner refresh failed"
        fi
    fi

    install_root_commands "$release_scripts"
    return 0
}
refresh_from_release "$staging_dir" "${#updated_instances[@]}"

# Cleanup temp files.
# When running via --apply-prepared we leave the staging dir alone: the operator
# (or the remote-runner that prepared it) is responsible for its lifecycle.
# When we prepared it in this run, remove it only if every instance succeeded.
if [ -z "$apply_prepared_dir" ]; then
    if [ ${#failed_instances[@]} -eq 0 ] && [ -n "$staging_dir" ] && [ -d "$staging_dir" ]; then
        rm -rf "$staging_dir"
    elif [ ${#failed_instances[@]} -gt 0 ]; then
        print info "Leaving staging dir in place for debugging: ${staging_dir}"
    fi
fi


log_action "Upgrade complete. Updated: ${#updated_instances[@]}, Failed: ${#failed_instances[@]}"

# ---------------------------------------------------------------------------
# Post-upgrade preflight — advisory, never fatal.
#
# smoke_check already gated the upgrade on "does the app respond", and that gate
# has done its job by now. This is the other question: the upgrade completed, so
# what is still wrong with this instance? Schema behind the code, audit triggers
# not reinstalled, a directory the app cannot write to, an Apache php.ini nobody
# updated. All of it survives a successful upgrade silently.
#
# Run as www-data because that is who has to live with the answer, --quiet so a
# clean instance costs one line, and `|| true` because a finding here is
# information about the instance, not a failure of the upgrade — the upgrade is
# already done and its exit status must keep meaning what it meant.
#
# One thing has to settle before this runs, or it reports a problem that is
# already fixing itself:
#
#   MySQL. The config rewrite restarts the server, and on_exit_restore_mysql
#   brings it back — but that is an EXIT trap, so it fires AFTER everything here.
#   Left alone, the check catches the server mid-restart and reports "mysql is
#   deactivating" moments before the trap starts it cleanly. ensure_mysql_running
#   is a no-op when MySQL is already up, so calling it here costs nothing and the
#   trap still stands as the last guard.
#
# The background permission pass, by contrast, does NOT need settling: the
# writability the check probes was fixed synchronously during apply. When the
# pass is still going, a note beside the check says so instead of a wait.
# ---------------------------------------------------------------------------
if [ ${#updated_instances[@]} -gt 0 ]; then
    ensure_mysql_running "/etc/mysql/mysql.conf.d/mysqld.cnf" || true

    if [ ${#permission_pids[@]} -gt 0 ]; then
        # No waiting. This used to block (bounded at 3 minutes) so the check
        # below reported a settled tree — but everything that check actually
        # probes (var/ and the upload dirs) was already fixed synchronously
        # during apply by the quick-sync ACL pass, so the wait spent a minute
        # of the operator's time buying a verdict that was already in. The
        # full-tree pass is belt-and-braces over paths the check never looks
        # at; it keeps running in the background and finishes on its own,
        # exactly as it did when Ctrl+C ended the old wait early.
        _perm_still_running=0
        for _pid in "${permission_pids[@]}"; do
            if kill -0 "$_pid" 2>/dev/null; then
                _perm_still_running=1
                break
            fi
        done
        if [ "$_perm_still_running" -eq 1 ]; then
            print info "The final permission pass is still finishing in the background."
            print info "  If an ownership line below looks wrong, wait a minute, then run: intelis check"
            log_action "Permission pass still running at post-upgrade check; not waiting on it"
        fi
    fi

    print header "Post-Upgrade Check"
    for p in "${updated_instances[@]}"; do
        if [ ! -f "${p}/bin/preflight.php" ]; then
            continue
        fi
        if [ ${#updated_instances[@]} -gt 1 ]; then
            print info "${p}"
        fi
        sudo -u www-data php "${p}/bin/preflight.php" --quiet || true
    done
    print info "Full report any time: intelis check"
fi

# Total for the run, printed last so it is the line still on screen when the
# upgrade ends. It is wall clock from before the download, which is what the
# operator actually waited through -- the per-instance figures above will not
# add up to it, and are not meant to.
_total_seconds=$(( $(date +%s) - upgrade_started_at ))

# Why it failed, at the bottom where the screenshot is taken. The summary above
# lists the failed paths; this repeats the reason and, for a migration, the
# statement and the MySQL error migrate.php left behind, so nobody has to be
# asked to scroll up and find them.
if [ ${#failed_instances[@]} -gt 0 ]; then
    print header "Why the update failed"
    for p in "${failed_instances[@]}"; do
        printf '   \033[1;91m✗\033[0m %s: %s\n' "$p" "${instance_failure_reason[$p]:-see $log_file}"
        _failure_file="${p}/var/logs/migrate-last-failure.txt"
        # Read as www-data, for the same reason the post-update log is: a root
        # read would follow a symlink planted in var/logs onto the screen.
        if [ -s "$_failure_file" ]; then
            sudo -u www-data sed 's/^/       /' "$_failure_file"
        elif [ -n "${instance_failure_detail[$p]:-}" ]; then
            printf '%s\n' "${instance_failure_detail[$p]}" | sed 's/^/       /'
        fi
    done
    echo
fi

# PHP 8.4 still works, but 8.5 is where new installs go. Said once at the end,
# never acted on: the move is the operator's choice, made with --php 8.5.
if [ "$(current_php_branch)" = "8.4" ]; then
    print info "$(php_84_support_notice)"
    print info "  Move this server to PHP 8.5 with: intelis update --php 8.5"
fi

# Replace the installed intelis-update with the latest upgrade.sh, so the
# command that deploys keeps up with the app it deploys. Nothing else refreshes
# it when it is run directly or by intelis-runner: a server could keep a copy
# from months back, and a copy from before PHP-FPM support deployed without
# reloading PHP-FPM, so the sites served the old code until someone did.
#
# Only a working copy that differs is installed. It is written beside the
# installed one and moved into place. Bash reads this script as it runs, and a
# copy written over it in place made a test run skip its remaining steps and
# exit 0. Moved, the old file stays open and this run finishes on it. The new
# copy runs next time.
#
# Best-effort: nothing here may fail an upgrade that succeeded, so every step
# is guarded and the function always returns 0.
# Usage: refresh_installed_intelis_update <downloaded upgrade.sh> [installed command]
refresh_installed_intelis_update() {
    local src="$1" dest="${2:-/usr/local/bin/intelis-update}" tmp
    [ -f "$src" ] && [ -f "$dest" ] || return 0
    # A symlink is an admin's own setup: replacing it with a file would undo it.
    [ -L "$dest" ] && return 0
    cmp -s "$src" "$dest" && return 0
    # The function's own name proves it is a current upgrade.sh, not an error
    # page, and the last line that it was not cut short.
    if ! grep -q '^refresh_installed_intelis_update()' "$src" 2>/dev/null ||
        [ "$(tail -n 1 "$src" 2>/dev/null)" != '# intelis-update ends here' ] ||
        ! bash -n "$src" 2>/dev/null; then
        print warning "The downloaded intelis-update is not a working script, so ${dest} was left as it was."
        log_action "Skipped refreshing ${dest}: the download is not a working upgrade.sh"
        return 0
    fi
    tmp="$(mktemp "${dest}.new.XXXXXX" 2>/dev/null)" || tmp=""
    if [ -z "$tmp" ]; then
        print warning "Could not write beside ${dest}, so it was left as it was."
        log_action "Refreshing ${dest} failed: could not write beside it"
        return 0
    fi
    if cp "$src" "$tmp" 2>/dev/null && chmod 755 "$tmp" 2>/dev/null && mv -f "$tmp" "$dest" 2>/dev/null; then
        print info "Updated ${dest} to the latest version. It is used from the next run."
        log_action "Refreshed ${dest}"
    else
        rm -f "$tmp" 2>/dev/null || true
        print warning "Could not update ${dest}, so it was left as it was."
        log_action "Refreshing ${dest} failed"
    fi
    return 0
}

# Downloads the latest upgrade.sh to <file>, from GitHub, as the first install
# did. The instances and their scripts/ folders belong to www-data, so a copy
# taken from them could hand a compromised web app a script that root runs
# next time. HTTPS only, and no redirects, with either tool.
download_intelis_update() { # download_intelis_update <file>
    local url="https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF:-master}/scripts/upgrade.sh"
    # wget's -T limits a stall, not the whole download: a link that trickles
    # bytes would otherwise hold a finished upgrade open, and a remote one past
    # the runner's time limit.
    local deadline=()
    command -v timeout >/dev/null 2>&1 && deadline=(timeout 60)
    if command -v wget >/dev/null 2>&1; then
        "${deadline[@]}" wget -q --https-only --max-redirect=0 -T 15 -t 2 -O "$1" "$url" 2>/dev/null
    elif command -v curl >/dev/null 2>&1; then
        "${deadline[@]}" curl -fsS --proto '=https' --max-redirs 0 --connect-timeout 15 --max-time 60 --retry 1 -o "$1" "$url" 2>/dev/null
    else
        return 1
    fi
}

# Refreshes the installed intelis-update after an upgrade that updated at
# least one instance. Always returns 0.
# Usage: self_refresh_intelis_update <instances updated> [installed command]
self_refresh_intelis_update() {
    local updated="${1:-0}" dest="${2:-/usr/local/bin/intelis-update}" new
    [ "$updated" -gt 0 ] 2>/dev/null || return 0
    new="$(mktemp 2>/dev/null)" || new=""
    if [ -n "$new" ] && download_intelis_update "$new"; then
        refresh_installed_intelis_update "$new" "$dest"
    else
        print warning "Could not download the latest intelis-update, so the installed one was kept."
        log_action "intelis-update self-refresh skipped: download failed"
    fi
    if [ -n "$new" ]; then
        rm -f "$new" 2>/dev/null || true
    fi
    return 0
}

self_refresh_intelis_update "${#updated_instances[@]}"
# Counted again, so the total includes the download above
_total_seconds=$(( $(date +%s) - upgrade_started_at ))

print info "Total time: $(format_duration "${_total_seconds}")"
log_action "Upgrade finished in $(format_duration "${_total_seconds}")"

if [ ${#instances_without_cron[@]} -gt 0 ]; then
    for p in "${instances_without_cron[@]}"; do
        warn_scheduled_tasks_not_set_up "$p"
    done
fi

# A copy that does not end with this line was cut short: refresh_installed_intelis_update refuses it.
# intelis-update ends here
