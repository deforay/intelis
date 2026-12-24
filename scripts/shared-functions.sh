#!/bin/bash
# shared-functions.sh - Common functions for LIS scripts

# Raised on every change to this file, together with the
# intelis_require_shared_fn_version line in each script that loads it, so a
# script never runs against an older copy than the one it was written for.
# To raise it everywhere: php bin/dev/bump-shared-fn-version.php
# bin/build/check-shell-loaders.php fails a push that changes this file without it.
SHARED_FN_VERSION=88

# Ensure UTF-8 locale so Unicode characters (─ ▶ ✓ ✅ etc.) render correctly.
export LANG="${LANG:-en_US.UTF-8}"
export LC_ALL="${LC_ALL:-en_US.UTF-8}"
# Unified print function for colored output
print() {
    local type=$1
    local message=$2
    local header_char="="

    case $type in
        error)
            printf "\033[1;91m❌ Error:\033[0m %s\n" "$message"
        ;;
        success)
            printf "\033[1;92m✅ Success:\033[0m %s\n" "$message"
        ;;
        warning)
            printf "\033[1;93m⚠️ Warning:\033[0m %s\n" "$message"
        ;;
        info)
            printf "\033[1;96mℹ️ Info:\033[0m %s\n" "$message"
        ;;
        debug)
            printf "\033[1;95m🐛 Debug:\033[0m %s\n" "$message"
        ;;
        header)
            local term_width
            term_width=$( [ -t 1 ] && tput cols 2>/dev/null || echo 80 )
            local msg_length=${#message}
            local padding=$(((term_width - msg_length) / 2))
            ((padding < 0)) && padding=0
            local pad_str
            pad_str=$(printf '%*s' "$padding" '')
            printf "\n\033[1;96m%*s\033[0m\n" "$term_width" '' | tr ' ' "$header_char"
            printf "\033[1;96m%s%s\033[0m\n" "$pad_str" "$message"
            printf "\033[1;96m%*s\033[0m\n\n" "$term_width" '' | tr ' ' "$header_char"
        ;;
        *)
            printf "%s\n" "$message"
        ;;
    esac
}

# Print a status board for all instances during multi-instance upgrades
# Usage: print_instance_status paths_array_name statuses_array_name
print_instance_status() {
    local -n _paths=$1
    local -n _statuses=$2
    local total=${#_paths[@]}
    local term_width
    term_width=$([ -t 1 ] && tput cols 2>/dev/null || echo 80)

    echo ""
    printf "\033[1;96m%${term_width}s\033[0m\n" '' | tr ' ' '='
    printf "\033[1;96m  Instance Progress (%d total)\033[0m\n" "$total"
    printf "\033[1;96m%${term_width}s\033[0m\n" '' | tr ' ' '='
    local i
    for i in "${!_paths[@]}"; do
        local status="${_statuses[$i]}"
        local icon label color
        case $status in
            pending)  icon="○"; label="pending";     color="\033[0;37m"  ;;
            running)  icon="▶"; label="in progress"; color="\033[1;93m"  ;;
            done)     icon="✓"; label="done";         color="\033[1;92m"  ;;
            failed)   icon="✗"; label="failed";       color="\033[1;91m"  ;;
        esac
        printf "  ${color}[%d/%d] %s  %s  (%s)\033[0m\n" "$((i+1))" "$total" "$icon" "${_paths[$i]}" "$label"
    done
    printf "\033[1;96m%${term_width}s\033[0m\n" '' | tr ' ' '='
    echo ""
}

escape_php_string_for_sed() {
    # Escape for a PHP single-quoted string that is delivered through a sed
    # replacement. Order matters, and the two layers are separate:
    #
    #   1. PHP layer: \ and ' must be backslash-escaped inside '...'.
    #   2. sed layer: sed consumes one level of backslashes in the replacement
    #      text, so every backslash produced by step 1 has to be doubled or the
    #      PHP escaping is eaten on the way through and the file stops parsing.
    #      (A password containing an apostrophe used to write a broken config.)
    local value="$1"
    value=${value//\\/\\\\}   # PHP: escape backslashes
    value=${value//\'/\\\'}   # PHP: escape single quotes
    value=${value//\\/\\\\}   # sed: double every backslash so one survives
    value=${value//|/\\|}     # sed: escape the delimiter used by our s|| commands
    value=${value//&/\\&}     # sed: & means "the whole match" in a replacement
    printf '%s' "$value"
}

# Install required packages
install_packages() {
    local required_pkgs=(curl aria2 wget lsb-release bc pigz gpg fzf zstd git rsync)
    # Map package names to their actual command names
    declare -A pkg_to_cmd=(
        ["curl"]="curl"
        ["aria2"]="aria2c"
        ["wget"]="wget"
        ["lsb-release"]="lsb_release"
        ["bc"]="bc"
        ["pigz"]="pigz"
        ["gpg"]="gpg"
        ["fzf"]="fzf"
        ["zstd"]="zstd"
        ["git"]="git"
        ["rsync"]="rsync"
    )
    
    local missing_pkgs=()
    for pkg in "${required_pkgs[@]}"; do
        local cmd="${pkg_to_cmd[$pkg]}"
        if ! command -v "$cmd" &>/dev/null; then
            missing_pkgs+=("$pkg")
        fi
    done

    if [ "${#missing_pkgs[@]}" -gt 0 ]; then
        apt-get update
        apt-get install -y "${missing_pkgs[@]}"
        
        # Re-check all required packages with correct command names
        for pkg in "${required_pkgs[@]}"; do
            local cmd="${pkg_to_cmd[$pkg]}"
            if ! command -v "$cmd" &>/dev/null; then
                print error "Failed to install required package: $pkg (command: $cmd). Exiting."
                exit 1
            fi
        done
    fi

    # Tools for whoever is on the box: ripgrep searches file contents (logs, the
    # audit trail) far faster than grep -r, and fd finds files by name. No script
    # depends on them, so a failed install is not a reason to stop an install or
    # an upgrade. Ubuntu names fd's binary fdfind; the fd link is the name
    # everyone types.
    declare -A optional_pkg_to_cmd=(
        ["ripgrep"]="rg"
        ["fd-find"]="fdfind"
    )
    local optional_missing=()
    for pkg in "${!optional_pkg_to_cmd[@]}"; do
        command -v "${optional_pkg_to_cmd[$pkg]}" &>/dev/null || optional_missing+=("$pkg")
    done
    # apt's own output stays on screen: the download and unpack take a minute or
    # more on a slow mirror or disk, and hidden they looked like a hang right
    # after "Downloaded shared-functions.sh". This runs once per server.
    if [ "${#optional_missing[@]}" -gt 0 ]; then
        print info "Installing ${optional_missing[*]} (one-time, optional)..."
        DEBIAN_FRONTEND=noninteractive apt-get install -y -q "${optional_missing[@]}" ||
            print warning "Could not install ${optional_missing[*]} (optional, continuing)."
    fi
    if ! command -v fd &>/dev/null && command -v fdfind &>/dev/null; then
        ln -sf "$(command -v fdfind)" /usr/local/bin/fd 2>/dev/null || true
    fi
}
prepare_system() {
    install_packages
    check_ubuntu_version "22.04"

    if ! command -v needrestart &>/dev/null; then
        print info "Installing needrestart..."
        apt-get install -y needrestart
    fi

    export NEEDRESTART_MODE=a # Auto-restart services non-interactively

    # Configure needrestart to non-interactive
    local conf_file="/etc/needrestart/needrestart.conf"
    if [ -f "$conf_file" ]; then
        sed -i "s/^\(\$nrconf{restart}\s*=\s*\).*/\1'a';/" "$conf_file" || echo "\$nrconf{restart} = 'a';" >>"$conf_file"
    else
        echo "\$nrconf{restart} = 'a';" >"$conf_file"
    fi

    print success "System preparation complete with non-interactive restarts configured."
}
spinner() {
    # BC signature: spinner <pid> [message]
    local pid="${1:-}"
    local message="${2:-Processing...}"
    local delay=0.2
    local status=1
    local is_tty=0

    # Basic validation
    [[ "$pid" =~ ^[0-9]+$ ]] || {
        printf "[FAIL] %s (invalid pid)\n" "$message"
        return 1
    }

    # TTY check (no locale/tput usage; set -u safe)
    [ -t 1 ] && is_tty=1

    # One-line start
    if (( is_tty )); then
        # Print message and then dots while we wait
        printf "%s " "$message"
    fi

    # First try to 'wait' if it's our child; else fall back to polling
    if wait "$pid" 2>/dev/null; then
        status=0
    else
        status=$?
        if [[ $status -eq 127 ]]; then
            # Not our child → poll existence until it exits
            status=0
            while kill -0 "$pid" 2>/dev/null; do
                (( is_tty )) && printf "."
                sleep "$delay"
            done
            # Can't know true exit code here; treat as success unless caller checks otherwise
        fi
    fi

    # Line end for TTY
    (( is_tty )) && printf "\n"

    # BC: print a clear success/fail line with the same message
    if (( status == 0 )); then
        printf "\033[1;92m✅ Success:\033[0m %s\n" "$message"
    else
        printf "\033[1;91m❌ Error:\033[0m %s (exit code: %d)\n" "$message" "$status"
    fi

    return "$status"
}


download_file() {
    local output_file="$1"
    local url="$2"
    local default_msg="Downloading $(basename "$output_file")..."
    local message="${3:-$default_msg}"

    # Get output directory and filename
    local output_dir
    output_dir=$(dirname "$output_file")
    local filename
    filename=$(basename "$output_file")

    # Create the directory if it doesn't exist
    if [ ! -d "$output_dir" ]; then
        mkdir -p "$output_dir" || {
            print error "Failed to create directory $output_dir"
            return 1
        }
    fi

    # Remove existing file if it exists
    [ -f "$output_file" ] && rm -f "$output_file"

    print info "$message"

    local log_file
    log_file=$(mktemp)

    # Try aria2c first
    if command -v aria2c &>/dev/null; then
        aria2c -x 5 -s 5 \
            --console-log-level=error \
            --summary-interval=0 \
            --allow-overwrite=true \
            --no-conf \
            --conditional-get=false \
            --remote-time=false \
            -d "$output_dir" \
            -o "$filename" \
            "$url" >"$log_file" 2>&1 &
        
        local download_pid=$!
        spinner "$download_pid" "$message"
        
        # Check if file downloaded successfully
        if [ -f "$output_file" ] && [ -s "$output_file" ]; then
            print success "Download completed: $filename"
            rm -f "$log_file"
            return 0
        fi
        
        # aria2c failed, try wget
        print warning "aria2c failed, trying wget..."
        rm -f "$output_file"
    fi

    # Fallback to wget
    if command -v wget &>/dev/null; then
        wget --progress=bar:force \
            --tries=3 \
            --timeout=30 \
            -O "$output_file" \
            "$url" >"$log_file" 2>&1 &
        
        local download_pid=$!
        spinner "$download_pid" "$message"
        
        # Check if wget succeeded
        if [ -f "$output_file" ] && [ -s "$output_file" ]; then
            print success "Download completed: $filename"
            rm -f "$log_file"
            return 0
        fi
    fi

    # Both failed
    print error "Download failed for: $filename"
    print info "Detailed download logs:"
    cat "$log_file"
    rm -f "$log_file"
    return 1
}


# Download a file only if the remote version has changed
download_if_changed() {
    local output_file="$1"
    local url="$2"

    local tmpfile
    tmpfile=$(mktemp)

    if ! wget -q -O "$tmpfile" "$url"; then
        print error "Failed to download $(basename "$output_file") from $url"
        rm -f "$tmpfile"
        return 1
    fi

    if [ -f "$output_file" ]; then
        local new_checksum old_checksum
        new_checksum=$(md5sum "$tmpfile" | awk '{print $1}')
        old_checksum=$(md5sum "$output_file" | awk '{print $1}')

        if [ "$new_checksum" = "$old_checksum" ]; then
            print info "$(basename "$output_file") is already up-to-date."
            rm -f "$tmpfile"
            return 0
        fi
    fi

    mv "$tmpfile" "$output_file"
    chmod +x "$output_file"
    print success "Downloaded and updated $(basename "$output_file")"
    return 0
}


error_handling() {
    local last_cmd=$1
    local last_line=$2
    local last_error=$3
    echo "Error on or near line ${last_line}; command executed was '${last_cmd}' which exited with status ${last_error}"
    log_action "Error on or near line ${last_line}; command executed was '${last_cmd}' which exited with status ${last_error}"
    exit 1
}

# Ubuntu version check
check_ubuntu_version() {
    local min_version=$1
    local current_version=$(lsb_release -rs)

    # Check if version is greater than or equal to min_version
    if [[ "$(printf '%s\n' "$min_version" "$current_version" | sort -V | head -n1)" != "$min_version" ]]; then
        print error "This script requires Ubuntu ${min_version} or newer. This machine runs Ubuntu ${current_version}."
        print info "Move this lab to a new machine on Ubuntu 26.04 LTS (24.04 LTS also works): https://deforay.github.io/intelis/guides/migrating-ubuntu-machines/"
        exit 1
    fi

    # Check if it's an LTS release
    local description=$(lsb_release -d)
    if ! echo "$description" | grep -q "LTS"; then
        print error "This script requires an Ubuntu LTS release."
        exit 1
    fi

    print success "Ubuntu version check passed: Running Ubuntu ${current_version} LTS."
}

# The PHP major.minor a new machine is set up on, when the operator has not
# pinned one with --php: PHP 8.5 on every supported Ubuntu. PHP 8.4 gets bug
# fixes only until the end of 2026, and 8.5 until the end of 2027 (security
# fixes until 2029). Ubuntu 26.04 ships 8.5 itself, and packages.sury.org
# builds it for 22.04 and 24.04. The app supports PHP 8.4 from 8.4.27 and
# PHP 8.5 from 8.5.12 (see composer.json and php_security_floor), so an
# operator can still pin 8.4.
#
# upgrade.sh keeps a server that already runs 8.4 or 8.5 on it. Only a
# server on another PHP moves, and it moves to this version.
default_php_version_for_os() {
    echo "8.5"
}

# The PHP major.minor the php command runs now, else the default. A helper
# that was not told which version to use takes this one, so it never moves
# the machine to another PHP.
current_php_branch() {
    local ver
    # -n skips php.ini, so a startup warning (a missing extension, with
    # display_startup_errors on) cannot end up in the answer.
    ver="$(php -n -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' 2>/dev/null || true)"
    if [[ "$ver" =~ ^[0-9]+\.[0-9]+$ ]]; then
        echo "$ver"
    else
        default_php_version_for_os
    fi
}

# What PHP 8.4 still gets, for the line that suggests moving to 8.5. PHP 8.4
# gets bug fixes until 31 December 2026, then security fixes only until
# 31 December 2028.
php_84_support_notice() {
    local today
    today="$(date +%Y%m%d)"
    if [ "$today" -le 20261231 ]; then
        echo "This server runs PHP 8.4. PHP 8.4 gets bug fixes until 31 December 2026, then security fixes only."
    elif [ "$today" -le 20281231 ]; then
        echo "This server runs PHP 8.4. PHP 8.4 gets security fixes only, until 31 December 2028."
    else
        echo "This server runs PHP 8.4. PHP 8.4 gets no more fixes since 31 December 2028."
    fi
}

# Oldest patch release InteLIS accepts on each supported PHP branch. These are
# the PHP2Shell fixes (CVE-2026-109618, CVE-2026-109619, released 2026-10-21).
# Keep in step with "php" in composer.json: Composer's platform check answers
# every page with HTTP 500 on anything older.
php_security_floor() {
    case "$1" in
        8.4) echo "8.4.27" ;;
        8.5) echo "8.5.12" ;;
        *) echo "" ;;
    esac
}

# True when the running Apache started before the installed mod_php of
# <major.minor> was written, so its parent process still holds the old PHP
# core. Uses the file's ctime: dpkg keeps the package's build-time mtime but
# the install itself sets ctime.
apache_runs_stale_mod_php() {
    local so="/usr/lib/apache2/modules/libphp${1}.so" pid elapsed started so_ctime
    [ -f "$so" ] || return 1
    pid="$(systemctl show -p MainPID --value apache2 2>/dev/null)"
    [ -n "$pid" ] && [ "$pid" != "0" ] || return 1
    elapsed="$(ps -o etimes= -p "$pid" 2>/dev/null | tr -d ' ')"
    [[ "$elapsed" =~ ^[0-9]+$ ]] || return 1
    started=$(( $(date +%s) - elapsed ))
    so_ctime="$(stat -c %Z "$so" 2>/dev/null)" || return 1
    [ "$so_ctime" -gt "$started" ]
}

# How Apache runs PHP now: mod_php, fpm or none. An enabled php<ver>.load means
# mod_php. An enabled php<ver>-fpm conf, or an enabled site that hands PHP to a
# php-fpm socket itself, means fpm. A server with both reports mod_php. The
# same rule is in utility-scripts' switch-php and lamp-setup.sh, which do not
# look at the sites.
php_web_handler() {
    local f
    for f in /etc/apache2/mods-enabled/php*.load; do
        [ -e "$f" ] && { echo mod_php; return 0; }
    done
    for f in /etc/apache2/conf-enabled/php*-fpm.conf; do
        [ -e "$f" ] && { echo fpm; return 0; }
    done
    if [ -n "$(php_fpm_site_branches)" ]; then
        echo fpm
        return 0
    fi
    echo none
}

# The PHP branches that enabled sites hand PHP to themselves, one per line:
# a SetHandler, ProxyPass or ProxyPassMatch (any case) to a
# unix:/run/php/...fpm.sock or /var/run/php/...fpm.sock socket. The unversioned php-fpm.sock link counts as the branch it points
# to. Other lines that mention a socket (ErrorLog, comments) do not count.
# No match is an empty answer, never an error.
php_fpm_site_branches() {
    local sock target
    {
        grep -hiE '^[[:space:]]*(sethandler|proxypass|proxypassmatch)[[:space:]].*unix:(/var)?/run/php/php[0-9.]*-?fpm\.sock([|"[:space:]\]|$)' \
            /etc/apache2/sites-enabled/*.conf 2>/dev/null |
            sed -nE 's#.*unix:((/var)?/run/php/php[0-9.]*-?fpm\.sock)([|"[:space:]\].*)?$#\1#p' |
            while read -r sock; do
                target="$(readlink -f "$sock" 2>/dev/null)" || target="$sock"
                basename "${target:-$sock}" | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm\.sock$/\1/p'
            done | sort -u
    } || true
}

# The lamp-setup.sh flag for a setup run that was given neither --fpm nor
# --mod-php. A new machine (Apache runs no PHP, and no mod_php package is
# installed) gets PHP-FPM. Any other machine keeps how it runs PHP now, so the
# flag is empty and lamp-setup.sh keeps it too. Only an explicit flag changes
# the mode of a machine that already runs PHP.
new_install_handler_flag() {
    case "$(php_web_handler)" in
    fpm) echo "--fpm" ;;
    mod_php) echo "" ;;
    *)
        if dpkg-query -W -f='${db:Status-Status} ${Package}\n' 'libapache2-mod-php*' 2>/dev/null |
            grep -q '^installed '; then
            echo ""
        else
            echo "--fpm"
        fi
        ;;
    esac
}

# The PHP branches Apache hands requests to through PHP-FPM, one per line:
# from the enabled php<ver>-fpm confs and from sites that name a php-fpm
# socket themselves. Prints nothing under mod_php, so a php-fpm on a mod_php
# server is never reconfigured or reloaded, as before PHP-FPM support.
php_fpm_branches() {
    local f
    [ "$(php_web_handler)" = "fpm" ] || return 0
    {
        for f in /etc/apache2/conf-enabled/php*-fpm.conf; do
            [ -e "$f" ] || continue
            basename "$f" .conf | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm$/\1/p'
        done
        php_fpm_site_branches
    } | sort -u || true
}

# The PHP branches Apache runs, one per line: each enabled mod_php, each
# enabled php<ver>-fpm conf, and each php-fpm socket a site names itself.
# A server can mix them. Not the php command, which can be on another branch.
apache_php_branches() {
    local f
    {
        for f in /etc/apache2/mods-enabled/php*.load; do
            [ -e "$f" ] || continue
            basename "$f" .load | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)$/\1/p'
        done
        for f in /etc/apache2/conf-enabled/php*-fpm.conf; do
            [ -e "$f" ] || continue
            basename "$f" .conf | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm$/\1/p'
        done
        php_fpm_site_branches
    } | sort -u || true
}

# Whether an enabled site hands PHP to a socket it names itself: a
# SetHandler, ProxyPass or ProxyPassMatch to a unix: socket over FastCGI,
# whatever the socket is called. switch-php does not read the sites, so such
# a site keeps its PHP whatever switch-php does.
sites_name_own_php_socket() {
    grep -qiE '^[[:space:]]*(sethandler|proxypass|proxypassmatch)[[:space:]].*unix:[^|"[:space:]]+\|fcgi://' \
        /etc/apache2/sites-enabled/*.conf 2>/dev/null
}

# Kept for upgrade scripts already on servers, which call it by this name
# with the shared functions of a later release.
apache_fpm_from_sites_only() {
    sites_name_own_php_socket
}

# Reload the php-fpm services Apache hands PHP to. PHP-FPM keeps its own
# OPcache and reads php.ini only when it starts or reloads, so an Apache reload
# alone leaves it serving the old code and the old settings. Under mod_php, or
# with no PHP in Apache, nothing is reloaded: a php-fpm that something else on
# the server uses is left alone. A stopped service is started. Returns 1, after
# a warning, when a service could not be reloaded or started.
reload_php_fpm() {
    local ver unit rc=0
    while read -r ver; do
        [ -n "$ver" ] || continue
        unit="php${ver}-fpm"
        if systemctl reload "$unit" 2>/dev/null || systemctl restart "$unit" 2>/dev/null; then
            log_action "Reloaded ${unit}"
        else
            print warning "Could not reload ${unit}, so PHP may still run the old code and settings. Run: sudo systemctl restart ${unit}"
            log_action "Reload of ${unit} failed"
            rc=1
        fi
    done < <(php_fpm_branches)
    return "$rc"
}

# True when php<major.minor>-fpm started before its installed binary was
# written, so it still runs the old PHP. Same ctime rule as
# apache_runs_stale_mod_php.
php_fpm_runs_stale() {
    local bin="/usr/sbin/php-fpm${1}" pid elapsed started bin_ctime
    [ -f "$bin" ] || return 1
    pid="$(systemctl show -p MainPID --value "php${1}-fpm" 2>/dev/null)"
    [ -n "$pid" ] && [ "$pid" != "0" ] || return 1
    elapsed="$(ps -o etimes= -p "$pid" 2>/dev/null | tr -d ' ')"
    [[ "$elapsed" =~ ^[0-9]+$ ]] || return 1
    started=$(( $(date +%s) - elapsed ))
    bin_ctime="$(stat -c %Z "$bin" 2>/dev/null)" || return 1
    [ "$bin_ctime" -gt "$started" ]
}

# apt source for PHP or Apache: use_sury_repo php|apache2.
#
# PHP and Apache come from packages.sury.org. The ondrej Launchpad PPAs they
# used to come from are frozen and get no more updates, so their source files
# are removed once the packages.sury.org source is in place: left in place,
# apt would keep offering their older builds. Where packages.sury.org has no
# build for this release, or its key cannot be installed, the PPA stays: it
# still serves its last builds, and removing it would leave only Ubuntu's own.
# Mirrors use_sury_repo in utility-scripts' switch-php. Returns 0 when the
# sources changed (run apt-get update), 1 when nothing changed, and 2 when the
# key could not be installed.
SURY_KEYRING=/usr/share/keyrings/debsuryorg-archive-keyring.gpg

# True when apt reads an active packages.sury.org/<component> source for
# <codename>: sury_source_active php|apache2 noble.
#
# Only what apt reads counts: sources.list, sources.list.d/*.list (uncommented
# deb lines) and sources.list.d/*.sources (deb822 stanzas of Types deb, not
# "Enabled: no", with fields that may continue onto following lines). A release
# upgrade comments third-party sources out, leaves .save and .distUpgrade
# copies behind, and keeps the old codename, so none of those count. Missing a
# deb822 source would add a second one with a different Signed-By, which apt
# rejects. The apt directory can be overridden with SURY_APT_DIR, for testing.
# The same function is in utility-scripts' switch-php and lamp-setup.sh, and in
# ePT's bin/shared-functions.sh.
sury_source_active() {
    local component="$1" codename="$2" dir="${SURY_APT_DIR:-/etc/apt}" f
    local url="packages[.]sury[.]org/${component}([/[:space:]]|$)"

    for f in "$dir/sources.list" "$dir"/sources.list.d/*.list; do
        [ -f "$f" ] || continue
        grep -Eqs "^[[:space:]]*deb[[:space:]].*packages\\.sury\\.org/${component}/?[[:space:]]+${codename}([[:space:]]|$)" "$f" &&
            return 0
    done

    for f in "$dir"/sources.list.d/*.sources; do
        [ -f "$f" ] || continue
        # apt ignores carriage returns, so a file saved with CRLF line endings
        # still has blank lines between its stanzas. Strip them before awk splits.
        tr -d '\r' <"$f" | awk -v url="$url" -v cn="$codename" '
            BEGIN { RS = "" }
            {
                enabled = 1; found = 0; suite = 0; isdeb = 0; field = ""
                n = split($0, lines, "\n")
                for (i = 1; i <= n; i++) {
                    line = lines[i]
                    if (line ~ /^[[:space:]]*#/) continue
                    value = line
                    # A line starting with whitespace continues the field above it.
                    if (line !~ /^[[:space:]]/) {
                        field = tolower(line)
                        sub(/:.*/, "", field)
                        sub(/^[^:]*:/, "", value)
                        if (tolower(line) ~ /^enabled:[[:space:]]*no[[:space:]]*$/) enabled = 0
                    }
                    if (field == "uris" && line ~ url) found = 1
                    if (field == "suites" || field == "types") {
                        m = split(value, words, /[[:space:]]+/)
                        for (j = 1; j <= m; j++) {
                            if (field == "suites" && words[j] == cn) suite = 1
                            if (field == "types" && words[j] == "deb") isdeb = 1
                        }
                    }
                }
                if (enabled && found && suite && isdeb) { hit = 1; exit }
            }
            END { exit hit ? 0 : 1 }
        ' && return 0
    done

    return 1
}

# Removes the frozen ondrej PPA source for <component>. True when one was there.
remove_frozen_ppa() {
    local component="$1" f removed=1
    for f in /etc/apt/sources.list.d/ondrej-ubuntu-"${component}"-*; do
        [ -e "$f" ] || continue
        rm -f "$f"
        log_action "Removed frozen apt source $(basename "$f")"
        removed=0
    done
    return "$removed"
}

# Keeps the frozen PPA as the fallback only while it has a build for this
# release. ondrej/apache2 has none for 26.04, and a source with no build for
# the release makes every apt-get update fail. True when it removed one.
remove_frozen_ppa_without_build() {
    local component="$1" codename="$2" f
    for f in /etc/apt/sources.list.d/ondrej-ubuntu-"${component}"-*; do
        [ -e "$f" ] || continue
        if [ "$(curl --proto =https -sSLI -o /dev/null --max-time 20 --retry 3 --retry-delay 2 -w '%{http_code}' \
            "https://ppa.launchpadcontent.net/ondrej/${component}/ubuntu/dists/${codename}/Release" 2>/dev/null)" = "404" ]; then
            remove_frozen_ppa "$component"
            return
        fi
        return 1
    done
    return 1
}

use_sury_repo() {
    local component="$1" codename code changed=1 tmp

    codename="$(lsb_release -sc 2>/dev/null)"
    [ -n "$codename" ] || return 1

    if ! sury_source_active "$component" "$codename"; then
        # No build for this release yet: stay on what is there.
        code="$(curl --proto =https -sSLI -o /dev/null --max-time 20 --retry 3 --retry-delay 2 -w '%{http_code}' \
            "https://packages.sury.org/${component}/dists/${codename}/Release" 2>/dev/null)" || true
        if [ "$code" = "404" ]; then
            log_action "packages.sury.org/${component} has no build for ${codename}; keeping the current packages"
            remove_frozen_ppa_without_build "$component" "$codename" && return 0
            return 1
        fi

        if [ ! -s "$SURY_KEYRING" ]; then
            tmp="$(mktemp --suffix=.deb)" || return 2
            if ! curl --proto =https -fsSL --max-time 60 --retry 3 -o "$tmp" https://packages.sury.org/debsuryorg-archive-keyring.deb ||
                ! dpkg -i "$tmp" >/dev/null; then
                rm -f "$tmp"
                log_action "Could not install the packages.sury.org signing key"
                remove_frozen_ppa_without_build "$component" "$codename" || true
                return 2
            fi
            rm -f "$tmp"
        fi

        echo "deb [signed-by=${SURY_KEYRING}] https://packages.sury.org/${component}/ ${codename} main" \
            >"/etc/apt/sources.list.d/sury-${component}.list"
        log_action "Added packages.sury.org/${component} for ${codename}"
        changed=0
    fi

    # packages.sury.org is in place, so the frozen PPA can go.
    remove_frozen_ppa "$component" && changed=0

    return "$changed"
}

# Upstream version of an installed package ("8.4.27" from
# "8.4.27-1+ubuntu24.04.1+deb.sury.org+1"), or nothing when not installed.
php_pkg_upstream_version() {
    dpkg-query -W -f='${db:Status-Status} ${Version}\n' "$1" 2>/dev/null |
        awk '$1 == "installed" { v = $2; sub(/^[0-9]+:/, "", v); sub(/[-+~].*/, "", v); print v }'
}

# The CVE that marks a distribution package as carrying the PHP2Shell fix.
# Ubuntu's own PHP keeps its upstream version (26.04 ships 8.5.4) and
# backports fixes, so its version alone says nothing. Its changelog names the
# CVEs it patched.
PHP_SECURITY_FLOOR_CVE="CVE-2026-109618"

# Oldest PHP the app starts on at all, whatever its patches: Composer's
# generated platform check refuses anything older. Keep in step with
# config.platform.php in composer.json.
PHP_RUNTIME_MINIMUM="8.4.27"

# True when installed package <pkg> carries the fix: either its upstream
# version is at least <floor>, or its Debian changelog lists the CVE and its
# version still meets PHP_RUNTIME_MINIMUM.
php_pkg_has_security_fix() {
    local pkg="$1" floor="$2" v changelog
    v="$(php_pkg_upstream_version "$pkg")"
    [ -n "$v" ] || return 1
    dpkg --compare-versions "$v" ge "$floor" && return 0
    dpkg --compare-versions "$v" ge "$PHP_RUNTIME_MINIMUM" || return 1
    changelog="/usr/share/doc/${pkg}/changelog.Debian.gz"
    [ -r "$changelog" ] && zgrep -q "$PHP_SECURITY_FLOOR_CVE" "$changelog"
}

# Lists "<package> <version>" for each installed core package of
# <major.minor> that lacks the fix. The CLI alone is not enough: mod_php or
# FPM can lag behind it. A php on PATH that no package owns (built from
# source, say) gets no credit from the packages' changelogs, so it is judged
# by its version.
php_branch_unfixed() {
    local ver="$1" floor="$2" pkg v bin
    for pkg in "php${ver}-cli" "php${ver}-common" "libapache2-mod-php${ver}" "php${ver}-fpm"; do
        v="$(php_pkg_upstream_version "$pkg")"
        [ -n "$v" ] || continue
        php_pkg_has_security_fix "$pkg" "$floor" || echo "${pkg} ${v}"
    done
    v="$(php -r 'echo PHP_VERSION;' 2>/dev/null)"
    case "$v" in
    "${ver}".*)
        bin="$(readlink -f "$(command -v php)" 2>/dev/null)"
        if ! dpkg -S "$bin" >/dev/null 2>&1; then
            dpkg --compare-versions "$v" ge "$floor" || echo "${bin:-php} ${v}"
        fi
        ;;
    esac
}

