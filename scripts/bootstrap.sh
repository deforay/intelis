#!/bin/bash
set -Eeuo pipefail

# Brings a machine's InteLIS commands up to date, and does nothing else.
#
# To use this script:
#   sudo bash -c "$(curl -fsSL https://raw.githubusercontent.com/deforay/intelis/master/scripts/bootstrap.sh)"
#
# or, with wget:
#   sudo bash -c "$(wget -qO- https://raw.githubusercontent.com/deforay/intelis/master/scripts/bootstrap.sh)"
#
# Run it once per machine. After it, `intelis update` updates the installation,
# and every other `intelis` command works, on a machine of any age.
#
# Why this exists
#
# /usr/local/bin/intelis used to be a thin composer wrapper, and on a machine
# that has not taken an upgrade since the dispatcher shipped it still is. There,
# `intelis update` means `composer update` — which rewrites composer.lock to
# whatever upstream released that morning and installs the development toolchain
# onto a server running a lab. The command cannot fix itself, because the fixed
# version only arrives with an upgrade that the broken command is what you would
# have used to get.
#
# So this breaks the circle from outside: it installs the current commands
# directly, and then the normal ones are safe to use.
#
# Note the invocation above is `bash -c "$(curl …)"`, not `curl … | bash`.
# Piping would make this script bash's standard input, which is fine here — this
# script asks nothing — but it is the habit that ruins the two scripts it
# installs. Both of those prompt, and a piped run answers their questions with
# their own text. setup.sh refuses to start when piped for exactly that reason.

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
RAW_BASE="https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF}"

print() {
  local type=${1:-info}; shift || true
  local message=${1:-};  shift || true
  case "$type" in
    error)   printf "\033[1;91m❌ Error:\033[0m %s\n" "$message" >&2 ;;
    success) printf "\033[1;92m✅ Success:\033[0m %s\n" "$message" ;;
    warning) printf "\033[1;93m⚠️ Warning:\033[0m %s\n" "$message" ;;
    *)       printf "\033[1;96mℹ️ Info:\033[0m %s\n" "$message" ;;
  esac
}

if [ "$(id -u)" -ne 0 ]; then
  print error "Need admin privileges. Run it with sudo."
  exit 1
fi

fetch() { # fetch <url> <destination>
  if command -v curl >/dev/null 2>&1; then
    curl -fsSL -o "$2" "$1"
  elif command -v wget >/dev/null 2>&1; then
    wget -q -O "$2" "$1"
  else
    print error "Neither curl nor wget is installed, so nothing can be downloaded."
    return 1
  fi
}

# install_file <source-path-in-repo> <destination> <mode> [a line a good copy holds]
# Written beside the destination and moved over it, so the copy already there
# stays until the new one is complete: a full disk or a failed download leaves
# the machine as it was. The move replaces a link rather than writing through it:
# /usr/local/bin/intelis is a link into the installation on machines set up by
# older releases, and writing through it would edit a file in the install tree.
install_file() {
  local src=$1 dest=$2 mode=$3 marker=${4:-} name tmp
  name="$(basename "$dest")"
  mkdir -p "$(dirname "$dest")"
  if ! tmp="$(mktemp "${dest}.XXXXXX" 2>/dev/null)"; then
    print error "Could not write ${name} into $(dirname "$dest")."
    return 1
  fi

  if ! fetch "${RAW_BASE}/${src}" "$tmp"; then
    rm -f "$tmp"
    print error "Could not download ${name}. Check this machine's internet connection."
    return 1
  fi

  # A download cut short is still a file, and installing half a script gives a
  # syntax error from a line nobody wrote. Cheap to rule out.
  if [ "$(head -c 2 "$tmp")" != '#!' ] || { [ -n "$marker" ] && ! grep -q "$marker" "$tmp"; }; then
    rm -f "$tmp"
    print error "What came back for ${name} is not what was asked for. This machine may be behind a portal that intercepted the download."
    return 1
  fi

  if ! chmod "$mode" "$tmp" || ! mv -f "$tmp" "$dest"; then
    rm -f "$tmp"
    print error "Could not install ${name}. The copy already there, if any, is unchanged."
    return 1
  fi

  print success "${name} installed"
}

# install_command <source-path-in-repo> <name-in-/usr/local/bin>
install_command() {
  install_file "$1" "/usr/local/bin/$2" 0755
}

printf "\n\033[1;96mUpdating this machine's InteLIS commands\033[0m\n\n"

install_command intelis intelis
install_command scripts/upgrade.sh intelis-update

# The recovery commands, so a machine that loses its connection can still be
# restored from a backup, have its database repaired and be checked. Each is a
# copy root owns: the intelis command refuses to run one from the install, which
# the web server's account can change. One that cannot be downloaded leaves the
# rest, and the commands above, in place.
# The library they load, from the same commit, so they start with no network.
install_file scripts/shared-functions.sh /usr/local/lib/intelis/shared-functions.sh 0644 '^ask_choice()' || true
chmod go-w /usr/local/lib/intelis 2>/dev/null || true
install_command scripts/restore-backup.sh intelis-restore || true
install_command scripts/remote-backup.sh intelis-backup-setup || true
install_command scripts/mysql-doctor.sh intelis-fix-database || true
install_command scripts/intelis-doctor.sh intelis-doctor || true
install_command scripts/default-host-setup.sh intelis-host-setup || true
install_command scripts/move-lab.sh intelis-move || true

echo
print success "Done. This machine's commands are current."
echo
print info "Update InteLIS      : intelis update"
print info "Check the machine   : intelis check"
print info "See the menu        : intelis"
echo
