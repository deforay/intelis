#!/bin/bash

# To install (download to a file, then run it):
#   cd ~ && wget -O setup.sh "https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=$(date +%s)" && sudo bash setup.sh
#
# Do NOT pipe it (curl ... | bash): the interactive prompts would read the
# script's own text from stdin and corrupt the run. The script detects a piped
# invocation and refuses to start.
#
# Options:
#   --database=<path>, --db=<path>
#       Import the given SQL dump into the 'vlsm' database instead of the
#       bundled sql/init.sql seed. Accepts absolute or relative paths.
#       Supported formats: .sql, .sql.gz, .sql.zst
#       Equivalent long forms also work: --database <path> | --db <path>
#
#   --restore-from-backup-folder=<folder>
#       Restore the newest backup in a lab's backups folder (the one holding
#       db/ and config/), e.g. one copied off a machine that has died. An
#       encrypted backup is opened with the old database password, read from
#       the config backups in that folder, so no key has to be typed.
#       --db <folder> and --db latest:<folder> do the same.
#
#   --move-file[=<file or folder>]
#       Restore a lab from the file "intelis move" wrote on its old machine.
#       Asks for the move code shown there, then restores everything and checks
#       that every record arrived. Without a path, setup looks for the file on
#       the drives plugged into this machine. Setup also looks there by itself
#       when no backup is named, and offers the file it finds.
#
#   --db-strategy=<drop|rename|use>
#       What to do if a 'vlsm' database already exists:
#         drop   - delete the existing database and create a fresh one
#         rename - back it up to vlsm_YYYYMMDD_HHMMSS, then create fresh (default)
#         use    - keep it as-is and skip the import entirely
#       May also be supplied via the INTELIS_DB_STRATEGY env var.
#       If omitted and a non-empty 'vlsm' DB is found, the script will prompt.
#
#   --php=<version>
#       PHP major.minor version to install via lamp-setup.sh (e.g. 8.4, 8.5).
#       Defaults to 8.5. Equivalent long form: --php <version>
#
#   --fpm | --mod-php
#       How Apache runs PHP. A new machine gets PHP-FPM unless --mod-php is
#       given. A machine that already runs PHP keeps how it runs it, unless
#       --fpm or --mod-php is given. Switching a machine that serves other
#       sites covers all of them: each one is tested before and after, and
#       Apache goes back to mod_php if any of them stops working.
#
#   --server-name=<name>
#       Serve this installation under the given hostname instead of the default
#       'intelis'. Setup only asks for a web address on a central server (STS);
#       use this for the uncommon lab machine that has an address of its own.
#
#   --resume
#       Skip the database setup/import step (only allowed after a previous
#       successful import; requires the setup-db-complete.checkpoint file).
#
# Examples:
#   sudo bash setup.sh --database=/root/backup.sql.gz
#   sudo bash setup.sh --db ./dump.sql --db-strategy=drop
#   sudo bash setup.sh --restore-from-backup-folder=/media/usb/backups
#   sudo bash setup.sh --php=8.5 --database=/root/backup.sql.gz
#   sudo INTELIS_DB_STRATEGY=use bash setup.sh

# Refuse to run when piped into a shell (curl ... | bash). With a pipe the
# shell's stdin IS the script, so the interactive prompts below would consume the
# script's own lines instead of the operator's input — corrupting the hostname,
# the STS URL, etc., and eventually failing with a confusing "syntax error".
# Download the script to a file first, then run it. (A real file argument makes
# BASH_SOURCE[0] point at an existing file; a piped run leaves it empty.)
if [ ! -f "${BASH_SOURCE[0]:-/dev/null}" ]; then
    echo "ERROR: Do not pipe this script into bash. The prompts read the script itself as their answers."
    echo "Download it first, then run it:"
    echo "  wget -O setup.sh \"https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=\$(date +%s)\""
    echo "  sudo bash setup.sh"
    exit 1
fi

# Check if running as root
if [ "$EUID" -ne 0 ]; then
    print error "Need admin privileges for this script. Run sudo -s before running this script or run this script with sudo"
    exit 1
fi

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

# wget where it exists, curl otherwise — a minimal Ubuntu image has curl and no
# wget, and this is line one of an install, so failing here means failing before
# anything has told the operator what is wrong.
if command -v wget >/dev/null 2>&1; then
    download_to() { wget -q -O "$1" "$2"; }
elif command -v curl >/dev/null 2>&1; then
    download_to() { curl -fsSL -o "$1" "$2"; }
else
    download_to() { return 1; }
fi

# Stage the download and swap it in only once it looks like the real thing:
# `wget -O` and `curl -o` both truncate the destination before transferring, so
# a network hiccup leaves a zero-byte file that exists, sources cleanly, and
# defines nothing. See the same guard in upgrade.sh, where that reached a lab.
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

# Existing is not the same as usable — check for a function it must define
# before prepare_system runs anything as root.
if ! declare -F prepare_system >/dev/null 2>&1; then
    echo "shared-functions.sh at $SHARED_FN_PATH is unusable (truncated or corrupt)."
    echo "Delete it and run this again: sudo rm -f $SHARED_FN_PATH"
    exit 1
fi

prepare_system

log_file="/tmp/intelis-setup-$(date +'%Y%m%d-%H%M%S').log"

# Error trap
trap 'error_handling "${BASH_COMMAND}" "$LINENO" "$?"' ERR

# Capture the directory we were launched from so the EXIT cleanup can still find
# transient downloads after we cd into the install path mid-run.
SETUP_CWD="$(pwd)"

# Best-effort cleanup of transient artifacts so an aborted run doesn't leave
# half-downloaded tarballs or temp dirs behind for the next attempt.
cleanup_on_exit() {
    [ -n "${temp_dir:-}" ] && rm -rf "${temp_dir}" 2>/dev/null || true
    rm -f "${SETUP_CWD}/master.tar.gz" "${SETUP_CWD}/lamp-setup.sh" 2>/dev/null || true
    [ -n "${lis_path:-}" ] && rm -f "${lis_path}/vendor.tar.gz" "${lis_path}/vendor.tar.gz.sha256" 2>/dev/null || true
    # Plaintext decrypted from an encrypted backup must never be left on disk.
    [ -n "${_GPG_DECRYPT_TMP:-}" ] && rm -rf "${_GPG_DECRYPT_TMP}" 2>/dev/null || true
    [ -n "${intelis_move_dir:-}" ] && rm -rf "${intelis_move_dir}" 2>/dev/null || true
    release_move_drive
    # Setup stopped while the site was offline for the database step. It stays
    # offline: the database may be empty or half-restored.
    if [ "${intelis_site_offline:-false}" = true ]; then
        echo "The InteLIS site is offline because setup did not finish. Fix the error above, then run setup again." >&2
    fi
}
# The drive find_move_file opened itself. One the desktop opened is left alone.
MOVE_WORK="${INTELIS_MOVE_WORK_DIR:-/var/lib/intelis-move}"
MOVE_DRIVE_MOUNT="${MOVE_WORK}/drive"
move_drive_mounted=false
release_move_drive() {
    if $move_drive_mounted; then umount "$MOVE_DRIVE_MOUNT" 2>/dev/null || true; fi
    move_drive_mounted=false
}
trap cleanup_on_exit EXIT

# --- DB strategy resolution: env/flag/prompt ---
resolve_db_strategy() {
    local strategy="$1"        # from flag (optional)
    local env_strategy="${INTELIS_DB_STRATEGY:-}"
    local resolved=""

    # explicit CLI flag wins
    if [[ -n "$strategy" ]]; then
        resolved="$strategy"
    elif [[ -n "$env_strategy" ]]; then
        resolved="$env_strategy"
    fi

    # normalize
    case "$resolved" in
        drop|DROP)   resolved="drop"   ;;
        rename|RENAME) resolved="rename" ;;
        use|USE|keep|KEEP) resolved="use" ;;
        "") resolved="" ;;
        *)  echo "Unknown db strategy: $resolved"; resolved="";;
    esac

    echo "$resolved"
}

prompt_db_strategy() {
    local tty="/dev/tty"
    # Same three answers as the upfront question, worded the same way. This is
    # the copy most operators will actually see, because the upfront one is only
    # asked when a database was already found before setup started.
    #
    # Written straight to the tty because the caller captures stdout.
    {
        echo
        echo "This machine already has a 'vlsm' database with data in it."
        echo "  1) Keep a copy, then start fresh. The copy is renamed vlsm_YYYYMMDD_HHMMSS. Nothing is lost. (default)"
        echo "  2) Leave it alone and use it. Nothing is imported. Choose this when reinstalling over live data."
        echo "  3) Delete it. The existing data is destroyed permanently."
    } >"$tty"

    # The order matches the list above, safest first, and anything unrecognised
    # falls to the same safe answer. Nothing here may map to "drop" by accident:
    # that branch deletes a lab's data with no copy kept.
    read -r -p "Enter choice [1=keep a copy (default), 2=use it, 3=delete]: " choice <"$tty"
    case "${choice:-1}" in
        1) echo "rename" ;;
        2) echo "use"    ;;
        3) echo "drop"   ;;
        *) echo "rename" ;;
    esac
}



mysql_exec() { mysql -e "$*"; }

# Dump files newest first, by the timestamp db-tools puts in the name
# (<db>-YYYYMMDD-HHMMSS-...), falling back to the file's modified time. Backups
# copied off a dead machine onto a USB drive or through Windows often come out
# with the copy time as their modified time, so `ls -t` alone can pick an old
# dump as the newest. Missing paths (unmatched globs) are skipped.
dumps_newest_first() {
    local f key
    for f in "$@"; do
        [[ -f "$f" ]] || continue
        if [[ "$(basename "$f")" =~ -([0-9]{8})-([0-9]{6})- ]]; then
            key="${BASH_REMATCH[1]}${BASH_REMATCH[2]}"
        else
            key="$(date -r "$f" +%Y%m%d%H%M%S)"
        fi
        printf '%s\t%s\n' "$key" "$f"
    done | sort -r | cut -f2-
}