# PHP branches in use: the php on PATH, plus each mod_php Apache has enabled
# or the PHP-FPM branch it hands requests to. Not what setup or upgrade asked
# for: an existing install is kept, and the CLI and Apache can be on
# different branches.
php_branches_in_use() {
    local load
    {
        php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION, "\n";' 2>/dev/null
        for load in /etc/apache2/mods-enabled/php*.load; do
            [ -e "$load" ] || continue
            basename "$load" .load | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)$/\1/p'
        done
        php_fpm_branches
    } | sort -u
}

# Bring every PHP branch in use up to php_security_floor with apt, whether or
# not the rest of the system is being updated. Only the installed packages of
# those branches are upgraded.
#
# Apache is then fully restarted if its mod_php is newer than the running
# process, whether this function or an earlier apt run installed it. Under
# mod_php a reload keeps the old PHP core in memory, new workers load the new
# extension .so files into it, and every request fails
# ("Call to undefined function mysqli_*").
#
# Returns 1 when any branch in use still lacks the fix.
ensure_php_security_floor() {
    local ver rc=0
    while read -r ver; do
        [ -n "$ver" ] || continue
        ensure_php_branch_security_floor "$ver" || rc=1
    done < <(php_branches_in_use)
    return "$rc"
}

ensure_php_branch_security_floor() {
    local ver="$1" floor before after sury_rc=0
    local -a pkgs=()

    floor="$(php_security_floor "$ver")"
    [ -n "$floor" ] || return 0

    before="$(php_branch_unfixed "$ver" "$floor")"
    if [ -n "$before" ]; then
        print info "PHP ${ver} lacks the security fixes in ${floor}: $(echo "$before" | paste -sd ',' - | sed 's/,/, /g'). Installing the PHP ${ver} security update..."
        log_action "PHP ${ver} below security floor ${floor} (${before//$'\n'/, }); upgrading php${ver} packages"

        mapfile -t pkgs < <(dpkg-query -W -f='${db:Status-Status} ${Package}\n' \
            "php${ver}*" "libapache2-mod-php${ver}" 2>/dev/null | awk '$1 == "installed" { print $2 }')
        if [ "${#pkgs[@]}" -eq 0 ]; then
            print warning "No php${ver} packages are installed through apt, so PHP cannot be updated here."
        else
            # The ondrej Launchpad PPA is frozen, so a server still on it never
            # gets the fix. Upgrade moves PHP to packages.sury.org only when it
            # changes the PHP version, so a server staying on its branch is
            # moved here. Apache is moved the same way on every upgrade.
            use_sury_repo php || sury_rc=$?
            if [ "$sury_rc" -eq 2 ]; then
                print warning "Could not add packages.sury.org for PHP. Trying the PHP update from the current source."
            fi
            if ! DEBIAN_FRONTEND=noninteractive NEEDRESTART_SUSPEND=1 apt-get update --allow-releaseinfo-change; then
                print warning "apt-get update failed. Trying the PHP update with the current package lists."
            fi
            if ! DEBIAN_FRONTEND=noninteractive NEEDRESTART_SUSPEND=1 apt-get \
                -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold" \
                install --only-upgrade -y "${pkgs[@]}"; then
                print warning "apt-get could not upgrade the php${ver} packages."
            fi
        fi
    fi
    after="$(php_branch_unfixed "$ver" "$floor")"

    if apache_runs_stale_mod_php "$ver"; then
        log_action "Apache started before the installed mod_php ${ver}; restarting"
        if ! restart_service apache; then
            print error "Could not restart Apache, so it may still run the old PHP. Run: systemctl restart apache2"
            log_action "Apache restart after PHP ${ver} update failed"
            return 1
        fi
    fi
    if systemctl is-active --quiet "php${ver}-fpm" 2>/dev/null &&
        { [ "$after" != "$before" ] || php_fpm_runs_stale "$ver"; }; then
        log_action "Restarting php${ver}-fpm to load the installed PHP ${ver}"
        if ! systemctl restart "php${ver}-fpm"; then
            print error "Could not restart php${ver}-fpm, so it may still run the old PHP. Run: systemctl restart php${ver}-fpm"
            log_action "php${ver}-fpm restart after PHP ${ver} update failed"
            return 1
        fi
    fi

    if [ -z "$after" ]; then
        print success "PHP ${ver} includes the security fixes in ${floor}."
        return 0
    fi

    print error "PHP ${ver} still lacks the security fixes in ${floor}: $(echo "$after" | paste -sd ',' - | sed 's/,/, /g'). InteLIS needs PHP ${floor} or newer, or a distribution package that lists ${PHP_SECURITY_FLOOR_CVE}."
    log_action "PHP ${ver} still below security floor ${floor} after apt (${after//$'\n'/, })"
    return 1
}

# Validate LIS application path
is_valid_application_path() {
    local path=$1
    if [ -f "$path/configs/config.production.php" ] && [ -d "$path/public" ]; then
        return 0
    else
        return 1
    fi
}

# Convert to absolute path
to_absolute_path() {
    local p="$1"

    # empty → echo empty (caller decides fallback)
    [ -z "$p" ] && { echo ""; return 0; }

    # expand leading "~" → $HOME
    [[ "$p" == "~"* ]] && p="${p/#\~/$HOME}"

    if command -v realpath >/dev/null 2>&1; then
        # -m: canonicalize even if components don’t exist; "." works too
        realpath -m -- "$p"
        return $?
    fi

    # GNU readlink: prefer -m if available, else -f (requires existing path)
    if readlink -m / >/dev/null 2>&1; then
        readlink -m -- "$p"
        return $?
    fi

    case "$p" in
        /*) printf '%s\n' "$p" ;;
        *)  printf '%s\n' "$(pwd)/$p" ;;
    esac
}


# ---------------------------------------------------------------------------
# Source acquisition — shared by setup.sh (first install) and upgrade.sh's
# prepare phase. Keeping it here means both fetch the master tree the same way:
# a persistent shallow git mirror with cheap delta fetches, a fresh shallow
# clone as fallback, and the codeload tarball as the last resort.
# ---------------------------------------------------------------------------
MASTER_GIT_URL="${MASTER_GIT_URL:-https://github.com/deforay/intelis.git}"

# What a lab upgrades TO.
#
# Labs tracked the tip of master, which made merging and shipping the same
# event: anything pushed reached every installation on its next upgrade, with
# no point in between where somebody decided it was ready.
#
# They then tracked the newest vN.N.N tag, which put a person between the two —
# and made that person the single point of failure. Forgetting `composer ship`
# meant the fix reached nobody, silently, and the only thing that ever said so
# was a pre-push warning. It also charged a version number for every delivery:
# 36 of the 46 releases in the 5.7 line carried no schema change at all, and
# each one still minted a version, a migration file and a tag.
#
# Now they follow the `stable` branch, which CI advances to any commit on
# master that passed Verify — every PHP file parses, the DI container compiles,
# the unit tests pass, and a fresh install migrates from sql/init.sql all the
# way up. Nothing to remember, and a red commit reaches no lab, which is more
# than the tag ever promised: tagging checked repo hygiene and never once
# looked at the code.
#
# Version numbers go back to meaning the schema/feature level, bumped by
# `composer ship` when there is real DDL or a milestone worth naming.
#
# INTELIS_TRACK overrides this:
#   INTELIS_TRACK=master     tip of master, unverified — for hotfixing one lab
#   INTELIS_TRACK=stable     the default, named explicitly
#   INTELIS_TRACK=v5.7.1     pin an installation to an exact release
#
# Falls back to the newest tag, then to master, so an instance is never left
# unable to update because `stable` does not exist yet.
INTELIS_TRACK="${INTELIS_TRACK:-latest}"

# resolve_intelis_ref — echo the git ref this machine should upgrade to.
#
# One ls-remote answers both questions, so preferring `stable` costs no extra
# round trip on a link where round trips are the expensive part.
#
# The tag filter is deliberately strict: ^v[0-9]+\.[0-9]+\.[0-9]+$ excludes the
# vendor-latest release tag, which is a build artefact and not a version of the
# application, and excludes pre-release suffixes. sort -V so v5.10.0 ranks above
# v5.7.1 rather than below it, which a lexical sort gets backwards.
resolve_intelis_ref() {
    case "$INTELIS_TRACK" in
        master) printf 'refs/heads/master'; return 0 ;;
        stable) printf 'refs/heads/stable'; return 0 ;;
        v[0-9]*) printf 'refs/tags/%s' "$INTELIS_TRACK"; return 0 ;;
    esac

    local refs
    # Anonymous on purpose, and never interactive. The repo is public, but a
    # machine whose root once stored a GitHub credential (helper,
    # .git-credentials, .netrc) sends it, gets 401 back once it expires, and
    # git then prompts for a username on /dev/tty — straight past the
    # 2>/dev/null, hanging a piped `intelis update` at "Username for
    # 'https://github.com':". Clearing the helper list makes git go anonymous,
    # which is all a public fetch ever needed; GIT_TERMINAL_PROMPT=0 turns any
    # remaining auth failure into a plain error the fallbacks below absorb.
    refs=$(GIT_TERMINAL_PROMPT=0 git -c credential.helper= \
        ls-remote "$MASTER_GIT_URL" 'refs/heads/stable' 'refs/tags/v*' 2>/dev/null)

    if printf '%s\n' "$refs" | grep -q '[[:space:]]refs/heads/stable$'; then
        printf 'refs/heads/stable'
        return 0
    fi

    local newest
    newest=$(printf '%s\n' "$refs" \
        | sed 's|.*refs/tags/||' \
        | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' \
        | sort -V | tail -1)

    if [ -n "$newest" ]; then
        printf 'refs/tags/%s' "$newest"
    else
        printf 'refs/heads/master'
    fi
}

INTELIS_REF="${INTELIS_REF:-$(resolve_intelis_ref)}"
MASTER_TARBALL_URL="${MASTER_TARBALL_URL:-https://codeload.github.com/deforay/intelis/tar.gz/${INTELIS_REF}}"

# Persistent shallow mirror of master. After the first clone, callers advance it
# with DELTA fetches (only changed objects, usually tens of KB) instead of
# re-downloading the full codeload tarball every time.
INTELIS_SRC_DIR="${INTELIS_SRC_DIR:-/usr/local/lib/intelis/src}"

# root_only_tree <dir> [uid]
#   True when root alone can change what is in <dir>: <dir> and everything
#   inside it are owned by root and writable by no group or other account,
#   and so is every folder above it, except that one above may be writable by
#   all if its sticky bit is set, as /tmp's is: there no other account can
#   rename or remove root's entries. Root runs scripts from such a folder. An
#   installation is not one: it belongs to the web server's account, so a
#   script root ran from it could be changed by anything that runs as the web
#   app. [uid] also accepts that account, for tests run without root.
#   Anything it cannot inspect counts against it.
root_only_tree() {
    local dir="$1" uid="${2:-0}" path found
    [ -d "$dir" ] && [ ! -L "$dir" ] || return 1
    path="$(cd "$dir" 2>/dev/null && pwd -P)" || return 1
    local not_owned=( ! -user 0 ! -user "$uid" )
    local writable=( -perm -g+w -o -perm -o+w )
    # Inside, including <dir> itself; a link is refused too, as it can lead anywhere
    found="$(find "$path" \( \( "${not_owned[@]}" \) -o "${writable[@]}" -o -type l \) -print -quit 2>/dev/null)" || return 1
    [ -z "$found" ] || return 1
    while [ "$path" != / ]; do
        path="$(dirname "$path")"
        found="$(find "$path" -maxdepth 0 \( \( "${not_owned[@]}" \) -o \( \( "${writable[@]}" \) ! -perm -1000 \) \) -print 2>/dev/null)" || return 1
        [ -z "$found" ] || return 1
    done
}

# install_root_command <script> <name> [folder] [uid]
#   Install <script>, from a release root_only_tree has checked, as the command
#   <name> in [folder] (/usr/local/bin): root runs these for repairs, backups
#   and restores, and the installed copy works with no network, as a restore
#   from a USB drive needs. Written beside the old copy and moved into place.
#   An identical copy is left only if root alone can change it and it can run,
#   which is what the intelis command and the doctor require of it. A link is an admin's own setup and is
#   left as it is. [uid] as for root_only_tree. Never fails.
install_root_command() {
    local src="$1" dest="${3:-/usr/local/bin}/$2" uid="${4:-0}" tmp found
    [ -f "$src" ] && [ ! -L "$dest" ] || return 0
    if cmp -s "$src" "$dest" 2>/dev/null; then
        found="$(find "$dest" -maxdepth 0 \( \( ! -user 0 ! -user "$uid" \) -o -perm -g+w -o -perm -o+w -o ! -perm -u+x \) -print 2>/dev/null)" &&
            [ -z "$found" ] && return 0
    fi
    tmp="$(mktemp "${dest}.new.XXXXXX" 2>/dev/null)" || tmp=""
    if [ -n "$tmp" ] && cp "$src" "$tmp" 2>/dev/null && chmod 755 "$tmp" 2>/dev/null && mv -f "$tmp" "$dest" 2>/dev/null; then
        log_action "Installed ${dest}"
    else
        [ -n "$tmp" ] && { rm -f "$tmp" 2>/dev/null || true; }
        print warning "Could not install ${dest}. The intelis command downloads it when it is needed."
        log_action "Installing ${dest} failed"
    fi
    return 0
}

# install_root_commands <release scripts folder> [folder] [uid]
#   The commands root runs for repairs, backups and restores, from a release.
#   Does nothing unless root_only_tree accepts the folder.
install_root_commands() {
    local scripts="$1" bin="${2:-/usr/local/bin}" uid="${3:-0}"
    root_only_tree "$scripts" "$uid" || return 0
    install_root_command "${scripts}/restore-backup.sh" intelis-restore "$bin" "$uid"
    install_root_command "${scripts}/remote-backup.sh" intelis-backup-setup "$bin" "$uid"
    install_root_command "${scripts}/mysql-doctor.sh" intelis-fix-database "$bin" "$uid"
    install_root_command "${scripts}/intelis-doctor.sh" intelis-doctor "$bin" "$uid"
    install_root_command "${scripts}/default-host-setup.sh" intelis-host-setup "$bin" "$uid"
    install_root_command "${scripts}/move-lab.sh" intelis-move "$bin" "$uid"
    return 0
}

# git network wrapper: a generous wall-clock backstop so a hung connection can't
# stall forever, plus a low-speed abort (below ~1KB/s for 60s) that fails a truly
# dead link fast while a slow-but-working one survives. Git refuses a mirror
# that root does not own; fetch_master_tree checks for that before using it.
run_git() {
    local _timeout_cmd=""
    command -v timeout >/dev/null 2>&1 && _timeout_cmd="timeout --kill-after=15 ${GIT_NET_TIMEOUT:-2400}"
    # credential.helper= + GIT_TERMINAL_PROMPT=0: everything fetched through
    # here is the public deforay/intelis repo, so stored credentials are never
    # needed — and a stale one on the machine turns into a 401 followed by an
    # interactive username prompt on /dev/tty that hangs a piped run. Go
    # anonymous always; if that still fails, fail as an error, never a prompt.
    GIT_TERMINAL_PROMPT=0 $_timeout_cmd git -c credential.helper= \
        -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=60 "$@"
}

# lock_fingerprint <composer.lock> — identify the dependency set a lock file
# describes, ignoring "content-hash".
#
# content-hash is a digest of composer.json, and composer.json carries the
# version field, so a release bump rewrites it while not one package moves —
# the last six releases changed exactly those two lines and nothing else.
# Hashing the whole file therefore reported "dependencies changed" on every
# release, which is how a 23MB vendor tarball came to be downloaded, extracted
# and rsynced over a vendor/ that was already byte-for-byte correct.
#
# Everything else in the lock does describe what gets installed — packages,
# packages-dev, platform, plugin-api-version — so it all stays in the hash. A
# real dependency change still shows up here; a version bump no longer does.
lock_fingerprint() {
    local file="$1"
    [ -f "$file" ] || return 1
    grep -v '"content-hash"' "$file" | md5sum | awk '{print $1}'
}

# fetch_master_tree <extract_dir>
#   Populate <extract_dir> with the deforay/intelis master working tree — the
#   equivalent of the codeload tarball's intelis-master/ contents at the top
#   level. <extract_dir>'s basename MUST be "intelis-master" so the tarball
#   fallback (which extracts into the parent) lands in the right place.
#
#   Strategy, cheapest first:
#     1. delta-fetch an existing shallow mirror at $INTELIS_SRC_DIR
#     2. fresh shallow clone into the mirror (3 attempts)
#     3. codeload tarball (git missing/unreachable) — no mirror, so no future
#        deltas; the next run re-establishes it
#
#   Writes <extract_dir>/VERSION.txt with the commit SHA when it can determine
#   one (rev-parse on the git paths; best-effort GitHub API on the tarball path).
#   Echoes progress to stdout so callers may redirect it to a log. Returns 0 only
#   when <extract_dir>/composer.json exists afterward.
fetch_master_tree() {
    local extract_dir="$1"
    if [ -z "$extract_dir" ]; then
        echo "fetch_master_tree: no extract dir given" >&2
        return 2
    fi

    local staging_dir
    staging_dir="$(dirname "$extract_dir")"
    local master_tar="${staging_dir}/master.tar.gz"
    local src_ready=false

    # Already staged (resumable callers) — skip.
    if [ -d "$extract_dir" ] && [ -f "$extract_dir/composer.json" ]; then
        echo "master: already staged at ${extract_dir}, skipping"
        return 0
    fi

    # The release staged here is what root installs and runs. A mirror that
    # another account could have changed is cloned again rather than used.
    # One that cannot be removed is not used at all: git is skipped for the tarball.
    local use_git=true
    command -v git >/dev/null 2>&1 || use_git=false
    if [ -e "$INTELIS_SRC_DIR" ] && ! root_only_tree "$INTELIS_SRC_DIR"; then
        echo "master: the source mirror at ${INTELIS_SRC_DIR} is not root's alone; cloning it again"
        rm -rf "$INTELIS_SRC_DIR" 2>/dev/null
        if [ -e "$INTELIS_SRC_DIR" ]; then
            echo "master: could not remove ${INTELIS_SRC_DIR}; using the tarball"
            use_git=false
        fi
    fi

    # Attempt 1: delta-fetch an existing mirror (cheap; changed objects only).
    if [ "$use_git" = true ] && [ -d "$INTELIS_SRC_DIR/.git" ]; then
        echo "source: updating mirror to ${INTELIS_REF} (delta fetch — only changed files)"
        # umask 022: what root writes here is writable by root alone
        if (umask 022 && run_git -C "$INTELIS_SRC_DIR" fetch --depth 1 origin "$INTELIS_REF" &&
            git -C "$INTELIS_SRC_DIR" reset --hard FETCH_HEAD &&
            git -C "$INTELIS_SRC_DIR" clean -fd); then
            # Shallow fetch/reset orphans the previous tip; sweep it now so the
            # mirror doesn't bloat over many runs.
            # Under the same umask: what gc rewrites must stay root's alone.
            (umask 022 && git -C "$INTELIS_SRC_DIR" gc --prune=now --quiet) 2>/dev/null || true
            src_ready=true
            echo "master: mirror updated via delta fetch"
        else
            echo "master: delta fetch failed; will re-clone the mirror"
            rm -rf "$INTELIS_SRC_DIR"
        fi
    fi

    # Attempt 2: fresh shallow clone into the mirror.
    if [ "$src_ready" = false ] && [ "$use_git" = true ]; then
        echo "source: shallow-cloning ${INTELIS_REF} into source mirror"
        local attempt
        # --branch takes a tag as well as a branch name, so the short ref works
        # for both; strip the refs/ prefix the resolver returns.
        local clone_ref="${INTELIS_REF#refs/heads/}"
        clone_ref="${clone_ref#refs/tags/}"
        for attempt in 1 2 3; do
            rm -rf "$INTELIS_SRC_DIR"
            mkdir -p "$(dirname "$INTELIS_SRC_DIR")"
            # Only InteLIS's own folder: a custom mirror's parent (/tmp, say) is
            # checked as it is, never changed
            if [ "$(dirname "$INTELIS_SRC_DIR")" = /usr/local/lib/intelis ]; then
                chmod go-w /usr/local/lib/intelis 2>/dev/null || true
            fi
            if (umask 022 && run_git clone --depth 1 --single-branch --branch "$clone_ref" \
                "$MASTER_GIT_URL" "$INTELIS_SRC_DIR"); then
                src_ready=true
                echo "master: cloned (attempt ${attempt}); future updates will be delta-only"
                break
            fi
            echo "master: clone attempt ${attempt}/3 failed"
            sleep 3
        done
    fi

    # Checked again after a clone: removing the mirror does not make a folder
    # above it safe. The tarball is staged instead.
    if [ "$src_ready" = true ] && ! root_only_tree "$INTELIS_SRC_DIR"; then
        echo "master: the source mirror at ${INTELIS_SRC_DIR} is not root's alone; using the tarball"
        rm -rf "$INTELIS_SRC_DIR"
        src_ready=false
    fi

    if [ "$src_ready" = true ]; then
        # Stage the working tree (minus .git, which must never reach an instance).
        echo "master: staging tree from mirror"
        rm -rf "$extract_dir"
        mkdir -p "$extract_dir"
        # Writable by root alone, whatever modes the mirror holds
        rsync -a --chmod=go-w --exclude='.git' --exclude='.git/' "$INTELIS_SRC_DIR/" "$extract_dir/"

        local _master_sha
        _master_sha=$(git -C "$INTELIS_SRC_DIR" rev-parse HEAD 2>/dev/null || true)
        if [ -n "$_master_sha" ]; then
            printf '%s\n' "$_master_sha" >"$extract_dir/VERSION.txt"
            echo "master: commit SHA $_master_sha captured"
        fi
    else
        # Attempt 3: tarball fallback (git missing/unreachable).
        echo "master: git unavailable; falling back to codeload tarball"
        if [ ! -f "$master_tar" ]; then
            echo "master: downloading from $MASTER_TARBALL_URL"
            download_file "$master_tar" "$MASTER_TARBALL_URL" "master: downloading tarball" || {
                echo "master: tarball download failed" >&2
                return 1
            }
        else
            echo "master: tarball already present, skipping download"
        fi
        # Verify it's a valid gzip tarball before extracting so a truncated or
        # corrupt download fails loudly instead of extracting a partial tree.
        if ! tar -tzf "$master_tar" >/dev/null 2>&1; then
            echo "master: ${master_tar} is not a valid archive (truncated/corrupt)" >&2
            return 1
        fi
        echo "master: extracting"
        rm -rf "$extract_dir"
        # codeload wraps the contents in one folder named after the ref:
        # intelis-master/, intelis-stable/ or intelis-<tag>/. Extracted on its
        # own, that one folder is moved to $extract_dir, whatever its name.
        # Owned by root and writable by root alone, whatever the archive says.
        local unpack="${staging_dir}/.master-unpack" top
        rm -rf "$unpack"
        mkdir -p "$unpack" || return 1
        (umask 022 && tar --no-same-owner --no-same-permissions -xzf "$master_tar" -C "$unpack") || {
            rm -rf "$unpack"
            echo "master: tarball extraction failed" >&2
            return 1
        }
        top="$(find "$unpack" -mindepth 1 -maxdepth 1 2>/dev/null)"
        if [ "$(printf '%s\n' "$top" | grep -c .)" -ne 1 ] || [ ! -d "$top" ] || [ -L "$top" ] ||
            ! mv "$top" "$extract_dir"; then
            rm -rf "$unpack"
            echo "master: the tarball does not hold one top folder" >&2
            return 1
        fi
        rm -rf "$unpack"

        # No local git to rev-parse; capture the staged ref's SHA via the GitHub
        # API (best-effort): the branch or tag staged, not master. Tiny race: the
        # API's answer and the tarball can differ by a commit if someone pushes
        # between the two requests.
        local _sha_response _master_sha
        _sha_response=$(curl -sS --max-time 10 \
            "https://api.github.com/repos/deforay/intelis/commits/${INTELIS_REF#refs/*/}" 2>/dev/null || true)
        _master_sha=$(printf '%s' "$_sha_response" \
            | grep -oE '"sha"[[:space:]]*:[[:space:]]*"[0-9a-f]{40}"' \
            | head -1 \
            | grep -oE '[0-9a-f]{40}')
        if [ -n "$_master_sha" ]; then
            printf '%s\n' "$_master_sha" >"$extract_dir/VERSION.txt"
            echo "master: commit SHA $_master_sha captured"
        else
            echo "master: commit SHA lookup skipped (no network or rate-limited)"
        fi
    fi

    if [ ! -f "$extract_dir/composer.json" ]; then
        echo "master: composer.json missing after staging" >&2
        return 1
    fi
    echo "master: ready"
    return 0
}


# app_heavy_dirs — the subtrees of an install that no upgrade ever writes into
# and that are unbounded in size, printed one absolute path per line (only the
# ones that actually exist).
#
# Every full-tree pass over an install — the ACL pass, the ownership pass, the
# rollback snapshot — is O(files), and on a mature lab almost all of those files
# are in here: the audit-trail alone is one entry per sample. Walking them is
# what turns a four-minute upgrade into a forty-minute one, and it buys nothing,
# because the application wrote every one of them as www-data in the first
# place. The pruned roots get an owner and a default ACL instead, so whatever is
# created in them next inherits the right access without anyone re-walking what
# is already there.
#
# The bare names are the pre-var/ locations of the same content. The migration
# into var/ runs in the background during an upgrade, so a passthrough that only
# knows the var/ names misses the whole audit-trail on any instance that has not
# been migrated yet — which is exactly the long-running instance where it costs
# the most.
#
# var/track-api holds a compressed request and response body for every tracked
# API call. On an STS serving dozens of labs that is thousands of files an hour,
# and it had reached several million files in two flat folders before anyone
# noticed that the hourly refresh was stat-ing every one of them.
app_heavy_dirs() {
    local lp="${1%/}"
    local d
    for d in var/audit-trail var/cache var/track-api backups \
        audit-trail logs cache metadata \
        public/uploads public/temporary public/files; do
        [ -d "${lp}/${d}" ] && printf '%s\n' "${lp}/${d}"
    done
    return 0
}

# io_walk_jobs — how many batched setfacl/chown processes a tree walk may run at
# once.
#
# This was $(nproc). On an SSD that is harmless, but on spinning disks every
# extra process is another head seeking the same platters: an 80-thread server
# on RAID-5 SAS ran 80 chowns in parallel and left everything else on the
# machine waiting on the disk. The single-threaded find feeding them is the real
# limit anyway, so a small cap costs an SSD almost nothing. INTELIS_IO_JOBS
# overrides it for a machine known to be fast.
io_walk_jobs() {
    local cap=${INTELIS_IO_JOBS:-4}
    local n=1
    command -v nproc >/dev/null 2>&1 && n=$(nproc)
    [[ "$cap" =~ ^[1-9][0-9]*$ ]] || cap=4
    (( n > cap )) && n=$cap
    printf '%s\n' "$n"
}

# Whether $1 is an InteLIS installation, as the intelis command judges one.
intelis_looks_like_install() {
    [ -f "$1/composer.json" ] && [ -d "$1/public" ] && [ -f "$1/configs/config.production.php" ]
}

# The installation the operator chose with `sudo intelis primary <folder>`,
# when it is still an installation. The choice is kept in a file root owns,
# apart from the command, so every release reads it. Prints nothing otherwise.
intelis_chosen_primary() {
    local file="${INTELIS_PRIMARY_FILE:-/etc/intelis/primary}" dir
    [ -f "$file" ] && [ ! -L "$file" ] || return 0
    dir="$(head -n 1 "$file")"
    [ -n "$dir" ] && intelis_looks_like_install "$dir" && printf '%s' "$dir"
    return 0
}

# The installation to tie the intelis command to when the operator has not
# chosen one. The same answer whichever installation an update is working on,
# so the command no longer follows the last one updated. /var/www/intelis,
# then /var/www/vlsm, which is where the intelis command
# looks first. Then any other, a copy for training, testing or a demo last.
# Copies setup keeps when it replaces an installation (<folder>-YYYYMMDD-HHMMSS)
# never count. $1 is the folder to look in, /var/www unless a test says.
intelis_choose_primary() {
    local root="${1:-/var/www}" dir name preferred="" others="" spares="" lower
    for dir in "$root/intelis" "$root/vlsm"; do
        intelis_looks_like_install "$dir" && { printf '%s' "$dir"; return 0; }
    done
    for dir in "$root"/*; do
        [ -d "$dir" ] || continue
        name="$(basename "$dir")"
        [[ "$name" =~ -[0-9]{8}-[0-9]{6}$ ]] && continue
        intelis_looks_like_install "$dir" || continue
        lower="$(printf '%s' "$name" | tr '[:upper:]' '[:lower:]')"
        if [[ "$lower" =~ (^|[-_.])(training|test|testing|demo|staging|sandbox)([-_.]|$) ]]; then
            [ -n "$spares" ] || spares="$dir"
        else
            [ -n "$others" ] || others="$dir"
        fi
    done
    preferred="${others:-$spares}"
    [ -n "$preferred" ] && printf '%s' "$preferred"
    return 0
}

# Install the intelis command for the installation at $1 as a copy owned by
# root, never as a symlink. The installation is writable by the web server's
# account, so a symlink let anyone running code as that account change what
# the next `sudo intelis` ran as root. $2 is the script to copy: the
# downloaded release, which that account cannot write. Without it the copy
# comes from the installation. The copy gets the installation's path on its
# INSTALLED_APP_DIR="" line, so it keeps acting on that installation when the
# machine has more than one.
#
# The installation it is tied to, its primary: the one the operator chose
# with `sudo intelis primary <folder>`, else intelis_choose_primary's pick.
# Neither depends on which installation is being updated.
#
# A release from before that line finds its installation by searching
# /var/www, which can pick another installation, so a copy of it could act on
# the wrong one. A command that is already a root-owned copy stays as it is.
# Otherwise the command is the symlink that release's own setup makes: without
# it the machine has no intelis command. The copy replaces the symlink once
# the installation runs a newer release.
install_intelis_command() {
    local lis_path="$1" source="${2:-$1/intelis}"
    local target="${INTELIS_COMMAND_TARGET:-/usr/local/bin/intelis}" tmp primary
    primary="$(intelis_chosen_primary)"
    [ -n "$primary" ] || primary="$(intelis_choose_primary "${INTELIS_WWW_ROOT:-/var/www}")"
    [ -n "$primary" ] || primary="$lis_path"
    local owner=()
    [ "$(id -u)" -eq 0 ] && owner=(-o root -g root)
    if [ ! -f "$source" ]; then
        print warning "intelis script not found at ${source}, so the intelis command was not installed"
        return 1
    fi
    if ! grep -qx 'INSTALLED_APP_DIR=""' "$source"; then
        if [ -f "$target" ] && [ ! -L "$target" ]; then
            if [ -s "$target" ] && [ -x "$target" ]; then
                print info "intelis command at ${target} kept: this release cannot replace it."
                return 0
            fi
            print warning "${target} is empty or cannot run. This release cannot replace it. Run the update again once the installation has a newer release."
            return 1
        fi
        # A link to another installation's script cannot be checked against
        # this download, and that installation is the primary: leave it,
        # unless it leads nowhere.
        if [ "$primary" != "$lis_path" ] && [ -e "$target" ]; then
            print info "intelis command left as it is: it acts on ${primary}."
            return 0
        fi
        # The link leads to the installation's copy, so that copy must be the
        # whole downloaded script.
        if [ "$(head -c 2 "$source")" != '#!' ] || ! bash -n "$source" 2>/dev/null ||
            ! cmp -s "$source" "${lis_path}/intelis"; then
            print warning "The intelis script at ${lis_path}/intelis does not match the download, so the intelis command was not changed"
            return 1
        fi
        own_inside "$lis_path" once intelis 2>/dev/null
        as_web_user chmod 755 "${lis_path}/intelis" 2>/dev/null || true
        rm -f "$target" 2>/dev/null || true
        ln -s "${lis_path}/intelis" "$target" || return 1
        print info "intelis command linked to ${lis_path}/intelis. It becomes a copy owned by root with a newer release."
        return 0
    fi
    # The path goes inside double quotes in a bash script.
    case "$primary" in
        *'"'* | *'\'* | *'$'* | *'`'*)
            print warning "The installation path ${primary} has characters the intelis command cannot hold, so it was not installed"
            return 1
            ;;
    esac
    tmp="$(mktemp)" || return 1
    # awk takes the path from the environment as it is: sed would read & and
    # \ in it as its own. A copy cut short must not replace the command, so
    # it has to have every line of the script.
    if ! INTELIS_APP_PATH="$primary" awk '
            !done && $0 == "INSTALLED_APP_DIR=\"\"" { print "INSTALLED_APP_DIR=\"" ENVIRON["INTELIS_APP_PATH"] "\""; done = 1; next }
            { print }' "$source" >"$tmp" ||
        ! grep -qxF "INSTALLED_APP_DIR=\"${primary}\"" "$tmp" ||
        [ "$(wc -l <"$tmp")" -ne "$(wc -l <"$source")" ] ||
        [ "$(head -c 2 "$tmp")" != '#!' ] || ! bash -n "$tmp" 2>/dev/null; then
        rm -f "$tmp"
        print warning "Could not prepare the intelis command from ${source}, so it was not installed"
        return 1
    fi
    # rm first: install would write through a symlink left from earlier
    # versions, into the installation itself.
    rm -f "$target" 2>/dev/null || true
    [ "$target" = /usr/local/bin/intelis ] && rm -f /usr/bin/intelis 2>/dev/null
    if ! install ${owner[@]+"${owner[@]}"} -m 0755 "$tmp" "$target"; then
        rm -f "$tmp"
        print warning "Could not install the intelis command at ${target}"
        return 1
    fi
    rm -f "$tmp"
    print success "intelis command installed at ${target}, owned by root. It acts on ${primary}."
    return 0
}

# Gives an ACL or an owner to the files and folders on stdin (NUL separated), and
# to nothing outside <root>:
#
#   only_inside <root> acl <entries>      as setfacl -m <entries>
#   only_inside <root> own <account>      as chown <account>:<its group>
#   only_inside <root> share <account>    as chown <account>:www-data and
#                                         chmod u+rwX,g+rwX
#   only_inside <root> read www-data      as chmod a+rX
#
# www-data can write the installation, so it can replace a folder with a link to
# one of the system's between the moment find lists a path and the moment root
# changes it. chown and setfacl follow such a link. So each path is opened first,
# the kernel is asked where the opened file really is, and the change is made on
# the open file: replacing the path after that has no effect. A path that leads
# out of <root> is reported on stderr and left as it is.
#
# Reads BATCH, PARALLEL, CPU_NICE and IO_NICE when the caller has set them.
# perl-base is on every Ubuntu machine.
only_inside() {
    local root
    root="$(cd -P "$1" 2>/dev/null && pwd -P)" || return 1
    # PERL_BADLANG=0: no warnings about a language that is not installed
    ${CPU_NICE:-} ${IO_NICE:-} env PERL_BADLANG=0 perl -e '
        use strict;
        use Fcntl qw(O_RDONLY O_NONBLOCK O_NOFOLLOW);
        my ($root, $batch, $jobs, $what, $value) = @ARGV;
        $batch = 200 if $batch !~ /^[0-9]+$/ || $batch < 1 || $batch > 500;
        $jobs = 1 if $jobs !~ /^[0-9]+$/ || $jobs < 1;
        my (undef, undef, $uid, $gid) = $what eq "acl" ? (0, 0, 0, 0) : getpwnam($value);
        $gid = getgrnam("www-data") if $what eq "share";
        defined $uid && defined $gid or die "No account $value or no group for it\n";
        # Open files stay open in setfacl, which gets them as /proc/self/fd/<n>
        $^F = 100000;
        $/ = "\0";
        my ($failed, $running, @open) = (0, 0);
        sub reap { wait; $failed = 1 if $?; $running--; }
        sub apply {
            return if !@open;
            reap() while $running >= $jobs;
            my $pid = fork;
            defined $pid or die "Cannot start setfacl: $!\n";
            if (!$pid) {
                exec "setfacl", "-m", $value, map { "/proc/self/fd/" . fileno($_) } @open;
                exit 127;
            }
            $running++;
            @open = ();
        }
        while (my $path = <STDIN>) {
            chomp $path;
            my $file;
            if (!sysopen($file, $path, O_RDONLY | O_NONBLOCK | O_NOFOLLOW)) {
                next if $!{ENOENT};
                warn "$path: " . ($!{ELOOP} ? "is a link, left as it is" : $!) . "\n";
                $failed = 1 if !$!{ELOOP};
                next;
            }
            my $real = readlink("/proc/self/fd/" . fileno($file));
            if (!defined $real || ($real ne $root && index($real, "$root/") != 0)) {
                warn "$path: leads out of $root, left as it is\n";
                next;
            }
            next if !(-d $file || -f _);
            if ($what ne "acl") {
                my $done = $what eq "read" || chown($uid, $gid, $file);
                my $mode = (stat $file)[2] & 07777;
                if ($what eq "read") {
                    $done = chmod($mode | 0444 | (-d _ || $mode & 0111 ? 0111 : 0), $file);
                } elsif ($done && $what eq "share") {
                    $done = chmod($mode | 0660 | (-d _ || $mode & 0111 ? 0110 : 0), $file);
                }
                $done or do { warn "$path: $!\n"; $failed = 1; };
                next;
            }
            push @open, $file;
            apply() if @open >= $batch;
        }
        apply();
        reap() while $running > 0;
        exit $failed;
    ' "$root" "${BATCH:-200}" "${PARALLEL:-1}" "$2" "$3"
}

# Runs a command as www-data. Root uses it for what it does in an installation:
# www-data can put a link in place of any file there, and root would write, or
# give away, what the link points to.
as_web_user() { # as_web_user <command> [arguments...]
    if [ "$(id -u)" -ne 0 ]; then
        "$@"
    else
        (cd / && runuser -u www-data -- "$@")
    fi
}

# Gives folders or files of an installation to www-data, without following a link
# out of it. "once" is the folder alone, "recursive" is everything in it.
#
#   own_inside <installation> once|recursive <folder or file>...
own_inside() {
    local root="${1%/}" depth="$2" d
    shift 2
    for d in "$@"; do
        [ -e "${root}/${d}" ] || continue
        if [ "$depth" = recursive ] && [ ! -L "${root}/${d}" ]; then
            find "${root}/${d}" \( -type d -o -type f \) -print0
        else
            printf '%s\0' "${root}/${d}"
        fi | only_inside "$root" own www-data || true
    done
}

# For a machine or disk without ACLs: gives <folder> and all in it to <account>
# and the web server's group, and to nothing outside <installation>.
share_inside() { # share_inside <installation> <folder> <account>
    find "$2" \( -type d -o -type f \) -print0 | only_inside "$1" share "$3" || true
}

# Set ACL-based permissions (async by default; pass third arg "sync" to wait).
#
# Performance notes:
#   - Batched: setfacl is called with up to $ACL_BATCH paths per invocation
#     (~200 by default), not one fork per file. On a typical instance this
#     turns ~15k forks into ~75 and cuts wall-clock from minutes to seconds.
#   - Excludes .git and node_modules across ALL modes (was previously only
#     excluded in `full`).
#   - Probes ACL support upfront: filesystems that reject ACLs (overlayfs,
#     some NFS mounts) fall back to chown/chmod once instead of every file
#     bouncing through setfacl + the failures log.
#   - Truncates /var/log/intelis-acl-failures.log at start so the warning at the end
#     reflects ONLY this run's failures (was previously cumulative across
#     every upgrade).
set_permissions() {
    local path=$1
    local mode=${2:-"full"}          # full | quick | minimal | deep
    local wait_mode=${3:-"async"}    # async | sync
    # The installation, when path is a folder in it. www-data can replace such a
    # folder with a link, so only the installation can say what is inside.
    local inside=${4:-$path}

    # Who to grant (robust under sudo/non-interactive)
    local who="${SUDO_USER:-${USER:-root}}"

    # The path may legitimately not exist yet (e.g. var/logs on a fresh
    # instance). Don't let a missing directory get misdiagnosed as "no ACL
    # support" and then abort the whole run when chown/chmod fail. Create it
    # so permissions can actually be applied.
    if [[ ! -e "$path" ]]; then
        if ! as_web_user mkdir -p "$path" 2>/dev/null; then
            print warning "Path ${path} does not exist and could not be created. Skipping permissions."
            return 0
        fi
    fi

    # Only THIS run's failures should drive the warning at the end.
    local acl_log=/var/log/intelis-acl-failures.log
    { : >"$acl_log"; } 2>/dev/null || acl_log=/dev/null

    if ! command -v setfacl &>/dev/null; then
        print warning "setfacl not found. Falling back to chown/chmod..."
        share_inside "$inside" "$path" "$who"
        return 0
    fi

    # Probe: does this filesystem accept ACLs at all? If not, every setfacl
    # below would fail; fall back once instead of churning through thousands
    # of forks.
    if ! printf '%s\0' "$path" | only_inside "$inside" acl "u:${who}:rwx" 2>/dev/null; then
        print warning "Filesystem at ${path} does not support ACLs. Falling back to chown/chmod..."
        share_inside "$inside" "$path" "$who"
        return 0
    fi

    # Tunables
    local PARALLEL=${PARALLEL:-$(io_walk_jobs)}
    local BATCH=${ACL_BATCH:-200}                      # files per setfacl call
    local CPU_NICE="nice -n 10"
    # The find does the stat walk, which is most of the disk work, so it runs at
    # low I/O priority too, not just the setfacl batches. A background pass gets
    # the idle class. A sync pass gets the lowest best-effort level instead: the
    # upgrade waits on it, and on a busy STS the disk may never be idle.
    local IO_NICE=""
    if command -v ionice >/dev/null 2>&1; then
        if [[ "$wait_mode" == "sync" ]]; then
            IO_NICE="ionice -c2 -n7"
        else
            IO_NICE="ionice -c3"
        fi
    fi

    print info "Setting permissions for ${path} (${mode}, ${wait_mode})..."

    # Common excludes, pruned rather than filtered.
    #
    # `-not -path` only stops find PRINTING a match; find still descends the
    # directory and stats every file in it, which is the whole cost. -prune
    # stops it walking in at all.
    #
    # What is pruned, and why each one is safe to leave alone:
    #
    #   .git, node_modules  — not part of the running application. .git alone
    #                         can be 5k-30k files on a long-running repo.
    #   var/audit-trail     — one compressed CSV per sample, so on a mature
    #                         instance this is most of the files in the whole
    #                         install. No upgrade ever writes to them, and the
    #                         application only ever reads them back.
    #   backups             — same: written by the backup task, never by an
    #                         upgrade, and large.
    #   audit-trail, logs,  — the pre-var/ locations of the same content. This
    #   cache, metadata       pass runs while the migration into var/ is still
    #                         going, so on an instance that has not been
    #                         migrated yet the audit-trail is sitting at the
    #                         root under its old name and none of the var/
    #                         prunes match it.
    #   var/cache           — regenerable, and the default ACL below is what
    #                         actually keeps it clearable; walking every shard
    #                         buys nothing.
    #   var/track-api       — a request and response body per tracked API
    #                         call, written only by the application. Millions
    #                         of files on a busy STS.
    #   public/uploads,     — user-uploaded data. Written by the application,
    #   public/temporary,     never by an upgrade, and unbounded.
    #   public/files
    #
    # Everything pruned gets an ACL on the directory itself plus a DEFAULT ACL,
    # so everything created in them from here on inherits the right access
    # without anything ever having to walk what is already there. `-m deep`
    # still sweeps them, for the one-off case where existing files really do
    # have the wrong owner.
    local root="${path%/}"
    local -a PRUNE=(-path "*/.git" -o -path "*/node_modules")
    local -a HEAVY=()

    if [[ "$mode" != "deep" ]]; then
        mapfile -t HEAVY < <(app_heavy_dirs "$root")
        local heavy
        for heavy in "${HEAVY[@]}"; do
            PRUNE+=(-o -path "$heavy")
        done
    fi

    local -a EXCLUDES=(\( "${PRUNE[@]}" \) -prune -o)

    local pids=()

    # The prune expression has to come before the -type test, or find has
    # already descended by the time the test is evaluated.
    case "$mode" in
        full|deep)
            # Directories: rwx to user + www-data
            $CPU_NICE $IO_NICE find "$path" "${EXCLUDES[@]}" -type d -print0 \
                | only_inside "$inside" acl "u:${who}:rwx,u:www-data:rwx" 2>>"$acl_log" &
            pids+=($!)

            # Files: rw to user + www-data, and x where the file is already
            # executable (X). A named-user entry is checked before "other", so a
            # plain rw entry on a 755 script took execute away from that user:
            # `intelis` then failed with "Permission denied" for whoever ran
            # the upgrade with sudo.
            $CPU_NICE $IO_NICE find "$path" "${EXCLUDES[@]}" -type f -print0 \
                | only_inside "$inside" acl "u:${who}:rwX,u:www-data:rwX" 2>>"$acl_log" &
            pids+=($!)
        ;;
        quick)
            $CPU_NICE $IO_NICE find "$path" "${EXCLUDES[@]}" -type d -print0 \
                | only_inside "$inside" acl "u:${who}:rwx,u:www-data:rwx" 2>>"$acl_log" &
            pids+=($!)

            $CPU_NICE $IO_NICE find "$path" "${EXCLUDES[@]}" -type f -name "*.php" -print0 \
                | only_inside "$inside" acl "u:${who}:rw,u:www-data:rw" 2>>"$acl_log" &
            pids+=($!)
        ;;
        minimal)
            $CPU_NICE $IO_NICE find "$path" "${EXCLUDES[@]}" -type d -print0 \
                | only_inside "$inside" acl "u:${who}:rwx,u:www-data:rwx" 2>>"$acl_log" &
            pids+=($!)
        ;;
      *)
        print warning "Unknown mode '${mode}', using 'full'."
        "$FUNCNAME" "$path" full "$wait_mode"
        return
        ;;
    esac

    # Executable files (intelis, scripts/*.sh) get x in their ACL entries. Older
    # passes gave every file a plain rw entry, which took execute away from the
    # user who ran the upgrade. quick mode only touches *.php, so without this
    # those machines would never be repaired. Only a handful of files match.
    if [[ "$mode" != "minimal" ]]; then
        find "$path" "${EXCLUDES[@]}" -type f -perm /111 -print0 \
            | only_inside "$inside" acl "u:${who}:rwx,u:www-data:rwx" 2>>"$acl_log" || true
    fi

    # Default ACLs on the directories that get written at runtime.
    #
    # An access ACL only covers entries that already exist. What keeps causing
    # trouble is the ones that do not yet: the scheduled tasks run from root's
    # crontab, so composer and the application create var/cache entries -- and
    # the sharded subdirectories holding them -- owned by root. Unlinking a file
    # needs write access to the DIRECTORY that holds it, not ownership of the
    # file, so a root-owned subdirectory is what stops www-data clearing the
    # cache, and what surfaces as "N cache entries could not be removed while
    # running as www-data (N owned by root)".
    #
    # A default ACL is inherited by everything created underneath from here on,
    # and inheritance is transitive: a directory created inside one carries the
    # default forward to its own children. So setting it high enough is enough
    # to keep every future entry removable, whoever writes it.
    local acl_default="u:${who}:rwx,u:www-data:rwx,d:u:${who}:rwx,d:u:www-data:rwx"
    local dflt_dir

    # The runtime directories are swept in full, directories only. They are
    # small, and going all the way down repairs an instance whose existing
    # cache shards are already root-owned rather than only fixing the next
    # entries to be written.
    for dflt_dir in var/cache var/logs var/temporary public/temporary public/uploads; do
        [[ -d "${root}/${dflt_dir}" ]] || continue
        $CPU_NICE $IO_NICE find "${root}/${dflt_dir}" -type d -print0 \
            | only_inside "$inside" acl "$acl_default" 2>>"$acl_log" || true
    done

    # The pruned trees get the roots and their immediate children only -- going
    # deeper is exactly the walk the pruning exists to avoid, and nothing but
    # the application writes there anyway.
    for dflt_dir in "${HEAVY[@]}"; do
        [[ -d "$dflt_dir" ]] || continue
        find "$dflt_dir" -maxdepth 1 -type d -print0 \
            | only_inside "$inside" acl "$acl_default" 2>>"$acl_log" || true
    done

    if [[ "$wait_mode" == "sync" ]]; then
        for pid in "${pids[@]}"; do wait "$pid"; done
        if [[ -s "$acl_log" ]]; then
            local n_fail
            n_fail=$(wc -l <"$acl_log" | tr -d ' ')
            print warning "Some ACL operations failed (${n_fail} line(s)). See ${acl_log}"
        fi
        print success "Permissions applied (sync)."
    else
        print info "ACLs applying in background (async)."
    fi
}

# Function to restart a service (MySQL or Apache)
restart_service() {
    local service_type=$1

    case "$service_type" in
        apache)
            if systemctl list-unit-files apache2.service >/dev/null 2>&1; then
                print info "Restarting Apache (apache2)..."
                log_action "Restarting apache2"
                systemctl restart apache2 || return 1
            elif systemctl list-unit-files httpd.service >/dev/null 2>&1; then
                print info "Restarting Apache (httpd)..."
                log_action "Restarting httpd"
                systemctl restart httpd || return 1
            else
                print warning "Apache/httpd service not found"
                log_action "Apache/httpd not found"
                return 1
            fi
            ;;
        mysql)
            print info "Restarting MySQL..."
            log_action "Restarting MySQL"
            systemctl restart mysql || return 1
        ;;
      *)
        print error "Unknown service type: $service_type"
        log_action "Unknown service type: $service_type"
        return 1
        ;;
    esac

    print success "$service_type restarted successfully"
    return 0
}


# Resolve the MySQL/MariaDB systemd unit name on this host.
mysql_unit_name() {
    local unit
    for unit in mysql mysqld mariadb; do
        if systemctl list-unit-files "${unit}.service" >/dev/null 2>&1; then
            echo "$unit"
            return 0
        fi
    done
    echo "mysql"
}

# Reachability probe. `mysqladmin ping` reports the server alive even on auth
# errors, so this needs no credentials.
mysql_is_up() {
    mysqladmin ping --silent >/dev/null 2>&1
}

# --- MySQL option-file editing ------------------------------------------------
#
# MySQL reads an option file top to bottom and every option belongs to the
# [section] heading above it. Appending a server setting to the end of the file
# therefore only does the right thing while the last heading in that file is
# [mysqld]. The moment anything adds a [client] or [mysql] section at the bottom
# - by hand, or by a tool setting default-character-set - every setting appended
# after it silently becomes a *client* option instead. Two things then go wrong
# at once and neither announces itself: the server never reads the tuning, so it
# runs on defaults while the file says otherwise, and every client (mysql, and
# mysqldump, and therefore the nightly backup) refuses to start with
# "unknown variable 'innodb_file_per_table=1'". These helpers write into the
# [mysqld] section rather than at the end of the file so that cannot happen.
#
# Option names treat - and _ as the same character, so every comparison here is
# made on a normalised name: character-set-server and character_set_server are
# one setting, not two, and matching only one of them would write a duplicate.

# Print the value <section> gives to <key>, and return 1 when the section does
# not set it at all. Absent and set-to-empty have to stay distinguishable:
# sql_mode is deliberately set to the empty string, while a missing sql_mode
# line means the server keeps its own non-empty default - opposite meanings that
# would otherwise both look like "". The last occurrence wins, which is how
# MySQL itself resolves a repeated option.
mysql_cnf_get_option() { # mysql_cnf_get_option <file> <section> <key>
    local file="$1" section="$2" key="$3" found

    [ -f "$file" ] || return 1

    # The "=" prefix is what separates found-and-empty from not-found; the value
    # itself can be anything, so nothing that could also be a value is usable as
    # the marker.
    found="$(
        awk -v want_section="$section" -v want_key="$key" '
            function norm(s) { gsub(/-/, "_", s); return tolower(s) }
            /^[[:space:]]*[#;!]/ { next }
            /^[[:space:]]*\[/ {
                s = $0
                sub(/^[[:space:]]*\[/, "", s)
                sub(/\].*$/, "", s)
                gsub(/[[:space:]]/, "", s)
                current = norm(s)
                next
            }
            current != norm(want_section) { next }
            {
                k = $0
                sub(/=.*$/, "", k)
                gsub(/[[:space:]]/, "", k)
                if (k == "" || norm(k) != norm(want_key)) next
                v = ""
                if (index($0, "=")) {
                    v = $0
                    sub(/^[^=]*=/, "", v)
                    sub(/^[[:space:]]+/, "", v)
                    sub(/[[:space:]]+$/, "", v)
                }
                value = v
                seen = 1
            }
            END { if (seen) printf "=%s", value }
        ' "$file" 2>/dev/null
    )"

    [ -n "$found" ] || return 1
    printf '%s' "${found#=}"
}

# Comment out every active occurrence of <key>, in every section of the file.
# Deliberately not limited to one section: a copy stranded under [client] is
# precisely the fault this exists to clear, and a stale copy anywhere else would
# only go on overriding the line we are about to write.
mysql_cnf_comment_option() { # mysql_cnf_comment_option <file> <key>
    local file="$1" key="$2" tmp

    [ -f "$file" ] || return 1

    tmp="$(mktemp)" || return 1
    awk -v want_key="$key" '
        function norm(s) { gsub(/-/, "_", s); return tolower(s) }
        /^[[:space:]]*[#;!]/ { print; next }
        /^[[:space:]]*\[/    { print; next }
        {
            k = $0
            sub(/=.*$/, "", k)
            gsub(/[[:space:]]/, "", k)
            if (k != "" && norm(k) == norm(want_key)) { print "#" $0; next }
            print
        }
    ' "$file" >"$tmp" 2>/dev/null || {
        rm -f "$tmp"
        return 1
    }

    # Written back through the original so the file keeps its owner and mode.
    cat "$tmp" >"$file" || {
        rm -f "$tmp"
        return 1
    }
    rm -f "$tmp"
}

# Add the lines in <lines-file> to the end of the [mysqld] section, creating the
# section when the file has none. Inserting before the next heading instead of
# at the end of the file is the entire point. The blank lines that trail the
# section are stepped over so that running this repeatedly does not open a
# widening gap in the middle of the file.
mysql_cnf_insert_mysqld_options() { # mysql_cnf_insert_mysqld_options <file> <lines-file>
    local file="$1" lines="$2" tmp

    [ -f "$file" ] && [ -s "$lines" ] || return 1

    tmp="$(mktemp)" || return 1
    awk -v lines_file="$lines" '
        function emit_new_lines(   line) {
            while ((getline line < lines_file) > 0) print line
            close(lines_file)
        }
        { text[NR] = $0 }
        /^[[:space:]]*\[/ {
            s = $0
            sub(/^[[:space:]]*\[/, "", s)
            sub(/\].*$/, "", s)
            gsub(/[[:space:]]/, "", s)
            # The last [mysqld] is the one to extend: when a file has two, the
            # later one has the final say on any option written in both.
            if (tolower(s) == "mysqld") { start = NR; stop = 0 }
            else if (start && !stop)    { stop = NR }
        }
        END {
            if (!start) {
                for (i = 1; i <= NR; i++) print text[i]
                if (NR > 0 && text[NR] !~ /^[[:space:]]*$/) print ""
                print "[mysqld]"
                emit_new_lines()
                exit
            }
            if (!stop) stop = NR + 1
            at = stop - 1
            while (at > start && text[at] ~ /^[[:space:]]*$/) at--
            for (i = 1; i <= at; i++) print text[i]
            emit_new_lines()
            for (i = at + 1; i <= NR; i++) print text[i]
        }
    ' "$file" >"$tmp" 2>/dev/null || {
        rm -f "$tmp"
        return 1
    }

    cat "$tmp" >"$file" || {
        rm -f "$tmp"
        return 1
    }
    rm -f "$tmp"
}

# Best-effort recovery: make sure MySQL is running. Safe to call multiple times
# and on hosts without MySQL (returns 0 quietly). Strategy:
#   1) if already reachable, do nothing;
#   2) try to start/restart the unit and wait for the socket;
#   3) if a recent mysqld.cnf backup exists, the live config is probably the
#      culprit (e.g. a removed option that makes mysqld refuse to start) — restore
#      the newest backup and retry once;
#   4) on continued failure, dump recent journal lines to help the operator.
# Returns 0 if MySQL ends up reachable, 1 otherwise.
ensure_mysql_running() {
    local cnf="${1:-/etc/mysql/mysql.conf.d/mysqld.cnf}"
    local unit i newest_bak

    # Nothing to restore if MySQL isn't installed on this host.
    command -v mysqladmin >/dev/null 2>&1 || return 0

    if mysql_is_up; then
        return 0
    fi

    unit="$(mysql_unit_name)"
    print warning "MySQL is not reachable. Attempting to bring it back up (unit: ${unit})..."
    log_action "ensure_mysql_running: MySQL down, attempting recovery"

    # 1) Plain start, then restart as a fallback.
    systemctl start "$unit" 2>/dev/null || systemctl restart "$unit" 2>/dev/null || true
    for ((i = 1; i <= 30; i++)); do
        if mysql_is_up; then
            print success "MySQL is back up."
            log_action "ensure_mysql_running: recovered via start/restart"
            return 0
        fi
        sleep 1
    done

    # 2) Live config may be bad. Restore the newest backup and retry.
    newest_bak="$(ls -1t "${cnf}".bak.* 2>/dev/null | head -1)"
    if [ -n "$newest_bak" ] && [ -f "$newest_bak" ]; then
        print warning "Restoring MySQL config from backup: ${newest_bak}"
        log_action "ensure_mysql_running: restoring config from ${newest_bak}"
        cp "$cnf" "${cnf}.failed.$(date +%Y%m%d%H%M%S)" 2>/dev/null || true
        cp "$newest_bak" "$cnf" 2>/dev/null || true
        systemctl restart "$unit" 2>/dev/null || true
        for ((i = 1; i <= 30; i++)); do
            if mysql_is_up; then
                print success "MySQL recovered after restoring config from backup."
                log_action "ensure_mysql_running: recovered via config restore"
                return 0
            fi
            sleep 1
        done
    fi

    # 3) Give up, but leave breadcrumbs.
    print error "MySQL is still down after recovery attempts."
    mysql_diagnostics || true
    log_action "ensure_mysql_running: FAILED to recover MySQL"
    return 1
}

# Resolve the MySQL/MariaDB error log, which is where the reason for a refusal
# to start is actually written (the journal usually only says "failed").
mysql_error_log_path() {
    local candidate cnf
    for cnf in /etc/mysql/mysql.conf.d/mysqld.cnf /etc/mysql/my.cnf /etc/my.cnf /etc/mysql/mariadb.conf.d/50-server.cnf; do
        if [ -f "$cnf" ]; then
            candidate="$(awk -F= '/^[[:space:]]*log[-_]error[[:space:]]*=/ {gsub(/[[:space:]]/, "", $2); print $2; exit}' "$cnf" 2>/dev/null || true)"
            if [ -n "$candidate" ] && [ -f "$candidate" ]; then
                echo "$candidate"
                return 0
            fi
        fi
    done

    for candidate in /var/log/mysql/error.log /var/log/mysqld.log /var/log/mariadb/mariadb.log /var/log/mysql/mysql.err; do
        if [ -f "$candidate" ]; then
            echo "$candidate"
            return 0
        fi
    done

    return 1
}

# Explain why MySQL is down or unreachable.
#
# "Database not reachable" on its own is useless on a machine we cannot log in
# to, and these boxes are in labs on the other side of the world. So gather the
# evidence that actually distinguishes the handful of real causes — the OOM
# killer, a full disk, a config option mysqld refuses, a crash loop — print a
# verdict, and leave the full detail in a file the operator can send back.
#
# Every probe here is best-effort and individually guarded: this runs on a host
# that is already in trouble and must never itself abort the caller.
mysql_diagnostics() {
    local report="${1:-/var/log/intelis-mysql-diagnostics-$(date +%Y%m%d%H%M%S).log}"
    local unit err_log verdicts=() line
    local oom_hits="" disk_line="" avail_kb="" mem_total_kb="" pool_setting="" refusal=""

    command -v mysqladmin >/dev/null 2>&1 || return 0
    unit="$(mysql_unit_name)"

    {
        echo "=== InteLIS MySQL diagnostics: $(date +'%F %T') ==="
        echo "--- host ---"
        uname -a 2>/dev/null || true
        echo
        echo "--- unit: ${unit} ---"
        systemctl is-active "$unit" 2>/dev/null || true
        systemctl is-enabled "$unit" 2>/dev/null || true
        systemctl status "$unit" --no-pager -l 2>/dev/null | head -n 25 || true
        echo
        echo "--- journal (last 60 lines) ---"
        journalctl -u "$unit" -n 60 --no-pager 2>/dev/null || true
        echo
        echo "--- kernel: OOM / I/O errors (last 24h) ---"
        journalctl -k --since "-24 hours" --no-pager 2>/dev/null |
            grep -iE 'out of memory|oom.?kill|killed process|I/O error|EXT4-fs error' | tail -n 40 || true
        echo
        echo "--- memory ---"
        free -m 2>/dev/null || true
        echo
        echo "--- disk (data dir + root) ---"
        df -h /var/lib/mysql / 2>/dev/null || true
        df -i /var/lib/mysql / 2>/dev/null || true
        echo
        echo "--- innodb sizing in effect ---"
        grep -rhiE '^[[:space:]]*innodb_(buffer_pool_size|log_file_size|log_buffer_size)' /etc/mysql 2>/dev/null || true
        echo
        echo "--- recent config changes ---"
        ls -1t /etc/mysql/mysql.conf.d/mysqld.cnf.bak.* /etc/mysql/mysql.conf.d/mysqld.cnf.failed.* 2>/dev/null | head -n 5 || true
    } >"$report" 2>&1 || true

    err_log="$(mysql_error_log_path 2>/dev/null || true)"
    if [ -n "$err_log" ]; then
        {
            echo
            echo "--- error log: ${err_log} (last 80 lines) ---"
            tail -n 80 "$err_log" 2>/dev/null || true
        } >>"$report" 2>&1 || true
    fi

    # --- work out a verdict from what was collected ---

    oom_hits="$(journalctl -k --since "-24 hours" --no-pager 2>/dev/null |
        grep -iE 'oom.?kill|out of memory' | grep -ci mysql || true)"
    if [ -n "$oom_hits" ] && [ "$oom_hits" -gt 0 ] 2>/dev/null; then
        verdicts+=("The kernel OOM killer has killed mysqld (${oom_hits} event(s) in the last 24h). The server is running out of RAM — check innodb_buffer_pool_size against actual memory, and what else runs on this box.")
    fi

    avail_kb="$(df -Pk /var/lib/mysql 2>/dev/null | awk 'NR==2 {print $4}' || true)"
    if [ -n "$avail_kb" ] && [ "$avail_kb" -lt 524288 ] 2>/dev/null; then
        disk_line="$(df -h /var/lib/mysql 2>/dev/null | awk 'NR==2 {print $4" free of "$2}' || true)"
        verdicts+=("The MySQL data partition is nearly full (${disk_line}). InnoDB stops and the server shuts down when it cannot extend its files.")
    fi

    if [ -n "$err_log" ]; then
        refusal="$(grep -iE "unknown variable|unknown option|can't start server|aborting|permission denied|corrupt|table space|Cannot allocate memory" "$err_log" 2>/dev/null | tail -n 3 || true)"
        if [ -n "$refusal" ]; then
            verdicts+=("mysqld reported: ${refusal}")
        fi
    fi

    if [ -n "$(ls -1t /etc/mysql/mysql.conf.d/mysqld.cnf.failed.* 2>/dev/null | head -n 1 || true)" ]; then
        verdicts+=("A previous run already had to roll back the MySQL config (see mysqld.cnf.failed.* in /etc/mysql/mysql.conf.d), so the tuning this script applies is a suspect.")
    fi

    if [ "${#verdicts[@]}" -eq 0 ]; then
        # Total RAM vs configured buffer pool is worth stating even with no
        # smoking gun: it is the setting this script itself writes.
        mem_total_kb="$(awk '/MemTotal/ {print $2}' /proc/meminfo 2>/dev/null || true)"
        pool_setting="$(grep -rhiE '^[[:space:]]*innodb_buffer_pool_size' /etc/mysql 2>/dev/null | tail -n 1 || true)"
        print warning "No single obvious cause found. Total RAM: $(( ${mem_total_kb:-0} / 1024 ))MB; ${pool_setting:-innodb_buffer_pool_size not set in /etc/mysql}"
    else
        print error "Likely cause:"
        for line in "${verdicts[@]}"; do
            printf '    - %s\n' "$line"
        done
    fi

    print info "Full MySQL diagnostics written to: ${report}"
    print info "  Send that file along when reporting this, it has the service log, the error log, memory and disk."
    log_action "mysql_diagnostics written to ${report}"
    return 0
}


# Ask user yes/no
# ask_yes_no <question> [default] [timeout-seconds]
#
# There is no timeout unless one is asked for. There used to be a flat 15
# seconds, which could only ever fire when a human WAS at the keyboard —
# a run with no terminal returns the default at the top of this function and
# never reaches the read — so its whole effect was to answer for operators who
# stopped to think. On a question like "reuse your previous answers?" that is
# the machine making the decision the operator came to make.
ask_yes_no() {
    local prompt="$1"
    local default="${2:-no}"
    local timeout="${3:-0}"
    local answer

    # Normalize default
    default=$(echo "$default" | awk '{print tolower($0)}')
    [[ "$default" != "yes" && "$default" != "no" ]] && default="no"

    # With nobody to answer, fall back to the default
    if ui_unattended || [ ! -t 0 ]; then
        [[ "$default" == "yes" ]] && return 0 || return 1
    fi

    # gum confirm has no timeout of its own, so it is only used for the
    # untimed case — which, since the timeout is now opt-in, is nearly all of
    # them. Its exit status is the answer: 0 for yes, 1 for no.
    if [ "$timeout" -eq 0 ] 2>/dev/null && [ "$(ui_renderer)" = "gum" ]; then
        local affirmative="Yes" negative="No" default_flag="--default=true"
        [ "$default" = "no" ] && default_flag="--default=false"
        local rc=0
        gum confirm "$prompt" --affirmative "$affirmative" --negative "$negative" "$default_flag" || rc=$?
        _ui_gum_failed "$rc" || return "$rc"
    fi

    # A typo is asked again. Taking the default on one turned "yse" into a no,
    # and the operator learned that only from what happened next.
    while true; do
        if [ "$timeout" -gt 0 ] 2>/dev/null; then
            echo -n "$prompt (y/n) [default: $default, continues with $default in ${timeout}s]: "
            if ! read -t "$timeout" answer; then
                echo
                print info "No answer in ${timeout} seconds. Continuing with: $default"
                [[ "$default" == "yes" ]] && return 0 || return 1
            fi
        else
            echo -n "$prompt (y/n) [default: $default]: "
            if ! read -r answer; then
                [[ "$default" == "yes" ]] && return 0 || return 1
            fi
        fi

        # Enter on its own chooses the default.
        answer=$(echo "$answer" | awk '{print tolower($0)}' | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')
        if [ -z "$answer" ]; then
            print info "Using default: $default"
            [[ "$default" == "yes" ]] && return 0 || return 1
        fi

        case "$answer" in
            y | yes) return 0 ;;
            n | no)  return 1 ;;
            *) print warning "'$answer' is not an answer. Type y for yes or n for no." ;;
        esac
    done
}