handle_database_setup_and_import() {
    local sql_file="${1:-${lis_path}/sql/init.sql}"
    local default_sql_file="${lis_path}/sql/init.sql"
    local is_user_supplied_dump=false

    # Clear the checkpoint before starting so interrupted imports cannot be resumed as if they succeeded.
    rm -f "${db_setup_checkpoint_file}"

    if [[ -n "$1" ]]; then
        is_user_supplied_dump=true
    fi

    # Detect DB status
    local db_exists db_not_empty
    db_exists=$(mysql -sse "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='vlsm';")
    db_not_empty=$(mysql -sse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='vlsm';")

    # Helper: rename + reset vlsm
    perform_backup_rename() {
        echo "Backing up and resetting 'vlsm'..."
        log_action "Renaming existing 'vlsm' database to backup and recreating..."
        ts="$(date +%Y%m%d_%H%M%S)"
        new_db_name="vlsm_${ts}"
        mysql_exec "CREATE DATABASE ${new_db_name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

        # Collect all base tables
        mapfile -t _tables < <(mysql -Nse "SELECT TABLE_NAME FROM information_schema.tables
                                        WHERE table_schema='vlsm' AND TABLE_TYPE='BASE TABLE';")

        if ((${#_tables[@]})); then
            # Build one atomic RENAME TABLE statement: RENAME TABLE vlsm.`t1` TO vlsm_ts.`t1`, ...
            rename_sql="RENAME TABLE "
            sep=""
            for t in "${_tables[@]}"; do
                rename_sql+="${sep}vlsm.\`${t}\` TO ${new_db_name}.\`${t}\`"
                sep=", "
            done
            # MySQL refuses to rename a table with triggers into another schema.
            # The application makes its audit triggers again when it starts.
            # They are saved first, to be put back if the copy fails.
            _triggers_file="$(mktemp)"
            if ! mysqldump --no-create-info --no-data --triggers --skip-add-locks vlsm >"$_triggers_file"; then
                print error "The existing database could not be read, so setup stopped. It was not changed."
                exit 1
            fi
            while read -r _trigger; do
                [[ -z "$_trigger" ]] || mysql -e "DROP TRIGGER vlsm.\`${_trigger}\`"
            done < <(mysql -Nse "SELECT TRIGGER_NAME FROM information_schema.triggers WHERE trigger_schema='vlsm';")
            # The old database is dropped below, so nothing may be left in it.
            if ! mysql -e "SET FOREIGN_KEY_CHECKS=0; ${rename_sql}; SET FOREIGN_KEY_CHECKS=1;"; then
                mysql vlsm <"$_triggers_file" || print warning "Its audit triggers are saved in ${_triggers_file}."
                print error "The existing database could not be kept as a copy, so setup stopped. It was not deleted."
                log_action "Renaming the vlsm database to ${new_db_name} failed"
                exit 1
            fi
            rm -f "$_triggers_file"
        fi
        if [[ "$(mysql -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='vlsm' AND TABLE_TYPE='BASE TABLE';")" != 0 ]]; then
            print error "The existing database could not be kept as a copy, so setup stopped. It was not deleted."
            exit 1
        fi

        # Recreate views in backup (strip DEFINER)
        while read -r view; do
            [[ -z "$view" ]] && continue
            def=$(mysql -Nse "SHOW CREATE VIEW vlsm.\`${view}\`\G" | sed -n 's/^ *Create View: \(.*\)$/\1/p' | sed -E 's/DEFINER=`[^`]+`@`[^`]+` //')
            [[ -n "$def" ]] && mysql -D "${new_db_name}" -e "$def"
        done < <(mysql -Nse "SELECT TABLE_NAME FROM information_schema.views WHERE table_schema='vlsm';")

        # Remove the now-empty schema and recreate fresh to avoid leftover routines/events
        mysql_exec "DROP DATABASE vlsm;"
        mysql_exec "CREATE DATABASE vlsm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        echo "Backup complete: ${new_db_name}"

        # Prune old renamed backups (keep the most recent BACKUP_KEEP) so repeated
        # rename-strategy runs don't accumulate full DB copies and fill the disk.
        mapfile -t _old_db_backups < <(mysql -Nse "SELECT schema_name FROM information_schema.schemata WHERE schema_name REGEXP '^vlsm_[0-9]{8}_[0-9]{6}$' ORDER BY schema_name DESC;" | tail -n +$((BACKUP_KEEP + 1)))
        for _old_db in "${_old_db_backups[@]}"; do
            [ -z "$_old_db" ] && continue
            print info "Pruning old database backup: ${_old_db}"
            mysql_exec "DROP DATABASE \`${_old_db}\`;"
            log_action "Pruned old database backup: ${_old_db}"
        done
    }

    recreate_vlsm_database() {
        mysql_exec "SET FOREIGN_KEY_CHECKS=0; DROP DATABASE IF EXISTS vlsm; SET FOREIGN_KEY_CHECKS=1;"
        mysql_exec "CREATE DATABASE vlsm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    }

    # Inspect magic bytes (and tar header at offset 257) to figure out what
    # the file actually is, rather than trusting the extension. This catches
    # tar.gz archives renamed to .sql.gz, truncated dumps, and other lies.
    detect_dump_format() {
        local file="$1"
        local hex2 hex4

        hex2=$(head -c 2 "$file" 2>/dev/null | od -An -tx1 | tr -d ' \n')
        hex4=$(head -c 4 "$file" 2>/dev/null | od -An -tx1 | tr -d ' \n')

        # gzip: 1f 8b — could be a gzipped SQL dump, or a tar.gz archive.
        if [[ "$hex2" == "1f8b" ]]; then
            local inner_magic
            inner_magic=$(gunzip -c "$file" 2>/dev/null | dd bs=1 skip=257 count=5 2>/dev/null)
            if [[ "$inner_magic" == "ustar" ]]; then
                echo "tar.gz"
            else
                echo "gzip"
            fi
            return
        fi

        # zstd: 28 b5 2f fd
        if [[ "$hex4" == "28b52ffd" ]]; then
            echo "zstd"
            return
        fi

        # Uncompressed tar: "ustar" at offset 257
        if [[ "$(dd if="$file" bs=1 skip=257 count=5 2>/dev/null)" == "ustar" ]]; then
            echo "tar"
            return
        fi

        # Plain SQL heuristic: look for typical mysqldump tokens in the head.
        if head -c 2048 "$file" 2>/dev/null \
            | grep -aqiE '(^|[[:space:]])(--[[:space:]]|/\*|CREATE[[:space:]]|INSERT[[:space:]]|DROP[[:space:]]|SET[[:space:]]|USE[[:space:]]|LOCK[[:space:]]|START[[:space:]]+TRANSACTION)'; then
            echo "sql"
            return
        fi

        echo "unknown"
    }

    # Database passwords from the config backups (config-*.tgz, written by
    # bin/backup-configs.php) in the config folder beside the dump folder, newest
    # first, one per line, without repeats. db-tools keys an encrypted backup on
    # the database password of the machine that made it, and on a replacement
    # machine this is the only place that password survives. It is read out of
    # the PHP source as a literal and never by running the file.
    old_config_db_passwords() {
        local config_dir src pw
        local -A seen=()
        config_dir="$(dirname "$(dirname "$1")")/config"
        [[ -d "$config_dir" ]] || return 0
        while IFS= read -r src; do
            case "$src" in
                *.tgz) pw="$(tar -xzOf "$src" --wildcards '*config.production.php' 2>/dev/null || true)" ;;
                *)     pw="$(cat "$src" 2>/dev/null || true)" ;;
            esac
            # The value setup.sh writes: a PHP single-quoted string, where only
            # \\ and \' are escapes.
            pw="$(printf '%s' "$pw" | perl -ne 'if (/\$systemConfig\[\x27database\x27\]\[\x27password\x27\]\s*=\s*\x27((?:[^\x27\\]|\\.)*)\x27/) { ($p = $1) =~ s/\\([\\\x27])/$1/g; print $p; exit }')"
            [[ -n "$pw" && -z "${seen[$pw]:-}" ]] || continue
            seen[$pw]=1
            printf '%s\n' "$pw"
        done < <(ls -1t "$config_dir"/config-*.tgz "$config_dir"/config.production.php 2>/dev/null)
    }

    import_sql_dump_into_vlsm() {
        local import_file="$1"
        local import_pid import_status detected

        # Encrypted (.gpg) backup: decrypt to a temp file with its inner name, then
        # fall through to the normal detect/validate/import path unchanged. db-tools
        # encrypts with gpg --symmetric AES256. The passphrase is resolved in order:
        #   1) --encryption-password  (offline recovery code / fixed key),
        #   2) --recovery-token       (exchanged with the STS for the key),
        #   3) legacy backups         (a DB password + the 32-char filename
        #      token: this machine's, then the old machine's from the config
        #      backups beside the dumps).
        if [[ "$import_file" == *.gpg ]]; then
            if ! command -v gpg >/dev/null 2>&1; then
                print error "Backup ${import_file} is encrypted but gpg is not installed."
                log_action "gpg missing for encrypted import: ${import_file}"
                return 1
            fi

            local _pp="" _base
            _base="$(basename "$import_file")"
            if [[ -n "$intelis_enc_password" ]]; then
                _pp="$intelis_enc_password"
            elif [[ -n "$intelis_recovery_token" ]]; then
                if [[ -z "$remote_sts_url" ]]; then
                    print error "--recovery-token needs an STS URL, but none is configured."
                    log_action "recovery-token given without STS URL"
                    return 1
                fi
                print info "Retrieving backup key from STS using the recovery token..."
                _pp="$(curl -fsS -X POST "${remote_sts_url%/}/remote/v2/backup-key-release.php" \
                        -H 'Content-Type: application/json' \
                        --data "{\"recoveryToken\":\"${intelis_recovery_token}\"}" 2>/dev/null \
                        | sed -n 's/.*"key"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p')"
                if [[ -z "$_pp" ]]; then
                    print error "Could not retrieve the backup key from the STS."
                    print info  "Check the STS URL, and that the token is approved and not expired or already used."
                    log_action "STS backup key release failed for ${import_file}"
                    return 1
                fi
            fi

            # Every key worth trying, in order. An explicit key or a token is the
            # only candidate. Otherwise it is a db-tools backup keyed on the old
            # machine's database password plus the code in its file name: this
            # machine's password first (a same-machine reinstall), then each
            # password found in the config backups beside the dumps (a backup
            # carried off a machine that no longer exists).
            local -a _keys=()
            local _key _opened=false _tried_configs=false
            if [[ -n "$_pp" ]]; then
                _keys+=("$_pp")
            elif [[ "$_base" =~ -[0-9]{8}-[0-9]{6}-([A-Za-z0-9]{32})\. ]]; then
                local _code="${BASH_REMATCH[1]}" _old_pw
                _keys+=("${mysql_root_password}${_code}")
                while IFS= read -r _old_pw; do
                    _tried_configs=true
                    [[ "$_old_pw" == "$mysql_root_password" ]] || _keys+=("${_old_pw}${_code}")
                done < <(old_config_db_passwords "$import_file")
            else
                print error "Encrypted backup needs a key: ${import_file}"
                print info  "Re-run with --recovery-token=<token from your STS admin> or --encryption-password=<recovery code>."
                log_action "Encrypted backup without key material: ${import_file}"
                return 1
            fi

            _GPG_DECRYPT_TMP="$(mktemp -d)"
            local _decrypted="${_GPG_DECRYPT_TMP}/$(basename "${import_file%.gpg}")"
            # A wrong key fails at the session key, before any data is read, so
            # trying several costs nothing on a large dump.
            for _key in "${_keys[@]}"; do
                if printf '%s' "$_key" | gpg --batch --yes --pinentry-mode loopback \
                        --passphrase-fd 0 -o "$_decrypted" --decrypt "$import_file" 2>/dev/null; then
                    _opened=true
                    break
                fi
            done
            if ! $_opened; then
                print error "Failed to decrypt ${import_file} (wrong key, or corrupt file)."
                if [[ -z "${intelis_enc_password}${intelis_recovery_token}" ]]; then
                    if $_tried_configs; then
                        print info "Tried this machine's MySQL password and every password in the settings backups beside it."
                    else
                        print info "No settings backups (config-*.tgz) were found next to the dump folder to read the old password from."
                    fi
                    print info "Pass the old machine's key as --encryption-password=<code>, or use --recovery-token."
                fi
                log_action "gpg decryption failed for ${import_file}"
                return 1
            fi
            print info "Decrypted ${_base} for import."
            log_action "Decrypted encrypted backup ${_base}"
            import_file="$_decrypted"
        fi

        detected="$(detect_dump_format "$import_file")"

        # Reject archives outright — these are not SQL dumps and would feed
        # mysql binary garbage.
        case "$detected" in
            tar|tar.gz)
                print error "Refusing to import ${detected} archive: ${import_file}"
                print info  "Expected a mysqldump-style file (.sql, .sql.gz, or .sql.zst), not a tar archive."
                log_action "Refused archive (${detected}) presented as SQL dump: ${import_file}"
                return 1
                ;;
            unknown)
                print error "Could not identify ${import_file} as SQL, gzip, or zstd."
                print info  "File may be truncated, encrypted, or in an unsupported format."
                log_action "Unrecognized dump format: ${import_file}"
                return 1
                ;;
        esac

        # Cross-check the declared extension against the detected content so
        # mislabeled files fail loudly before we touch the database.
        case "$import_file" in
            *.sql.gz|*.gz)
                if [[ "$detected" != "gzip" ]]; then
                    print error "${import_file} has a .gz extension but is not gzip-compressed (detected: ${detected})."
                    log_action "Extension/content mismatch (.gz vs ${detected}): ${import_file}"
                    return 1
                fi
                ;;
            *.sql.zst|*.zst)
                if [[ "$detected" != "zstd" ]]; then
                    print error "${import_file} has a .zst extension but is not zstd-compressed (detected: ${detected})."
                    log_action "Extension/content mismatch (.zst vs ${detected}): ${import_file}"
                    return 1
                fi
                ;;
            *.sql)
                if [[ "$detected" != "sql" ]]; then
                    print error "${import_file} has a .sql extension but content looks like ${detected}."
                    log_action "Extension/content mismatch (.sql vs ${detected}): ${import_file}"
                    return 1
                fi
                ;;
        esac

        # Ensure required decompressor is available before kicking off the import.
        if [[ "$detected" == "zstd" ]] && ! command -v zstd >/dev/null 2>&1; then
            print error "zstd is not installed but ${import_file} is zstd-compressed."
            print info  "Install zstd (e.g. 'apt-get install -y zstd') and retry."
            log_action "Missing zstd binary for import of ${import_file}"
            return 1
        fi

        # Run the import in a child process so we can show progress for large dumps.
        (
            set -o pipefail

            case "$detected" in
                gzip) gunzip -c "$import_file" | mysql vlsm ;;
                zstd) zstd -dc  "$import_file" | mysql vlsm ;;
                sql)  mysql vlsm < "$import_file" ;;
            esac
        ) &
        import_pid=$!

        spinner "${import_pid}" "Importing database dump (${detected})..."
        wait "${import_pid}"
        import_status=$?

        return "${import_status}"
    }

    prompt_failed_import_fallback() {
        local failed_file="$1"
        local tty="/dev/tty"

        {
            echo
            echo "Setup could not import this file: ${failed_file}"
            echo "The file itself is not changed. Choose how to continue:"
            echo "  1) Stop setup, then run it again with the right backup or key. (default)"
            echo "  2) Start with a new InteLIS database instead. The lab's data is not restored."
            echo "  3) Start with an empty database. For support staff only."
        } >"$tty"

        # Stop is the default. A new database as the default turned one press
        # of Enter on a backup that would not decrypt into an empty lab that
        # setup then called complete.
        read -r -p "Enter choice [1=stop (default), 2=new database, 3=empty]: " choice <"$tty" || choice=""
        case "${choice:-1}" in
            2) echo "seed"  ;;
            3) echo "blank" ;;
            *) echo "abort" ;;
        esac
    }

    local strategy
    strategy="$(resolve_db_strategy "$DB_STRATEGY_FLAG")"
    if [[ -z "$strategy" && "$db_exists" -eq 1 && "$db_not_empty" -gt 0 ]]; then
    strategy="$(prompt_db_strategy)"
    fi
    echo "→ Selected strategy: ${strategy:-rename}"

    if [[ "$db_exists" -eq 1 && "$db_not_empty" -gt 0 ]]; then
        case "$strategy" in
            drop)
                echo "Dropping existing 'vlsm' database..."
                log_action "Dropping existing 'vlsm' database..."
                mysql_exec "SET FOREIGN_KEY_CHECKS=0; DROP DATABASE IF EXISTS vlsm; SET FOREIGN_KEY_CHECKS=1;"
                mysql_exec "CREATE DATABASE vlsm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
                ;;
            rename)
                perform_backup_rename
                ;;
            use)
                echo "Using existing 'vlsm' database as-is. Skipping schema import."
                log_action "Using existing vlsm database; skipping import."
                mysql -e "CREATE DATABASE IF NOT EXISTS interfacing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
                [[ -f "${lis_path}/sql/interface-init.sql" ]] && mysql interfacing < "${lis_path}/sql/interface-init.sql" 2>/dev/null || true
                return 0
                ;;
            *)
                echo "No valid database strategy given. Using rename: the existing database is kept as a copy."
                perform_backup_rename
                ;;
        esac
    else
        # Ensure DBs exist if we got here with empty/non-existent db
        mysql -e "CREATE DATABASE IF NOT EXISTS vlsm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    fi

    mysql -e "CREATE DATABASE IF NOT EXISTS interfacing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

    echo "Importing base schema into 'vlsm' from: ${sql_file}"
    if ! import_sql_dump_into_vlsm "$sql_file"; then
        if [[ "$is_user_supplied_dump" == true ]]; then
            print warning "Import failed for user-provided dump: ${sql_file}"
            log_action "User-provided database import failed: ${sql_file}"

            fallback_choice="$(prompt_failed_import_fallback "$sql_file")"
            case "$fallback_choice" in
                seed)
                    # Recreate the database first so we do not keep a partially imported schema.
                    recreate_vlsm_database
                    echo "Falling back to default seed: ${default_sql_file}"
                    log_action "Falling back to default seed after failed import: ${sql_file}"
                    import_sql_dump_into_vlsm "$default_sql_file"
                    ;;
                blank)
                    # Recreate the database first so we leave the instance in a known empty state.
                    recreate_vlsm_database
                    echo "Continuing with a blank 'vlsm' database."
                    log_action "Continuing with blank database after failed import: ${sql_file}"
                    ;;
                *)
                    print error "Setup stopped because the backup could not be restored."
                    [[ -n "${new_db_name:-}" ]] && print info "The database this machine had before is kept as ${new_db_name}."
                    log_action "Setup aborted after failed database import: ${sql_file}"
                    exit 1
                    ;;
            esac
        else
            return 1
        fi
    elif [[ "$is_user_supplied_dump" == true ]]; then
        # A lab's backup holds the lab's administrator. One without is of a
        # database nobody finished setting up, such as a new machine's own
        # dump: restoring it leaves the lab at the first-run setup page, and the
        # menu offers it first when it is the newest file in the folder.
        local _admins
        _admins="$(mysql -Nse "SELECT COUNT(*) FROM vlsm.user_details WHERE role_id = 1" 2>/dev/null || echo 0)"
        if [[ ! "$_admins" =~ ^[0-9]+$ ]] || [[ "$_admins" -eq 0 ]]; then
            print warning "This backup holds no administrator, so it is not a lab's data: ${sql_file}"
            log_action "Restored backup holds no administrator: ${sql_file}"
            if ! ask_yes_no "Keep this database anyway?" "no"; then
                print error "Setup stopped. Run setup again and choose another backup."
                [[ -n "${new_db_name:-}" ]] && print info "The database this machine had before is kept as ${new_db_name}."
                log_action "Setup stopped: restored backup holds no administrator: ${sql_file}"
                exit 1
            fi
            log_action "Operator kept a restored backup with no administrator: ${sql_file}"
        fi
    fi

    # Audit Trail v2 triggers are created later (after `composer post-install`
    # runs migrations so audit_log exists). The legacy sql/audit-triggers.sql
    # was retired with v2.
    [[ -f "${lis_path}/sql/interface-init.sql"   ]] && mysql interfacing  < "${lis_path}/sql/interface-init.sql"

    echo "Database setup/import completed."
    log_action "Database setup/import completed (strategy: ${strategy:-create})."

    mkdir -p "$(dirname "${db_setup_checkpoint_file}")"
    # A move is complete only after its records are checked, and says so itself.
    [[ -z "$intelis_move_dir" ]] || return 0
    # The second line names the backup that was restored, empty for a new
    # database, so a re-run with another backup imports it.
    if [[ "$is_user_supplied_dump" == true ]]; then
        printf 'completed\n%s\n' "$sql_file" >"${db_setup_checkpoint_file}"
    else
        printf 'completed\n\n' >"${db_setup_checkpoint_file}"
    fi
    log_action "Database setup checkpoint written to ${db_setup_checkpoint_file}."
}