# Extract MySQL root password from config file
extract_mysql_password_from_config() {
    local config_file="$1"
    if [ ! -f "$config_file" ]; then
        print error "Config file not found: $config_file"
        return 1
    fi
    extract_config_value "$config_file" database.password
}

# Read any dotted key out of an instance config, e.g. database.username.
#
# The settings are PHP that www-data can change, so www-data runs them and never
# root. A file it cannot read yet, such as one put back by hand, is given to it.
extract_config_value() {
    local config_file="$1" dotted_key="$2"
    [ -f "$config_file" ] || return 1
    config_file="$(cd "$(dirname "$config_file")" && pwd)/$(basename "$config_file")"
    hand_over_config "$config_file"
    # shellcheck disable=SC2016
    as_web_user php -r '
        error_reporting(0);
        $value = include $argv[1];
        foreach (explode(".", $argv[2]) as $part) {
            $value = is_array($value) ? ($value[$part] ?? "") : "";
        }
        echo is_scalar($value) ? trim((string) $value) : "";
    ' "$config_file" "$dotted_key" 2>/dev/null
}

# Gives <install>/configs/<file> to www-data when it cannot read and change it.
hand_over_config() { # hand_over_config <install>/configs/<file>
    local folder="${1%/*}"
    # shellcheck disable=SC2016
    as_web_user sh -c '[ -r "$1" ] && [ -w "$1" ] && [ -w "$2" ]' sh "$1" "$folder" 2>/dev/null && return 0
    own_inside "${folder%/*}" once "${folder##*/}" "${folder##*/}/${1##*/}" 2>/dev/null
    as_web_user chmod u+rwX "$folder" "$1" 2>/dev/null || true
}

# Put back the settings, signatures, report templates and logos from the newest
# config backup (config-*.tgz, written by bin/backup-configs.php). The settings
# come from its config.production.php, and the files from its uploads/ folder.
# Returns 1 when the folder holds no config backup.
#
# The database lines of this machine's config are kept. They hold this
# machine's credentials, which are not the ones the backed-up machine had. The
# replaced config is kept beside it as config.production.php.pre-restore.
#
# The archived config is never run, only merged as text, as setup.sh does when
# it reads the old password out of it.
restore_from_config_backup() { # restore_from_config_backup <config-backup-folder> <lis_path>
    local config_dir="$1" lis_path="$2"
    local archive tmp_dir db_password_line copied=false
    local config_file="${lis_path}/configs/config.production.php"

    # For the caller: whether the lab's settings were taken over, and whether
    # reading the files in the backup failed.
    CONFIG_SETTINGS_RESTORED=false
    CONFIG_RESTORE_INCOMPLETE=false
    archive="$(ls -1t "${config_dir}"/config-*.tgz 2>/dev/null | head -1 || true)"
    [[ -n "$archive" && -f "$archive" ]] || return 1
    print info "Restoring settings, signatures, report templates and logos from $(basename "$archive")"

    tmp_dir="$(mktemp -d)"
    if [[ -f "$config_file" ]] &&
        tar -xzOf "$archive" --wildcards '*config.production.php' >"${tmp_dir}/old.php" 2>/dev/null &&
        [[ -s "${tmp_dir}/old.php" ]]; then
        # Every database line of this machine replaces the archived line with the
        # same key: $systemConfig['database'][...] and
        # $systemConfig['interfacing']['database'][...].
        awk '
            function key(line) { sub(/=.*/, "", line); gsub(/[[:space:]]/, "", line); return line }
            function is_db(line) {
                return line ~ /^[[:space:]]*\$systemConfig\[.database.\]\[/ ||
                       line ~ /^[[:space:]]*\$systemConfig\[.interfacing.\]\[.database.\]\[/
            }
            FNR == NR { if (is_db($0)) keep[key($0)] = $0; next }
            is_db($0) && (key($0) in keep) { print keep[key($0)]; next }
            { print }
        ' "$config_file" "${tmp_dir}/old.php" >"${tmp_dir}/merged.php"

        # An archived config written in another layout would keep its own
        # credentials, and the application could not reach the database.
        db_password_line="$(grep -m1 "^[[:space:]]*\$systemConfig\['database'\]\['password'\]" "$config_file" || true)"
        if [[ -n "$db_password_line" ]] && grep -qxF "$db_password_line" "${tmp_dir}/merged.php" &&
            php -l "${tmp_dir}/merged.php" >/dev/null 2>&1; then
            hand_over_config "$config_file"
            # An earlier restore may have left a .pre-restore that only root can write.
            # tee, not mv: the config keeps its owner and permissions.
            if as_web_user rm -f "${config_file}.pre-restore" &&
                as_web_user cp -p "$config_file" "${config_file}.pre-restore" &&
                as_web_user chmod 600 "${config_file}.pre-restore" &&
                copied=true &&
                as_web_user tee "$config_file" <"${tmp_dir}/merged.php" >/dev/null; then
                CONFIG_SETTINGS_RESTORED=true
                print success "Settings restored. The previous settings are in ${config_file}.pre-restore"
            else
                # A full disk may have cut the settings short.
                ! $copied || as_web_user cp "${config_file}.pre-restore" "$config_file"
                CONFIG_RESTORE_INCOMPLETE=true
                print warning "The settings could not be written to ${config_file}. This machine keeps its own settings."
            fi
        else
            print warning "The settings backup does not merge cleanly. This machine keeps its own settings."
        fi
    else
        print warning "The settings backup holds no config.production.php. This machine keeps its own settings."
    fi
    # Listed to a file, not piped into grep -q: under pipefail, tar killed by
    # SIGPIPE when grep stops early would read as "no uploads".
    tar -tzf "$archive" 2>/dev/null >"${tmp_dir}/contents.txt" || CONFIG_RESTORE_INCOMPLETE=true
    grep '^uploads/' "${tmp_dir}/contents.txt" >"${tmp_dir}/uploads.txt" || true
    if [[ -s "${tmp_dir}/uploads.txt" ]]; then
        own_inside "$lis_path" once public
        own_inside "$lis_path" recursive public/uploads
        if as_web_user tar -xzf - -C "${lis_path}/public" --wildcards 'uploads/*' <"$archive"; then
            print success "Signatures, report templates and logos restored"
        else
            CONFIG_RESTORE_INCOMPLETE=true
            print warning "Restoring the signatures, report templates and logos from the settings backup failed."
        fi
    elif grep -qx './uploads-included.txt' "${tmp_dir}/contents.txt"; then
        # Every settings backup that can hold them carries this list, so the lab
        # simply had none when the backup was made.
        print info "The lab had no signatures, report templates or logos when this backup was made."
    else
        print info "This settings backup holds no signatures, report templates or logos. Older settings backups leave them out."
    fi
    rm -rf "$tmp_dir"
    return 0
}

# Put back the audit trail (var/audit-trail) that the off-machine backup copies
# beside the dumps. Once a change is archived there it is deleted from the
# database, so a restored dump does not hold it. Two layouts are recognised:
#   <folder>/db + <folder>/audit-trail          (what `intelis restore` copies down)
#   <copy>/backups/db + <copy>/var/audit-trail  (the off-machine copy itself)
#   <copy>/backups/db + <copy>/audit-trail      (a copy of an install that
#                                                predates the var/ folder)
#
# An installation that already has an audit trail keeps it: that history is
# newer than the backup's, and nothing in it is ever overwritten or deleted.
# When it holds less than 80% of the backup's, part of it was lost, and the
# missing files are copied back beside it; a file here is still never replaced
# by an older one. The backup runner in remote-backup.sh uses the same 80% rule
# to stop sending an audit trail that looks lost.
# A copy that did not finish leaves var/.audit-trail-restore-incomplete, so the
# files it did copy are not mistaken for such a history and the next run
# resumes it. Returns 1 when the backup holds no audit trail, 2 when copying it
# failed.
# audit_trail_short_of <lis_path> <bytes>
# True when the installation holds less than 80% of <bytes> of audit trail.
audit_trail_short_of() {
    local have
    [[ "${2:-}" =~ ^[0-9]+$ ]] || return 1
    have="$(du -sb "$1/var/audit-trail" 2>/dev/null | cut -f1)"
    ((${have:-0} < $2 / 5 * 4))
}

# True when www-data can change <path> or put something else in its place.
web_user_controls() { # web_user_controls <path>
    # shellcheck disable=SC2016
    as_web_user sh -c 'for p in "$1" "$(readlink -f "$1")"; do
            # The owner of a file can always make it writable again.
            [ ! -w "$p" ] && [ ! -O "$p" ] || exit 0
            while [ "$p" != / ] && [ "$p" != . ]; do
                p="$(dirname "$p")"
                # In a folder like /tmp, only the owner can replace a file.
                [ ! -O "$p" ] || exit 0
                [ ! -w "$p" ] || [ -k "$p" ] || exit 0
            done
        done
        exit 1' sh "$1" 2>/dev/null
}

# Copies files of <source> to <target>. Root may be the only one that can read
# the backup, and www-data can put links in <target>. So www-data runs the
# receiving side, which rsync starts as it would start one on another machine:
# "env to=web rsync --server ...". -s sends the paths without a shell.
audit_trail_send() { # audit_trail_send <root|web> <source> <target> [rsync options...]
    local reader="$1" source="$2" target="$3"
    shift 3
    if [ "$reader" = web ] || [ "$(id -u)" -ne 0 ]; then
        as_web_user rsync -rt --omit-dir-times "$@" "${source}/" "${target}/"
    else
        (cd / && rsync -s -rt --omit-dir-times -e 'runuser -u www-data -- env' "$@" "${source}/" "to=web:${target}/")
    fi
}

# Root reads the backup, and www-data does all that is written in <lis_path>:
# it can put a link in place of any file there. A backup that www-data could
# have changed is read as www-data too, or a link in it would show it root's files.
restore_audit_trail() { # restore_audit_trail <dump-folder> <lis_path>
    local dump_dir="$1" lis_path="$2"
    local target="${lis_path}/var/audit-trail" source="" candidate need_kb free_kb resume
    local marker="${lis_path}/var/.audit-trail-restore-incomplete" has_own=false
    [[ ! -e "$marker" && -n "$(find "$target" -type f ! -name .gitkeep -print -quit 2>/dev/null)" ]] && has_own=true

    for candidate in "$(dirname "$dump_dir")/audit-trail" "$(dirname "$(dirname "$dump_dir")")/var/audit-trail" \
        "$(dirname "$(dirname "$dump_dir")")/audit-trail"; do
        if [[ -d "$candidate" && -n "$(find "$candidate" -type f ! -name .gitkeep -print -quit 2>/dev/null)" ]]; then
            source="$(cd "$candidate" && pwd -P)"
            break
        fi
    done
    if $has_own; then
        # `intelis restore` does not copy the audit trail down for an
        # installation that has a whole one, so the backup folder then holds none.
        if [[ -z "$source" ]] || ! audit_trail_short_of "$lis_path" "$(du -sb "$source" 2>/dev/null | cut -f1)"; then
            print info "This installation already has an audit trail. It is kept, because it is newer than the one in the backup."
            return 0
        fi
        print info "This installation holds less of the audit trail than the backup does, so part of it is missing. The missing files are copied back. Every file already here is kept."
    fi
    [[ -n "$source" ]] || return 1
    local reader=root
    local -a read_as=()
    if web_user_controls "$(cd "$(dirname "$candidate")" && pwd)/${candidate##*/}" ||
        [[ -n "$(as_web_user find "$source" ! -type l \( -writable -o -user www-data \) -print -quit 2>/dev/null)" ]]; then
        reader=web
        read_as=(as_web_user)
        # Some of it may still belong to root, as after a copy made with sudo.
        [[ -z "$(as_web_user find "$source" ! -readable -print -quit 2>/dev/null || echo unreadable)" ]] ||
            find "$source" \( -type d -o -type f \) -print0 | only_inside "$source" own www-data
        if [[ -n "$(as_web_user find "$source" ! -readable -print -quit 2>/dev/null || echo unreadable)" ]]; then
            print error "www-data cannot read all of ${source}. The audit trail was NOT restored."
            print info "Copy the backup to a folder that only root can change, then restore from that folder."
            return 2
        fi
    fi
    # An earlier restore ran as root, and may have stopped before it gave the
    # files to www-data.
    own_inside "$lis_path" once var
    as_web_user mkdir -p "$target" 2>/dev/null
    own_inside "$lis_path" recursive var/audit-trail
    if ! as_web_user test -w "$target"; then
        print error "www-data cannot write to ${target}. The audit trail was NOT restored."
        print info "Make that folder writable for www-data, then run the restore again."
        return 2
    fi
    local plan="${lis_path}/var/.audit-trail-restore-plan" php_ok=false
    # Plan files without the marker are left from a restore that finished or
    # was abandoned. Only an unfinished one may carry its record forward.
    if [[ -e "$marker" && ! -L "$marker" ]]; then
        own_inside "$lis_path" once var/.audit-trail-restore-incomplete var/.audit-trail-restore-plan.held
    else
        as_web_user rm -f "$marker" "$plan" "${plan}.merge" "${plan}.held" "${plan}.held.tmp"
    fi
    command -v php >/dev/null 2>&1 && php -r 'exit(class_exists("ZipArchive") ? 0 : 1);' 2>/dev/null && php_ok=true
    # Resuming runs this same function again, so a resumed copy is planned the
    # same way as the first one.
    # The paths go in as arguments, so no quoting inside the inner script is needed.
    # Root loads the library only after the check every script makes first: a
    # regular file and a folder that no account but root could have changed. A
    # check that cannot run counts against it.
    local resume_script
    resume_script='f=/usr/local/lib/intelis/shared-functions.sh; d=${f%/*}; '
    resume_script+='if [ -f "$f" ] && [ ! -L "$f" ] && [ ! -L "$d" ] && '
    resume_script+='bad="$(find "$f" "$d" -maxdepth 0 \( ! -user 0 -o -perm -g+w -o -perm -o+w \) -print)" && [ -z "$bad" ]; '
    resume_script+='then source "$f" && restore_audit_trail "$1" "$2"; '
    resume_script+='else echo "$f could have been changed by an account other than root, so nothing was run."; exit 1; fi'
    resume="sudo bash -c '${resume_script}' _ $(printf '%q %q' "$dump_dir" "$lis_path")"

    need_kb="$(du -sk "$source" 2>/dev/null | awk '{print $1}')"
    free_kb="$(df -Pk "$target" 2>/dev/null | awk 'NR == 2 {print $4}')"
    if [[ -n "$need_kb" && -n "$free_kb" ]] && ((need_kb + 1048576 > free_kb)); then
        print error "The audit trail needs about $(((need_kb + 2097151) / 1048576)) GB of free space, and only $((free_kb / 1048576)) GB is free. The audit trail was NOT restored."
        print info "Free up space, then run: ${resume}"
        return 2
    fi

    print info "Restoring the audit trail ($((need_kb / 1024)) MB). This can take a while."
    if ! as_web_user touch "$marker"; then
        print error "${marker} could not be written. The audit trail was NOT restored."
        return 2
    fi
    # The marker stops new archiving runs; the lock waits for one already
    # running (AuditBundleService::writeGuard holds it shared while it writes).
    # The lock goes when this shell exits or the descriptor is closed below.
    local lock="${lis_path}/var/.audit-trail.lock" lock_fd=""
    if command -v flock >/dev/null 2>&1; then
        own_inside "$lis_path" once var var/.audit-trail.lock
        as_web_user touch "$lock" 2>/dev/null || true
    fi
    if command -v flock >/dev/null 2>&1 && [ -f "$lock" ]; then
        # Opened for reading: root creates and changes nothing if it is a link.
        exec {lock_fd}<"$lock"
        if ! flock -n -x "$lock_fd"; then
            print info "Waiting for the audit trail archiving that is running now to finish."
            flock -x "$lock_fd"
        fi
    fi
    if ! $php_ok; then
        # No PHP to read the bundles with: copy it all.
        # --update: rsync renames each file into place only once it is whole, so
        # a file already here is complete, and it is replaced only by a newer copy.
        if ! audit_trail_send "$reader" "$source" "$target" --update --info=progress2; then
            print error "Copying the audit trail did not finish. To resume it, run: ${resume}"
            [[ -z "$lock_fd" ]] || exec {lock_fd}>&-
            return 2
        fi
    else
        # Planned even when nothing is here yet: the plan records what this
        # machine held before the first attempt, and an interrupted copy resumes
        # against that record. A sample is one file,
        # loose ({uid}.csv.zst or .csv.gz) or a member of a monthly bundle
        # ({YYYY-MM}.zip), and the reader takes a loose file before any bundle.
        # Copying file by file would let the backup's older copy of a sample win:
        # under another extension, as a loose file beside a bundle here, or as a
        # whole bundle replacing one that holds members the backup lacks. So
        # only samples this machine does not hold come back. A bundle is copied
        # whole when none of its samples is here, and otherwise only its other
        # members are written out as loose files, with their own dates, for the
        # next bundling pass to file again.
        # What must outlast an interruption is the record of the first attempt,
        # in var/. The rest is made again each time, in the reader's own folder.
        local planned=false
        if (
            set -o pipefail
            work="$(${read_as[@]+"${read_as[@]}"} mktemp -d)" || exit 1
            trap '${read_as[@]+"${read_as[@]}"} rm -rf "$work"' EXIT
            if ! as_web_user test -f "${plan}.held"; then
                as_web_user rm -f "${plan}.held.tmp" &&
                    audit_trail_plan_as web held "$target" | as_web_user tee "${plan}.held.tmp" >/dev/null &&
                    as_web_user mv "${plan}.held.tmp" "${plan}.held" || exit 1
            fi
            as_web_user cat "${plan}.held" | ${read_as[@]+"${read_as[@]}"} tee "${work}/plan.held" >/dev/null &&
                audit_trail_plan_as web held "$target" | ${read_as[@]+"${read_as[@]}"} tee "${work}/plan.now" >/dev/null &&
                audit_trail_plan_as "$reader" plan "$source" "${work}/plan" &&
                audit_trail_send "$reader" "$source" "$target" --update --from0 --files-from="${work}/plan" --info=progress2 &&
                audit_trail_plan_as "$reader" pick "$source" "${work}/plan" | audit_trail_plan_as web put "$target"
        ); then
            planned=true
        fi
        if ! $planned; then
            print error "Copying the audit trail did not finish. To resume it, run: ${resume}"
            [[ -z "$lock_fd" ]] || exec {lock_fd}>&-
            return 2
        fi
    fi
    as_web_user rm -f "$marker" "$plan" "${plan}.merge" "${plan}.held" "${plan}.held.tmp"
    [[ -z "$lock_fd" ]] || exec {lock_fd}>&-
    print success "Audit trail restored"
    return 0
}

# Adds to <target> each sample's history that only <source> holds, loose or
# bundled, under any extension. What <target> holds is never replaced, and
# <source> is left as it is. The web server account owns both folders and does
# the work, so a link it left there never gets root's rights.
audit_trail_add() { # audit_trail_add <source> <target>
    local source="$1" target="$2" need_kb free_kb
    local -a as_web=()
    [[ $EUID -ne 0 ]] || as_web=(runuser -u www-data --)
    need_kb="$(du -sk "$source" 2>/dev/null | awk 'NR == 1 && $1 ~ /^[0-9]+$/ {print $1}')"
    free_kb="$(df -Pk "$target" 2>/dev/null | awk 'NR == 2 && $4 ~ /^[0-9]+$/ {print $4}')"
    [[ -n "$need_kb" && -n "$free_kb" ]] && ((need_kb + 1048576 <= free_kb)) || return 1
    ${as_web[@]+"${as_web[@]}"} bash -c "$(declare -f audit_trail_plan)"'
        set -o pipefail
        cd / && work="$(mktemp -d)" || exit 1
        audit_trail_plan held "$2" >"${work}/plan.held" && cp "${work}/plan.held" "${work}/plan.now" &&
            audit_trail_plan plan "$1" "${work}/plan" &&
            rsync -rt --ignore-existing --from0 --files-from="${work}/plan" "$1/" "$2/" &&
            audit_trail_plan pick "$1" "${work}/plan" | audit_trail_plan put "$2"
        rc=$?
        rm -rf "$work"
        exit "$rc"' _ "$source" "$target"
}

audit_trail_plan_as() { # audit_trail_plan_as <root|web> <mode> [arguments...]
    local who="$1"
    shift
    if [ "$who" = web ]; then
        as_web_user bash -c "$(declare -f audit_trail_plan)"'
            audit_trail_plan "$@"' _ "$@"
    else
        audit_trail_plan "$@"
    fi
}

# No step reads the backup and also writes the installation, so each can run as
# the account that may do its part. Lists are NUL separated.
# held <target>:        prints the samples <target> holds, as <type>/<sample>,
#                       and its bundles, as <type>/@<name>.
# plan <source> <plan>: reads two such lists, <plan>.held (before the first
#                       attempt) and <plan>.now. Writes to <plan>, for rsync
#                       --files-from, the files of <source> that hold samples
#                       <target> did not, and to <plan>.merge the bundles to
#                       merge instead of copying.
# pick <source> <plan>: prints each sample of those bundles that <target> did
#                       not hold: path, date, size, then its bytes.
# put <target>:         writes what pick prints as loose files, with their dates.
audit_trail_plan() {
    php -- "$@" 3<&0 <<'PHP'
<?php
[, $mode, $src] = $argv;
$dst = $src;
$planFile = $argv[3] ?? '';
$fail = static function (string $why): never {
    file_put_contents('php://stderr', "$why\n");
    exit(1);
};
$isBundle = static fn (string $n): bool => preg_match('/^\d{4}-\d{2}\.zip$/', $n) === 1;
$sampleOf = static fn (string $n): ?string => preg_match('/^(.+)\.csv(\.zst|\.gz|\.zip)?$/', $n, $m) ? $m[1] : null;
$entries = static fn (string $dir): array => is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
$members = static function (string $zipPath) use ($sampleOf): ?array {
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
        return null;
    }
    $out = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (!str_contains($name, '/') && ($sample = $sampleOf($name)) !== null) {
            $out[$name] = $sample;
        }
    }
    $zip->close();
    return $out;
};
// The samples a folder holds, loose or bundled, under any extension.
$held = static function (string $dir) use ($entries, $isBundle, $sampleOf, $members): array {
    $have = [];
    foreach ($entries($dir) as $n) {
        if ($isBundle($n)) {
            foreach ($members("$dir/$n") ?? [] as $sample) {
                $have[$sample] = true;
            }
        } elseif (($sample = $sampleOf($n)) !== null) {
            $have[$sample] = true;
        }
    }
    return $have;
};

$out = fopen('php://stdout', 'wb');
$say = static function (string $bytes) use ($out, $fail): void {
    if (fwrite($out, $bytes) !== strlen($bytes)) {
        $fail('Cannot pass on the audit trail');
    }
};
$readList = static function (string $file) use ($fail): array {
    $list = is_file($file) ? @file_get_contents($file) : false;
    return $list === false ? $fail("Cannot read the restore plan $file") : array_filter(explode("\0", $list));
};

if ($mode === 'held') {
    $have = [];
    foreach ($entries($dst) as $d) {
        foreach (is_dir("$dst/$d") ? $held("$dst/$d") : [] as $sample => $_) {
            $have[] = "$d/$sample";
        }
        foreach ($entries("$dst/$d") as $n) {
            if ($isBundle($n)) {
                $have[] = "$d/@$n";
            }
        }
    }
    $say(implode("\0", $have));
    exit(0);
}

if ($mode === 'put') {
    $in = fopen('php://fd/3', 'rb');
    $field = static function () use ($in, $fail): string {
        $text = '';
        while (($c = fgetc($in)) !== "\0") {
            $c === false && $fail('The audit trail from the backup ended too early');
            $text .= $c;
        }
        return $text;
    };
    while (($path = $field()) !== 'end') {
        [$mtime, $left] = [(int) $field(), (int) $field()];
        $sample = dirname($path) . '/' . $sampleOf(basename($path));
        // Archiving pauses while the restore marker exists, but a run that
        // started before it can still be writing. Whatever is here now wins.
        $there = false;
        foreach (['.csv.zst', '.csv.gz', '.csv.zip', '.csv'] as $ext) {
            $there = $there || file_exists("$dst/$sample$ext");
        }
        $part = "$dst/" . dirname($path) . '/.' . basename($path) . '.part';
        // Left by an attempt that was interrupted
        !$there && (is_link($part) || is_file($part)) && unlink($part);
        $file = $there ? null : @fopen($part, 'xb');
        $file === false && $fail("Cannot write $dst/$path");
        while ($left > 0) {
            $bytes = fread($in, min($left, 65536));
            if ($bytes === false || $bytes === '') {
                $fail('The audit trail from the backup ended too early');
            }
            $left -= strlen($bytes);
            if ($file !== null && fwrite($file, $bytes) !== strlen($bytes)) {
                $fail("Cannot write $dst/$path");
            }
        }
        if ($file === null) {
            continue;
        }
        // link() fails when the name exists, so a file written here meanwhile
        // is never replaced. rename() would replace it.
        if (!fclose($file) || !touch($part, $mtime) || (!@link($part, "$dst/$path") && !file_exists("$dst/$path"))) {
            $fail("Cannot write $dst/$path");
        }
        unlink($part);
    }
    exit(0);
}

// What the installation held before the first attempt copied anything. Nothing
// the restore writes may replace these. A resumed restore keeps the first
// attempt's record, because by then the target also holds the older copies that
// attempt brought in, and counting those as this machine's own would skip the
// newer ones still to come.
$orig = array_flip($readList("$planFile.held"));

if ($mode === 'plan') {
    $now = array_flip($readList("$planFile.now"));
    $list = fopen($planFile, 'wb');
    if ($list === false) {
        $fail("Cannot write the restore plan $planFile");
    }
    // fclose() succeeds after a short write, so each write is checked itself.
    $listOk = true;
    $put = static function (string $entry) use ($list, &$listOk): void {
        $listOk = $listOk && fwrite($list, $entry) === strlen($entry);
    };
    $merge = [];
    foreach ($entries($src) as $d) {
        if (!is_dir("$src/$d")) {
            $put("$d\0");
            continue;
        }
        foreach ($entries("$src/$d") as $n) {
            $path = "$d/$n";
            if (is_dir("$src/$path")) {
                $put("$path\0");
            } elseif ($isBundle($n)) {
                $inside = $members("$src/$path");
                if ($inside === null) {
                    $fail("Cannot read $src/$path");
                }
                // A bundle already here that this machine did not have is one an
                // earlier attempt copied, possibly from an older backup, so its
                // members are reconciled rather than the copy being skipped.
                $overlap = isset($orig["$d/@$n"]) || isset($now["$d/@$n"]);
                foreach ($inside as $sample) {
                    $overlap = $overlap || isset($orig["$d/$sample"]);
                }
                if ($overlap) {
                    $merge[] = $path;
                } else {
                    $put("$path\0");
                }
            } elseif (($sample = $sampleOf($n)) === null || !isset($orig["$d/$sample"])) {
                $put("$path\0");
            }
        }
    }
    // An unwritten list would read back as "nothing to merge" and pass for
    // success, so every write is checked.
    $mergeData = implode("\0", $merge);
    if (!$listOk || !fflush($list) || !fclose($list)
        || file_put_contents("$planFile.merge", $mergeData) !== strlen($mergeData)) {
        $fail("Cannot write the restore plan beside $planFile");
    }
    exit(0);
}

$merge = $readList("$planFile.merge");
// Which copy of each sample the backup itself would read, by the reader's own
// order (AuditTrailService::findAuditFile, AuditBundleService::readSample): a
// loose file first, then the newest bundle, .csv.zst before .csv.gz inside it.
// Only that copy is written out. An older member would otherwise become a loose
// file and hide the newer copy the backup holds.
$winner = [];
foreach (array_unique(array_map('dirname', $merge)) as $d) {
    $bundles = [];
    foreach ($entries("$src/$d") as $n) {
        if ($isBundle($n)) {
            $bundles[] = $n;
        } elseif (($sample = $sampleOf($n)) !== null) {
            $winner[$d][$sample] = 'loose';
        }
    }
    rsort($bundles, SORT_STRING);
    foreach ($bundles as $n) {
        foreach ($members("$src/$d/$n") ?? [] as $name => $sample) {
            $current = $winner[$d][$sample] ?? null;
            if ($current === null || (is_array($current) && $current[0] === $n && str_ends_with($name, '.csv.zst'))) {
                $winner[$d][$sample] = [$n, $name];
            }
        }
    }
}
foreach ($merge as $path) {
    $d = dirname($path);
    $n = basename($path);
    $zip = new ZipArchive();
    if ($zip->open("$src/$path", ZipArchive::RDONLY) !== true) {
        $fail("Cannot read $src/$path");
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = (string) ($stat['name'] ?? '');
        $sample = str_contains($name, '/') ? null : $sampleOf($name);
        if ($sample === null || isset($orig["$d/$sample"]) || ($winner[$d][$sample] ?? null) !== [$n, $name]) {
            continue;
        }
        $in = $zip->getStream($name);
        $in === false && $fail("Cannot read $name in $src/$path");
        $say("$d/$name\0" . (int) $stat['mtime'] . "\0" . (int) $stat['size'] . "\0");
        for ($sent = 0; !feof($in); $sent += strlen($bytes)) {
            $bytes = (string) fread($in, 65536);
            $say($bytes);
        }
        fclose($in);
        $sent === (int) $stat['size'] || $fail("Cannot read $name in $src/$path");
    }
    $zip->close();
}
// Its absence tells put that something is missing.
$say("end\0");
exit(0);
PHP
}