# Gather every interactive answer up front so the rest of the run is
# unattended. Anything that needs MySQL or extracted files (password
# verification, ~/.my.cnf write, vhost config) is deferred to its original place but uses the values collected here.
# Validator for the install folder, passed to ask_text.
#
# A relative path lands wherever setup happened to be started, and a system
# folder gets its contents replaced. Both are refused here, with the fix named,
# so the operator types again instead of breaking the machine.
_validate_install_path() {
    local candidate="${1%/}"
    if [[ "$1" != /* ]]; then
        print error "'${1}' is not a full path. A full path starts with /"
        print info "To keep the suggested folder, type /var/www/intelis or press enter."
        return 1
    fi
    if [[ "$candidate" =~ [[:space:]\'\"\\\$\`] ]]; then
        print error "The folder path cannot contain spaces, quotes, \\, \$ or \`."
        return 1
    fi
    case "$candidate" in
        ""|/bin|/boot|/dev|/etc|/home|/lib|/lib64|/opt|/proc|/root|/run|/sbin|/srv|/sys|/tmp|/usr|/usr/local|/usr/bin|/usr/bin/*|/usr/sbin|/usr/sbin/*|/usr/lib|/usr/lib/*|/usr/share|/usr/share/*|/var|/var/www|/var/lib|/var/lib/*|/var/log|/var/log/*|/etc/*|/boot/*|/proc/*|/sys/*|/dev/*|/run/*)
            print error "${candidate:-/} is a system folder or inside one. Setup replaces the contents of the install folder."
            print info "Use a folder of its own, for example /var/www/intelis."
            return 1
            ;;
    esac
    return 0
}

# Validator for the local-address answer, passed to ask_text.
#
# It rejects, in order: anything that is not a hostname, the STS address, and
# (after a confirmation) a name that already belongs to some other server.
#
# The middle check is the one that matters. A lab machine is no longer asked for
# a name at all, which removes the path that actually broke a lab, but a name
# can still arrive here through --server-name or a saved answers file — and the
# operator supplying it is often holding the STS URL at the time.
#
# The cleaned-up name is published in _validated_hostname rather than returned,
# because ask_text hands back what was typed and the caller wants what it meant.
_validate_local_hostname() {
    local candidate="$1" normalized sts_host resolved
    normalized="$(normalize_hostname_input "$candidate")"

    if ! is_valid_hostname "$normalized"; then
        print error "'${candidate}' is not a valid web address."
        print info "Use only letters, digits, dots and hyphens. For example: lab.health.gov.zm"
        return 1
    fi

    if [ -n "${remote_sts_url:-}" ]; then
        sts_host="$(normalize_hostname_input "$remote_sts_url")"
        if [ -n "$sts_host" ] && [ "$normalized" = "$sts_host" ]; then
            print error "That is the STS address you entered earlier (${remote_sts_url})."
            print info "This question asks for the address of THIS machine."
            print error "If this machine uses the STS name, it answers for the STS, and syncing stops completely."
            log_action "Rejected hostname '${normalized}': same host as the STS URL"
            return 1
        fi
    fi

    resolved="$(dns_resolve_host "$normalized")"
    if [ -n "$resolved" ] && ! ip_is_local "$resolved"; then
        # A server behind a router or firewall resolves its own name to the
        # router's address, so this is a question, not a fault: only the
        # operator knows whether that address forwards to this server.
        ui_note "${normalized} resolves to ${resolved}, an address this machine does not have." \
            "That is normal when a router or firewall forwards ${resolved} to this server." \
            "If ${resolved} is another server, use another name: this machine would answer for it."
        if ! ask_yes_no "Does ${resolved} reach this server?" "no"; then
            return 1
        fi
        log_action "Operator confirmed hostname '${normalized}' despite resolving to ${resolved}"
    fi

    if [ "$normalized" != "$candidate" ]; then
        print info "Using: ${normalized}"
    fi

    _validated_hostname="$normalized"
    return 0
}

# Is there an existing, non-empty 'vlsm' database on this machine?
#
# Prints "yes", "no", or "unknown". Only "no" is acted on, and only to skip a
# question: everything else falls through to asking, because being wrong about
# this in the cautious direction costs one prompt and being wrong in the other
# direction costs a database.
#
# On a clean server there is no mysql binary at all, which is the common case
# and the cheapest possible answer.
_vlsm_database_state() {
    command -v mysql >/dev/null 2>&1 || { printf 'no'; return; }

    local tables
    tables=$(mysql -sse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='vlsm';" 2>/dev/null) || {
        printf 'unknown'
        return
    }

    [[ "$tables" =~ ^[0-9]+$ ]] || { printf 'unknown'; return; }
    [ "$tables" -gt 0 ] && printf 'yes' || printf 'no'
}

collect_user_inputs() {
    # The ERR trap is fatal on any non-zero exit. read can legitimately return
    # non-zero (timeout, EOF, etc.), so disable the trap across the whole
    # collection phase and restore it before returning.
    local saved_trap
    saved_trap=$(trap -p ERR)
    trap - ERR

    # If a previous run saved its answers, offer to reuse them so a retry after
    # a mid-run failure doesn't re-ask everything (and can run unattended).
    local answers_file="/usr/local/lib/intelis/setup-answers.env"
    local _cli_db_strategy="$DB_STRATEGY_FLAG"
    if [ -f "$answers_file" ]; then
        print info "Found saved answers from a previous run: ${answers_file}"
        if ask_yes_no "Use the same answers as last time and skip the questions?" "yes"; then
            # shellcheck disable=SC1090
            source "$answers_file"
            reuse_saved_answers=true
            log_action "Reusing saved setup answers from ${answers_file}"
        else
            rm -f "$answers_file"
            reuse_saved_answers=false
        fi
    fi
    # An explicit --db-strategy on the command line always wins over a saved one.
    [ -n "$_cli_db_strategy" ] && DB_STRATEGY_FLAG="$_cli_db_strategy"

    print header "Setup questions"
    echo "Answer these questions. Setup then runs on its own."
    echo "Some questions can still appear while the web server and database install."
    echo

    # Count the questions this particular machine will be asked, so the step
    # numbers describe the run in front of the operator rather than a general
    # case. Where to install and what this machine is are always asked; an
    # address question is always asked too, but which one depends on the role,
    # so a supplied flag can only be counted out when it covers both.
    vlsm_db_state="$(_vlsm_database_state)"
    local _total=3
    if [ -n "$intelis_sts_url_flag" ] && [ -n "$intelis_server_name_flag" ]; then
        _total=2
    fi
    # A moved lab brings its own answers. Only a MySQL already here asks.
    [[ -z "$intelis_move_dir" ]] || _total=0
    [ -f ~/.my.cnf ] || _total=$((_total + 1))
    if ! $resume_setup && [ -z "$DB_STRATEGY_FLAG" ] && [ "$vlsm_db_state" != "no" ]; then
        _total=$((_total + 1))
    fi
    ui_steps_total "$_total"

    # --- 1. Where to install ---
    # The old prompt timed out after 60 seconds and chose the default silently,
    # so an operator who stopped to check something came back to a decision
    # already made for them. Nothing here is on a clock.
    if [[ -n "$intelis_move_dir" ]] && ! $reuse_saved_answers; then
        lis_path="/var/www/intelis"
        print info "Installing into ${lis_path}"
    elif ! $reuse_saved_answers; then
        ui_step_next "Where to install"
        ui_note "InteLIS is installed in this folder on this machine." \
            "To keep the suggested folder, press enter." \
            "To use another folder, type its full path, for example /opt/intelis."
        ask_text lis_path "/var/www/intelis" "Installation folder" _validate_install_path "/var/www/intelis"
        lis_path="${lis_path%/}"
        print info "Installing into ${lis_path}"
    else
        print info "Reusing saved LIS path: ${lis_path}"
    fi
    log_action "LIS installation path is set to ${lis_path}."
    db_setup_checkpoint_file="${lis_path}/var/run/setup-db-complete.checkpoint"

    # --- Preflight: resume mode (needs the path; asks nothing) ---
    if $resume_setup; then
        intelis_sql_file=""
        DB_STRATEGY_FLAG=""
        if [ ! -f "${db_setup_checkpoint_file}" ]; then
            print error "Resume mode is only available after a successful database setup/import. No checkpoint was found at ${db_setup_checkpoint_file}."
            log_action "Resume mode rejected because the database setup checkpoint was missing."
            exit 1
        fi
        print info "Resume mode is on. Setup skips the database step."
        log_action "Resume mode enabled. Skipping database setup/import."
    fi

    # --- Preflight: existing installation ---
    if ! $reuse_saved_answers && [ -d "${lis_path}" ] && [ -n "$(ls -A ${lis_path} 2>/dev/null)" ]; then
        if [ -f "${lis_path}/composer.json" ] || [ -f "${lis_path}/bootstrap.php" ]; then
            print warning "InteLIS is already installed in ${lis_path}."
            ui_note "If you continue, setup copies this folder to ${lis_path}-<date>-<time>," \
                "then replaces it with the new version."
            if ask_yes_no "Continue and replace the current installation?" "yes"; then
                print info "Continuing. Setup copies the current installation before replacing it."
                log_action "User chose to proceed with setup over existing installation"
            else
                print info "Setup cancelled by user."
                log_action "Setup cancelled - existing installation found"
                exit 0
            fi
        fi
    fi

    # --- Preflight: SQL dump file (path came from --database/--db; asks only which
    #     backup, when restoring from a folder) ---
    # Resolve the "latest" keyword to the newest db-tools backup so you can feed a
    # routine backup straight into a (re)install without hunting for a timestamp:
    #   --db latest            -> newest backup in <lis_path>/backups/db
    #   --db latest:/some/dir  -> newest backup in /some/dir (e.g. a mounted disk)
    #   --db /some/dir, --restore-from-backup-folder /some/dir -> the same as latest:
    # The folder may be the dump folder itself or the backups folder copied off a
    # lab (the one holding db/ and config/); a db/ inside it is where the dumps are.
    if [[ -n "$intelis_sql_file" && -d "$intelis_sql_file" ]]; then
        intelis_sql_file="latest:${intelis_sql_file}"
        intelis_pick_backup=true
    fi
    if [[ "$intelis_sql_file" == "latest" || "$intelis_sql_file" == latest:* ]]; then
        local _bkdir="${lis_path}/backups/db"
        [[ "$intelis_sql_file" == latest:* ]] && _bkdir="${intelis_sql_file#latest:}"
        if [[ ! -d "$_bkdir" ]]; then
            echo "Backup folder not found: ${_bkdir}. Check the path and run setup again."
            log_action "--db latest: folder not found: ${_bkdir}"
            exit 1
        fi
        _bkdir="$(cd "$_bkdir" && pwd)"
        # Also the lab's folder at the backup destination, which holds backups/.
        if [[ -d "${_bkdir}/db" ]]; then
            _bkdir="${_bkdir}/db"
        elif [[ -d "${_bkdir}/backups/db" ]]; then
            _bkdir="${_bkdir}/backups/db"
        fi
        local _newest
        # Include encrypted (.gpg) backups — db-tools encrypts by default — so a
        # routine encrypted backup is picked up like any other.
        # vlsm-* as well as intelis-*: db-tools names a dump after the database,
        # and the main database is still called vlsm on every installation made
        # before the rename, which is most of them.
        local -a _dumps=()
        mapfile -t _dumps < <(dumps_newest_first "${_bkdir}"/intelis-*.sql.zst "${_bkdir}"/intelis-*.sql.gz "${_bkdir}"/intelis-*.sql.zst.gpg "${_bkdir}"/intelis-*.sql.gz.gpg \
                                                 "${_bkdir}"/vlsm-*.sql.zst "${_bkdir}"/vlsm-*.sql.gz "${_bkdir}"/vlsm-*.sql.zst.gpg "${_bkdir}"/vlsm-*.sql.gz.gpg)
        # The fallback takes the newest dump of any name, so it has to refuse the
        # one dump in this directory that is certainly the wrong database:
        # `db-tools backup --all` writes interfacing-* after the main dump, which
        # makes it the newest file and therefore the one a plain `ls -1t` picks.
        # Restoring it over the main database would replace a lab's test data
        # with the instrument staging tables.
        if [[ ${#_dumps[@]} -eq 0 ]]; then
            mapfile -t _dumps < <(dumps_newest_first "${_bkdir}"/*.sql.zst "${_bkdir}"/*.sql.gz "${_bkdir}"/*.sql "${_bkdir}"/*.sql.zst.gpg "${_bkdir}"/*.sql.gz.gpg "${_bkdir}"/*.sql.gpg \
                                  | grep -v '/interfacing-[^/]*$')
        fi
        if [[ ${#_dumps[@]} -eq 0 ]]; then
            echo "No db-tools backup found in ${_bkdir}. Pass an explicit file with --db <path>."
            log_action "--db latest: no backup found in ${_bkdir}"
            exit 1
        fi
        intelis_sql_file="${_dumps[0]}"

        # Restoring from a folder offers the recent dumps to choose from, newest
        # first and preselected, so an older one can be taken when the newest is
        # known to be bad. `latest` on its own still takes the newest unasked.
        if $intelis_pick_backup && [[ ${#_dumps[@]} -gt 1 ]]; then
            local -a _opts=()
            local _i _f _day _time _size _pick
            for _i in "${!_dumps[@]}"; do
                [[ $_i -ge 20 ]] && break
                _f="${_dumps[$_i]}"
                if [[ "$(basename "$_f")" =~ -([0-9]{4})([0-9]{2})([0-9]{2})-([0-9]{2})([0-9]{2})[0-9]{2}- ]]; then
                    _day="${BASH_REMATCH[1]}-${BASH_REMATCH[2]}-${BASH_REMATCH[3]}"
                    _time="${BASH_REMATCH[4]}:${BASH_REMATCH[5]}"
                else
                    _day="$(date -r "$_f" +%Y-%m-%d)"
                    _time="$(date -r "$_f" +%H:%M)"
                fi
                _size="$(numfmt --to=iec --suffix=B "$(stat -c %s "$_f")" 2>/dev/null || echo "?")"
                # ask_choice splits on ':', so the time goes after the label.
                _opts+=("${_i}:${_day}:${_time} · ${_size}$([[ "$_f" == *.gpg ]] && echo " · encrypted")$([[ $_i -eq 0 ]] && echo " · newest")")
            done
            ask_choice _pick 0 "Which backup should be restored?" "${_opts[@]}"
            intelis_sql_file="${_dumps[$_pick]}"
        fi
        print info "Using backup: ${intelis_sql_file}"
        log_action "Resolved --db latest to ${intelis_sql_file}"
    fi

    if [[ -n "$intelis_sql_file" ]]; then
        if [[ "$intelis_sql_file" != /* ]]; then
            intelis_sql_file="$(pwd)/$intelis_sql_file"
        fi
        if [[ ! -f "$intelis_sql_file" ]]; then
            echo "Database file not found: $intelis_sql_file. Check the path and run setup again."
            log_action "SQL file not found: $intelis_sql_file. Please check the path."
            exit 1
        fi
        # Accept an optional .gpg suffix — encrypted backups are decrypted at import
        # time (see import_sql_dump_into_vlsm) before the normal restore runs.
        if [[ ! "$intelis_sql_file" =~ \.(sql|sql\.gz|sql\.zst)(\.gpg)?$ ]]; then
            echo "Unsupported SQL file format: $intelis_sql_file. Use .sql, .sql.gz, or .sql.zst (optionally .gpg)"
            log_action "Unsupported SQL file format: $intelis_sql_file"
            exit 1
        fi
    fi

    # --- 2. What this machine is ---
    # A menu, not free text. The old prompt read the first character of whatever
    # was typed and defaulted to LIS on anything unrecognised, so a mistyped
    # answer chose for you and said so only in the log.
    #
    # Asked before the addresses because it decides which address question gets
    # asked at all: a lab machine is asked where its STS is, a central server is
    # asked what its own web address should be, and neither is ever asked both.
    if [[ -n "$intelis_move_dir" ]]; then
        # Only a lab moves this way.
        is_lis=true
        is_sts=false
    elif ! $reuse_saved_answers; then
        ui_step_next "What this machine is"
        local _role=""
        ask_choice _role "lis" "What is this machine?" \
            "lis:Lab machine (LIS):Runs in a laboratory. Results are entered here and sent up to the STS." \
            "sts:Central server (STS):Receives data from the labs. Normally one per country."
        if [ "$_role" = "sts" ]; then
            is_lis=false
            is_sts=true
            print info "This machine is set up as the central server (STS)."
            log_action "Will install InteLIS alongside other apps (STS)"
        else
            is_lis=true
            is_sts=false
            print info "This machine is set up as a lab machine (LIS)."
            log_action "Will install InteLIS as the default host (LIS)"
        fi
    else
        print info "Reusing saved installation type: $([ "$is_lis" = true ] && echo LIS || echo STS)"
    fi

    # --- 3. Remote STS URL (LIS only; validated with curl, no local setup needed) ---
    # Collected before anything that could be confused with it, so that a name
    # arriving later — from --server-name, or from a saved answers file — can be
    # checked against it rather than silently accepted.
    if [ -n "$intelis_sts_url_flag" ]; then
        remote_sts_url="${intelis_sts_url_flag%/}"
        print info "Using STS URL: ${remote_sts_url}"
        log_action "STS URL from --sts-url flag: ${remote_sts_url}"
    elif [[ -n "$intelis_move_dir" ]]; then
        remote_sts_url=""
        print info "The old machine used no STS, so none is set up here."
    elif $reuse_saved_answers; then
        [ -n "${remote_sts_url:-}" ] && print info "Reusing saved Remote STS URL: ${remote_sts_url}"
    elif $is_lis; then
        remote_sts_url=""
        local max_sts_url_attempts=3
        local sts_url_attempts=0
        ui_step_next "Address of the STS"
        ui_note "The STS is the central server this lab sends its results to." \
            "Type its full address, starting with https://" \
            "If you do not know it, ask the national programme." \
            "To set up syncing later, leave it blank and press enter." \
            "The lab also needs a setup key from the STS administrator." \
            "The web setup at the end asks for it."
        while true; do
            ask_text remote_sts_url "" "STS address" "" "https://sts.example.org"
            log_action "Remote STS URL entered: $remote_sts_url"
            if [ -z "$remote_sts_url" ]; then
                echo "No STS address given. Syncing is not set up."
                log_action "No STS URL provided. Skipping validation."
                break
            fi
            remote_sts_url="${remote_sts_url%/}"
            if [[ "$remote_sts_url" != http://* && "$remote_sts_url" != https://* ]]; then
                remote_sts_url="https://${remote_sts_url}"
                print info "Using ${remote_sts_url}"
            fi
            echo "Checking that this machine can reach the STS..."
            local response_code
            if command -v curl >/dev/null 2>&1; then
                response_code=$(curl -s -o /dev/null -w "%{http_code}" "$remote_sts_url/api/version.php" || true)
            else
                # curl should be installed by prepare_system; fall back to wget
                # (always present) so a missing curl can't dead-end the install.
                response_code=$(wget -q -S --max-redirect=0 -O /dev/null "$remote_sts_url/api/version.php" 2>&1 \
                    | awk '/^  HTTP\//{code=$2} END{print code}' || true)
            fi
            if [[ "$response_code" =~ ^[0-9]+$ ]] && [ "$response_code" -eq 200 ]; then
                print success "The STS answered."
                log_action "STS URL validation successful."
                break
            fi
            sts_url_attempts=$((sts_url_attempts + 1))
            log_action "STS URL validation failed with response code $response_code."
            if [ "$sts_url_attempts" -ge "$max_sts_url_attempts" ]; then
                print warning "Could not reach the STS after ${max_sts_url_attempts} tries (last HTTP code: ${response_code:-none}). Syncing is not set up."
                log_action "Skipping STS configuration after ${max_sts_url_attempts} failed validation attempts."
                remote_sts_url=""
                break
            fi
            local remaining_sts_url_attempts=$((max_sts_url_attempts - sts_url_attempts))
            print error "Could not reach ${remote_sts_url} (HTTP code: ${response_code:-none})."
            print info "Check the address and this machine's internet connection. Tries left: ${remaining_sts_url_attempts}."
        done
    fi

    # --- 3b. Web address (STS only) ---
    #
    # A lab machine is never asked. It is reached from the bench by IP address
    # or by http://intelis/, it has no public name, and the question that used
    # to be put to it — "Enter domain name" — is jargon to the person doing the
    # install. Worse, an operator with the STS URL in hand answered it with that,
    # setup wrote "127.0.0.1 sts.example.org" into /etc/hosts, and the lab spent
    # the following weeks syncing to itself.
    #
    # A central server does need a name, because the labs have to reach it, so
    # it is asked there — where it cannot be confused with "the address of the
    # STS", because on an STS this machine IS the STS.
    #
    # The uncommon lab machine that really does have an address of its own is
    # served by --server-name, which skips the prompt entirely.
    if ! $reuse_saved_answers; then
        hostname="intelis"
        if [ -n "$intelis_server_name_flag" ]; then
            _validated_hostname=""
            if _validate_local_hostname "$intelis_server_name_flag"; then
                hostname="$_validated_hostname"
                print info "Using server name from --server-name: ${hostname}"
            else
                print error "Ignoring --server-name. Using ${hostname} instead."
            fi
        elif $is_sts; then
            ui_step_next "Web address of this server"
            ui_note "The address labs type in a browser to reach this server." \
                "Its DNS record must already point to this machine." \
                "" \
                "If labs use this machine's IP address, press enter to skip."
            _validated_hostname=""
            local _hostname_answer=""
            ask_text _hostname_answer "intelis" \
                "Web address of this server" \
                _validate_local_hostname \
                "e.g. sts.health.gov.zm"
            hostname="${_validated_hostname:-intelis}"
        fi
        if [ "$hostname" = "intelis" ]; then
            # InteLIS is served over plain HTTP on the lab network.
            print info "Open InteLIS at http://intelis/ on this machine, or at its IP address from other computers." # NOSONAR
        else
            print info "Open InteLIS at http://${hostname}/" # NOSONAR
        fi
    else
        print info "Reusing saved hostname: ${hostname}"
    fi
    log_action "Hostname: $hostname"

    # --- 4. MySQL root password (collect only; verify+persist after lamp-setup) ---
    mysql_password_needs_persisting=false
    if [ -f ~/.my.cnf ]; then
        mysql_root_password=$(mysql_cnf_password ~/.my.cnf)
        echo "MySQL root password extracted from ~/.my.cnf"
    elif [[ -n "$intelis_move_dir" && -n "$(move_note "$intelis_move_dir" mysql_root_password)" ]] &&
        ! command -v mysqld >/dev/null 2>&1 && ! command -v mariadbd >/dev/null 2>&1; then
        # The one the lab already has on record. The Interface Tool and the
        # lab's older backups use it too, so both keep working.
        mysql_root_password="$(move_note "$intelis_move_dir" mysql_root_password)"
        mysql_password_needs_persisting=true
        print info "The MySQL root password stays the one of the old machine."
    else
        ui_step_next "MySQL root password"
        if command -v mysqld >/dev/null 2>&1 || command -v mariadbd >/dev/null 2>&1; then
            # MySQL is already here without a saved password, so the password
            # exists and must be recalled. Asking twice only repeats a typo.
            ui_note "MySQL is already installed on this machine." \
                "Enter its current root password." \
                "If you do not know it, ask the person who installed MySQL."
            while true; do
                if ! ask_password mysql_root_password "MySQL root password" ""; then
                    # Unattended: nobody can type it, so asking again loops forever.
                    print error "MySQL is already installed, and its root password is not saved in /root/.my.cnf."
                    print info "Run setup again in a terminal and type the password when asked,"
                    print info "or save it in /root/.my.cnf first (a [client] section with user=root and password=...)."
                    log_action "Existing MySQL, no /root/.my.cnf, and no terminal to ask for the password."
                    exit 1
                fi
                # A stopped server cannot check it. The check after the web
                # server and database install catches a wrong one then.
                if ! mysqladmin ping >/dev/null 2>&1; then
                    print info "MySQL is not running, so setup checks this password later."
                    break
                fi
                if mysql -u root -p"$mysql_root_password" -e 'SELECT 1' >/dev/null 2>&1; then
                    print success "MySQL accepted the password."
                    break
                fi
                print error "MySQL rejected this password. Type it again."
            done
        else
            ui_note "MySQL is not installed yet. Choose a new root password for it now." \
                "Write it down before you continue. Backups and restores need it."
            ask_password mysql_root_password "New MySQL root password" "Type the same password again"
        fi
        mysql_password_needs_persisting=true
    fi

    # --- 5. DB-collision strategy (skip if --db-strategy / env supplied or resuming) ---
    # Asked only when there is actually a database to decide about — which is
    # rare, and means someone is re-running setup after a failure. Putting it to
    # every operator on every clean install asked them to rule on a hypothetical,
    # and the three answers only make sense once you know something is there.
    #
    # Nothing is lost by staying quiet when the check says there is none. If one
    # turns up anyway, the import step already prompts at the point it finds it,
    # where the question is concrete.
    if ! $resume_setup && [[ -z "$DB_STRATEGY_FLAG" ]] && [ "$vlsm_db_state" != "no" ]; then
        if [ "$vlsm_db_state" = "unknown" ]; then
            ui_step_next "There may be an existing database"
        else
            ui_step_next "An existing database was found"
        fi
        if [ "$vlsm_db_state" = "unknown" ]; then
            ui_note "MySQL is installed, but setup cannot open it yet." \
                "Setup cannot tell whether a 'vlsm' database already exists."
        else
            ui_note "This machine already has a 'vlsm' database with data in it." \
                "This usually means setup is running again after a problem."
        fi
        ask_choice DB_STRATEGY_FLAG "rename" "What should setup do with it?" \
            "rename:Keep a copy, then start fresh:Renamed to vlsm_YYYYMMDD_HHMMSS. Nothing is lost. Safest." \
            "use:Leave it alone and use it:No import. Choose this when reinstalling over live data." \
            "drop:Delete it:The existing data is destroyed permanently."
        case "$DB_STRATEGY_FLAG" in
            rename) print info "Setup keeps a copy of the existing database, then starts fresh." ;;
            use)    print info "Setup uses the existing database as it is." ;;
            drop)   print warning "Setup deletes the existing database." ;;
        esac
        log_action "DB strategy chosen upfront: ${DB_STRATEGY_FLAG}"
    fi

    # Last chance to catch a wrong answer, and the only screen on which the
    # answers appear next to each other — which is what makes a domain name that
    # is really the STS address look as wrong as it is. Nothing has been
    # installed at this point beyond the base packages prepare_system pulls in,
    # so declining is free.
    if ! $reuse_saved_answers && ui_interactive; then
        local _role_label _db_label
        _role_label=$($is_sts && echo "Central server (STS)" || echo "Lab machine (LIS)")
        case "${DB_STRATEGY_FLAG:-}" in
            rename) _db_label="keep a copy, then start fresh" ;;
            use)    _db_label="leave it alone and use it" ;;
            drop)   _db_label="delete it" ;;
            "")     _db_label="none found" ;;
            *)      _db_label="$DB_STRATEGY_FLAG" ;;
        esac
        ui_recap \
            "Role: ${_role_label}" \
            "Install path: ${lis_path}" \
            "Reached at: http://${hostname}/" \
            "Sends data to: ${remote_sts_url:-not set (syncing is not set up)}" \
            "Existing vlsm database: ${_db_label}"
        if ! ask_yes_no "Is this correct?" "yes"; then
            print info "Stopped. Nothing is installed."
            print info "Run the same command again to start over."
            log_action "Operator rejected the configuration recap; setup aborted before install."
            exit 0
        fi
    fi

    # Persist the answers so a re-run after a mid-setup failure can skip the
    # prompts. The MySQL password is deliberately NOT stored here (it lives in
    # ~/.my.cnf at 0600); this file holds only non-secret choices.
    mkdir -p "$(dirname "$answers_file")"
    cat >"$answers_file" <<EOF
lis_path='${lis_path}'
hostname='${hostname}'
is_lis=${is_lis}
is_sts=${is_sts}
DB_STRATEGY_FLAG='${DB_STRATEGY_FLAG}'
remote_sts_url=$(printf '%q' "$remote_sts_url")
EOF
    chmod 600 "$answers_file"
    log_action "Saved setup answers to ${answers_file}"

    print success "All questions answered. Setup now runs on its own. Keep this window open until it finishes."
    print info "Log file: ${log_file}"
    echo

    eval "$saved_trap"
}


# Present while a move file is being imported, and only then. A run that was cut
# short left part of that lab behind, not a lab of this machine's own.
MOVE_UNFINISHED="${MOVE_WORK}/unfinished"

# Whether this machine already holds a lab's samples. A move file never replaces
# those: a drive left plugged in would put the lab back to the day it moved. An
# install with no samples is an empty one, and can be replaced.
lab_already_here() {
    local counts
    [[ ! -e "$MOVE_UNFINISHED" ]] || return 1
    if [[ ! -f /var/www/intelis/configs/config.production.php && ! -f /var/www/vlsm/configs/config.production.php ]] &&
        ! command -v mysql >/dev/null 2>&1; then
        return 1
    fi
    # A database that cannot be asked may hold anything.
    counts="$(move_table_counts vlsm 2>/dev/null)" || return 0
    [[ "$(awk -F= '/^form_/ {n += $2} END {print n + 0}' <<<"$counts")" -gt 0 ]]
}

# Move files in the places a plugged-in drive or a copied file can be, newest
# first by the date in the name: copying a file can change its own date.
list_move_files() { # list_move_files <folder...>
    find "$@" -maxdepth 3 -type f -name 'lab-move-*.intelis' -printf '%f\t%p\n' 2>/dev/null |
        sed -E 's/^(.*-([0-9]{8}-[0-9]{6})\.intelis)\t/\2\t/' | sort -r | cut -f2- | awk '!seen[$0]++'
}

# Sets intelis_move_file. With --move-file it keeps asking for the drive until
# the file is there. Without, it looks once, and returns 1 when there is none
# or the operator does not want it.
find_move_file() {
    local -a files=() options=()
    local i key pick name

    if lab_already_here; then
        $move_file_given || return 1
        print error "This machine already holds a lab's samples, or its database could not be read. A move file is only for a new machine, so nothing was changed."
        print info "To finish a setup that stopped, run it without --move-file: sudo bash setup.sh"
        exit 1
    fi

    if [[ -n "$intelis_move_file" && -f "$intelis_move_file" ]]; then return 0; fi
    if [[ -n "$intelis_move_file" && ! -d "$intelis_move_file" ]]; then
        print error "There is no file at ${intelis_move_file}."
        intelis_move_file=""
        ui_interactive || exit 1
        print info "Setup looks for it on the drives plugged into this machine instead."
    fi

    while true; do
        if [[ -n "$intelis_move_file" ]]; then
            mapfile -t files < <(list_move_files "$intelis_move_file")
        else
            mapfile -t files < <(list_move_files /media /run/media /mnt /root /home)
        fi
        # A drive no desktop has opened: open each, read-only, until one has it.
        if [[ ${#files[@]} -eq 0 && -z "$intelis_move_file" ]] && command -v lsblk >/dev/null 2>&1; then
            # shellcheck disable=SC2034  # list_drives leaves out the disk it is on
            LIS_PATH=/
            list_drives
            mkdir -p "$MOVE_DRIVE_MOUNT"
            chmod 700 "$(dirname "$MOVE_DRIVE_MOUNT")"
            for key in "${DRIVE_KEYS[@]}"; do
                findmnt -rno TARGET -S "UUID=${key}" >/dev/null 2>&1 && continue
                mount -o ro,nosuid,nodev,noexec "UUID=${key}" "$MOVE_DRIVE_MOUNT" 2>/dev/null || continue
                move_drive_mounted=true
                move_drive_uuid="$key"
                mapfile -t files < <(list_move_files "$MOVE_DRIVE_MOUNT")
                [[ ${#files[@]} -gt 0 ]] && break
                release_move_drive
                move_drive_uuid=""
            done
        fi
        [[ ${#files[@]} -gt 0 ]] && break
        $move_file_given || return 1
        print warning "No move file was found on this machine or on a drive plugged into it."
        if ! ui_interactive || ! ask_yes_no "Plug in the USB drive from the old machine, then look again?" "yes"; then
            print info "Stopped. Nothing is installed."
            exit 1
        fi
    done

    if ! ui_interactive; then
        # Unattended, a file nobody named is left alone.
        $move_file_given || { release_move_drive; return 1; }
        intelis_move_file="${files[0]}"
        return 0
    fi
    [[ ${#files[@]} -le 9 ]] || print info "${#files[@]} move files were found. The newest 9 are listed. For an older one, stop and run: sudo bash setup.sh --move-file <file>"
    for i in "${!files[@]}"; do
        name="$(basename "${files[$i]}" .intelis)"
        [[ $i -ge 9 ]] && break
        if [[ "$name" =~ ^lab-move-(.*)-([0-9]{4})([0-9]{2})([0-9]{2})-([0-9]{2})([0-9]{2})([0-9]{2})$ ]]; then
            options+=("${i}:Restore the lab from ${BASH_REMATCH[1]}:Closed for the move on ${BASH_REMATCH[2]}-${BASH_REMATCH[3]}-${BASH_REMATCH[4]} at ${BASH_REMATCH[5]}.${BASH_REMATCH[6]}.${BASH_REMATCH[7]}$([[ $i -gt 0 || ${#files[@]} -eq 1 ]] || echo ' (newest)')")
        else
            options+=("${i}:Restore the lab in ${name//:/-}:A move file.")
        fi
    done
    options+=("none:Install a new, empty InteLIS:Do not restore a lab from the old machine.")
    ask_choice pick 0 "A lab moved from another machine was found. What should setup do?" "${options[@]}"
    if [[ "$pick" == none ]]; then
        release_move_drive
        return 1
    fi
    intelis_move_file="${files[$pick]}"
}

# Opens the file "intelis move" wrote: asks for the code until one fits, unpacks
# it into a folder only root can read, and points the restore at the database
# in it. The folder has the layout of a lab's backups, so the settings and the
# audit trail are found beside it. It is removed when setup ends.
open_move_file() {
    local size_kb free_kb typed="" code=""
    if ! command -v gpg >/dev/null 2>&1; then
        apt-get install -y gnupg >/dev/null 2>&1 || true
        command -v gpg >/dev/null 2>&1 || { print error "gpg could not be installed. Check the internet connection, then run setup again."; exit 1; }
    fi

    print header "Opening the move file"
    print info "File: $(basename "$intelis_move_file")"
    print info "Setup deletes this file when the whole lab is restored. If setup stops before that, the file stays."
    mkdir -p "$MOVE_WORK"
    chmod 700 "$MOVE_WORK"
    size_kb="$(du -k --apparent-size "$intelis_move_file" | cut -f1)"
    free_kb="$(df -Pk "$MOVE_WORK" | awk 'NR == 2 {print $4}')"
    if ((free_kb < size_kb + 1048576)); then
        print error "This machine has $((free_kb / 1048576)) GB free, and needs $(((size_kb + 2097151) / 1048576)) GB to open the move file."
        exit 1
    fi

    if ! ui_interactive; then
        # Unattended, from the environment, so the code is in no process list.
        code="$(move_code_clean "${INTELIS_MOVE_CODE:-}")" && move_code_opens "$intelis_move_file" "$code" || {
            print error "The move code is missing or does not open this file."
            exit 1
        }
    fi
    while [[ -z "$code" ]]; do
        ask_text typed "" "Move code from the old machine" "" "XXXX-XXXX-XXXX-XXXX"
        if [[ -z "$typed" ]]; then
            ask_yes_no "No code was typed. Stop setup?" "no" && { print info "Stopped. Nothing is installed."; exit 0; }
        elif ! code="$(move_code_clean "$typed")"; then
            code=""
            print error "This is not a whole move code. Type every digit from the paper."
        elif ! move_code_opens "$intelis_move_file" "$code"; then
            code=""
            print error "This code does not open the file. Check the paper and type it again."
            print info "If the code is lost, run 'intelis move' on the old machine again. It makes a new file and code."
        fi
    done

    # Named after the file, so running setup again with it is recognised.
    intelis_move_dir="${MOVE_WORK}/$(basename "$intelis_move_file" .intelis | tr -cd 'A-Za-z0-9-')-open"
    print info "The code is right. Unpacking the file. A large lab takes a few minutes."
    if ! move_file_unpack "$intelis_move_file" "$code" "$intelis_move_dir"; then
        print error "The move file is damaged, or its copy is incomplete. Nothing is installed."
        print info "Copy it from the USB drive again, or run 'intelis move' on the old machine again."
        exit 1
    fi
    if [[ "$(move_note "$intelis_move_dir" format)" != 1 ]]; then
        print error "This move file was made by a newer InteLIS than this setup knows. Download setup.sh again."
        exit 1
    fi
    intelis_sql_file="$(find "${intelis_move_dir}/backups/db" -maxdepth 1 -type f -name 'vlsm-*.sql.zst' -print -quit)"
    if [[ -z "$intelis_sql_file" ]]; then
        print error "The move file holds no database."
        exit 1
    fi
    # The old machine's web server account could write this value, and here it
    # goes into files root reads. Only a plain web address gets through.
    if [[ -z "$intelis_sts_url_flag" ]]; then
        intelis_sts_url_flag="$(move_note "$intelis_move_dir" sts_url)"
        if [[ -n "$intelis_sts_url_flag" ]] && ! move_url_is_plain "$intelis_sts_url_flag"; then
            print error "The STS address in the move file is not a web address setup can use. Run setup again and add --sts-url https://<the STS address>"
            exit 1
        fi
    fi
    # Only an empty or half-imported database can be here. It is kept as a copy.
    DB_STRATEGY_FLAG=rename
    move_file_opened="$(move_file_mark "$intelis_move_file")"
    release_move_drive
    print success "Lab from $(move_note "$intelis_move_dir" machine), closed for the move on $(move_note "$intelis_move_dir" created)"
    log_action "Move file opened: ${intelis_move_file}"
}

# The first bytes of a move file hold random salt, so no two files share them.
move_file_mark() { # move_file_mark <file>
    head -c 512 "$1" 2>/dev/null | sha256sum | cut -d' ' -f1
}

# Deletes the move file once the lab is here, so no copy of the patients' data
# stays on a USB drive. Setup took a while, so the drive can be gone, or another
# one can be in its place: only the file setup opened is deleted. The old machine
# still holds everything. Returns 1 when the file is still there, or may be.
delete_move_file() {
    local file="$intelis_move_file" folder
    if [[ -n "$move_drive_uuid" ]]; then
        # Setup opened this drive itself. The desktop can have opened it since.
        folder="$(findmnt -rnfo TARGET -S "UUID=${move_drive_uuid}" 2>/dev/null | head -n 1)" || folder=""
        if [[ -n "$folder" ]]; then
            folder="$(printf '%b' "$folder")"
        else
            mount -o rw,nosuid,nodev,noexec "UUID=${move_drive_uuid}" "$MOVE_DRIVE_MOUNT" 2>/dev/null || return 1
            move_drive_mounted=true
            folder="$MOVE_DRIVE_MOUNT"
        fi
        file="${folder}/${file#"${MOVE_DRIVE_MOUNT}/"}"
    fi
    if [[ -z "$move_file_opened" || ! -f "$file" || "$(move_file_mark "$file")" != "$move_file_opened" ]] ||
        ! rm -f -- "$file" 2>/dev/null || ! sync -f "$(dirname "$file")" 2>/dev/null; then
        release_move_drive
        return 1
    fi
    release_move_drive
}

# After the import, before migrations change anything: every table that matters
# must hold as many records as it did on the old machine.
check_moved_records() {
    local expected found
    expected="$(sed -n 's/^rows\.//p' "${intelis_move_dir}/move.txt")"
    found="$(move_table_counts vlsm)" || found="the database could not be read"
    if [[ -z "$expected" || "$expected" != "$found" ]]; then
        print error "The restored database does not hold the same records as the old machine, so setup stopped."
        diff <(printf '%s\n' "$expected") <(printf '%s\n' "$found") | sed -n 's/^</  old machine:  /p; s/^>/  this machine: /p' || true
        print info "The old machine still holds everything. Run this setup again, or make a new move file there."
        log_action "Moved records do not match the old machine"
        exit 1
    fi
    print success "Every record arrived: $(awk -F= '/^form_/ {n += $2} END {print n + 0}' <<<"$expected") samples, as on the old machine"
    log_action "Moved records match the old machine"
}

restore_moved_interfacing() {
    local dump
    dump="$(find "${intelis_move_dir}/backups/db" -maxdepth 1 -type f -name 'interfacing-*.sql.zst' -print -quit)"
    [[ -n "$dump" ]] || return 0
    # Results can wait there too, so what this machine had is kept in a file.
    if ! grep -qx interfacing "$MOVE_UNFINISHED" && [[ "$(mysql -Nse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'interfacing'")" != 0 ]]; then
        if ! (umask 077; set -o pipefail; mysqldump --single-transaction interfacing | zstd -q >"${MOVE_WORK}/interfacing-before-move-$(date +%Y%m%d-%H%M%S).sql.zst"); then
            print error "The Interface Tool database on this machine could not be copied first, so setup stopped."
            exit 1
        fi
    fi
    echo interfacing >>"$MOVE_UNFINISHED"
    if (set -o pipefail; zstd -dc "$dump" | mysql interfacing); then
        print success "Interface Tool database restored"
        return 0
    fi
    print error "The Interface Tool database could not be restored, so setup stopped. The old machine still holds everything. Run this setup again."
    log_action "Restoring the moved interfacing database failed"
    exit 1
}

# --- Parse CLI flags before any prompts so collect_user_inputs sees them ---
intelis_sql_file=""
# Set by --restore-from-backup-folder (or --db <folder>): offer a menu of the
# dumps in the folder instead of taking the newest unasked.
intelis_pick_backup=false
# Set by --move-file, and the folder open_move_file unpacks it into.
intelis_move_file=""
move_file_opened=""
move_drive_uuid=""
move_file_given=false
intelis_move_dir=""
DB_STRATEGY_FLAG=""
resume_setup=false
reuse_saved_answers=false
remote_sts_url=""
# Defaults to PHP 8.5. Overridable with --php. See default_php_version_for_os
# in shared-functions.sh.
PHP_VERSION="$(default_php_version_for_os)"
# How Apache runs PHP: --fpm, --mod-php, or empty to let new_install_handler_flag
# decide (PHP-FPM on a new machine, otherwise what the machine runs now).
WEB_HANDLER_FLAG=""

# Decryption inputs for encrypted (.gpg) backups. Both optional and never
# persisted to the saved-answers file. --encryption-password is the full
# passphrase (e.g. an offline recovery code); --recovery-token is a one-time
# token the new machine exchanges with the STS for the key.
intelis_enc_password=""
intelis_recovery_token=""

# Optional STS URL for non-interactive (re)installs and migrations. When set it is
# used verbatim and the STS-URL prompt is skipped. Needed by --recovery-token to
# reach the key-release endpoint without an operator at the keyboard.
intelis_sts_url_flag=""
intelis_server_name_flag=""

# How many timestamped code/DB backups to retain when re-running setup.
BACKUP_KEEP="${BACKUP_KEEP:-3}"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --database=*|--db=*)
        intelis_sql_file="${1#*=}"
        shift
        ;;
        --database|--db)
        intelis_sql_file="$2"
        shift 2
        ;;
        --db-strategy=*)
        DB_STRATEGY_FLAG="${1#*=}"
        shift
        ;;
        --db-strategy)
        DB_STRATEGY_FLAG="$2"
        shift 2
        ;;
        --php=*)
        PHP_VERSION="${1#*=}"
        shift
        ;;
        --php)
        PHP_VERSION="$2"
        shift 2
        ;;
        --restore-from-backup-folder=*)
        intelis_sql_file="latest:${1#*=}"
        intelis_pick_backup=true
        shift
        ;;
        --restore-from-backup-folder)
        intelis_sql_file="latest:$2"
        intelis_pick_backup=true
        shift 2
        ;;
        --move-file=*)
        intelis_move_file="${1#*=}"
        move_file_given=true
        shift
        ;;
        --move-file)
        move_file_given=true
        shift
        if [[ $# -gt 0 && "$1" != --* ]]; then
            intelis_move_file="$1"
            shift
        fi
        ;;
        --encryption-password=*)
        intelis_enc_password="${1#*=}"
        shift
        ;;
        --encryption-password)
        intelis_enc_password="$2"
        shift 2
        ;;
        --recovery-token=*)
        intelis_recovery_token="${1#*=}"
        shift
        ;;
        --recovery-token)
        intelis_recovery_token="$2"
        shift 2
        ;;
        --server-name=*)
        intelis_server_name_flag="${1#*=}"
        shift
        ;;
        --server-name)
        intelis_server_name_flag="$2"
        shift 2
        ;;
        --sts-url=*)
        intelis_sts_url_flag="${1#*=}"
        shift
        ;;
        --sts-url)
        intelis_sts_url_flag="$2"
        shift 2
        ;;
        --resume)
        resume_setup=true
        shift
        ;;
        --mod-php)
        WEB_HANDLER_FLAG="--mod-php"
        shift
        ;;
        --fpm)
        WEB_HANDLER_FLAG="--fpm"
        shift
        ;;
        *)
        # unrecognized -> discard
        shift
        ;;
    esac
done

# Validate PHP_VERSION format (e.g. 8.4, 8.5) — must be major.minor digits.
if [[ ! "$PHP_VERSION" =~ ^[0-9]+\.[0-9]+$ ]]; then
    echo "Invalid --php value: '$PHP_VERSION'. Expected format like 8.4 or 8.5."
    exit 1
fi

# Prompts render in plain text everywhere; this only makes them nicer when it
# works. It is deliberately best-effort and silent about failing — an install
# must never be blocked by a cosmetic dependency.
ensure_gum || true

if ! $resume_setup && { $move_file_given || [[ -z "$intelis_sql_file" ]]; } && find_move_file; then
    open_move_file
fi

collect_user_inputs

# From here the import replaces what is in the database. The file also notes what was
# set aside already, so a second attempt does not set the first one's work aside.
# This machine holds no samples, so whatever an earlier run
# marked as imported is not here any more: a move always imports.
if [[ -n "$intelis_move_dir" ]]; then
    touch "$MOVE_UNFINISHED"
    # With another file, the history here can be another lab's.
    if [[ "$(sed -n 's/^file=//p' "$MOVE_UNFINISHED")" != "$(basename "$intelis_move_file")" ]]; then
        sed -i -e '/^file=/d' -e '/^audit$/d' "$MOVE_UNFINISHED"
        printf 'file=%s\n' "$(basename "$intelis_move_file")" >>"$MOVE_UNFINISHED"
    fi
    rm -f "$db_setup_checkpoint_file"
fi

# Download and install lamp-setup script
download_file  "lamp-setup.sh" "https://raw.githubusercontent.com/deforay/utility-scripts/master/lamp/lamp-setup.sh" "Downloading lamp-setup.sh..." || {
    print error "LAMP Setup file download failed - cannot continue with update"
    log_action "LAMP Setup file download failed - update aborted"
    exit 1
}

chmod u+x ./lamp-setup.sh

# Hand lamp-setup the MySQL root password we already collected so it doesn't
# prompt a second time. lamp-setup falls back to its own prompt if this is empty
# or an older lamp-setup that ignores the variable.
[ -n "$WEB_HANDLER_FLAG" ] || WEB_HANDLER_FLAG="$(new_install_handler_flag)"
lamp_setup_args=("$PHP_VERSION")
[ -n "$WEB_HANDLER_FLAG" ] && lamp_setup_args+=("$WEB_HANDLER_FLAG")
log_action "lamp-setup.sh ${lamp_setup_args[*]} (Apache runs PHP as: $(php_web_handler) before setup)"
if ! MYSQL_ROOT_PASSWORD="${mysql_root_password}" ./lamp-setup.sh "${lamp_setup_args[@]}"; then
    rm -f ./lamp-setup.sh
    print error "Installing the web server, database or PHP (lamp-setup.sh) failed."
    print info "The messages just above this one show which step failed and how to fix it."
    print info "Full log: ${HOME}/logsetup.log"
    print info "After fixing the problem, run setup again. Steps already done are skipped."
    log_action "lamp-setup.sh failed - setup aborted"
    exit 1
fi

rm -f ./lamp-setup.sh

# lamp-setup keeps a PHP that is already installed, so a reused machine can
# still carry a patch release older than the one InteLIS needs. The version
# check at the top guarantees the function; this stays as a last guard.
if ! declare -F ensure_php_security_floor >/dev/null; then
    print error "shared-functions.sh is out of date, so setup cannot check the PHP security update. Check the network connection, then run setup again."
    log_action "Setup aborted: shared-functions.sh lacks ensure_php_security_floor"
    exit 1
fi
if ! ensure_php_security_floor; then
    print error "Setup stopped. Update PHP with apt, then run setup again."
    log_action "Setup aborted: PHP below security floor"
    exit 1
fi

# Configure PHP INI settings (session timeout, opcache, security, etc.)
configure_php_ini "${PHP_VERSION}"

echo "Calculating checksums of current composer files..."
CURRENT_COMPOSER_JSON_CHECKSUM="none"
CURRENT_COMPOSER_LOCK_CHECKSUM="none"

if [ -f "${lis_path}/composer.json" ]; then
    CURRENT_COMPOSER_JSON_CHECKSUM=$(md5sum "${lis_path}/composer.json" | awk '{print $1}')
    echo "Current composer.json checksum: ${CURRENT_COMPOSER_JSON_CHECKSUM}"
fi

if [ -f "${lis_path}/composer.lock" ]; then
    CURRENT_COMPOSER_LOCK_CHECKSUM=$(md5sum "${lis_path}/composer.lock" | awk '{print $1}')
    echo "Current composer.lock checksum: ${CURRENT_COMPOSER_LOCK_CHECKSUM}"
fi

# LIS Setup
print header "Downloading LIS"

# Acquire the master tree via the shared helper: a persistent shallow git mirror
# (so a re-run delta-fetches only changed objects, the mirror primes the first
# `intelis upgrade`, and we stamp the exact commit SHA into VERSION.txt), with a
# shallow-clone and codeload-tarball fallback. Progress goes to the terminal.
temp_dir=$(mktemp -d)
if ! fetch_master_tree "${temp_dir}/intelis-master"; then
    print error "Failed to acquire the LIS source tree - cannot continue with setup."
    log_action "fetch_master_tree failed - setup aborted"
    exit 1
fi

log_action "LIS downloaded."

# Create installation directory or backup existing installation
if [ ! -d "${lis_path}" ]; then
    mkdir -p "${lis_path}"
    log_action "Created fresh installation directory: ${lis_path}"
elif [ -n "$(ls -A ${lis_path} 2>/dev/null)" ]; then
    # Only backup if directory exists AND has content
    print info "Existing installation detected. Creating selective backup..."
    backup_dir="${lis_path}-$(date +%Y%m%d-%H%M%S)"
    rsync -a \
        --exclude 'vendor/' \
        --exclude 'var/cache/' \
        --exclude 'var/logs/' \
        --exclude 'var/audit-trail/' \
        --exclude 'var/track-api/' \
        --exclude 'public/temporary/' \
        --exclude 'public/uploads/' \
        "${lis_path}/" "${backup_dir}/"
    log_action "Selective backup created: ${backup_dir}"

    # Keep only the most recent code backups so repeated re-runs can't fill the disk.
    ls -dt "${lis_path}"-[0-9]* 2>/dev/null | tail -n +$((BACKUP_KEEP + 1)) | while read -r _old_backup; do
        print info "Pruning old code backup: ${_old_backup}"
        rm -rf "$_old_backup"
        log_action "Pruned old code backup: ${_old_backup}"
    done
fi

# Copy the unzipped content to the LIS PATH, overwriting any existing files
# cp -R "$temp_dir/intelis-master/"* "${lis_path}"
rsync -a --info=progress2 "$temp_dir/intelis-master/" "$lis_path/"

# Remove the staged tree (the temp dir itself is swept by the EXIT cleanup trap,
# along with any tarball-fallback master.tar.gz that lived inside it).
# Keep the intelis script from the download, which only root can write, for
# installing the intelis command later: by then the web server's account can
# write the copy in the installation.
cp "$temp_dir/intelis-master/intelis" "$temp_dir/intelis-command" || rm -f "$temp_dir/intelis-command"
# Root's commands for repairs, backups and restores, from the same download,
# so a restore works before the first upgrade and with no network.
install_root_commands "$temp_dir/intelis-master/scripts"
rm -rf "$temp_dir/intelis-master/"

log_action "LIS copied to ${lis_path}."

# Set proper permissions
set_permissions "${lis_path}" "quick" "sync"
# On a second run the web server's account may have left links in here, so
# own_inside looks where each file really is.
own_inside "${lis_path}" recursive . 2>/dev/null

# Run Composer Install as www-data
print header "Running composer operations"
cd "${lis_path}"

# Ensure composer files are writable by www-data before running composer commands
own_inside "${lis_path}" once composer.json composer.lock

# Make sure the CLI PHP Composer uses has phar (and friends) before we call it —
# a phar blacklist here otherwise aborts Composer with a cryptic error.
if ! ensure_php_cli_extensions "${PHP_VERSION}"; then
    print error "Aborting: required PHP CLI extensions are unavailable for Composer."
    exit 1
fi

# A Composer that exists but does not start (a download cut short) crashed
# setup here with "PharException ... broken signature". Repair it first.
ensure_composer

# Configure composer timeout regardless of installation path
wwwdata_composer config process-timeout 30000
wwwdata_composer clear-cache

echo "Checking if composer dependencies need updating..."
NEED_FULL_INSTALL=false

# Check if the vendor directory exists
if [ ! -d "${lis_path}/vendor" ]; then
    echo "Vendor directory doesn't exist. Full installation needed."
    NEED_FULL_INSTALL=true
else
    # Calculate new checksums
    NEW_COMPOSER_JSON_CHECKSUM="none"
    NEW_COMPOSER_LOCK_CHECKSUM="none"

    if [ -f "${lis_path}/composer.json" ]; then
        NEW_COMPOSER_JSON_CHECKSUM=$(md5sum "${lis_path}/composer.json" 2>/dev/null | awk '{print $1}')
        echo "New composer.json checksum: ${NEW_COMPOSER_JSON_CHECKSUM}"
    else
        echo "Warning: composer.json is missing after extraction. Full installation needed."
        NEED_FULL_INSTALL=true
    fi

    if [ -f "${lis_path}/composer.lock" ] && [ "$NEED_FULL_INSTALL" = false ]; then
        NEW_COMPOSER_LOCK_CHECKSUM=$(md5sum "${lis_path}/composer.lock" 2>/dev/null | awk '{print $1}')
        echo "New composer.lock checksum: ${NEW_COMPOSER_LOCK_CHECKSUM}"
    else
        echo "Warning: composer.lock is missing after extraction. Full installation needed."
        NEED_FULL_INSTALL=true
    fi

    # Only do checksum comparison if we haven't already determined we need a full install
    if [ "$NEED_FULL_INSTALL" = false ]; then
        # Compare checksums - only if both files existed before and after
        if [ "$CURRENT_COMPOSER_JSON_CHECKSUM" = "none" ] || [ "$CURRENT_COMPOSER_LOCK_CHECKSUM" = "none" ] ||
            [ "$NEW_COMPOSER_JSON_CHECKSUM" = "none" ] || [ "$NEW_COMPOSER_LOCK_CHECKSUM" = "none" ] ||
            [ "$CURRENT_COMPOSER_JSON_CHECKSUM" != "$NEW_COMPOSER_JSON_CHECKSUM" ] ||
            [ "$CURRENT_COMPOSER_LOCK_CHECKSUM" != "$NEW_COMPOSER_LOCK_CHECKSUM" ]; then
            echo "Composer files have changed or were missing. Full installation needed."
            NEED_FULL_INSTALL=true
        else
            echo "Composer files haven't changed. Skipping full installation."
            NEED_FULL_INSTALL=false
        fi
    fi
fi

# Download vendor.tar.gz if needed
if [ "$NEED_FULL_INSTALL" = true ]; then
    print info "Dependency update needed. Checking for vendor packages..."

    # Check if the vendor package exists
    if curl --output /dev/null --silent --head --fail "https://github.com/deforay/intelis/releases/download/vendor-latest/vendor.tar.gz"; then
        # Download the vendor archive
        download_file "vendor.tar.gz" "https://github.com/deforay/intelis/releases/download/vendor-latest/vendor.tar.gz" "Downloading vendor packages..."
        if [ $? -ne 0 ]; then
            print error "Failed to download vendor.tar.gz"
            exit 1
        fi

        # Download the checksum file
        download_file "vendor.tar.gz.sha256" "https://github.com/deforay/intelis/releases/download/vendor-latest/vendor.tar.gz.sha256" "Downloading checksum file..."
        if [ $? -ne 0 ]; then
            print error "Failed to download vendor.tar.gz.sha256"
            exit 1
        fi

        print info "Verifying checksum..."
        if ! sha256sum -c vendor.tar.gz.sha256; then
            print error "Checksum verification failed"
            exit 1
        fi
        print success "Checksum verification passed"

        print info "Extracting files from vendor.tar.gz..."
        tar -xzf vendor.tar.gz -C "${lis_path}" &
        vendor_tar_pid=$!
        spinner "${vendor_tar_pid}" "Extracting vendor files..."
        wait ${vendor_tar_pid}
        vendor_tar_status=$?

        if [ $vendor_tar_status -ne 0 ]; then
            print error "Failed to extract vendor.tar.gz"
            exit 1
        fi

        # Clean up downloaded files
        rm vendor.tar.gz
        rm vendor.tar.gz.sha256

        # Fix permissions on the vendor directory
        print info "Setting permissions on vendor directory..."
        own_inside "${lis_path}" recursive vendor 2>/dev/null
        as_web_user chmod -R 755 "${lis_path}/vendor" 2>/dev/null || true

        print success "Vendor files successfully installed"

        # Update the composer.lock file to match the current state
        print info "Finalizing composer installation..."
        wwwdata_composer install --no-scripts --no-autoloader --prefer-dist --no-dev
    else
        print warning "Vendor package not found in GitHub releases. Proceeding with regular composer install."

        # Perform full install if vendor.tar.gz isn't available. --no-scripts:
        # the only composer event script is install-hooks, a git-clone-only
        # convenience that has no business printing in prod output.
        print info "Running full composer install (this may take a while)..."
        wwwdata_composer install --no-scripts --prefer-dist --no-dev
    fi
else
    print info "Dependencies are up to date. Skipping vendor download."
fi

# Always generate the optimized autoloader, regardless of install path
wwwdata_composer dump-autoload -o

log_action "Composer operations completed."

# Function to configure Apache Virtual Host
configure_vhost() {
    local vhost_file=$1
    local document_root="${lis_path}/public"
    local directory_block="<Directory ${lis_path}/public>\n\
        AddDefaultCharset UTF-8\n\
        Options -Indexes -MultiViews +FollowSymLinks\n\
        AllowOverride All\n\
        Require all granted\n\
    </Directory>"

    # Replace the DocumentRoot line
    sed -i "s|DocumentRoot .*|DocumentRoot ${document_root}|" "$vhost_file"

    # Check if any Directory block exists
    if grep -q "<Directory" "$vhost_file"; then
        # Replace existing Directory block
        sed -i "/<Directory/,/<\/Directory>/c\\$directory_block" "$vhost_file"
    else
        # Insert Directory block after DocumentRoot line
        sed -i "/DocumentRoot/a\\$directory_block" "$vhost_file"
    fi
}

# Hostname was collected upfront in collect_user_inputs.
#
# These entries let the machine reach itself by name. They go through
# hosts_file_add_local, which refuses any name that already resolves to another
# server — because "127.0.0.1 sts.example.org" written here is the single line
# that silently cut a lab off from its STS, and refusing to write it is the last
# defence after the prompts that used to invite it.
#
# The old guard grepped unanchored too, so a name inside a comment, or one that
# was a substring of another entry, read as already present.
for _hosts_name in "${hostname}" intelis vlsm; do
    case " ${_hosts_written:-} " in
        *" ${_hosts_name} "*) continue ;;
    esac
    _hosts_written="${_hosts_written:-} ${_hosts_name}"
    hosts_file_add_local "$_hosts_name" || true
done
unset _hosts_name _hosts_written

# Installation type (is_lis / is_sts) was collected upfront. Write the vhost.
if $is_lis; then
    echo "Installing InteLIS as the default host..."
    log_action "Installing InteLIS as the default host..."
    apache_vhost_file="/etc/apache2/sites-available/000-default.conf"
    # Only snapshot the pristine original once; a re-run must not overwrite the
    # backup with an already-modified vhost.
    [ -f "${apache_vhost_file}.bak" ] || cp "$apache_vhost_file" "${apache_vhost_file}.bak"
    configure_vhost "$apache_vhost_file"
else
    echo "Installing InteLIS alongside other apps..."
    log_action "Installing InteLIS alongside other apps..."
    vhost_file="/etc/apache2/sites-available/${hostname}.conf"
    echo "<VirtualHost *:80>
    ServerName ${hostname}
    ServerAlias intelis
    ServerAlias vlsm
    DocumentRoot ${lis_path}/public
    <Directory ${lis_path}/public>
        AddDefaultCharset UTF-8
        Options -Indexes -MultiViews +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>" >"$vhost_file"
fi

# The site stays offline until the database is restored and migrated; the
# restart near the end of setup brings it up. Served any earlier, an empty or
# half-imported database shows the first-run setup page, where anyone who
# opens the site can create an administrator in the lab's database.
#
# The configuration is still checked here, so a broken vhost stops setup now
# rather than after the import. A lab machine serves only InteLIS, so Apache is
# stopped; a central server may serve other sites, so only this one is
# disabled.
if ! apache_configtest_out="$(apache2ctl configtest 2>&1)"; then
    printf '%s\n' "$apache_configtest_out" | tail -n 20
    print error "The Apache configuration has an error. Check it with: sudo apache2ctl configtest"
    log_action "apache2ctl configtest failed: ${apache_configtest_out}"
    exit 1
fi
if $is_lis; then
    systemctl stop apache2 2>/dev/null || true
else
    a2dissite -q "${hostname}.conf" 2>/dev/null || true
    systemctl reload apache2 2>/dev/null || true
fi
intelis_site_offline=true
print info "The InteLIS site is offline until setup finishes."
log_action "InteLIS site taken offline for the database step"
# Under PHP-FPM, PHP reads the php.ini written above only when php-fpm
# starts or reloads.
reload_php_fpm || true


# Update LIS config.production.php with database credentials
config_file="${lis_path}/configs/config.production.php"
source_file="${lis_path}/configs/config.production.dist.php"

config_is_new=false
if [ ! -e "${config_file}" ]; then
    config_is_new=true
    print info  "Renaming config.production.dist.php to config.production.php..."
    log_action "Renaming config.production.dist.php to config.production.php..."
    as_web_user mv "${source_file}" "${config_file}"
else
    echo "File config.production.php already exists. Skipping renaming."
    log_action "File config.production.php already exists. Skipping renaming."
fi

# Restoring a backup: put back the settings, signatures, report templates and
# logos from the config backups beside the dumps. The database lines are
# rewritten for this machine just below either way. A re-run with --db latest
# repairs a working install from its own newest dump. That run keeps the
# current settings, which can be newer than last night's config backup.
if ! $resume_setup && [[ -n "$intelis_sql_file" && -f "$intelis_sql_file" ]] &&
    { $config_is_new || [[ "$(dirname "$intelis_sql_file")" != "${lis_path}/backups/db" ]]; }; then
    restore_config_dir="$(dirname "$(dirname "$intelis_sql_file")")/config"
    if ! declare -F restore_from_config_backup >/dev/null; then
        print warning "shared-functions.sh is out of date. Setup did not restore the settings, signatures, report templates or logos."
    elif restore_from_config_backup "$restore_config_dir" "${lis_path}"; then
        log_action "Restored settings, signatures, report templates and logos from ${restore_config_dir}"
        if [[ -n "$intelis_move_dir" ]] && ${CONFIG_RESTORE_INCOMPLETE:-true}; then
            print error "The lab's signatures, report templates and logos were not all restored, so setup stopped. The old machine still holds everything."
            exit 1
        fi
    elif [[ -n "$intelis_move_dir" ]]; then
        print error "The move file holds no settings, so setup stopped. Make a new move file on the old machine."
        exit 1
    elif $intelis_pick_backup; then
        print warning "${restore_config_dir} holds no settings backup (config-*.tgz). Setup did not restore the settings, signatures, report templates or logos."
    fi
    if ! declare -F restore_audit_trail >/dev/null; then
        print warning "shared-functions.sh is out of date. Setup did not restore the audit trail."
    else
        audit_rc=0
        # The keys to what the database holds encrypted. In place before the
        # application first starts, or it makes new ones.
        if [[ -n "$intelis_move_dir" ]]; then
            as_web_user mkdir -p "${lis_path}/var" 2>/dev/null || true
            own_inside "$lis_path" once var
            while read -r moved_key; do
                [[ "$moved_key" =~ ^[A-Za-z0-9._-]+\.storage$ ]] || continue
                # shellcheck disable=SC2016
                if ! as_web_user sh -c 'umask 077; rm -f "$1" && cat >"$1"' sh "${lis_path}/var/${moved_key}" <"${intelis_move_dir}/var/${moved_key}"; then
                    print error "The lab's encryption key ${moved_key} could not be restored, so setup stopped. The old machine still holds everything."
                    exit 1
                fi
            done < <(sed -n 's/^key=//p' "${intelis_move_dir}/move.txt")
            # Another history here belongs to the empty install being replaced.
            if ! grep -qx audit "$MOVE_UNFINISHED" && [[ -n "$(find "${lis_path}/var/audit-trail" -type f ! -name .gitkeep -print -quit 2>/dev/null)" ]]; then
                if ! as_web_user mv -T "${lis_path}/var/audit-trail" "${lis_path}/var/audit-trail-before-move-$(date +%Y%m%d-%H%M%S)"; then
                    print error "${lis_path}/var/audit-trail could not be moved aside, so setup stopped. The old machine still holds everything."
                    exit 1
                fi
            fi
            echo audit >>"$MOVE_UNFINISHED"
        fi
        restore_audit_trail "$(dirname "$intelis_sql_file")" "${lis_path}" || audit_rc=$?
        # History from a second folder on the old machine, newest first. What the
        # main one lacks is added to it, and the folder itself is kept beside it.
        # The web server account writes it: root writes nothing by name in var/.
        if [[ -n "$intelis_move_dir" && $audit_rc -le 1 ]]; then
            older_copies=("${intelis_move_dir}"/var/audit-trail-older-copy*)
            for ((n = ${#older_copies[@]} - 1; n >= 0; n--)); do
                [[ -d "${older_copies[n]}" ]] || continue
                older_copy="${lis_path}/var/$(basename "${older_copies[n]}")"
                if ! runuser -u www-data -- mkdir -p "$older_copy" "${lis_path}/var/audit-trail" ||
                    ! (set -o pipefail; tar -cf - -C "${older_copies[n]}" . | runuser -u www-data -- tar -xf - -C "$older_copy" --no-same-permissions) ||
                    ! audit_trail_add "$older_copy" "${lis_path}/var/audit-trail"; then
                    audit_rc=2
                    break
                fi
            done
        fi
        if [[ $audit_rc -gt 1 && -n "$intelis_move_dir" ]]; then
            print error "The audit trail was not restored, so setup stopped. The old machine still holds everything. Correct the problem above, then run this setup again."
            exit 1
        fi
        if [[ $audit_rc -eq 1 ]] && $intelis_pick_backup; then
            print warning "This backup folder holds no audit trail. It is in the off-machine backup, in var/audit-trail. Copy that folder into ${lis_path}/var/audit-trail."
        fi
    fi
fi

# MySQL root password was collected upfront. If it was prompted (not read
# from a pre-existing ~/.my.cnf), verify it against the now-running MySQL
# instance and persist it to ~/.my.cnf for future logins.
if [ "${mysql_password_needs_persisting:-false}" = true ]; then
    echo "Verifying MySQL root password..."
    # mysqladmin ping exits 0 even when the password is refused, because the
    # server still answered. Only a real query proves the password.
    if ! mysql -u root -p"$mysql_root_password" -e 'SELECT 1' &>/dev/null; then
        print error "MySQL rejected this root password. Run setup again and enter the correct password."
        exit 1
    fi

    echo "Storing MySQL password for secure login..."
    # Quoted: unquoted, a # in the password starts a comment and MySQL reads
    # only the part before it.
    printf '[client]\nuser=root\npassword=%s\nhost=localhost\n' "$(mysql_cnf_quote "$mysql_root_password")" >~/.my.cnf
    chmod 600 ~/.my.cnf
    echo "MySQL credentials saved in secure file."
else
    echo "MySQL root password already configured via ~/.my.cnf."
fi

# Escape password for sed replacement and PHP single-quoted strings
escaped_mysql_root_password=$(escape_php_string_for_sed "${mysql_root_password}")

# Use sed to update database configurations, using | as a delimiter instead of /
hand_over_config "${config_file}"
as_web_user sed -i "s|\$systemConfig\['database'\]\['host'\]\s*=.*|\$systemConfig['database']['host'] = 'localhost';|" "${config_file}"
as_web_user sed -i "s|\$systemConfig\['database'\]\['username'\]\s*=.*|\$systemConfig['database']['username'] = 'root';|" "${config_file}"
as_web_user sed -i "s|\$systemConfig\['database'\]\['password'\]\s*=.*|\$systemConfig['database']['password'] = '$escaped_mysql_root_password';|" "${config_file}"

as_web_user sed -i "s|\$systemConfig\['interfacing'\]\['database'\]\['host'\]\s*=.*|\$systemConfig['interfacing']['database']['host'] = 'localhost';|" "${config_file}"
as_web_user sed -i "s|\$systemConfig\['interfacing'\]\['database'\]\['username'\]\s*=.*|\$systemConfig['interfacing']['database']['username'] = 'root';|" "${config_file}"
as_web_user sed -i "s|\$systemConfig\['interfacing'\]\['database'\]\['password'\]\s*=.*|\$systemConfig['interfacing']['database']['password'] = '$escaped_mysql_root_password';|" "${config_file}"

# Handle database setup and SQL file import
if $resume_setup; then
    print info "Skipping database setup/import in resume mode."
    log_action "Database setup/import skipped due to resume mode."
elif [ -f "${db_setup_checkpoint_file}" ] && \
     [[ -z "$intelis_sql_file" || "$(sed -n 2p "${db_setup_checkpoint_file}")" == "$intelis_sql_file" ]] && \
     [ "$(mysql -sse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='vlsm';" 2>/dev/null || echo 0)" -gt 0 ]; then
    # A prior run completed the import (checkpoint is written only on success and
    # cleared at the start of every import). Re-running must NOT re-reset or
    # re-import over an already-populated database.
    #
    # Only for the same backup, or when none is given. A backup named on this run
    # that differs from the one restored is what the operator asked for: skipping
    # it left a lab with whatever the earlier run had restored.
    print info "A previous run already set up the database. Skipping the database step."
    print info "Delete ${db_setup_checkpoint_file} to force a fresh import."
    log_action "Auto-skipped DB import: checkpoint present at ${db_setup_checkpoint_file}."
elif [[ -n "$intelis_sql_file" && -f "$intelis_sql_file" ]]; then
    handle_database_setup_and_import "$intelis_sql_file"
    if [[ -n "$intelis_move_dir" ]]; then
        # Done only when all of it is: until then the next run imports again.
        check_moved_records
        restore_moved_interfacing
        printf 'completed\n%s\n' "$intelis_sql_file" >"${db_setup_checkpoint_file}"
    fi
elif [[ -n "$intelis_sql_file" ]]; then
    print error "Database file not found: $intelis_sql_file. Check the path and run setup again."
    exit 1
else
    handle_database_setup_and_import # Default to init.sql
fi
rm -f "$MOVE_UNFINISHED"


mysql_cnf="/etc/mysql/mysql.conf.d/mysqld.cnf"
backup_timestamp=$(date +%Y%m%d%H%M%S)

# Detect server flavor + version so we don't append options that the running
# server has dropped. MySQL 8.4 removed default_authentication_plugin and
# disabled mysql_native_password by default; MariaDB never had that option.
mysql_version_string="$(mysql --version 2>/dev/null || true)"
mysql_is_mariadb=false
if [[ "$mysql_version_string" == *MariaDB* ]]; then
    mysql_is_mariadb=true
    mysql_major_minor="$(echo "$mysql_version_string" | grep -oE 'Distrib [0-9]+\.[0-9]+' | awk '{print $2}')"
else
    mysql_major_minor="$(echo "$mysql_version_string" | grep -oE 'Ver [0-9]+\.[0-9]+' | awk '{print $2}')"
fi

# Returns 0 (true) if $1 is strictly less than $2 (semver-ish).
version_lt() {
    [[ "$1" != "$2" ]] && [[ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -1)" == "$1" ]]
}

# --- define what we want ---
declare -A mysql_settings=(
    ["sql_mode"]=""
    ["innodb_strict_mode"]="0"
    ["character-set-server"]="utf8mb4"
    ["collation-server"]="utf8mb4_unicode_ci"
    ["max_connect_errors"]="10000"
)

# Only set default_authentication_plugin on MySQL < 8.4. Skip on MySQL 8.4+
# (removed) and on MariaDB (never existed).
if ! $mysql_is_mariadb && [[ -n "$mysql_major_minor" ]] && version_lt "$mysql_major_minor" "8.4"; then
    mysql_settings["default_authentication_plugin"]="mysql_native_password"
fi

# Settings the script may have written on an older MySQL that the running
# server no longer accepts. We comment these out before restarting so an
# upgrade-in-place (e.g. 8.0 -> 8.4) doesn't leave a broken cnf behind.
declare -a mysql_obsolete_keys=()
if $mysql_is_mariadb || ([[ -n "$mysql_major_minor" ]] && ! version_lt "$mysql_major_minor" "8.4"); then
    mysql_obsolete_keys+=("default_authentication_plugin")
fi

# --- work out what has to change, without touching the file yet ---
#
# Only the [mysqld] section counts. A copy of the setting in another section is
# not the server's value, and reading it as one is how a line stranded under
# [client] would convince this that the work is already done.
mysql_settings_to_write=()
for setting in "${!mysql_settings[@]}"; do
    if current_value="$(mysql_cnf_get_option "$mysql_cnf" mysqld "$setting")"; then
        [ "$current_value" = "${mysql_settings[$setting]}" ] && continue
    fi
    mysql_settings_to_write+=("$setting")
done

mysql_obsolete_present=()
for obsolete in ${mysql_obsolete_keys[@]+"${mysql_obsolete_keys[@]}"}; do
    if grep -qE "^[[:space:]]*${obsolete}[[:space:]]*=" "$mysql_cnf"; then
        mysql_obsolete_present+=("$obsolete")
    fi
done

if [ ${#mysql_settings_to_write[@]} -gt 0 ] || [ ${#mysql_obsolete_present[@]} -gt 0 ]; then
    print info "Changes needed. Backing up and updating MySQL config..."
    print info "Detected MySQL flavor: $([ "$mysql_is_mariadb" = true ] && echo MariaDB || echo MySQL) ${mysql_major_minor:-unknown}"
    cp "$mysql_cnf" "${mysql_cnf}.bak.${backup_timestamp}"

    # Comment out any obsolete-on-this-version keys first.
    for obsolete in ${mysql_obsolete_present[@]+"${mysql_obsolete_present[@]}"}; do
        print info "Disabling obsolete option for this server: $obsolete"
        mysql_cnf_comment_option "$mysql_cnf" "$obsolete"
    done

    # Written into the [mysqld] section rather than appended to the end of the
    # file: appending is only correct while the last heading happens to be
    # [mysqld], and where it is not, the settings land under [client], where the
    # server ignores them and every client refuses to start.
    if [ ${#mysql_settings_to_write[@]} -gt 0 ]; then
        mysql_new_lines="$(mktemp)"
        for setting in "${mysql_settings_to_write[@]}"; do
            mysql_cnf_comment_option "$mysql_cnf" "$setting"
            printf '%s = %s\n' "$setting" "${mysql_settings[$setting]}" >>"$mysql_new_lines"
        done

        if ! mysql_cnf_insert_mysqld_options "$mysql_cnf" "$mysql_new_lines"; then
            print error "Failed to write MySQL settings. Restoring backup and exiting..."
            cp "${mysql_cnf}.bak.${backup_timestamp}" "$mysql_cnf"
            rm -f "$mysql_new_lines"
            exit 1
        fi
        rm -f "$mysql_new_lines"
    fi

    print info "Restarting MySQL service to apply changes..."
    restart_service mysql || {
        print error "Failed to restart MySQL. Restoring backup and exiting..."
        mv "${mysql_cnf}.bak.${backup_timestamp}" "$mysql_cnf"
        restart_service mysql
        exit 1
    }

    print success "MySQL configuration updated successfully."

else
    print success "MySQL configuration already correct. No changes needed."
fi

# --- Always clean up old .bak files ---
find "$(dirname "$mysql_cnf")" -maxdepth 1 -type f -name "$(basename "$mysql_cnf").bak.*" -exec rm -f {} \;
print info "Removed all MySQL backup files matching *.bak.*"


print info "Applying SET PERSIST sql_mode='' to override MySQL defaults..."

# Determine which password to use
if [ -n "$mysql_root_password" ]; then
    mysql_pw="$mysql_root_password"
    print info "Using the MySQL root password you entered."
elif [ -f "${lis_path}/configs/config.production.php" ]; then
    mysql_pw=$(extract_mysql_password_from_config "${lis_path}/configs/config.production.php")
    print info "Using the MySQL root password from config.production.php."
else
    print error "No MySQL root password was entered, and config.production.php does not exist. Run setup again."
    exit 1
fi

if [ -z "$mysql_pw" ]; then
    print warning "The config file has no MySQL root password."
    ask_password mysql_pw "MySQL root password" ""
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

chmod 644 "$mysql_cnf"
restart_service mysql

# Remote STS URL was collected (and validated) upfront for LIS nodes.
if $is_lis && [ -n "$remote_sts_url" ]; then
    desired_sts_url="\$systemConfig['remoteURL'] = '$(escape_php_string_for_sed "$remote_sts_url")';"
    config_file="${lis_path}/configs/config.production.php"

    if ! grep -qF "$desired_sts_url" "${config_file}"; then
        as_web_user sed -i "s|\$systemConfig\['remoteURL'\]\s*=\s*'.*';|$desired_sts_url|" "${config_file}"
        print info "Remote STS URL updated in the configuration file."
    else
        print info "Remote STS URL is already set as desired in the configuration file."
    fi
fi

if grep -q "'cache_di' => false," "${config_file}"; then
    as_web_user sed -i "s|\('cache_di' => \)false,|\1true,|" "${config_file}"
fi

# Set ACLs
set_permissions "${lis_path}" "quick"

# Make intelis command globally accessible
print info "Setting up intelis command..."

if install_intelis_command "${lis_path}" "${temp_dir}/intelis-command"; then
    log_action "intelis command installed at /usr/local/bin/intelis"
else
    log_action "intelis command not installed"
fi

# Ensure www-data owns the var/ (cache) tree before anything runs as www-data.
# The rsync above excludes var/cache/, so on a re-run an existing cache is
# preserved and may still hold root-owned files from an earlier run; the
# www-data `composer post-install` (purge-cache) then fails to clear them with
# "[ERROR] Could not clear the application cache." The whole-tree chown only
# runs at the very end of setup, which is too late for this step.
mkdir -p "${lis_path}/var" 2>/dev/null || true
chown -R www-data:www-data "${lis_path}/var" 2>/dev/null || true

# Run as www-data (not root): db-tools bootstraps the app and warms var/cache,
# so running it as root leaves root-owned cache files that the subsequent
# www-data `composer post-install` (purge-cache) can't clear.
# Probe the main profile only. --all also walks the optional interfacing
# profile, and with the ERR trap armed an absent secondary database would abort
# the whole setup. On failure, explain it instead of dying on an exit code.
if ! db_probe_out=$(sudo -u www-data php "${lis_path}/vendor/bin/db-tools" db:test 2>&1); then
    print error "Database connectivity probe failed. Its output was:"
    printf '%s\n' "$db_probe_out" | tail -n 20
    if ! mysql_is_up; then
        mysql_diagnostics || true
    fi
    print error "Fix the database connection and re-run the setup."
    exit 1
fi
printf '%s\n' "$db_probe_out"

print header "Running database migrations and other post-install tasks"
cd "${lis_path}"
# Audit Trail v2 triggers are generated inside `composer post-install`
# (right after the migrate step), so no separate invocation is needed here.
# INTELIS_NONINTERACTIVE tells post-install hooks (e.g. sts-setup) not to prompt:
# the STS URL was already collected upfront, so they use the configured value
# instead of re-asking. Set it later from Admin or via `composer sts-setup`.
ensure_composer_runnable_by_wwwdata
sudo -u www-data env INTELIS_NONINTERACTIVE=1 composer post-install





if [ -f "${lis_path}/var/cache/CompiledContainer.php" ]; then
    rm "${lis_path}/var/cache/CompiledContainer.php"
fi

# The update command, installed here rather than left for the operator to fetch.
# Until now nothing put it on a fresh machine: the first update of a new
# installation began with a two-command wget-and-chmod copied out of a document,
# and a lab that mistyped it had no way to update at all.
#
# Checked before installing, like everything else here: setup is idempotent and
# re-running it on a working machine must not disturb what is already in place.
# Staleness is not a reason to overwrite it either — `intelis update` refreshes
# this copy from master every time it runs.
if [ ! -x /usr/local/bin/intelis-update ]; then
    download_file "/usr/local/bin/intelis-update" "https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF:-master}/scripts/upgrade.sh"
    chmod +x /usr/local/bin/intelis-update
    print success "Update command installed. To update this machine, run: intelis update"
fi

# Set proper permissions
download_file "/usr/local/bin/intelis-refresh" "https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF:-master}/scripts/refresh.sh"
chmod +x /usr/local/bin/intelis-refresh
# INTELIS_SHARED_FN_FRESH: this run already fetched the shared functions, so
# intelis-refresh has no reason to fetch them again.
#
# chown_app_tree rather than a bare `find -exec chown`: the flat walk covered
# .git and node_modules as well, which nothing serving the application ever
# reads, and on a re-run over an existing install it covered backups and
# var/audit-trail too — the trees set_permissions prunes precisely because they
# are the largest thing there.
(print success "Setting final permissions in the background..." &&
    INTELIS_SHARED_FN_FRESH=1 intelis-refresh -p "${lis_path}" -m full >/dev/null 2>&1 &&
    chown_app_tree "${lis_path}" || true) &
permissions_pid=$!

# The database is restored and migrated: the cron jobs and the site can run
# against it now.
scheduled_tasks_on=true
setup_intelis_cron "${lis_path}" || scheduled_tasks_on=false
if ! $is_lis; then
    a2ensite -q "${hostname}.conf"
fi
configure_apache_compression
enable_brotli_and_http2
restart_service apache || {
    print error "Apache did not start. Check the Apache configuration with: sudo apache2ctl configtest"
    log_action "Failed to restart Apache after the database step."
    exit 1
}
intelis_site_offline=false

# Wait for the permission pass rather than disowning it. The preflight below
# reports on what www-data can write, and a half-chowned tree would have it
# reporting failures that fix themselves seconds later — which is worse than not
# reporting at all, because the installer learns to ignore it. Nothing follows
# this point, so the wait costs the install nothing.
wait_with_progress "Setting final permissions" "${permissions_pid}"

# ---------------------------------------------------------------------------
# Install preflight — advisory, never fatal.
#
# Everything above installs and configures; this is the only step that stands
# back and asks whether the result actually works. A fresh install is where the
# answer is most often "not quite": a MySQL user without rights on the new
# database, an Apache php.ini the distro shipped its own defaults into, a
# directory the app cannot write to.
#
# `|| true` because setup has genuinely completed by now — a finding here is
# something to fix on this machine, not a reason to report the install as failed.
# ---------------------------------------------------------------------------
if [ -f "${lis_path}/bin/preflight.php" ]; then
    print header "Install Check"
    sudo -u www-data php "${lis_path}/bin/preflight.php" || true
    print info "Re-run any time: intelis check"
fi

# ---------------------------------------------------------------------------
# Off-machine backups — optional, offered once at the end.
#
# The backup setup needs a destination that is already prepared (a backup
# machine, a Windows shared folder, or a USB drive), so the default is to skip.
# A machine that already sends backups somewhere is not asked again, and an
# unattended run takes the default. A failed backup setup does not fail the
# install: `if` keeps the ERR trap out of it.
# ---------------------------------------------------------------------------
if [ ! -x /usr/local/bin/intelis-backup.sh ] && [ -x /usr/local/bin/intelis ]; then
    print header "Off-machine Backups"
    if ui_interactive; then
        ui_note "Backups copy this machine's data to a backup server, a Windows" \
            "shared folder, or a USB drive. That place must be ready first."
    fi
    ask_choice _backup_choice "later" "Set up backups now?" \
        "now:Set up backups now:The backup server, shared folder, or USB drive is ready." \
        "later:Not now:Set up later with: sudo intelis backup setup"
    if [ "${_backup_choice}" = "now" ]; then
        if ! /usr/local/bin/intelis backup setup; then
            print warning "Backup setup did not finish. Run it again any time: sudo intelis backup setup"
            log_action "Backup setup from setup.sh did not finish"
        fi
    else
        print info "Backups are not set up. To set them up later: sudo intelis backup setup"
    fi
fi

print success "Setup is complete."
if [[ -n "$intelis_move_dir" ]]; then
    if ! ${CONFIG_SETTINGS_RESTORED:-false}; then
        print warning "The old machine's settings could not be taken over. Check the modules and the STS address under System Configuration."
        print info "The move file was kept: $(basename "$intelis_move_file"). Delete it once the lab works here."
    elif delete_move_file; then
        print success "The move file was deleted, because the whole lab is on this machine now."
        log_action "Move file deleted: ${intelis_move_file}"
    else
        print warning "The move file could not be deleted. Delete it from the USB drive yourself: $(basename "$intelis_move_file")"
        log_action "Move file not deleted: ${intelis_move_file}"
    fi
    print info "Log in with the same user name and password as on the old machine."
    print info "Keep the old machine switched off. Do not erase it until the lab has worked here for a while."
    [[ -z "$(find "${intelis_move_dir}/backups/db" -name 'interfacing-*' -print -quit)" ]] ||
        print info "This lab uses the Interface Tool. Connect it to this machine with: sudo intelis interface setup"
fi
# InteLIS is served over plain HTTP on the lab network.
if [ "${hostname:-intelis}" = "intelis" ]; then
    print info "To finish, open http://intelis/ in a web browser on this machine." # NOSONAR
    print info "From another computer, open http://<this machine's IP address>/ instead." # NOSONAR
else
    print info "To finish, open http://${hostname}/ in a web browser." # NOSONAR
fi
# The web setup connects the lab with a setup key: have it ready.
# A restored lab has its connection already and is not asked.
if ${is_lis:-false} && [ -n "${remote_sts_url:-}" ] && [ -z "$intelis_sql_file" ]; then
    print info "The web setup asks for the lab's setup key. Get it from the STS administrator."
fi
$scheduled_tasks_on || warn_scheduled_tasks_not_set_up "${lis_path}"
log_action "Setup complete."