# Repair a database password that was HTML-escaped on its way into the config.
#
# The app's input sanitizer is an HTML purifier, and until this was fixed it ran
# over the setup form's database fields too: a password of mko)(*&^ was written
# to config.production.php as mko)(*&amp;^. Every connection from that instance
# then fails with access denied, which surfaces as "database not reachable" and
# blocks upgrades on a machine that is otherwise fine.
#
# Only rewrites the file when the escaped password fails AND the decoded one is
# proven to work, so it cannot make a working instance worse. Returns 0 if it
# repaired the config.
repair_html_escaped_db_password() {
    local config_file="$1"
    local current decoded user host port db_name backup

    [ -f "$config_file" ] || return 1
    command -v mysql >/dev/null 2>&1 || return 1

    current="$(extract_mysql_password_from_config "$config_file" 2>/dev/null || true)"
    [ -n "$current" ] || return 1

    case "$current" in
        *"&amp;"* | *"&lt;"* | *"&gt;"* | *"&quot;"* | *"&#039;"* | *"&#39;"*) ;;
        *) return 1 ;;
    esac

    decoded="$(php -r 'echo html_entity_decode($argv[1], ENT_QUOTES | ENT_HTML5, "UTF-8");' "$current" 2>/dev/null || true)"
    [ -n "$decoded" ] || return 1
    [ "$decoded" != "$current" ] || return 1

    user="$(extract_config_value "$config_file" "database.username" || true)"
    host="$(extract_config_value "$config_file" "database.host" || true)"
    port="$(extract_config_value "$config_file" "database.port" || true)"
    db_name="$(extract_config_value "$config_file" "database.db" || true)"
    [ -n "$user" ] || user="root"
    [ -n "$host" ] || host="localhost"
    [ -n "$port" ] || port="3306"

    # Both probes below ask "does this exact password work". They have to be the
    # only source of one, and --no-defaults is what makes them so.
    #
    # MySQL reads option files before anything handed to it, and the precedence
    # between the three ways to supply a password is command line > option file >
    # environment. These pass it in MYSQL_PWD, the weakest of the three, and
    # setup_mysql_config() writes /root/.my.cnf on every machine this runs on. So
    # without the flag both probes silently test that file's password instead of
    # the two being compared, and the answer is the same for both: either the
    # stored password appears to work and the repair is skipped as unnecessary,
    # or the decoded one appears to fail and it is skipped as unproven. This
    # function could not repair anything on the machines it was written for.
    #
    # It must be the first argument or MySQL ignores it without saying so.
    # Unconditional here, unlike elsewhere: both passwords are non-empty by the
    # checks above, so there is never a case where the option file is the
    # intended source.

    # The stored password must actually be broken...
    if MYSQL_PWD="$current" mysql --no-defaults -u "$user" -h "$host" -P "$port" ${db_name:+"$db_name"} -e "SELECT 1" >/dev/null 2>&1; then
        return 1
    fi
    # ...and the decoded one must actually work.
    if ! MYSQL_PWD="$decoded" mysql --no-defaults -u "$user" -h "$host" -P "$port" ${db_name:+"$db_name"} -e "SELECT 1" >/dev/null 2>&1; then
        return 1
    fi

    backup="${config_file}.bak.$(date +%Y%m%d%H%M%S)"
    hand_over_config "$config_file"
    as_web_user cp "$config_file" "$backup" || return 1

    local escaped
    escaped="$(escape_php_string_for_sed "$decoded")"
    as_web_user sed -i "s|\$systemConfig\['database'\]\['password'\][[:space:]]*=.*|\$systemConfig['database']['password'] = '$escaped';|" "$config_file"

    # Verify the file still parses and now holds the working password, or put it back.
    if [ "$(extract_mysql_password_from_config "$config_file" 2>/dev/null || true)" != "$decoded" ]; then
        as_web_user cp "$backup" "$config_file"
        print warning "Could not rewrite the database password in ${config_file}; restored the original."
        return 1
    fi

    print success "Repaired an HTML-escaped database password in ${config_file} (backup: ${backup})."
    print info "  The stored password contained &amp; and similar entities, which MySQL rejected."
    log_action "repair_html_escaped_db_password: fixed ${config_file}"
    return 0
}

# Log action to log file
log_action() {
    local message=$1
    local logfile="${log_file:-/tmp/intelis-$(date +'%Y%m%d').log}"

    # Rotate if larger than 10MB
    if [ -f "$logfile" ] && [ $(stat -c %s "$logfile") -gt 10485760 ]; then
        mv "$logfile" "${logfile}.old"
    fi

    echo "$(date +'%Y-%m-%d %H:%M:%S') - $message" >>"$logfile"
}

# Helper for idempotent file writing
write_if_different() {
    local target="$1"
    local tmp
    tmp="$(mktemp)"
    cat >"$tmp"
    if [[ -f "$target" ]] && cmp -s "$tmp" "$target"; then
        rm -f "$tmp"
        return 1  # unchanged
    fi
    install -D -m 0644 "$tmp" "$target"
    rm -f "$tmp"
    return 0  # written/changed
}

# List active Intelis monitoring timers
list_timers() {
    print header "Intelis System Timers"

    local timers_found=false

    # Get timer info and filter for our timers
    while IFS= read -r line; do
        if [[ "$line" =~ (service-guard|resource-monitor|intelis) ]]; then
            echo "$line"
            timers_found=true
        fi
    done < <(systemctl list-timers --no-pager)

    if [[ "$timers_found" == "false" ]]; then
        print warning "No Intelis monitoring timers found"
    fi

    echo
    print info "To check logs: journalctl -u <service-name> -f"
    print info "To check status: systemctl status <timer-name>"
}


# Remove timer and service by name
remove_timer() {
    local timer_name="$1"

    if [[ -z "$timer_name" ]]; then
        print error "Usage: remove_timer <timer-name>"
        print info "Example: remove_timer intelis-vlsm"
        return 1
    fi

    print info "Removing ${timer_name} timer..."

    systemctl disable --now "${timer_name}.timer" 2>/dev/null || true
    rm -f "/etc/systemd/system/${timer_name}.timer"
    rm -f "/etc/systemd/system/${timer_name}.service"
    systemctl daemon-reload

    print success "${timer_name} timer removed"
}

# Remove all intelis timers
remove_all_intelis_timers() {
    print info "Removing all Intelis timers..."

    systemctl list-unit-files 'intelis*.timer' --no-legend \
    | awk '{print $1}' | xargs -r systemctl disable --now 2>/dev/null || true
    find /etc/systemd/system -maxdepth 1 \( -name 'intelis*.timer' -o -name 'intelis*.service' \) -type f -exec rm -f {} +

    systemctl daemon-reload

    print success "All Intelis timers removed"
}

# Remove all monitoring timers (guard + resource-monitor only)
remove_all_monitoring() {
    print info "Removing all monitoring timers..."

    for timer in service-guard resource-monitor; do
        systemctl disable --now "${timer}.timer" 2>/dev/null || true
        rm -f "/etc/systemd/system/${timer}.timer" "/etc/systemd/system/${timer}.service"
    done

    systemctl daemon-reload

    print success "All monitoring timers removed"
}





# Setup Intelis cron job (classic crontab, idempotent)
# chown_app_tree — give www-data ownership of the application tree, skipping
# the directories an upgrade never writes to.
#
# The plain `chown -R` this replaces walked the entire install: .git (which the
# ACL sweep prunes precisely because it is large and has nothing to do with the
# running application), vendor/ (already chowned right after the vendor sync)
# and var/audit-trail (one compressed CSV per sample, written only ever by the
# application itself). On a mature instance that was the longest single step of
# an upgrade, and all of it was repeating work already done.
chown_app_tree() {
    local lp="${1%/}"
    [ -d "$lp" ] || return 0

    # At idle I/O priority: every caller runs this in the background after the
    # site is already back up.
    local -a io_nice=(nice -n 10)
    command -v ionice >/dev/null 2>&1 && io_nice+=(ionice -c3)

    local -a heavy=()
    mapfile -t heavy < <(app_heavy_dirs "$lp")

    local -a prune=(-path "*/.git" -o -path "*/node_modules")
    local d
    for d in "${heavy[@]}"; do
        prune+=(-o -path "$d")
    done

    # only_inside checks where each file really is before it changes the owner.
    {
        "${io_nice[@]}" find "$lp" \
            \( "${prune[@]}" \) -prune \
            -o \( -type d -o -type f \) \( -not -user www-data -o -not -group www-data \) -print0
        # The pruned roots still need the right owner themselves; their contents
        # do not, and set_permissions has given them default ACLs so new entries
        # inherit access without anyone walking what is already there.
        for d in "${heavy[@]}"; do
            [ ! -d "$d" ] || printf '%s\0' "$d"
        done
    } | CPU_NICE="${io_nice[*]}" only_inside "$lp" own www-data 2>/dev/null || true

    own_audit_trail_files "$lp"
    return 0
}

# own_audit_trail_files — give www-data the audit-trail files it does not own.
#
# The nightly drain runs as root and wrote each file readable by root alone, so
# the Audit Trail page said a sample had no records when it had. A default ACL
# does not help: the file's own mode masks it. New files are written correctly;
# this repairs the ones already there, and any a restore brings back as root.
# It only looks at the owner, so once they are repaired it changes nothing.
#
# www-data can write these folders, so only_inside checks where each file really
# is. A hard link has no other place to check, so -links 1 leaves those alone.
own_audit_trail_files() {
    local lp="${1%/}"
    [ -d "${lp}/var/audit-trail" ] || return 0

    local CPU_NICE="nice -n 10" IO_NICE=""
    command -v ionice >/dev/null 2>&1 && IO_NICE="ionice -c3"
    $CPU_NICE $IO_NICE find "${lp}/var/audit-trail" -type f -links 1 ! -user www-data -print0 \
        | only_inside "$lp" own www-data 2>/dev/null || true
    return 0
}

# format_duration — seconds as something an operator can read at a glance.
#
# Upgrades range from seconds on a small instance to well over an hour on a big
# one, so a bare seconds count is either noise or arithmetic. Units are dropped
# once they are not needed rather than zero-padded through: "48s", "6m 12s",
# "1h 04m".
format_duration() {
    local total="${1:-0}"

    # Guard against a clock that moved backwards mid-run (NTP stepping the time
    # on a machine that has just come up is the realistic way this happens).
    [[ "$total" =~ ^[0-9]+$ ]] || total=0

    local h=$(( total / 3600 ))
    local m=$(( (total % 3600) / 60 ))
    local s=$(( total % 60 ))

    if [ "$h" -gt 0 ]; then
        printf '%dh %02dm' "$h" "$m"
    elif [ "$m" -gt 0 ]; then
        printf '%dm %02ds' "$m" "$s"
    else
        printf '%ds' "$s"
    fi
}

# wait_with_progress — block on background jobs, but visibly.
#
# `wait` is silent. On a big or slow instance the final permission pass can
# still be running when everything else is done, and the operator gets a line
# saying we are waiting followed by minutes of nothing — indistinguishable from
# a hang, on exactly the machines where it is most likely to be one.
#
# Not gum: `gum spin` takes a command to run, cannot poll jobs belonging to this
# shell, and shows a fixed title with no elapsed time — and the older machines
# where this wait is long are the least likely to have it installed. A counter
# ticking upward is the thing that answers "is it stuck?", so we print one.
#
# Falls back to a plain wait when stdout is not a terminal: a log full of
# carriage returns helps nobody.
# Returns 0 when every job finished, 2 when it gave up waiting — either because
# WAIT_PROGRESS_TIMEOUT elapsed or because the operator pressed Ctrl+C. In both
# of those cases the jobs are still running; the caller decides what that means
# for whatever it was going to do next.
#
# Giving up is the point. This is the last thing an upgrade does, on work that
# nobody is blocked on, and an operator watching a spinner tick past ten minutes
# has no way to tell it from a hang — so they interrupt, which used to take the
# half-finished ownership pass down with the script and skip the post-upgrade
# check entirely. Now the wait ends and the pass carries on.
#
# The jobs survive Ctrl+C only if the caller made them ignore SIGINT; a job in
# this shell's process group still gets the terminal's interrupt regardless of
# what happens here.
wait_with_progress() {
    local message="${1:-Working}"
    shift

    local pids=("$@")
    [ "${#pids[@]}" -gt 0 ] || return 0

    local timeout="${WAIT_PROGRESS_TIMEOUT:-0}"
    [[ "$timeout" =~ ^[0-9]+$ ]] || timeout=0

    local interrupted=false
    local previous_int_trap
    previous_int_trap="$(trap -p INT || true)"
    trap 'interrupted=true' INT

    local started frames='|/-\' i=0 alive elapsed rc=0 tty=false
    [ -t 1 ] && tty=true
    started=$(date +%s)

    while :; do
        alive=0
        for pid in "${pids[@]}"; do
            kill -0 "$pid" 2>/dev/null && alive=1
        done
        [ "$alive" -eq 0 ] && break

        elapsed=$(( $(date +%s) - started ))

        if [ "$interrupted" = true ]; then
            rc=2
            break
        fi
        if [ "$timeout" -gt 0 ] && [ "$elapsed" -ge "$timeout" ]; then
            rc=2
            break
        fi

        if [ "$tty" = true ]; then
            printf '\r  %s %s  %s' "${frames:$i:1}" "$message" "$(format_duration "$elapsed")"
            i=$(( (i + 1) % 4 ))
        fi
        sleep 0.5
    done

    # Clear the spinner line so whatever prints next starts clean.
    [ "$tty" = true ] && printf '\r\033[K'

    trap - INT
    [ -n "$previous_int_trap" ] && eval "$previous_int_trap"

    if [ "$rc" -eq 0 ]; then
        for pid in "${pids[@]}"; do wait "$pid" 2>/dev/null || true; done
    fi
    return "$rc"
}

# Phase timing within one instance.
#
# The run total says an upgrade took an hour and never which part of it did.
# These record wall clock between marks so the summary can name the step that
# actually cost the time, which is the difference between "the upgrade is slow"
# and something anyone can act on.
declare -A phase_seconds=()
declare -a phase_order=()
_phase_label=""
_phase_started=0

# Steps that happen once for the whole run, before any instance is touched --
# downloading and extracting the update package. They belong in the same table
# as the per-instance steps (the download is often the honest answer to "why
# was that slow"), but they are not owned by any one instance, so they are kept
# separately and printed once, at the top of the first instance's breakdown.
declare -A prelude_seconds=()
declare -a prelude_order=()
_prelude_reported=false

# Resets the per-instance steps only. The prelude is per run, and the loop
# calls this between instances.
phase_reset() {
    phase_seconds=()
    phase_order=()
    _phase_label=""
    _phase_started=0
}

# Record an already-measured whole-run step. Separate from phase_mark because
# these are timed around a single call rather than being marked off in sequence.
phase_record() {
    local label="$1" secs="${2:-0}"
    [ -n "$label" ] || return 0
    [[ "$secs" =~ ^[0-9]+$ ]] || secs=0
    if [ -z "${prelude_seconds[$label]:-}" ]; then
        prelude_order+=("$label")
        prelude_seconds["$label"]=0
    fi
    prelude_seconds["$label"]=$(( ${prelude_seconds[$label]} + secs ))
}

# Close the phase in progress, if any, and open one called $1. Called with no
# argument it only closes, which is how the last phase of a run is ended.
phase_mark() {
    if [ -n "$_phase_label" ]; then
        local elapsed=$(( $(date +%s) - _phase_started ))
        [ "$elapsed" -lt 0 ] && elapsed=0
        if [ -z "${phase_seconds[$_phase_label]:-}" ]; then
            phase_order+=("$_phase_label")
            phase_seconds["$_phase_label"]=0
        fi
        phase_seconds["$_phase_label"]=$(( ${phase_seconds[$_phase_label]} + elapsed ))
    fi

    _phase_label="${1:-}"
    _phase_started=$(date +%s)
}

# Print the breakdown, longest step called out.
#
# Silent when nothing was marked, so an instance that failed before the first
# mark says nothing rather than printing an empty table. An instance that
# failed part-way through prints what it got through, which is the half worth
# having.
phase_report() {
    phase_mark   # close whatever is still open

    # One table, prelude first: the reader wants the whole cost of the run in
    # front of them, not a download timing they have to go and find elsewhere.
    local -a labels=() values=()
    local label
    if [ "$_prelude_reported" != true ] && [ "${#prelude_order[@]}" -gt 0 ]; then
        for label in "${prelude_order[@]}"; do
            labels+=("$label")
            values+=("${prelude_seconds[$label]}")
        done
        _prelude_reported=true
    fi
    if [ "${#phase_order[@]}" -gt 0 ]; then
        for label in "${phase_order[@]}"; do
            labels+=("$label")
            values+=("${phase_seconds[$label]}")
        done
    fi

    [ "${#labels[@]}" -gt 0 ] || return 0

    local i longest_idx=-1 longest_secs=0 width=0
    for i in "${!labels[@]}"; do
        [ "${#labels[$i]}" -gt "$width" ] && width=${#labels[$i]}
        if [ "${values[$i]}" -gt "$longest_secs" ]; then
            longest_secs=${values[$i]}
            longest_idx=$i
        fi
    done

    print info "Where the time went:"
    for i in "${!labels[@]}"; do
        local note=""
        # Only worth pointing at when there is a spread to point at.
        if [ "$i" -eq "$longest_idx" ] && [ "$longest_secs" -ge 10 ]; then
            note="   <- longest"
        fi
        printf '    %-*s  %8s%s\n' \
            "$width" "${labels[$i]}" "$(format_duration "${values[$i]}")" "$note"
    done
}

# pause_cron / resume_cron — hold scheduled tasks across a window where the
# database is being altered.
#
# A marker file rather than a crontab edit, deliberately. Editing the crontab
# means an upgrade that dies at the wrong moment leaves the instance with its
# scheduled tasks switched off and nothing to say so; a marker cron.sh checks
# is inert on its own and expires after 30 minutes regardless of what happens
# to the process that wrote it.
#
# This only stops NEW runs from starting. A task already running keeps its
# transactions, which is fine: the point is to stop fresh ones piling in for
# the couple of minutes the DDL needs.
pause_cron() {
    local lis_path="$1"
    [ -n "$lis_path" ] || return 0

    own_inside "$lis_path" once var 2>/dev/null
    # shellcheck disable=SC2016
    if as_web_user sh -c 'mkdir -p "$1" && rm -f "$1/cron-paused" && : >"$1/cron-paused"' sh "${lis_path}/var" 2>/dev/null; then
        print info "Scheduled tasks paused for the database step."
    else
        # Not fatal. The window is short and the DDL now fails fast rather than
        # hanging, so an unpaused cron costs a retry at worst.
        print warning "Could not pause scheduled tasks; continuing."
    fi
}

resume_cron() {
    local lis_path="$1"
    [ -n "$lis_path" ] || return 0

    rm -f "${lis_path}/var/cron-paused" 2>/dev/null || true
}

setup_intelis_cron() {
    local lis_path="$1"
    local cron_job
    cron_job="$(intelis_cron_line "$lis_path")"

    # Without the script, the line would only fail every minute.
    if ! as_web_user test -x "${lis_path}/cron.sh" 2>/dev/null; then
        own_inside "$lis_path" once cron.sh 2>/dev/null
        as_web_user chmod +x "${lis_path}/cron.sh" 2>/dev/null
    fi
    if [ ! -f "${lis_path}/cron.sh" ] || [ ! -x "${lis_path}/cron.sh" ]; then
        print error "The scheduled tasks need ${lis_path}/cron.sh, which is missing or cannot be run."
        log_action "cron.sh is missing or cannot be run. Cron job for LIS not added."
        return 1
    fi

    # Root may have no crontab yet. Any other failure to read it stops here:
    # writing it back would delete root's other jobs.
    local current_crontab
    if ! current_crontab="$(crontab -l 2>&1)"; then
        case "$current_crontab" in
            "no crontab for "*) current_crontab="" ;;
            *)
                print error "Could not read root's crontab, so it was not changed."
                log_action "Could not read root's crontab. Cron job for LIS not added."
                return 1
                ;;
        esac
    fi
    local saved_crontab="$current_crontab"
    if ! current_crontab="$(crunz_lines_to_cron_sh "$lis_path" <<<"$saved_crontab")"; then
        print error "Could not prepare root's crontab, so it was not changed."
        log_action "Could not prepare root's crontab. Cron job for LIS not added."
        return 1
    fi
    if [ "$current_crontab" != "$saved_crontab" ]; then
        log_action "Lines in root's crontab that start crunz, before the change: $(grep 'crunz' <<<"$saved_crontab")"
    fi

    # Drop this install's own line, whether it runs the tasks as root as before,
    # is switched off with # or is spaced differently. Keep every other line.
    local other_lines
    if ! other_lines="$(
        printf '%s\n' "$current_crontab" | awk -v job="$cron_job" -v path="${lis_path%/}" \
            -v run=" && /usr/sbin/runuser -u www-data -- ./cron.sh" '{
            line = $0
            sub(/^[ \t]*#?[ \t]*/, "", line)
            gsub(/[ \t]+/, " ", line)
            sub(/ $/, "", line)
            command = line
            for (i = 0; i < 5; i++) sub(/^[^ ]+ /, "", command)
            command = command " "
            schedule = substr(line, 1, length(line) + 1 - length(command))
            sub(/ \/usr\/sbin\/runuser -u www-data -- \.\/cron\.sh/, " ./cron.sh", command)
            sub(/ \.\/cron\.sh>/, " ./cron.sh >", command)
            at = 0
            if (index(command, "cd " path " && ./cron.sh ") == 1) at = length("cd " path " && ./cron.sh ")
            if (index(command, "cd " path "/ && ./cron.sh ") == 1) at = length("cd " path "/ && ./cron.sh ")
            if (line == job) next
            if (!at) { print; next }
            # A line for another environment, as in "./cron.sh staging", stays, and so
            # does one that goes on with another command.
            rest = substr(command, at + 1)
            sub(/ $/, "", rest)
            if (rest ~ /^(production)? *([0-9]*>>? ?(&[0-9]|[^ ;&|]+) ?)*(#.*)?$/) next
            if ($0 ~ /^[ \t]*#/) { print; next }
            print schedule "cd " path run substr($0, index($0, "./cron.sh") + 9)
        }'
    )"; then
        print error "Could not prepare root's crontab, so it was not changed."
        log_action "Could not prepare root's crontab. Cron job for LIS not added."
        return 1
    fi

    # Nothing to change?
    local new_crontab="$cron_job"
    if awk -v job="$cron_job" 'index($0, job) == 1 && substr($0, length(job) + 1) ~ /^( +production)? *[0-9]*[>&;|]/ { found = 1 }
        END { exit !found }' <<<"$other_lines"; then
        # The line that goes on with another command runs the tasks already.
        new_crontab="$other_lines"
    elif [ -n "$other_lines" ]; then
        new_crontab="${other_lines}"$'\n'"${cron_job}"
    fi
    if [ "$new_crontab" = "$saved_crontab" ]; then
        print info "Cron job for LIS already active. Skipping."
        log_action "Cron job for LIS already active. Skipped."
        warn_second_scheduler "$lis_path"
        tasks_can_run_as_web_user "$lis_path" ||
            print warning "The scheduled tasks that need this fail until it is fixed."
        return 0
    fi

    # The tasks ran as root before, so root owns some of what they now write.
    hand_over_task_files "$lis_path"

    # Tasks that work today must work after the change. If www-data cannot do all
    # of it yet, a line that runs them as root may be the only one that works. The
    # crontab then stays as it is, and the next update tries again.
    if ! tasks_can_run_as_web_user "$lis_path"; then
        if grep -qvE '^$|runuser|sudo -u www-data' <<<"$(scheduler_lines "$lis_path" <<<"$saved_crontab")"; then
            print warning "The scheduled tasks keep running as root, as before, until this is fixed. The next update tries again."
            log_action "The scheduled tasks still run as root: www-data cannot do all they do."
            return 0
        fi
        print warning "The scheduled tasks that need this fail until it is fixed."
    fi

    # crontab refuses the whole file for one bad line, and then keeps the old one.
    if ! printf '%s\n' "$new_crontab" | crontab -; then
        print error "Could not add the scheduled tasks to root's crontab."
        log_action "Could not add the cron job for LIS to root's crontab."
        return 1
    fi

    print success "Cron job for LIS added/replaced in root's crontab."
    log_action "Cron job for LIS added/replaced in root's crontab."
    warn_second_scheduler "$lis_path"
}

# The lines of a crontab, given on stdin, that start this installation's scheduler.
# There must be one: with two, every task runs twice. A line for another
# environment, as in "./cron.sh staging", or for one task only is not counted.
scheduler_lines() { # scheduler_lines <install path>
    awk -v path="${1%/}" '/^[ \t]*#/ { next }
        {
            line = $0
            gsub(/[ \t]+/, " ", line)
            if (line ~ /cron\.sh [A-Za-z]/ && line !~ /cron\.sh production/) next
            if (line ~ /crunz schedule:run.* (-t|--task)/) next
            while (at = index(line, path)) {
                before = at > 1 ? substr(line, at - 1, 1) : " "
                line = substr(line, at + length(path))
                if (before !~ /[ "=(;&]/ && before != "\047") continue
                # Its own cron.sh or crunz, by the full path or from its folder
                rest = line " "
                if (rest ~ /^\/(\.\/)?(cron\.sh|vendor\/bin\/crunz schedule:run)[ "\047;&|<>)]/ ||
                    rest !~ /^\/?["\047]? ?[;&].* cd / && rest ~ /^\/?["\047]? ?[;&](.*[ "\047;&(])?(\.\/)?(cron\.sh|vendor\/bin\/crunz schedule:run)[ "\047;&|<>)]/) {
                    print
                    next
                }
            }
        }'
}

# Older installations start crunz itself, as root and without the pause that an
# update needs. If cron.sh is in the crontab too, the crunz line goes. If not, it
# becomes a cron.sh line. A command that follows on the line stays.
crunz_lines_to_cron_sh() { # crunz_lines_to_cron_sh <install path>, crontab on stdin
    local crontab_text has_cron_sh=0
    crontab_text="$(cat)"
    if grep -q 'cron\.sh' <<<"$(scheduler_lines "$1" <<<"$crontab_text")"; then
        has_cron_sh=1
    fi
    printf '%s\n' "$crontab_text" | awk -v path="${1%/}" -v has="$has_cron_sh" '
        BEGIN {
            for (i = 1; i <= length(path); i++) {
                c = substr(path, i, 1)
                p = p (c ~ /[A-Za-z0-9_\/-]/ ? c : "[" c "]")
            }
            php = "([^ \t]*php[0-9.]*[ \t]+)?"
            crunz = "vendor/bin/crunz[ \t]+schedule:run"
            start = "(cd[ \t]+" p "/?[ \t]*&&[ \t]*" php "([.]/)?" crunz "|" php p "/" crunz ")"
        }
        /^[ \t]*#/ || !match($0, start) { print; next }
        {
            schedule = substr($0, 1, RSTART - 1)
            rest = substr($0, RSTART + RLENGTH)
            from_folder = substr($0, RSTART, 2) == "cd"
            # cron.sh takes no options. These change only what crunz prints.
            while (match(rest, /^[ \t]+(-[vqn]+|--(verbose|quiet|ansi|no-ansi|no-interaction))([ \t]|$)/)) {
                rest = substr(rest, RSTART + RLENGTH - (substr(rest, RLENGTH, 1) ~ /[ \t]/))
            }
            # Another option, such as --task, does something else: that line stays
            if (rest ~ /^[ \t]+[^ \t0-9<>;&|#]/) { print; next }
            # Only the five time fields may come before it
            if (split(schedule, fields, " ") != 5 || schedule !~ /[ \t]$/ || rest !~ /^([ \t>;&|]|$)/) { print; next }
            alone = rest ~ /^[ \t]*([0-9]*>>?[ \t]*(&[0-9]|[^ \t;&|]+)[ \t]*)*(#.*)?$/
            if (alone && has) next
            # The next command may depend on the folder that cron starts in
            if (!alone && !from_folder) { print; next }
            print schedule "cd " path " && ./cron.sh" rest
            has = 1
        }'
}

# Name every line that starts the scheduler, when more than one is left. A line
# somebody wrote in another form is theirs to change.
warn_second_scheduler() { # warn_second_scheduler <install path>
    local root_lines web_lines task_lines
    # An account without a crontab makes crontab fail, which must not stop an update
    root_lines="$(scheduler_lines "$1" <<<"$(crontab -l 2>/dev/null || true)")"
    web_lines="$(scheduler_lines "$1" <<<"$(crontab -u www-data -l 2>/dev/null || true)")"
    task_lines="$(root_task_lines "$1" <<<"$(crontab -l 2>/dev/null || true)" | grep -E 'schedule:run.* (-t|--task)' || true)"
    if [ -n "$task_lines" ]; then
        print warning "This line in root's crontab runs a task as root. Run it as www-data instead:"$'\n'"${task_lines}"
        log_action "Root's crontab runs a task as root: ${task_lines}"
    fi
    [ "$(printf '%s\n%s\n' "$root_lines" "$web_lines" | grep -c .)" -gt 1 ] || return 0
    print warning "More than one line starts the scheduled tasks of ${1%/}, so every task runs more than once."
    print warning "Keep the line with ./cron.sh in root's crontab and remove the others:"
    [ -z "$root_lines" ] || print warning "In sudo crontab -e:"$'\n'"${root_lines}"
    [ -z "$web_lines" ] || print warning "In sudo crontab -u www-data -e:"$'\n'"${web_lines}"
    log_action "More than one line starts the scheduled tasks of ${1%/}."
}

# The lines of a crontab, given on stdin, that run this installation's tasks as root.
root_task_lines() { # root_task_lines <install path>
    awk -v path="${1%/}" '/^[ \t]*#/ || !/cron\.sh|crunz/ || /runuser|sudo -u www-data/ { next }
        { line = $0; gsub(/\t/, " ", line) }
        index(line, path "/") || index(line, path " ") { print }'
}

# Root's crontab line for an installation's scheduled tasks. www-data can write
# the installation, so the tasks run as www-data: root would run whatever
# www-data put there. cron's PATH has no /usr/sbin, where runuser is.
intelis_cron_line() { # intelis_cron_line <install path>
    printf '* * * * * cd %s && /usr/sbin/runuser -u www-data -- ./cron.sh\n' "$1"
}

# Give www-data what a run as root left behind in the folders the scheduled
# tasks write to. What www-data owns already is only looked at. var/audit-trail
# and var/track-api can hold millions of files, so intelis-refresh does those,
# once and in the background (hand_over_large_trees). With "quick", for the hourly
# pass, var/cache and backups are left out as well: they take long to walk.
hand_over_task_files() { # hand_over_task_files <install path> [quick]
    local root="${1%/}" d
    local -a folders=(var configs public/temporary backups)
    local -a skip=(-path "${root}/var/audit-trail" -o -path "${root}/var/track-api")
    if [ "${2:-}" = quick ]; then
        folders=(var configs public/temporary)
        skip+=(-o -path "${root}/var/cache")
    fi
    for d in "${folders[@]}"; do
        [ -d "${root}/${d}" ] || continue
        find "${root}/${d}" \( "${skip[@]}" \) -prune \
            -o \( -type d -o -type f \) -not -user www-data -print0 2>/dev/null
    done | only_inside "$root" own www-data || true
}

# Then also what a task started as root before the update still wrote after it.
hand_over_large_trees() { # hand_over_large_trees <install path>
    local root="${1%/}" done_file d
    done_file="/var/lib/intelis-refresh/$(printf '%s' "$root" | sha256sum | cut -c1-32)"
    [ -e "$done_file" ] && return 0
    local -a slow=(nice -n 10)
    command -v ionice >/dev/null 2>&1 && slow+=(ionice -c3)
    # A folder that could not be read is tried again at the next pass.
    (
        set -o pipefail
        {
            missed=0
            for d in var/audit-trail var/track-api var/cache backups; do
                [ -d "${root}/${d}" ] || continue
                "${slow[@]}" find "${root}/${d}" -ignore_readdir_race \( -type d -o -type f \) \
                    -not -user www-data -print0 2>/dev/null || missed=1
            done
            exit "$missed"
        } | CPU_NICE="${slow[*]}" only_inside "$root" own www-data
    ) || return 0
    mkdir -p "${done_file%/*}" && : >"$done_file"
}

# Let www-data use the Interface Tool's own database, when the installation reads
# results from it. The tool keeps it in the operator's home folder. SQLite needs
# to write next to the file even to read it, and the import marks each result as
# taken. The default entries give the files SQLite makes there to both accounts.
#
# The path comes from a file www-data can write. So only the tool's own path in a
# home folder counts, and only_inside keeps to that home folder. A tool that runs
# as root is left out: whoever can write its folder could become root. For that,
# the operator decides in interface setup.
#
#   share_interface_db <install path> [again]
#
# With "again", only where access was given before: the tool makes a new file
# when its database is deleted.
share_interface_db() {
    local config ok=0
    # One configuration per environment
    for config in "${1%/}"/configs/config.*.php; do
        grep -qs sqlite3Path "$config" || continue
        share_interface_db_of "$config" "${2:-}" || ok=1
    done
    return "$ok"
}
share_interface_db_of() { # share_interface_db_of <configuration file> [again]
    local again="${2:-}" db dir home owner
    db="$(cd / && timeout 20 runuser -u www-data -- php -r '
        error_reporting(0);
        if (!is_readable($argv[1])) exit(1);
        $config = include $argv[1];
        $tool = is_array($config) ? ($config["interfacing"] ?? []) : [];
        echo empty($tool["enabled"]) ? "" : ($tool["sqlite3Path"] ?? "");
    ' "$1" 2>/dev/null)" || {
        [ -n "$again" ] || print warning "www-data cannot read ${1}."
        return 1
    }
    [ -n "$db" ] && [[ "$db" != *[[:cntrl:]]* ]] || return 0
    # Root could not read a file that is not there either.
    [ -e "$db" ] || return 0
    interface_db_usable "$db" && return 0

    if command -v setfacl >/dev/null 2>&1 && [[ "$db" =~ ^(/home/[^/]+)/\.config/vlsm-interfacing/interface\.db$ ]] &&
        [ -f "$db" ] && [ "$(readlink -f "$db" 2>/dev/null)" = "$db" ] &&
        ! stat -c %U "$db" "${db%/*}" | grep -qx root; then
        home="${BASH_REMATCH[1]}"
        dir="${db%/*}"
        if [ -n "$again" ] && ! getfacl -p "$dir" 2>/dev/null | grep -q '^default:user:www-data:'; then
            return 0
        fi
        owner="$(stat -c %U "$home")"
        # The files first: with the folder, www-data can replace them.
        printf '%s\0' "$db" "${db}-wal" "${db}-shm" |
            only_inside "$home" acl "u:www-data:rw,u:${owner}:rw" 2>/dev/null
        printf '%s\0' "$dir" |
            only_inside "$home" acl "u:www-data:rwx,d:u:www-data:rw,d:u:${owner}:rw" 2>/dev/null
        printf '%s\0' "$home" "$home/.config" | only_inside "$home" acl "u:www-data:x" 2>/dev/null
        if interface_db_usable "$db"; then
            log_action "Gave www-data access to the Interface Tool's database at ${db}."
            return 0
        fi
    fi
    [ -n "$again" ] && return 0
    print warning "www-data cannot use the Interface Tool's database at ${db}. Run: sudo intelis interface setup"
    log_action "www-data cannot use the Interface Tool's database at ${db}."
    return 1
}

# True when www-data can write the database, its folder, and the two files
# SQLite keeps next to it while the tool is open.
interface_db_usable() { # interface_db_usable <database file>
    # shellcheck disable=SC2016
    (cd / && runuser -u www-data -- sh -c '
        [ -r "$1" ] && [ -w "$1" ] && [ -w "$(dirname "$1")" ] || exit 1
        for f in "$1-wal" "$1-shm"; do [ ! -e "$f" ] || { [ -r "$f" ] && [ -w "$f" ]; } || exit 1; done
    ' sh "$1") 2>/dev/null
}

# Name each folder the scheduled tasks write to and www-data cannot. Usually none:
# hand_over_task_files leaves out a folder that is a link to another disk.
task_folders_writable() { # task_folders_writable <install path>
    local root="${1%/}" folder top target ok=0
    for folder in "$root"/{var,var/*,var/remote-commands/*,public/temporary,configs,backups,backups/*}; do
        [ -d "$folder" ] || continue
        (cd / && runuser -u www-data -- test -w "$folder") 2>/dev/null && continue
        ok=1
        print warning "www-data cannot write to ${folder}."
        # www-data can make a link itself, so only root's own link is trusted, and
        # only where that link itself points.
        top="$folder"
        while [ ! -L "$top" ] && [[ "${top#"$root"/}" == */* ]]; do top="${top%/*}"; done
        target="$(readlink "$top" 2>/dev/null)"
        if [[ "$target" == /* ]] && [ "$(stat -c %U "$top")" = root ]; then
            print warning "  Run: sudo chown -R www-data:www-data $(printf '%q' "$target")"
        else
            print warning "  Make that folder writable for www-data."
        fi
        log_action "www-data cannot write to ${folder}."
    done
    return "$ok"
}

# Can the scheduled tasks do as www-data all they do as root? Says what is in the way.
tasks_can_run_as_web_user() { # tasks_can_run_as_web_user <install path>
    local root="${1%/}" ok=0
    if ! (cd "$root" && /usr/sbin/runuser -u www-data -- sh -c 'test -x ./cron.sh && test -x vendor/bin/crunz && php -v') >/dev/null 2>&1; then
        print warning "www-data cannot start ${root}/cron.sh."
        log_action "www-data cannot start ${root}/cron.sh."
        ok=1
    fi
    if [ -f "${root}/configs/config.production.php" ] &&
        ! (cd / && runuser -u www-data -- test -r "${root}/configs/config.production.php") 2>/dev/null; then
        print warning "www-data cannot read ${root}/configs/config.production.php."
        ok=1
    fi
    task_folders_writable "$root" || ok=1
    share_interface_db "$root" || ok=1
    return "$ok"
}

# The last lines of a setup or update that could not set up the scheduled tasks.
# Everything else works, so nobody would notice until results stop syncing.
# Names the update, not the doctor: the doctor looks at one install per machine.
warn_scheduled_tasks_not_set_up() { # warn_scheduled_tasks_not_set_up <install path>
    print error "The scheduled tasks could not be set up for $1."
    print error "  Without them, sync with the central server, sample codes and backups do not run."
    print error "  Try again with: sudo intelis update -p $(printf '%q' "$1")"
    log_action "Finished without setting up the scheduled tasks for $1"
}



ensure_path() {
    case ":$PATH:" in
        *":/usr/local/bin:"*) ;; # already present
        *) export PATH="/usr/local/bin:$PATH" ;;
    esac
}


# Install switch-php, or replace it with the current copy. A copy left from an
# older run keeps its old fixes and, before the PHP-FPM switch existed, read
# --fpm as "also install php-fpm". The new copy replaces the old one only
# when it downloads whole and parses, so an offline server keeps the one it
# has.
ensure_switch_php() {
    local target="/usr/local/bin/switch-php" tmp
    tmp="$(mktemp /usr/local/bin/.switch-php.XXXXXX)" || tmp=""
    if [ -n "$tmp" ] &&
        download_file "$tmp" "https://raw.githubusercontent.com/deforay/utility-scripts/master/php/switch-php" "Downloading switch-php..." >/dev/null 2>&1 &&
        [ -s "$tmp" ] && head -n 1 "$tmp" | grep -q '^#!/bin/bash' && bash -n "$tmp" 2>/dev/null; then
        chmod 0755 "$tmp" && mv -f "$tmp" "$target"
        return 0
    fi
    [ -n "$tmp" ] && rm -f "$tmp"
    if command -v switch-php >/dev/null 2>&1; then
        print warning "Could not download the current switch-php. Using the one already installed."
        return 0
    fi
    print error "switch-php is not installed and could not be downloaded."
    return 1
}

# True when the installed switch-php can move Apache to PHP-FPM itself.
# Copies older than that read --fpm as "also install php-fpm" and leave
# Apache on mod_php.
switch_php_supports_fpm() {
    local bin
    bin="$(command -v switch-php 2>/dev/null)" || return 1
    grep -q 'switch_apache_to_fpm' "$bin" 2>/dev/null
}


# Writable COMPOSER_HOME for www-data. The www-data passwd home (/var/www) is
# root-owned and not writable by www-data, and bare `sudo -u www-data` leaves
# HOME=/root (also unwritable), so composer otherwise runs cache-less, re-
# downloads every package each run, and emits "Cannot create cache directory"
# warnings. A dedicated www-data-owned home gives a shared, persistent package
# cache across all instances in a run.
WWW_DATA_COMPOSER_HOME="${WWW_DATA_COMPOSER_HOME:-/var/www/.composer}"

# Run composer as www-data with that writable COMPOSER_HOME. The mkdir/chown is
# idempotent and self-heals if the dir is missing or mis-owned. Use this for
# EVERY composer invocation that must run as www-data (setup.sh + upgrade.sh).
wwwdata_composer() {
    mkdir -p "$WWW_DATA_COMPOSER_HOME" 2>/dev/null || true
    chown www-data:www-data "$WWW_DATA_COMPOSER_HOME" 2>/dev/null || true
    ensure_composer_runnable_by_wwwdata
    sudo -u www-data env COMPOSER_HOME="$WWW_DATA_COMPOSER_HOME" composer "$@"
}

# Composer is a phar: www-data needs read AND execute on it. On a machine whose
# root umask is 077 (hardened images), `curl -o composer && chmod +x composer`
# leaves it 0700, so every `sudo -u www-data composer` dies with
# "env: 'composer': Permission denied" (exit 126). Make it 0755 once per run.
COMPOSER_WWWDATA_CHECKED=false
ensure_composer_runnable_by_wwwdata() {
    [ "$COMPOSER_WWWDATA_CHECKED" = true ] && return 0
    COMPOSER_WWWDATA_CHECKED=true

    local bin
    bin="$(sudo -u www-data sh -c 'command -v composer' 2>/dev/null)" || bin=""
    [ -n "$bin" ] || bin="$(command -v composer 2>/dev/null)" || return 0
    bin="$(readlink -f "$bin" 2>/dev/null || echo "$bin")"
    [ -f "$bin" ] || return 0

    if ! sudo -u www-data test -r "$bin" -a -x "$bin"; then
        print warning "Composer at ${bin} is not runnable by www-data; setting mode 0755."
        chmod 0755 "$bin" || print error "Could not chmod ${bin}; run: sudo chmod 0755 ${bin}"
    fi
}

# True when the Composer at <path> starts. A file that exists is not enough: a
# download cut short leaves a composer.phar with a broken signature, which PHP
# refuses with "PharException ... has a broken signature" the first time setup
# runs it.
composer_starts() { # composer_starts <path>
    [ -x "$1" ] && COMPOSER_ALLOW_SUPERUSER=1 "$1" --version --no-ansi --no-interaction >/dev/null 2>&1
}

# Install Composer into /usr/local/bin from getcomposer.org, checking the
# installer against its published signature first.
install_composer_verified() {
    local sig installer actual
    sig="$(curl -fsSL --proto =https https://composer.github.io/installer.sig)" || {
        print error "Could not download the Composer installer signature. Check this machine's internet connection, then run the same command again."; return 1; }
    installer="$(mktemp)"
    curl -fsSL --proto =https --proto-redir =https https://getcomposer.org/installer -o "$installer" || {
        print error "Could not download the Composer installer. Check this machine's internet connection, then run the same command again."; rm -f "$installer"; return 1; }
    actual="$(php -r "echo hash_file('sha384', '${installer}');")"
    if [ "$sig" != "$actual" ]; then
        print error "The Composer installer does not match its signature, so it was not run. Run the same command again."
        rm -f "$installer"; return 1
    fi
    php "$installer" --no-ansi --quiet --install-dir=/usr/local/bin --filename=composer || {
        print error "Composer installation failed."; rm -f "$installer"; return 1; }
    rm -f "$installer"
    chmod 0755 /usr/local/bin/composer 2>/dev/null || true
}

ensure_composer() {
    ensure_path

    local found
    found="$(command -v composer 2>/dev/null || true)"
    if [ -n "$found" ]; then
        if composer_starts "$found"; then
            echo "✓ Composer found: ${found}"
            export COMPOSER_ALLOW_SUPERUSER=1
            return 0
        fi
        # Damaged: replace it rather than let the composer step crash later.
        print warning "Composer at ${found} is damaged and does not start. Installing a fresh copy..."
        rm -f "$(readlink -f "$found")" "$found" /usr/local/bin/composer 2>/dev/null || true
        hash -r 2>/dev/null || true
        install_composer_verified || exit 1
    else
        echo "Composer not on PATH. Using switch-php to install it…"
        ensure_switch_php

        TARGET_PHP="${TARGET_PHP:-$(current_php_branch)}"
        switch-php "$TARGET_PHP"
        hash -r 2>/dev/null || true

        # Fallback: verified install if switch-php did not leave a working one.
        found="$(command -v composer 2>/dev/null || true)"
        if [ -z "$found" ] || ! composer_starts "$found"; then
            print warning "switch-php did not leave a working Composer. Installing a verified copy…"
            [ -n "$found" ] && rm -f "$(readlink -f "$found")" "$found" 2>/dev/null || true
            install_composer_verified || exit 1
        fi
    fi

    # Some cron environments miss /usr/local/bin on PATH, so link it from /usr/bin.
    if [ -x /usr/local/bin/composer ] && [ -w /usr/bin ]; then
        if [ ! -e /usr/bin/composer ] || [ "$(readlink -f /usr/bin/composer)" != "/usr/local/bin/composer" ]; then
            ln -sf /usr/local/bin/composer /usr/bin/composer
        fi
    fi
    hash -r 2>/dev/null || true

    found="$(command -v composer 2>/dev/null || true)"
    if [ -z "$found" ] || ! composer_starts "$found"; then
        print error "Composer still does not start after a fresh install. Check this machine's internet connection, then run the same command again."
        exit 1
    fi
    print success "Composer installed and working: ${found}"
    export COMPOSER_ALLOW_SUPERUSER=1
}

# --- Ensure OPcache is installed and enabled for the web PHP (don't rely on php -m) ---
# The web PHP is mod_php (the apache2 SAPI, desired_php_version, as always) or,
# where Apache runs PHP through PHP-FPM, the fpm SAPI of each branch it hands
# requests to. Each SAPI reads its own conf.d.
ensure_opcache() {
    local ver="${desired_php_version:-$(current_php_branch)}" target sapi pkg
    local -a targets=()

    if [ "$(php_web_handler)" = "fpm" ]; then
        while read -r target; do
            [ -n "$target" ] && targets+=("${target} fpm")
        done < <(php_fpm_branches)
    else
        targets+=("${ver} apache2")
    fi

    for target in "${targets[@]}"; do
        ver="${target% *}"
        sapi="${target#* }"
        pkg="php${ver}-opcache"
        # From PHP 8.5 OPcache is built in and on: there is no package to
        # install and no opcache.ini to enable.
        if dpkg --compare-versions "$ver" ge 8.5; then
            print success "OPcache is built into PHP ${ver} (${sapi})."
            continue
        fi
        if ls /etc/php/"${ver}"/"${sapi}"/conf.d/*opcache.ini >/dev/null 2>&1 &&
            dpkg-query -W -f='${Status}\n' "$pkg" 2>/dev/null | grep -q "install ok installed"; then
            print success "OPcache already installed and enabled for PHP ${ver} (${sapi}); skipping."
            continue
        fi

        if ! dpkg-query -W -f='${Status}\n' "$pkg" 2>/dev/null | grep -q "install ok installed"; then
            print info "Installing OPcache for PHP ${ver}…"
            apt-get update -y
            apt-get install -y "$pkg" || true
        fi

        if ! ls /etc/php/"${ver}"/"${sapi}"/conf.d/*opcache.ini >/dev/null 2>&1; then
            print info "Enabling OPcache for PHP ${ver} (${sapi})…"
            phpenmod -v "$ver" -s "$sapi" opcache 2>/dev/null || phpenmod opcache 2>/dev/null || true
        fi

        print success "OPcache is ready for PHP ${ver} (${sapi})."
    done
}


# Quote a value for a MySQL option file such as /root/.my.cnf.
#
# Unquoted, MySQL reads # as the start of a comment, so password=Root#Pass123
# is read as "Root" and every later login fails with "Access denied". Inside
# quotes MySQL unescapes \\ and \", which this escapes. Tested against MySQL 8
# with #, spaces, =, both quote kinds, backslashes, $ and a backtick.
mysql_cnf_quote() {
    local v="$1"
    v="${v//\\/\\\\}"
    if [[ "$v" == *\"* && "$v" != *\'* ]]; then
        printf "'%s'" "$v"
    else
        v="${v//\"/\\\"}"
        printf '"%s"' "$v"
    fi
}

# Print the [client] password from a MySQL option file, read the way MySQL
# reads it: quotes removed, escapes undone, comments dropped. awk on "=" breaks
# on a password that holds =, #, a quote or a backslash.
#
# my_print_defaults is MySQL's own parser. Before MySQL is installed it does
# not exist, so the fallback decodes the value with the same rules: a quoted
# value ends at its closing quote, an unquoted one at #, and \b \t \n \r \s \\
# and an escaped quote are undone.
mysql_cnf_password() {
    local file="${1:-$HOME/.my.cnf}"
    [ -r "$file" ] || return 1
    if command -v my_print_defaults >/dev/null 2>&1; then
        my_print_defaults --defaults-file="$file" -s client | sed -n 's/^--password=//p' | tail -n 1
        return 0
    fi
    local raw
    raw="$(awk '
        /^[[:space:]]*\[/ { in_client = ($0 ~ /^[[:space:]]*\[client\][[:space:]]*$/); next }
        in_client && /^[[:space:]]*password[[:space:]]*=/ { v = $0; sub(/^[^=]*=[[:space:]]*/, "", v); last = v }
        END { if (last != "") print last }
    ' "$file")"
    [ -n "$raw" ] || return 0
    _mysql_cnf_decode_value "$raw"
}

_mysql_cnf_decode_value() {
    local v="$1" out="" c q=""
    case "${v:0:1}" in
        \"|\') q="${v:0:1}"; v="${v:1}" ;;
    esac
    while [ -n "$v" ]; do
        c="${v:0:1}"; v="${v:1}"
        if [ "$c" = "\\" ] && [ -n "$v" ]; then
            c="${v:0:1}"; v="${v:1}"
            case "$c" in
                b) c=$'\b' ;; t) c=$'\t' ;; n) c=$'\n' ;; r) c=$'\r' ;; s) c=' ' ;;
                \\|\"|\') ;;
                *) c="\\$c" ;;
            esac
        elif [ -n "$q" ] && [ "$c" = "$q" ]; then
            break
        elif [ -z "$q" ] && [ "$c" = "#" ]; then
            break
        fi
        out+="$c"
    done
    # An unquoted value loses the spaces before a comment or the line end.
    [ -z "$q" ] && out="${out%"${out##*[![:space:]]}"}"
    printf '%s' "$out"
}

setup_mysql_config() {
    local config_file="$1"
    local mysql_cnf="/root/.my.cnf"

    if [ ! -f "$mysql_cnf" ] && [ -f "$config_file" ]; then
        local pw
        pw="$(extract_config_value "$config_file" database.password)"
        if [ -n "$pw" ]; then
            cat > "$mysql_cnf" << 'EOF'
[client]
user=root
EOF
            printf "password=%s\n" "$(mysql_cnf_quote "$pw")" >> "$mysql_cnf"
            chmod 600 "$mysql_cnf"
            return 0
        fi
    fi
    return 1
}

# Verify the CLI PHP that Composer will use has every extension we depend on,
# and self-heal the most common failure: a hardening profile that blacklists
# the (compiled-in) "phar" extension via disable_classes/disable_functions,
# which makes Composer abort with "PHP's phar extension is missing." before it
# can do anything. Call this BEFORE any composer invocation.
#
# Usage: ensure_php_cli_extensions <php_version>
# Returns 0 when all required extensions are loaded, 1 (after attempting a fix)
# when "phar" still cannot be loaded — callers should treat that as fatal.
ensure_php_cli_extensions() {
    local php_version="${1:-$(current_php_branch)}"
    # Extensions Composer + VLSM need at the CLI. "phar" is the one Composer
    # itself refuses to start without; the rest fail later and more obscurely.
    local required=(phar mbstring openssl curl json zip)

    print info "Verifying CLI PHP extensions for Composer..."

    # Helper: is a single extension loaded in the *CLI* php on PATH?
    _php_cli_has_ext() {
        php -r "exit(extension_loaded('$1') ? 0 : 1);" >/dev/null 2>&1
    }

    # First pass: collect what's missing.
    local missing=()
    local ext
    for ext in "${required[@]}"; do
        _php_cli_has_ext "$ext" || missing+=("$ext")
    done

    if [ ${#missing[@]} -eq 0 ]; then
        print success "All required CLI PHP extensions are present."
        return 0
    fi

    print warning "Missing CLI PHP extension(s): ${missing[*]}"

    # Self-heal phar: it ships compiled into php-cli, so if it's "missing" it is
    # almost always blacklisted in an ini under the CLI conf.d/ tree. Find and
    # neutralise any disable_classes/disable_functions line that names Phar/phar.
    local cli_ini_dirs=(
        "/etc/php/${php_version}/cli/conf.d"
        "/etc/php/${php_version}/cli"
    )
    if printf '%s\n' "${missing[@]}" | grep -qx 'phar'; then
        local ini
        while IFS= read -r ini; do
            [ -n "$ini" ] || continue
            print warning "Found phar blacklisted in ${ini}; commenting it out."
            cp "$ini" "${ini}.bak.$(date +%Y%m%d%H%M%S)" 2>/dev/null || true
            # Comment any disable_classes/disable_functions line mentioning phar.
            sed -i -E '/^[[:space:]]*disable_(classes|functions)[[:space:]]*=.*[Pp]har/ s/^/;/' "$ini"
        done < <(grep -rEil 'disable_(classes|functions)[[:space:]]*=.*phar' "${cli_ini_dirs[@]}" 2>/dev/null)
    fi

    # Re-check after the heal attempt.
    missing=()
    for ext in "${required[@]}"; do
        _php_cli_has_ext "$ext" || missing+=("$ext")
    done

    if [ ${#missing[@]} -eq 0 ]; then
        print success "CLI PHP extensions resolved."
        return 0
    fi

    # phar still missing is fatal — Composer cannot run. Give an actionable map
    # instead of letting the raw "phar extension is missing" error fly by.
    if printf '%s\n' "${missing[@]}" | grep -qx 'phar'; then
        print error "Composer cannot run: the 'phar' extension is not loaded in the CLI PHP."
        print info  "Diagnose and fix on this machine, then re-run:"
        print info  "  1. php --ini                       # which ini files load"
        print info  "  2. php -i | grep -Ei 'disable_(functions|classes)|suhosin'"
        print info  "  3. Remove 'Phar'/phar from any disable_classes/disable_functions line in"
        print info  "     /etc/php/${php_version}/cli/ (and conf.d/), or: apt-get install --reinstall php${php_version}-cli"
        print info  "  4. Confirm: php -r 'var_dump(extension_loaded(\"phar\"));'  # expect bool(true)"
        print info  "  Also check 'which -a php' / 'update-alternatives --config php' — a stray older php may be first on PATH."
        return 1
    fi

    # Non-phar extensions missing: warn but let Composer proceed (it may surface
    # a clearer per-package requirement, and these are usually apt-installable).
    print warning "Composer will proceed, but these extensions are still missing: ${missing[*]}"
    print info    "Install with: apt-get install $(printf 'php%s-%s ' "${php_version}" "${missing[@]}")"
    return 0
}

# Configure PHP INI settings for production use
# Usage: configure_php_ini <php_version>
# Example: configure_php_ini 8.4
configure_php_ini() {
    local php_version="${1:-$(current_php_branch)}"

    print header "Configuring PHP ${php_version}"

    # Define desired PHP settings
    # NOTE: no ~E_STRICT here. E_STRICT has been a no-op since PHP 8.0 (all its
    # notices were reclassified) and the constant itself is deprecated in 8.4+;
    # naming it in php.ini emits a startup deprecation on 8.4/8.5.
    local desired_error_reporting="error_reporting = E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING"
    local desired_display_errors="display_errors = Off"
    local desired_log_errors="log_errors = On"
    local desired_post_max_size="post_max_size = 1G"
    local desired_upload_max_filesize="upload_max_filesize = 1G"
    # The limit web pages ran with under switch-php's 99-custom-tuning.ini,
    # which this function now switches off. PHP's own default is 30s, and
    # exports and imports that never call set_time_limit() need longer.
    # The command-line PHP ignores it.
    local desired_max_execution_time="max_execution_time = 300"
    # preflight.php warns below 256M because exports and imports run out of memory
    # there, and Debian ships 128M, so without this the warning is permanent on
    # every box.
    #
    # Sized from RAM, like the MySQL tuning in upgrade.sh, because the ceiling that
    # lets a big export finish on a 32GB server is the one that lets a small box
    # start swapping. memory_limit is a per-request ceiling rather than a
    # reservation - an ordinary page still peaks at a few tens of MB, and only
    # exports and imports go near it - but with mod_php every Apache worker can
    # reach it at once, and MySQL has already claimed roughly half the machine for
    # its buffer pool. The tiers leave that room. The smallest one clears
    # preflight's floor and no more.
    local php_mem_total_kb php_mem_total_gb desired_memory_limit
    php_mem_total_kb="$(awk '/MemTotal/ {print $2}' /proc/meminfo 2>/dev/null || echo 0)"
    php_mem_total_gb=$((php_mem_total_kb / 1024 / 1024))
    if [ "$php_mem_total_gb" -ge 16 ]; then
        desired_memory_limit="memory_limit = 2G"
    elif [ "$php_mem_total_gb" -ge 8 ]; then
        desired_memory_limit="memory_limit = 1G"
    elif [ "$php_mem_total_gb" -ge 4 ]; then
        desired_memory_limit="memory_limit = 512M"
    else
        # Includes the case where /proc/meminfo could not be read at all, where
        # guessing high on an unknown machine is the worse mistake.
        desired_memory_limit="memory_limit = 256M"
    fi
    print info "RAM detected: ${php_mem_total_gb}GB - setting PHP ${desired_memory_limit#memory_limit = }"
    local desired_strict_mode="session.use_strict_mode = 1"
    local desired_sid_length="session.sid_length = 48"
    local desired_sid_bits="session.sid_bits_per_character = 6"
    local desired_gc_maxlifetime="session.gc_maxlifetime = 28800"
    local desired_expose_php="expose_php = Off"
    local desired_opcache_enable="opcache.enable=1"
    local desired_opcache_enable_cli="opcache.enable_cli=0"
    local desired_opcache_memory="opcache.memory_consumption=256"
    local desired_opcache_max_files="opcache.max_accelerated_files=40000"
    # Revalidate timestamps so edited PHP/config files are picked up without a
    # manual OPcache reset or Apache restart. revalidate_freq caps the stat()
    # cost to at most once per file per 60s. The app also self-heals instantly on
    # upgrade (composer purge-cache bumps var/cache/opcache.gen; bootstrap.php
    # resets OPcache on the next request), so this is the belt-and-suspenders for
    # manual config edits.
    local desired_opcache_validate="opcache.validate_timestamps=1"
    local desired_opcache_revalidate_freq="opcache.revalidate_freq=60"
    local desired_opcache_save_comments="opcache.save_comments=1"
    local desired_opcache_jit="opcache.jit=disable"
    local desired_opcache_interned="opcache.interned_strings_buffer=16"
    local desired_opcache_override="opcache.enable_file_override=1"
    # PCRE JIT needs to mmap executable memory, which AppArmor on Ubuntu 26.06+
    # and other hardened kernels refuse. Disabling avoids "Allocation of JIT
    # memory failed" fatals from RegexIterator / preg_* at request time.
    local desired_pcre_jit="pcre.jit=0"
    # remote/v2/requests.php sends a lab's whole request window by copying it to
    # the output a piece at a time, so memory stays flat however big the window
    # is. An unlimited output buffer (output_buffering = On) or PHP's own
    # compression would hold the whole answer in memory again, and a big window
    # would run the STS out of memory, as it did before the copy was streamed.
    local desired_output_buffering="output_buffering = 4096"
    local desired_zlib_compression="zlib.output_compression = Off"
    # Nothing in InteLIS reads upload progress from the session (upload bars use
    # the browser's own progress events). Off removes a way for any request to
    # write attacker-chosen data into a session file, the vector of the
    # PHP2Shell bypass reported on 2026-10-23.
    local desired_upload_progress="session.upload_progress.enabled = 0"

    # Inner function to update a single PHP ini file
    _update_php_ini_file() {
        local ini_file=$1
        local timestamp
        timestamp=$(date +%Y%m%d%H%M%S)
        local backup_file="${ini_file}.bak.${timestamp}"
        local changes_needed=false

        print info "Checking PHP settings in $ini_file..."

        # Check which settings are already correctly set
        local er_set de_set le_set pms_set umf_set ml_set sm_set sid_len_set sid_bits_set gc_maxlifetime_set expose_set
        local opcache_enable_set opcache_enable_cli_set opcache_memory_set opcache_max_files_set
        local opcache_validate_set opcache_revalidate_freq_set opcache_save_comments_set opcache_jit_set opcache_interned_set opcache_override_set
        local pcre_jit_set ob_set zlib_set upload_progress_set met_set

        er_set=$(grep -q "^${desired_error_reporting}$" "$ini_file" && echo true || echo false)
        de_set=$(grep -q "^${desired_display_errors}$" "$ini_file" && echo true || echo false)
        le_set=$(grep -q "^${desired_log_errors}$" "$ini_file" && echo true || echo false)
        pms_set=$(grep -q "^${desired_post_max_size}$" "$ini_file" && echo true || echo false)
        umf_set=$(grep -q "^${desired_upload_max_filesize}$" "$ini_file" && echo true || echo false)
        ml_set=$(grep -q "^${desired_memory_limit}$" "$ini_file" && echo true || echo false)
        sm_set=$(grep -q "^${desired_strict_mode}$" "$ini_file" && echo true || echo false)
        sid_len_set=$(grep -q "^${desired_sid_length}$" "$ini_file" && echo true || echo false)
        sid_bits_set=$(grep -q "^${desired_sid_bits}$" "$ini_file" && echo true || echo false)
        gc_maxlifetime_set=$(grep -q "^${desired_gc_maxlifetime}$" "$ini_file" && echo true || echo false)
        expose_set=$(grep -q "^${desired_expose_php}$" "$ini_file" && echo true || echo false)
        opcache_enable_set=$(grep -q "^${desired_opcache_enable}$" "$ini_file" && echo true || echo false)
        opcache_enable_cli_set=$(grep -q "^${desired_opcache_enable_cli}$" "$ini_file" && echo true || echo false)
        opcache_memory_set=$(grep -q "^${desired_opcache_memory}$" "$ini_file" && echo true || echo false)
        opcache_max_files_set=$(grep -q "^${desired_opcache_max_files}$" "$ini_file" && echo true || echo false)
        opcache_validate_set=$(grep -q "^${desired_opcache_validate}$" "$ini_file" && echo true || echo false)
        opcache_revalidate_freq_set=$(grep -q "^${desired_opcache_revalidate_freq}$" "$ini_file" && echo true || echo false)
        opcache_save_comments_set=$(grep -q "^${desired_opcache_save_comments}$" "$ini_file" && echo true || echo false)
        opcache_jit_set=$(grep -q "^${desired_opcache_jit}$" "$ini_file" && echo true || echo false)
        opcache_interned_set=$(grep -q "^${desired_opcache_interned}$" "$ini_file" && echo true || echo false)
        opcache_override_set=$(grep -q "^${desired_opcache_override}$" "$ini_file" && echo true || echo false)
        pcre_jit_set=$(grep -q "^${desired_pcre_jit}$" "$ini_file" && echo true || echo false)
        ob_set=$(grep -q "^${desired_output_buffering}$" "$ini_file" && echo true || echo false)
        zlib_set=$(grep -q "^${desired_zlib_compression}$" "$ini_file" && echo true || echo false)
        upload_progress_set=$(grep -q "^${desired_upload_progress}$" "$ini_file" && echo true || echo false)
        met_set=$(grep -q "^${desired_max_execution_time}$" "$ini_file" && echo true || echo false)

        # If ANY are missing, we need to rewrite
        if [ "$er_set" = false ] || [ "$de_set" = false ] || [ "$le_set" = false ] || [ "$pms_set" = false ] || [ "$umf_set" = false ] || [ "$ml_set" = false ] || [ "$sm_set" = false ] \
            || [ "$sid_len_set" = false ] || [ "$sid_bits_set" = false ] || [ "$gc_maxlifetime_set" = false ] \
            || [ "$expose_set" = false ] \
            || [ "$opcache_enable_set" = false ] || [ "$opcache_enable_cli_set" = false ] || [ "$opcache_memory_set" = false ] \
            || [ "$opcache_max_files_set" = false ] || [ "$opcache_validate_set" = false ] || [ "$opcache_revalidate_freq_set" = false ] || [ "$opcache_save_comments_set" = false ] || [ "$opcache_jit_set" = false ] \
            || [ "$opcache_interned_set" = false ] || [ "$opcache_override_set" = false ] \
            || [ "$pcre_jit_set" = false ] || [ "$ob_set" = false ] || [ "$zlib_set" = false ] \
            || [ "$upload_progress_set" = false ] || [ "$met_set" = false ]; then
            changes_needed=true
            cp "$ini_file" "$backup_file"
            print info "Changes needed. Backup created at $backup_file"
        fi

        if [ "$changes_needed" = true ]; then
            local temp_file
            temp_file=$(mktemp)

            # Rewrite file, commenting old keys and inserting desired ones once
            while IFS= read -r line; do
                if [[ "$line" =~ ^[[:space:]]*error_reporting[[:space:]]*= ]] && [ "$er_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_error_reporting" >>"$temp_file"; er_set=true
                elif [[ "$line" =~ ^[[:space:]]*display_errors[[:space:]]*= ]] && [ "$de_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_display_errors" >>"$temp_file"; de_set=true
                elif [[ "$line" =~ ^[[:space:]]*log_errors[[:space:]]*= ]] && [ "$le_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_log_errors" >>"$temp_file"; le_set=true
                elif [[ "$line" =~ ^[[:space:]]*post_max_size[[:space:]]*= ]] && [ "$pms_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_post_max_size" >>"$temp_file"; pms_set=true
                elif [[ "$line" =~ ^[[:space:]]*upload_max_filesize[[:space:]]*= ]] && [ "$umf_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_upload_max_filesize" >>"$temp_file"; umf_set=true
                elif [[ "$line" =~ ^[[:space:]]*memory_limit[[:space:]]*= ]] && [ "$ml_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_memory_limit" >>"$temp_file"; ml_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.use_strict_mode[[:space:]]*= ]] && [ "$sm_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_strict_mode" >>"$temp_file"; sm_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.sid_length[[:space:]]*= ]] && [ "$sid_len_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_sid_length" >>"$temp_file"; sid_len_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.sid_bits_per_character[[:space:]]*= ]] && [ "$sid_bits_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_sid_bits" >>"$temp_file"; sid_bits_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.gc_maxlifetime[[:space:]]*= ]] && [ "$gc_maxlifetime_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_gc_maxlifetime" >>"$temp_file"; gc_maxlifetime_set=true
                elif [[ "$line" =~ ^[[:space:]]*expose_php[[:space:]]*= ]] && [ "$expose_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_expose_php" >>"$temp_file"; expose_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.enable[[:space:]]*= ]] && [ "$opcache_enable_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_enable" >>"$temp_file"; opcache_enable_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.enable_cli[[:space:]]*= ]] && [ "$opcache_enable_cli_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_enable_cli" >>"$temp_file"; opcache_enable_cli_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.memory_consumption[[:space:]]*= ]] && [ "$opcache_memory_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_memory" >>"$temp_file"; opcache_memory_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.max_accelerated_files[[:space:]]*= ]] && [ "$opcache_max_files_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_max_files" >>"$temp_file"; opcache_max_files_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.validate_timestamps[[:space:]]*= ]] && [ "$opcache_validate_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_validate" >>"$temp_file"; opcache_validate_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.revalidate_freq[[:space:]]*= ]] && [ "$opcache_revalidate_freq_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_revalidate_freq" >>"$temp_file"; opcache_revalidate_freq_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.save_comments[[:space:]]*= ]] && [ "$opcache_save_comments_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_save_comments" >>"$temp_file"; opcache_save_comments_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.jit[[:space:]]*= ]] && [ "$opcache_jit_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_jit" >>"$temp_file"; opcache_jit_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.interned_strings_buffer[[:space:]]*= ]] && [ "$opcache_interned_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_interned" >>"$temp_file"; opcache_interned_set=true
                elif [[ "$line" =~ ^[[:space:]]*opcache\.enable_file_override[[:space:]]*= ]] && [ "$opcache_override_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_opcache_override" >>"$temp_file"; opcache_override_set=true
                elif [[ "$line" =~ ^[[:space:]]*pcre\.jit[[:space:]]*= ]] && [ "$pcre_jit_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_pcre_jit" >>"$temp_file"; pcre_jit_set=true
                elif [[ "$line" =~ ^[[:space:]]*output_buffering[[:space:]]*= ]] && [ "$ob_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_output_buffering" >>"$temp_file"; ob_set=true
                elif [[ "$line" =~ ^[[:space:]]*zlib\.output_compression[[:space:]]*= ]] && [ "$zlib_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_zlib_compression" >>"$temp_file"; zlib_set=true
                elif [[ "$line" =~ ^[[:space:]]*session\.upload_progress\.enabled[[:space:]]*= ]] && [ "$upload_progress_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_upload_progress" >>"$temp_file"; upload_progress_set=true
                elif [[ "$line" =~ ^[[:space:]]*max_execution_time[[:space:]]*= ]] && [ "$met_set" = false ]; then
                    echo ";$line" >>"$temp_file"; echo "$desired_max_execution_time" >>"$temp_file"; met_set=true
                else
                    echo "$line" >>"$temp_file"
                fi
            done <"$ini_file"

            # Append any directives that were entirely missing
            [ "$er_set" = true ] || echo "$desired_error_reporting" >>"$temp_file"
            [ "$de_set" = true ] || echo "$desired_display_errors" >>"$temp_file"
            [ "$le_set" = true ] || echo "$desired_log_errors" >>"$temp_file"
            [ "$pms_set" = true ] || echo "$desired_post_max_size" >>"$temp_file"
            [ "$umf_set" = true ] || echo "$desired_upload_max_filesize" >>"$temp_file"
            [ "$ml_set" = true ] || echo "$desired_memory_limit" >>"$temp_file"
            [ "$sm_set" = true ] || echo "$desired_strict_mode" >>"$temp_file"
            [ "$sid_len_set" = true ] || echo "$desired_sid_length" >>"$temp_file"
            [ "$sid_bits_set" = true ] || echo "$desired_sid_bits" >>"$temp_file"
            [ "$gc_maxlifetime_set" = true ] || echo "$desired_gc_maxlifetime" >>"$temp_file"
            [ "$expose_set" = true ] || echo "$desired_expose_php" >>"$temp_file"
            [ "$opcache_enable_set" = true ] || echo "$desired_opcache_enable" >>"$temp_file"
            [ "$opcache_enable_cli_set" = true ] || echo "$desired_opcache_enable_cli" >>"$temp_file"
            [ "$opcache_memory_set" = true ] || echo "$desired_opcache_memory" >>"$temp_file"
            [ "$opcache_max_files_set" = true ] || echo "$desired_opcache_max_files" >>"$temp_file"
            [ "$opcache_validate_set" = true ] || echo "$desired_opcache_validate" >>"$temp_file"
            [ "$opcache_revalidate_freq_set" = true ] || echo "$desired_opcache_revalidate_freq" >>"$temp_file"
            [ "$opcache_save_comments_set" = true ] || echo "$desired_opcache_save_comments" >>"$temp_file"
            [ "$opcache_jit_set" = true ] || echo "$desired_opcache_jit" >>"$temp_file"
            [ "$opcache_interned_set" = true ] || echo "$desired_opcache_interned" >>"$temp_file"
            [ "$opcache_override_set" = true ] || echo "$desired_opcache_override" >>"$temp_file"
            [ "$pcre_jit_set" = true ] || echo "$desired_pcre_jit" >>"$temp_file"
            [ "$ob_set" = true ] || echo "$desired_output_buffering" >>"$temp_file"
            [ "$zlib_set" = true ] || echo "$desired_zlib_compression" >>"$temp_file"
            [ "$upload_progress_set" = true ] || echo "$desired_upload_progress" >>"$temp_file"
            [ "$met_set" = true ] || echo "$desired_max_execution_time" >>"$temp_file"

            # mktemp creates its file 0600 root:root, and mv carries those bits
            # onto the destination — so a plain mv here quietly turns a 0644
            # php.ini into a root-only one. Nothing appears to break: Apache
            # opens its ini as root at startup and keeps serving. What breaks is
            # every other PHP on the box. `php -i` as www-data then reports
            # "Loaded Configuration File => (none)", so the cron jobs, bin/
            # scripts and composer migrations that run as www-data execute on
            # PHP's built-in defaults instead of these settings — and preflight,
            # which reads the Apache ini off disk as www-data, falls through to
            # whichever older version's ini is still readable and reports the
            # wrong PHP version for the whole instance.
            chmod --reference="$ini_file" "$temp_file" 2>/dev/null || chmod 0644 "$temp_file"
            chown --reference="$ini_file" "$temp_file" 2>/dev/null || true
            mv "$temp_file" "$ini_file"
            print success "Updated PHP settings in $ini_file"

            # Remove backup once successful
            if [ -f "$backup_file" ]; then
                rm "$backup_file"
                print info "Removed backup file $backup_file"
            fi
        else
            print info "PHP settings are already correctly set in $ini_file"
        fi
    }

    # Apply changes to PHP configuration files: the CLI's, and the web PHP's.
    # Under mod_php that is apache2/php.ini of this version, as it always was.
    # Under PHP-FPM it is fpm/php.ini of each branch Apache hands requests to,
    # which can differ from the CLI's. An fpm/php.ini that Apache does not use
    # is left alone.
    local handler phpini fpm_ver ini_ver ini_sapi
    local -a ini_files=()
    handler="$(php_web_handler)"
    if [ "$handler" = "fpm" ]; then
        while read -r fpm_ver; do
            [ -n "$fpm_ver" ] && ini_files+=("/etc/php/${fpm_ver}/fpm/php.ini")
        done < <(php_fpm_branches)
    else
        ini_files+=("/etc/php/${php_version}/apache2/php.ini")
    fi
    ini_files+=("/etc/php/${php_version}/cli/php.ini")
    for phpini in "${ini_files[@]}"; do
        if [ ! -f "$phpini" ]; then
            print warning "PHP configuration file not found: $phpini"
            continue
        fi
        # switch-php writes mods-available/99-custom-tuning.ini and enables it
        # for every SAPI. conf.d is read after php.ini, so its values (4000
        # OPcache files, 128 MB OPcache, 100M uploads, 512M memory) override
        # the ones set here. Switch it off for each php.ini this writes. A
        # later switch-php run turns it on again, and the next upgrade
        # switches it off. ePT does the same.
        ini_ver="${phpini#/etc/php/}"; ini_ver="${ini_ver%%/*}"
        ini_sapi="${phpini%/php.ini}"; ini_sapi="${ini_sapi##*/}"
        if compgen -G "/etc/php/${ini_ver}/${ini_sapi}/conf.d/*99-custom-tuning.ini" >/dev/null; then
            if phpdismod -v "$ini_ver" -s "$ini_sapi" 99-custom-tuning 2>/dev/null; then
                print info "Switched off switch-php's 99-custom-tuning.ini for PHP ${ini_ver} (${ini_sapi}): its values overrode ${phpini}."
            else
                print warning "Could not switch off 99-custom-tuning.ini for PHP ${ini_ver} (${ini_sapi}). Run: sudo phpdismod -v ${ini_ver} -s ${ini_sapi} 99-custom-tuning"
            fi
        fi
        # Repair a box the old mv already narrowed to 0600. The rewrite below
        # is skipped entirely once every setting is correct, so without this
        # the permissions are never revisited and an instance stays in that
        # state through every future upgrade.
        case "$(stat -c %a "$phpini" 2>/dev/null || echo '')" in
        *[4567][4567]) : ;;
        *)
            chmod 0644 "$phpini" && print info "Restored read permissions on $phpini"
            ;;
        esac

        _update_php_ini_file "$phpini"
    done
}

# Compress JSON answers. A lab pulls its requests, metadata and command answers
# from the STS as JSON, and Ubuntu's mod_deflate list leaves application/json out:
# one lab's page of 500 requests came down as 3.6 MB where gzip makes it about
# 0.4 MB, and older labs that pull a whole window timed out at 100 MB. Every lab
# unpacks gzip, so this needs nothing on the lab side.
# Safe to run on every upgrade: it writes and enables the file only when it is not
# already there as it should be. The caller's config test and reload apply it.
# Usage: configure_apache_compression
configure_apache_compression() {
    local conf_name="intelis-compression"
    local conf_file="/etc/apache2/conf-available/${conf_name}.conf"
    local desired

    if ! command -v a2enconf >/dev/null 2>&1 || [ ! -d /etc/apache2/conf-available ]; then
        return 0
    fi

    # The IfModule guards keep this from ever failing the config test: without
    # deflate (or the filter module it needs) the file does nothing.
    #
    # Labs up to 5.8.4 never send Accept-Encoding: Guzzle drops it when the client
    # only sets decode_content. Their curl still unpacks gzip, so a sync request
    # from one (a /remote/ path in the request line, which the front controller's
    # rewrite to index.php leaves as it was, a Guzzle user agent, no Accept-Encoding) is
    # treated as asking for it. Nothing else changes: browsers, the mobile app and
    # API clients under /api/ are left as they are.
    desired='# Managed by the InteLIS upgrade (configure_apache_compression). Edits are replaced.
<IfModule mod_filter.c>
    <IfModule mod_deflate.c>
        AddOutputFilterByType DEFLATE application/json
        <IfModule mod_headers.c>
            RequestHeader setifempty Accept-Encoding gzip "expr=%{THE_REQUEST} =~ m#^[A-Z]+ /remote/# && %{HTTP_USER_AGENT} =~ /^GuzzleHttp/"
        </IfModule>
    </IfModule>
</IfModule>'

    # Off because the server's administrator turned it off: leave it off.
    local state
    if ! state="$(a2query -m deflate 2>&1)" && [[ "$state" != *administrator* ]]; then
        a2enmod -q deflate >/dev/null 2>&1 && print info "Enabled Apache module: deflate"
    fi

    if [ ! -f "$conf_file" ] || [ "$(cat "$conf_file")" != "$desired" ]; then
        printf '%s\n' "$desired" >"$conf_file"
        print info "Apache now compresses JSON answers (${conf_file})"
        log_action "Wrote ${conf_file}"
    fi

    if [ ! -e "/etc/apache2/conf-enabled/${conf_name}.conf" ]; then
        a2enconf -q "$conf_name" >/dev/null 2>&1 && log_action "Enabled Apache config ${conf_name}"
    fi
}

# Turns on Brotli and HTTP/2 in Apache, where this Apache can use them.
#
# Brotli makes scripts and stylesheets smaller than gzip does. public/.htaccess says
# which files get it. HTTP/2 sends the many files of a page over one connection.
# Browsers use it only over https, and Apache only with the event or worker MPM, so a
# server on mod_php (prefork) stays on HTTP/1.1. The module would only log a warning.
#
# Both only make pages faster, so nothing here stops setup or an upgrade: when Apache's
# configuration test fails with a module on, the module goes off again. The caller
# reloads or restarts Apache.
#
# Usage: enable_brotli_and_http2
enable_brotli_and_http2() {
    local module mpm state

    if ! command -v a2enmod >/dev/null 2>&1 || ! command -v a2query >/dev/null 2>&1; then
        return 0
    fi
    # A configuration that is broken already says nothing about the modules.
    if ! apache2ctl -t >/dev/null 2>&1; then
        return 0
    fi

    mpm="$(a2query -M 2>/dev/null || true)"
    for module in brotli http2; do
        if [ "$module" = http2 ] && [ "$mpm" != event ] && [ "$mpm" != worker ]; then
            continue
        fi
        # On already, or turned off by the server's administrator or by a failed try below.
        if state="$(a2query -m "$module" 2>&1)" || [[ "$state" == *administrator* ]]; then
            continue
        fi
        if a2enmod -q "$module" >/dev/null 2>&1 && apache2ctl -t >/dev/null 2>&1; then
            print info "Enabled Apache module: ${module}"
            log_action "Enabled Apache module: ${module}"
        else
            a2dismod -q -f "$module" >/dev/null 2>&1 || true
            log_action "Apache module ${module} does not work here, so it stays off."
        fi
    done
    return 0
}

# ===========================================================================
# Interactive prompt layer
#
# Every question setup.sh and upgrade.sh ask goes through here, for one reason:
# a lab once answered "Enter domain name" with their STS URL. Setup wrote
# "127.0.0.1 sts.example.org" into /etc/hosts and the machine spent weeks
# syncing to itself. Nothing in the prompt said whose domain it wanted, nothing
# validated the answer, and nothing afterwards noticed.
#
# The fix is question design, not decoration: an identity question is a menu, so
# a URL cannot be typed into it; the STS URL is asked before the local name, so
# the two can be compared; and free text is validated in a loop instead of
# silently falling back to a default the operator never saw.
#
# Rendering is a separate concern. ask_* speaks plain text everywhere, and
# upgrades itself to gum when gum happens to be installed. Nothing here may
# depend on gum being present: Docker builds, CI and `bash setup.sh </dev/null`
# have no terminal at all, and those runs must still reach a sane default.
# Set INTELIS_UI=plain to force the plain renderer.
# ===========================================================================

# Whether there is anyone there to answer.
#
# Every unattended path in this project runs through here: cron-driven and
# remote-triggered upgrades, Docker builds, CI, `bash setup.sh </dev/null`. All
# of them must reach a default without a prompt and without a spinner, so this
# is checked before any question is asked and before gum is even considered.
#
# A terminal on both stdin and stdout is the real test; the environment
# variables are belt and braces for the cases where a tty exists but nobody is
# watching it.
#
# DEBIAN_FRONTEND is not one of them. The upgrade exports it for apt halfway
# through, and reading it as "nobody is here" made every later question answer
# itself with an operator at the keyboard. A run that must not ask sets
# INTELIS_UNATTENDED=1.
ui_interactive() {
    ui_unattended && return 1
    [ -t 0 ] && [ -t 1 ]
}

ui_unattended() {
    [ -n "${INTELIS_UNATTENDED:-}" ] || [ -n "${CI:-}" ]
}

# Every caller runs this as $(ui_renderer), where stdout is the pipe of the
# substitution and never the terminal. It used ui_interactive, whose stdout
# test therefore always failed, so gum was installed on every lab and never
# drawn a single prompt. gum reads the keyboard on stdin and draws on stderr,
# so those are the two that must be the terminal.
ui_renderer() {
    if [ "${INTELIS_UI:-}" = "plain" ] || ui_unattended || ! [ -t 0 ] || ! [ -t 2 ]; then
        printf 'plain'
    elif command -v gum >/dev/null 2>&1; then
        printf 'gum'
    else
        printf 'plain'
    fi
}

# Run one quiet step with a live "<label>... 12s" line, so a slow link reads as
# progress rather than a hang. The command runs in the background with its
# output discarded and stdin detached, so nothing it does can wait on the
# terminal. Ctrl-C stops the step as well as the script: an orphaned apt-get
# would otherwise keep the dpkg lock while the operator re-runs setup.
ui_quiet_step() {
    local label="$1"
    shift
    local pid start rc tty=0
    [ -t 1 ] && tty=1
    start=$SECONDS

    "$@" </dev/null >/dev/null 2>&1 &
    pid=$!
    trap 'kill "$pid" 2>/dev/null; trap - INT; kill -INT $$' INT

    if ((tty)); then
        while kill -0 "$pid" 2>/dev/null; do
            printf '\r   \033[2m%s... %ds\033[0m\033[K' "$label" $((SECONDS - start))
            sleep 1
        done
    fi
    wait "$pid"
    rc=$?
    trap - INT

    if ((tty)); then
        if ((rc == 0)); then
            printf '\r   \033[2m%s... done (%ds)\033[0m\033[K\n' "$label" $((SECONDS - start))
        else
            printf '\r   \033[2m%s... gave up after %ds\033[0m\033[K\n' "$label" $((SECONDS - start))
        fi
    fi
    return "$rc"
}

_gum_fetch_key() {
    curl -fsSL --proto =https --max-time 20 https://repo.charm.sh/apt/gpg.key |
        gpg --batch --yes --dearmor -o "$1"
}

# gum is a single static binary and a nicety, never a requirement — a lab on a
# bad link must not have its install blocked by it. Anything that goes wrong here
# leaves the plain renderer in place and says nothing.
#
# Installed from Charm's apt repo rather than a pinned .deb so it upgrades with
# everything else on the machine. The apt update is scoped to just that list
# file: refreshing every index on a lab link costs minutes, and nothing here is
# worth minutes.
ensure_gum() {
    command -v gum >/dev/null 2>&1 && return 0
    ui_interactive || return 1
    [ "${INTELIS_UI:-}" = "plain" ] && return 1
    [ "${INTELIS_SKIP_GUM:-}" = "1" ] && return 1
    [ "$(id -u)" -eq 0 ] || return 1

    local keyring="/etc/apt/keyrings/charm.gpg"
    local list="/etc/apt/sources.list.d/charm.list"

    # Say so before going quiet. prepare_system has just finished its own apt
    # work, so the install below routinely waits on the dpkg lock while
    # apt-daily finishes — and a silent wait immediately before the first
    # question is indistinguishable from a hang.
    print info "Preparing the installer (skip with INTELIS_UI=plain)..."

    # Every apt call is bounded twice: DPkg::Lock::Timeout so it gives up on a
    # held lock instead of blocking forever, and an outer timeout so a stalled
    # transfer cannot hold the install either. Neither failure matters — this is
    # cosmetic, and the plain prompts are already there.
    local apt_opts=(-o DPkg::Lock::Timeout=20)
    # -k: apt-get can sit out a SIGTERM mid-dpkg, and a timeout that only asks
    # politely is not a bound.
    local runner=()
    command -v timeout >/dev/null 2>&1 && runner=(timeout -k 10 90)

    if [ ! -s "$keyring" ]; then
        mkdir -p /etc/apt/keyrings || return 1
        # --batch --yes: an empty keyring left by an interrupted run otherwise
        # makes gpg ask "Overwrite?" on the tty, with its stderr hidden.
        if ! ui_quiet_step "Fetching the gum signing key" _gum_fetch_key "$keyring"; then
            rm -f "$keyring"
            print info "Continuing with plain prompts."
            return 1
        fi
        chmod 0644 "$keyring"
    fi

    if [ ! -s "$list" ]; then
        printf 'deb [signed-by=%s] https://repo.charm.sh/apt/ * *\n' "$keyring" >"$list" || return 1
    fi

    # The index refresh is scoped to this one list file on purpose: refreshing
    # every index on a lab link costs minutes, and nothing here is worth minutes.
    #
    # On any failure the repo is removed again rather than left behind. An
    # unreachable third-party repo makes every later `apt-get update` on the
    # machine noisy and non-zero — including the ones that run unattended, with
    # nobody there to read the error — and gum is not worth that.
    if ! ui_quiet_step "Reading the gum package list" \
        env DEBIAN_FRONTEND=noninteractive "${runner[@]}" apt-get update "${apt_opts[@]}" \
        -o Dir::Etc::sourcelist="$list" \
        -o Dir::Etc::sourceparts=- \
        -o APT::Get::List-Cleanup=0; then
        rm -f "$list" "$keyring"
        print info "Continuing with plain prompts."
        return 1
    fi

    if ! ui_quiet_step "Installing gum" \
        env DEBIAN_FRONTEND=noninteractive "${runner[@]}" apt-get install -y \
        --no-install-recommends "${apt_opts[@]}" gum; then
        rm -f "$list" "$keyring"
        print info "Continuing with plain prompts."
        return 1
    fi

    command -v gum >/dev/null 2>&1
}

# --- Step header ------------------------------------------------------------
# "Step 3 of 7" is not decoration. It tells an operator part-way through a long
# install whether they are nearly done, which is the difference between reading
# the question and hitting enter to get past it.
ui_step() {
    local current="$1" total="$2" title="$3"
    if [ "$(ui_renderer)" = "gum" ]; then
        gum style --foreground 51 --bold "── Step ${current} of ${total} · ${title} " >&2
    else
        printf '\n\033[1;96m── Step %s of %s · %s\033[0m\n' "$current" "$total" "$title" >&2
    fi
}

# Step numbering, counted rather than hard-coded. Questions that turn out not
# to apply are not asked, so the numbers have to be assigned as the run goes:
# a hard-coded "Step 5 of 6" is a promise the flow cannot keep once a step is
# skipped, and skipping steps is the point.
ui_steps_total() {
    _ui_step_total="$1"
    _ui_step_n=0
}

ui_step_next() {
    _ui_step_n=$((${_ui_step_n:-0} + 1))
    ui_step "$_ui_step_n" "${_ui_step_total:-?}" "$1"
}

# Supporting text under a question. Always shown, never abbreviated: the whole
# point is that the operator learns what the question means without asking.
ui_note() {
    local line
    for line in "$@"; do
        printf '   \033[2m%s\033[0m\n' "$line" >&2
    done
}

# --- Menu -------------------------------------------------------------------
# ask_choice <outvar> <default-key> <question> <key:label:description> ...
#
# Menus exist so that the answer space is closed. A free-text question about
# what kind of machine this is can be answered with a URL; a menu cannot.
ask_choice() {
    local __outvar="$1" default_key="$2" question="$3"
    shift 3

    local keys=() labels=() descs=() entry
    for entry in "$@"; do
        keys+=("${entry%%:*}")
        local rest="${entry#*:}"
        labels+=("${rest%%:*}")
        descs+=("${rest#*:}")
    done

    local count=${#keys[@]} i default_index=1
    for ((i = 0; i < count; i++)); do
        [ "${keys[$i]}" = "$default_key" ] && default_index=$((i + 1))
    done

    if ! ui_interactive; then
        printf -v "$__outvar" '%s' "$default_key"
        log_action "Non-interactive: ${question} -> ${default_key}"
        return 0
    fi

    printf '\n \033[1m%s\033[0m\n\n' "$question" >&2

    if [ "$(ui_renderer)" = "gum" ]; then
        local options=() chosen rc=0
        for ((i = 0; i < count; i++)); do
            options+=("${labels[$i]} — ${descs[$i]}")
        done
        chosen=$(gum choose --height "$((count + 2))" \
            --selected "${labels[$((default_index - 1))]} — ${descs[$((default_index - 1))]}" \
            "${options[@]}") || rc=$?
        if ! _ui_gum_failed "$rc"; then
            for ((i = 0; i < count; i++)); do
                if [ "$chosen" = "${labels[$i]} — ${descs[$i]}" ]; then
                    _ui_answered "${labels[$i]}"
                    printf -v "$__outvar" '%s' "${keys[$i]}"
                    log_action "${question} -> ${keys[$i]}"
                    return 0
                fi
            done
            _ui_answered "${labels[$((default_index - 1))]}"
            printf -v "$__outvar" '%s' "$default_key"
            log_action "${question} -> ${default_key} (default)"
            return 0
        fi
    fi

    for ((i = 0; i < count; i++)); do
        printf '   \033[1;96m%d)\033[0m %s\n' "$((i + 1))" "${labels[$i]}" >&2
        printf '      \033[2m%s\033[0m\n' "${descs[$i]}" >&2
    done
    echo >&2

    # No timeout. A question about what this machine IS must not answer itself
    # because the operator took a minute to think about it.
    local reply
    while true; do
        printf ' Choose 1-%d [%d]: ' "$count" "$default_index" >&2
        read -r reply || reply=""
        reply="${reply// /}"
        if [ -z "$reply" ]; then
            printf -v "$__outvar" '%s' "${keys[$((default_index - 1))]}"
            log_action "${question} -> ${keys[$((default_index - 1))]} (default)"
            return 0
        fi
        if [[ "$reply" =~ ^[0-9]+$ ]] && [ "$reply" -ge 1 ] && [ "$reply" -le "$count" ]; then
            printf -v "$__outvar" '%s' "${keys[$((reply - 1))]}"
            log_action "${question} -> ${keys[$((reply - 1))]}"
            return 0
        fi
        print error "Enter a number between 1 and ${count}."
    done
}

# --- Multiple choice --------------------------------------------------------
# ask_multi <question> <item> ...
#
# Prints the chosen items to stdout one per line; everything it shows the
# operator goes to stderr, so a caller can read the answer straight out of a
# command substitution. Read it with mapfile, since an item may contain spaces.
#
# An empty answer means everything: an upgrade of all instances is what the
# same command does without -i. Nothing else does. Esc shows the list again,
# Ctrl+C stops the run, and a terminal that closes picks nothing.
#
# Typed numbers are validated rather than filtered. The pickers this replaces
# built their list by silently dropping anything out of range, so asking for
# "1,3" of two instances updated instance 1 and said nothing about 3 — the
# operator watched an upgrade run and had no reason to doubt it covered what
# they asked for.
ask_multi() {
    local question="$1"
    shift

    local items=("$@")
    local count=${#items[@]}
    [ "$count" -gt 0 ] || return 0

    if ! _ui_can_ask; then
        printf '%s\n' "${items[@]}"
        return 0
    fi

    if [ "$(ui_renderer)" = "gum" ]; then
        local chosen rc
        # Enter on a highlighted item that is not picked picks nothing, which
        # means all, so say so first.
        printf '   \033[2mPress x to pick an item, then enter. Enter with nothing picked means all.\033[0m\n' >&2
        while true; do
            rc=0
            chosen=$(gum choose --no-limit --height "$((count + 2))" \
                --header "$question" "${items[@]}") || rc=$?
            # Esc exits 1. It reads as "cancel", so it must not become "all".
            [ "$rc" -eq 1 ] || break
            print info "Esc picks nothing. Pick with x and press enter, or press Ctrl+C to stop." >&2
        done
        if ! _ui_gum_failed "$rc"; then
            printf ' \033[1m%s\033[0m\n' "$question" >&2
            if [ -z "$chosen" ]; then
                _ui_answered "All"
                printf '%s\n' "${items[@]}"
            else
                _ui_answered "$(printf '%s' "$chosen" | paste -sd, - | sed 's/,/, /g')"
                printf '%s\n' "$chosen"
            fi
            return 0
        fi
    fi

    printf '\n \033[1m%s\033[0m\n\n' "$question" >&2
    local i
    for ((i = 0; i < count; i++)); do
        printf '   \033[1;96m%d)\033[0m %s\n' "$((i + 1))" "${items[$i]}" >&2
    done
    echo >&2

    local reply nums=() n picked=() bad seen
    while true; do
        printf ' Numbers separated by commas or spaces, or enter for all: ' >&2
        # The terminal closed, or Ctrl+D: that is no answer, so nothing is picked.
        _ui_read_line reply || return 1

        # "1 2", "1,2" and "1, 2" mean the same. An empty place between commas
        # is a slip and is asked again.
        reply="$(printf '%s' "$reply" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
        if [ -z "$reply" ] || [ "${reply,,}" = "all" ]; then
            printf '%s\n' "${items[@]}"
            return 0
        fi
        if [[ "$reply" =~ ^, || "$reply" =~ ,$ || "$reply" =~ ,[[:space:]]*, ]]; then
            print error "'${reply}' has an empty place between commas. Type numbers such as 1,3 or 1 3." >&2
            continue
        fi

        picked=()
        bad=""
        seen=""
        read -ra nums <<< "${reply//,/ }"
        for n in "${nums[@]}"; do
            # Base 10, so 08 is 8. Four digits at most: a longer number wraps
            # round in bash arithmetic and could land on a real item.
            if [[ "$n" =~ ^0*[0-9]{1,4}$ ]] && ((10#$n >= 1 && 10#$n <= count)); then
                n=$((10#$n))
                # "1,1" is a slip, not a request to do it twice.
                case " ${seen} " in
                    *" ${n} "*) continue ;;
                esac
                seen="${seen} ${n}"
                picked+=("${items[$((n - 1))]}")
            else
                bad="$n"
                break
            fi
        done

        # >&2, like every other line this function shows. stdout is the answer
        # here — the caller reads it out of a command substitution — so a
        # complaint printed there would come back as a selected item.
        if [ -n "$bad" ]; then
            print error "'${bad}' is not one of 1-${count}." >&2
            continue
        fi
        if [ ${#picked[@]} -eq 0 ]; then
            print error "Nothing selected." >&2
            continue
        fi

        printf '%s\n' "${picked[@]}"
        return 0
    done
}

# ask_multi is reached from a path the operator asked for explicitly (-i), and
# it has to survive `curl | bash` — where stdin is the script and ui_interactive is therefore
# false, but a terminal is still right there. The unattended flags still win:
# a cron or remote-triggered run must never stop on a question.
#
# /dev/tty is opened, not tested with -r: the device is readable for everyone,
# also in a cron run that has no terminal behind it.
_ui_can_ask() {
    ui_unattended && return 1
    ui_interactive && return 0
    { : </dev/tty >/dev/tty; } 2>/dev/null
}

# _ui_gum_failed <exit status>: whether gum gave no answer and the caller must
# ask again in plain text. 0 is an answer, and so is 1: "No", or Esc. 130 is
# Ctrl+C, which stops the whole run, as it does at a plain prompt: gum catches
# the key itself, so without this the default was taken and the run went on.
# Anything else is gum failing, and the rest of the run uses plain prompts.
_ui_gum_failed() {
    case "$1" in
    0 | 1) return 1 ;;
    130)
        printf '\n' >&2
        print info "Stopped." >&2
        # ask_multi runs beside the script, which is reading its answer. bash
        # can lose an INT there and go on, so it gets a TERM.
        if [ "$BASHPID" = "$$" ]; then kill -INT $$; else kill -TERM $$; fi
        exit 130
        ;;
    esac
    export INTELIS_UI=plain
    print warning "The gum prompt failed (exit $1). Asking in plain text instead." >&2
    return 0
}

_ui_read_line() {
    if [ -t 0 ]; then
        read -r "$1"
    else
        read -r "$1" < /dev/tty
    fi
}

# --- Free text --------------------------------------------------------------
# ask_text <outvar> <default> <question> [validator-fn] [placeholder]
#
# The validator is a function name taking the candidate answer; it prints its
# own complaint and returns non-zero to re-ask. An invalid answer is never
# silently swapped for the default — that is how an operator ends up believing
# they configured something they did not.
# What was answered, printed under the question. gum clears its input box and
# menu when enter is pressed, and leaves nothing on screen: the answers looked
# skipped, and the password prompts vanished entirely. The plain prompts keep
# what was typed on screen, so they need none of this.
_ui_answered() {
    printf '   \033[1;96m›\033[0m %s\n' "$1" >&2
}

ask_text() {
    local __outvar="$1" default="$2" question="$3" validator="${4:-}" placeholder="${5:-}"

    if ! ui_interactive; then
        printf -v "$__outvar" '%s' "$default"
        log_action "Non-interactive: ${question} -> ${default}"
        return 0
    fi

    local reply rc
    while true; do
        if [ "$(ui_renderer)" = "gum" ]; then
            printf '\n \033[1m%s\033[0m\n' "$question" >&2
            # gum draws the placeholder in grey. Operators read it as an example
            # to type over, not as the answer that enter gives. Print the
            # default as well. Skip this hint when the placeholder is a separate
            # example, because the caller's own note explains the default.
            if [ -n "$default" ] && { [ -z "$placeholder" ] || [ "$placeholder" = "$default" ]; }; then
                printf '   \033[2mpress enter for: %s\033[0m\n' "$default" >&2
            fi
            rc=0
            reply=$(gum input --placeholder "${placeholder:-$default}" --value "") || rc=$?
            _ui_gum_failed "$rc" && continue
        else
            printf '\n \033[1m%s\033[0m\n' "$question" >&2
            [ -n "$default" ] && printf '   \033[2mpress enter for: %s\033[0m\n' "$default" >&2
            printf ' > ' >&2
            read -r reply || reply=""
        fi

        reply="$(printf '%s' "$reply" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
        [ -z "$reply" ] && reply="$default"

        if [ -n "$validator" ] && ! "$validator" "$reply"; then
            continue
        fi

        [ "$(ui_renderer)" = "gum" ] && _ui_answered "${reply:-(none)}"
        printf -v "$__outvar" '%s' "$reply"
        return 0
    done
}

# --- Password ---------------------------------------------------------------
# _read_masked <outvar>
#
# Reads a password and prints one * per character. With no echo at all, an
# operator cannot tell whether the keyboard works, and types the password again
# on top of the first attempt. Backspace removes the last character and its *.
_read_masked() {
    local __out="$1" __pw="" __ch
    while IFS= read -rs -n1 __ch; do
        # Enter arrives as an empty read. Ctrl-D arrives as a byte because
        # read -n1 turns off line mode, so treat it as the end of input too.
        [ -z "$__ch" ] && break
        [ "$__ch" = $'\x04' ] && break
        if [ "$__ch" = $'\x7f' ] || [ "$__ch" = $'\b' ]; then
            if [ -n "$__pw" ]; then
                __pw="${__pw%?}"
                printf '\b \b' >&2
            fi
            continue
        fi
        __pw+="$__ch"
        printf '*' >&2
    done
    printf -v "$__out" '%s' "$__pw"
}

# --- Password ---------------------------------------------------------------
# ask_password <outvar> <question> [confirm-question]
#
# Typed twice and compared, because the MySQL root password is being CHOSEN at
# this prompt rather than recalled, and a typo is only discovered later by
# whoever tries to restore a backup.
#
# Pass an empty confirm-question to ask once. That is for the other case: a
# password that already exists and is being RECALLED, where there is nothing to
# protect against — the wrong answer is rejected by MySQL a second later, and
# asking twice only invites the operator to type their typo twice.
ask_password() {
    local __outvar="$1" question="$2" confirm_question="${3-Confirm password}"
    local first second rc

    if ! ui_interactive; then
        printf -v "$__outvar" '%s' ''
        return 1
    fi

    while true; do
        if [ "$(ui_renderer)" = "gum" ]; then
            printf '\n \033[1m%s\033[0m\n' "$question" >&2
            rc=0
            first=$(gum input --password) || rc=$?
            _ui_gum_failed "$rc" && continue
            _ui_answered "********"
            if [ -n "$confirm_question" ]; then
                printf ' \033[1m%s\033[0m\n' "$confirm_question" >&2
                rc=0
                second=$(gum input --password) || rc=$?
                _ui_gum_failed "$rc" && continue
                _ui_answered "********"
            else
                second="$first"
            fi
        else
            printf '\n \033[1m%s\033[0m\n > ' "$question" >&2
            _read_masked first
            if [ -n "$confirm_question" ]; then
                printf '\n \033[1m%s\033[0m\n > ' "$confirm_question" >&2
                _read_masked second
            else
                second="$first"
            fi
            echo >&2
        fi

        if [ -z "$first" ]; then
            print error "The password cannot be empty. Type a password, then press enter."
            continue
        fi
        if [ "$first" != "$second" ]; then
            print error "The two passwords do not match. Type them again."
            continue
        fi
        [ -n "$confirm_question" ] && print success "The passwords match."

        printf -v "$__outvar" '%s' "$first"
        return 0
    done
}

# --- Recap ------------------------------------------------------------------
# ui_recap "Label: value" ...
#
# Everything collected, on one screen, before the unattended phase starts. This
# is the last moment at which a wrong answer is free to fix, and it is the only
# place the operator sees their answers next to each other — which is what makes
# "Domain name: sts.example.org" next to "STS URL: https://sts.example.org"
# look as wrong as it is.
ui_recap() {
    print header "Check your answers before setup starts"
    local line
    for line in "$@"; do
        printf '   \033[1;96m%-24s\033[0m %s\n' "${line%%:*}" "${line#*: }"
    done
    echo
}

# ===========================================================================
# Hostnames and /etc/hosts
#
# A name typed at the domain prompt lands in two places: an Apache ServerName,
# where a wrong value is merely cosmetic, and /etc/hosts, where a wrong value
# takes a real server off the air for this machine. Everything below guards the
# second one.
# ===========================================================================

# Reduce whatever was typed to a bare hostname: scheme, credentials, port, path
# and trailing dot removed, lowercased. Prints nothing when nothing survives.
normalize_hostname_input() {
    local raw="$1"
    raw="$(printf '%s' "$raw" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
    raw="$(printf '%s' "$raw" | sed -E 's|^[A-Za-z][A-Za-z0-9+.-]*://||')"
    raw="${raw%%\?*}"
    raw="${raw%%/*}"
    raw="${raw##*@}"
    raw="${raw%%:*}"
    raw="${raw%.}"
    printf '%s' "$raw" | tr '[:upper:]' '[:lower:]'
}

is_valid_hostname() {
    local name="$1"
    [ -n "$name" ] || return 1
    [ ${#name} -le 253 ] || return 1
    [[ "$name" == *..* ]] && return 1
    [[ "$name" =~ ^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$ ]] || return 1
    return 0
}

# The address /etc/hosts maps a name to, if any. Comments and trailing comments
# are stripped and the first match wins, which is what the resolver does.
hosts_file_lookup() {
    local name
    name="$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]')"
    [ -r /etc/hosts ] || return 0
    awk -v want="$name" '
        { sub(/#.*/, "") }
        NF < 2 { next }
        {
            for (i = 2; i <= NF; i++) {
                if (tolower($i) == want) { print $1; exit }
            }
        }
    ' /etc/hosts 2>/dev/null
}

# Every address this machine answers on, loopback included.
local_ip_addresses() {
    printf '127.0.0.1\n::1\n0.0.0.0\n'
    if command -v ip >/dev/null 2>&1; then
        ip -o addr show 2>/dev/null |
            awk '{for (i = 1; i <= NF; i++) if ($i == "inet" || $i == "inet6") {split($(i+1), a, "/"); print a[1]}}'
    fi
}

ip_is_local() {
    local candidate="$1" addr
    [ -n "$candidate" ] || return 1
    while read -r addr; do
        [ "$addr" = "$candidate" ] && return 0
    done < <(local_ip_addresses)
    return 1
}

# What DNS says a name is. This consults /etc/hosts too, which is correct at the
# moment of asking: the entry under consideration has not been written yet, so a
# hit here means some other machine already owns the name.
dns_resolve_host() {
    local name="$1"
    command -v getent >/dev/null 2>&1 || return 0
    getent ahostsv4 "$name" 2>/dev/null | awk 'NR==1 {print $1}'
}

# Does /etc/hosts point a name at this machine when the name belongs elsewhere?
# This is the check that finds an already-broken box, so it deliberately asks
# only about /etc/hosts and not about DNS: once the bad line is in place, DNS
# lookups return 127.0.0.1 too and the evidence disappears.
hosts_file_shadows() {
    local name="$1" mapped
    mapped="$(hosts_file_lookup "$name")"
    [ -n "$mapped" ] || return 1
    ip_is_local "$mapped"
}

# Add "127.0.0.1 <name>" — but only when doing so cannot steal a name from a
# real server. Returns 0 when the entry is present, 1 when it was refused.
hosts_file_add_local() {
    local name="$1" mapped resolved

    if ! is_valid_hostname "$name"; then
        print warning "Not adding '${name}' to /etc/hosts: that is not a valid hostname."
        log_action "Refused /etc/hosts entry for invalid name: ${name}"
        return 1
    fi

    # An IP address is never looked up in /etc/hosts, so an entry for one
    # does nothing: there is nothing to add, whatever the address.
    if [[ "$name" =~ ^[0-9]+(\.[0-9]+){3}$ ]]; then
        log_action "No /etc/hosts entry for ${name}: an IP address needs none"
        return 0
    fi

    mapped="$(hosts_file_lookup "$name")"
    if [ -n "$mapped" ]; then
        print info "${name} is already in /etc/hosts (${mapped})."
        return 0
    fi

    resolved="$(dns_resolve_host "$name")"
    if [ -n "$resolved" ] && ! ip_is_local "$resolved"; then
        # Not a fault. A server behind a router or firewall resolves its own
        # public name to the router's address, which it does not hold, and
        # usually needs no entry. The warning that said "not this machine" read
        # as a broken DNS record. The entry is still left out, because the
        # name may belong to another server. A router that does not loop
        # traffic back leaves this machine unable to reach itself by that
        # name, so the operator is told which line to add then.
        print info "${name} resolves to ${resolved}, an address this machine does not have."
        print info "That is normal when a router or firewall forwards that address to this server."
        print info "Not added to /etc/hosts, so this machine reaches ${name} through ${resolved}."
        print info "If it cannot, because the router does not loop traffic back, add this line to /etc/hosts: 127.0.0.1 ${name}"
        log_action "Refused /etc/hosts entry for ${name}: resolves to ${resolved}"
        return 1
    fi

    printf '127.0.0.1 %s # added by intelis setup\n' "$name" >>/etc/hosts
    print info "Added ${name} to /etc/hosts"
    log_action "Added ${name} to hosts file"
    return 0
}

# ===========================================================================
# External drives, for the scripts that let an operator pick one from a list.
# The caller sets LIS_PATH first.
# ===========================================================================

# The whole disks holding this machine's own system or installation, one per
# line. Nothing on them is offered: a backup on the disk it protects is not a
# backup.
system_disks() {
  local m src
  for m in / /boot /boot/efi "$LIS_PATH"; do
    src="$(findmnt -no SOURCE -T "$m" 2>/dev/null)" || continue
    src="${src%%\[*}" # btrfs subvolumes read /dev/sda2[/@]
    [[ "$src" == /dev/* ]] || continue
    lsblk -lspno NAME,TYPE "$src" 2>/dev/null | awk '$2=="disk"{print $1}'
  done | sort -u
}

# lsblk -P prints KEY="value" pairs and escapes anything unusual in a value as
# \xNN, so a label with a space or a quote in it cannot break the parsing.
lsblk_field() {
  local re="(^|[[:space:]])${2}=\"([^\"]*)\""
  [[ "$1" =~ $re ]] || return 0
  printf '%b' "${BASH_REMATCH[2]}"
}

# ':' separates the fields of a menu row.
menu_safe() { printf '%s' "$1" | tr ':' '-'; }

# Fills DRIVE_KEYS (UUIDs, in lsblk order) and the per-UUID maps.
declare -a DRIVE_KEYS=()
declare -A DRIVE_DEV=() DRIVE_FS=() DRIVE_LABEL=() DRIVE_DESC=()
# shellcheck disable=SC2034  # the scripts that call it read these
list_drives() {
  DRIVE_KEYS=(); DRIVE_DEV=(); DRIVE_FS=(); DRIVE_LABEL=(); DRIVE_DESC=()
  local sys line dev type fs size uuid label mnt disk model
  sys="$(system_disks)"
  while IFS= read -r line; do
    dev="$(lsblk_field "$line" NAME)";  type="$(lsblk_field "$line" TYPE)"
    fs="$(lsblk_field "$line" FSTYPE)"; size="$(lsblk_field "$line" SIZE)"
    uuid="$(lsblk_field "$line" UUID)"; label="$(lsblk_field "$line" LABEL)"
    mnt="$(lsblk_field "$line" MOUNTPOINT)"
    case "$type" in part|disk) ;; *) continue ;; esac
    # lsblk reads these from udev's database. Where udev has not probed the
    # drive (a minimal system, or a drive that has just been plugged in), ask
    # the drive itself.
    if [ -z "$uuid" ] && command -v blkid >/dev/null 2>&1; then
      fs="$(blkid -s TYPE -o value "$dev" 2>/dev/null || true)"
      uuid="$(blkid -s UUID -o value "$dev" 2>/dev/null || true)"
      label="$(blkid -s LABEL -o value "$dev" 2>/dev/null || true)"
    fi
    [ -n "$uuid" ] && [ -n "$fs" ] || continue
    case "$fs" in swap|LVM2_member|crypto_LUKS|linux_raid_member|zfs_member|squashfs|erofs|iso9660|udf) continue ;; esac
    case "$mnt" in /|/boot|/boot/*|/snap/*|"[SWAP]") continue ;; esac
    [ -z "${DRIVE_DEV[$uuid]:-}" ] || continue # a cloned drive repeats a UUID
    disk="$(lsblk -lspno NAME,TYPE "$dev" 2>/dev/null | awk '$2=="disk"{print $1; exit}')"
    if [ -n "$disk" ] && [ -n "$sys" ] && grep -qxF "$disk" <<<"$sys"; then continue; fi
    model="$(lsblk -dno VENDOR,MODEL "${disk:-$dev}" 2>/dev/null | tr -s '[:space:]' ' ' | sed 's/^ //;s/ $//')"
    DRIVE_KEYS+=("$uuid")
    DRIVE_DEV[$uuid]="$dev"
    DRIVE_FS[$uuid]="$fs"
    DRIVE_LABEL[$uuid]="$(menu_safe "${label:-Unnamed drive} (${size})")"
    DRIVE_DESC[$uuid]="$(menu_safe "${model:+${model} · }${fs} · ${dev}")"
  done < <(lsblk -Ppno NAME,TYPE,FSTYPE,SIZE,UUID,LABEL,MOUNTPOINT 2>/dev/null)
}

# ===========================================================================
# Moving a lab to another machine
#
# scripts/move-lab.sh closes the lab on the old machine and writes everything
# it holds into one encrypted file. setup.sh --move-file opens that file on the
# new machine. Both sides, and the scripts that must leave a moving lab alone,
# use the functions below.
# ===========================================================================

# The file that says an installation is closed for a move. Kept in /etc, which
# root owns, so a restart keeps the lab closed and the web server's account
# cannot reopen it.
move_lock_file() { # move_lock_file <lis_path>
    local path
    path="$(readlink -f "$1" 2>/dev/null || printf '%s' "$1")"
    printf '%s/%s' "${INTELIS_MOVE_STATE_DIR:-/etc/intelis/moving}" "$(printf '%s' "${path#/}" | tr '/' '_')"
}

lab_is_moving() { # lab_is_moving <lis_path>
    [ -f "$(move_lock_file "$1")" ]
}

# A new move code: 16 digits, easy to copy onto paper and to type. Its length and
# the slow key setting in move_encrypt together make trying every code take too
# long, so neither may be made weaker. 12 digits were too few for that. Bytes
# from 250 up are left out: with them, 0 to 5 would come up more often than 6
# to 9.
move_code_new() {
    local code="" byte
    while [ "${#code}" -lt 16 ]; do
        byte="$(od -An -N1 -tu1 /dev/urandom | tr -d ' ')"
        [ -n "$byte" ] || return 1
        [ "$byte" -ge 250 ] || code+="$((byte % 10))"
    done
    printf '%s-%s-%s-%s' "${code:0:4}" "${code:4:4}" "${code:8:4}" "${code:12:4}"
}

# A typed code as it was made: no dashes or spaces, and letters read as the
# digits they look like. Earlier versions made codes of 16 letters and
# digits, then of 12 digits. Their files still open. Prints nothing and returns
# 1 when it cannot be a code.
move_code_clean() { # move_code_clean <typed code>
    local code
    code="$(printf '%s' "$1" | tr -d '[:space:]-' | tr '[:lower:]' '[:upper:]' | tr 'OIL' '011')"
    [[ "$code" =~ ^[0-9]{12}$ || "$code" =~ ^[0-9A-HJKMNP-TV-Z]{16}$ ]] || return 1
    printf '%s' "$code"
}

# gpg with a home of its own, removed afterwards, and the code passed on a file
# descriptor, so it is never in a process list or in root's keyring.
#
# Never give it --output /dev/null: a newer gpg writes to a .part file and
# renames that, which as root replaces the device itself. Redirect instead.
_move_gpg() { # _move_gpg <clean code> <gpg arguments...>
    local code="$1" home rc=0
    shift
    home="$(mktemp -d)" || return 1
    GNUPGHOME="$home" gpg --batch --yes --quiet --no-tty --pinentry-mode loopback \
        --passphrase-fd 3 "$@" 3< <(printf '%s' "$code") || rc=$?
    GNUPGHOME="$home" gpgconf --kill gpg-agent >/dev/null 2>&1 || true
    rm -rf "$home"
    return "$rc"
}

# Encrypts stdin to stdout. The databases inside are compressed already.
move_encrypt() { # move_encrypt <clean code>
    _move_gpg "$1" --symmetric --cipher-algo AES256 --s2k-digest-algo SHA512 \
        --s2k-count 65011712 --compress-algo none --output -
}

# Whether the code opens the file. Reads only its start, so a typing mistake is
# known at once however large the file is.
move_code_opens() { # move_code_opens <file> <clean code>
    local status
    status="$(head -c 262144 "$1" 2>/dev/null | _move_gpg "$2" --status-fd 4 --output - --decrypt 4>&1 >/dev/null 2>&1 || true)"
    [[ "$status" == *"[GNUPG:] PLAINTEXT "* ]]
}

# Reads the whole file. gpg checks its integrity code at the end, so a file cut
# short or damaged on the drive fails here.
move_file_verify() { # move_file_verify <file> <clean code>
    _move_gpg "$2" --output - --decrypt "$1" >/dev/null 2>&1
}

# Unpacks the file into an empty folder only root can read. Fails, leaving
# nothing there, unless all of it arrived whole.
move_file_unpack() { # move_file_unpack <file> <clean code> <folder>
    local file="$1" code="$2" dest="$3"
    rm -rf "$dest"
    mkdir -p "$dest" && chmod 700 "$dest" || return 1
    if {
        _move_gpg "$code" --output - --decrypt "$file" 2>/dev/null |
            tar -xf - -C "$dest" --no-same-owner --no-same-permissions 2>/dev/null
        [ "${PIPESTATUS[*]}" = "0 0" ]
    } && [ -s "${dest}/move.txt" ] && [ -z "$(find "$dest" ! -type f ! -type d -print -quit)" ]; then
        return 0
    fi
    rm -rf "$dest"
    return 1
}

# One value from the move's own notes. Read as text, never run.
move_note() { # move_note <folder> <name>
    sed -n "s/^${2}=//p" "${1}/move.txt" 2>/dev/null | head -n 1
}

# Whether a value read from a move file is a web address and nothing more.
move_url_is_plain() { # move_url_is_plain <address>
    [[ "$1" =~ ^https?://[A-Za-z0-9._-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?$ ]]
}

# How many rows the tables that matter hold, one "table=rows" per line. Taken
# on both machines and compared, so a restore that lost records is caught.
# Returns 1 when the database cannot answer.
move_table_counts() { # move_table_counts <database> [mysql arguments...]
    local db="$1" table have rows
    shift
    have="$(mysql "$@" -Nse "SELECT table_name FROM information_schema.tables WHERE table_schema = '${db}'")" || return 1
    for table in form_vl form_eid form_covid19 form_hepatitis form_tb form_cd4 form_generic \
        covid19_tests tb_tests generic_test_results batch_details facility_details user_details; do
        grep -qxF "$table" <<<"$have" || continue
        rows="$(mysql "$@" -Nse "SELECT COUNT(*) FROM \`${db}\`.\`${table}\`")" || return 1
        printf '%s=%s\n' "$table" "$rows"
    done
}
