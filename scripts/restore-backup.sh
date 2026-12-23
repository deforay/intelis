#!/bin/bash
set -Eeuo pipefail

# Fetches an InteLIS backup back from wherever remote-backup.sh sent it.
#
# To use this script:
#   intelis restore
#
# On a machine with no InteLIS on it yet, fetch it directly instead:
#   cd ~
#   wget -O restore-backup.sh https://raw.githubusercontent.com/deforay/intelis/master/scripts/restore-backup.sh
#   chmod u+x restore-backup.sh
#   sudo ./restore-backup.sh
#
# It connects to the backup server, Windows share, or drive, shows every lab
# stored there, and copies the chosen one back to this machine. It then either
# prints the exact command to rebuild a machine from it, or — on a machine that
# already runs InteLIS — restores the database in place.
#
# Options:
#   --list    Only show which labs are stored at the backup destination
#   --help    Show usage

trap 'echo -e "\033[1;91m❌ Error:\033[0m restore failed at line $LINENO (status $?)"' ERR

CONF_FILE="/etc/intelis/backup.conf"
SSH_CONTROL="/tmp/intelis-restore-ssh-%r@%h:%p"

# Deliberately not named MOUNT_POINT or SMB_CRED_FILE. Reading backup.conf below
# defines those names, and it must not be able to redirect this script's mount.
RESTORE_MOUNT="/mnt/intelis-restore"
RESTORE_CRED="/etc/intelis/smb-restore.cred"

ACTION="restore"
case "${1:-}" in
  "")        ACTION="restore" ;;
  --list)    ACTION="list" ;;
  --help|-h) sed -n '4,/^$/{ /^#/p; }' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
  *)         echo "Unknown option: $1"; echo "To see the options, run: intelis restore --help"; exit 2 ;;
esac

# Checked before anything else: the shared-functions bootstrap below writes
# under /usr/local/lib, so a non-root run has to fail here rather than partway
# through with a permission error nobody can read.
if [ "$(id -u)" -ne 0 ]; then
  echo "This needs administrator rights. Run it again with sudo:"
  echo "    sudo intelis restore"
  exit 1
fi

# --- helpers ------------------------------------------------------------------
#
# print, and the gum-aware ask_* prompt layer, come from shared-functions.sh, so
# this script asks its questions exactly the way setup.sh does: menus where the
# answer space is closed, validation that re-asks instead of quietly accepting,
# and gum rendering wherever gum is installed.
#
# INTELIS_TRACK is pinned before sourcing. shared-functions.sh resolves the
# ref labs follow at source time with an untimed `git ls-remote`, and nothing
# in this script upgrades anything, so that lookup is pure latency here. This is
# the script an operator reaches for when a machine has already gone wrong, and
# a dead link must not hang it before the first question is asked.
INTELIS_TRACK="${INTELIS_TRACK:-master}"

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

if command -v wget >/dev/null 2>&1; then
  download_to() { wget -q --timeout=15 --tries=1 -O "$1" "$2"; }
elif command -v curl >/dev/null 2>&1; then
  download_to() { curl -fsSL --connect-timeout 10 --max-time 30 -o "$1" "$2"; }
else
  download_to() { return 1; }
fi

# Stage the download and swap it in only once it looks like the real thing:
# `wget -O` and `curl -o` both truncate the destination before transferring, so
# a network hiccup leaves a zero-byte file that exists, sources cleanly, and
# defines nothing. Same guard as setup.sh, where that reached a lab.
fetch_shared_fn() {
  local dest="$1" url="$2" tmp
  tmp="$(mktemp "${dest}.XXXXXX" 2>/dev/null)" || return 1
  if download_to "$tmp" "$url" && [ -s "$tmp" ] && grep -q '^ask_choice()' "$tmp"; then
    # mktemp makes the staging file 0600, and mv keeps that. Set it back to a
    # readable mode: this is a library other scripts source, not a secret.
    chmod 0644 "$tmp"
    mv -f "$tmp" "$dest"
    return 0
  fi
  rm -f "$tmp"
  return 1
}

fetch_shared_fn "$SHARED_FN_PATH" "$SHARED_FN_URL" || true

if [ ! -r "$SHARED_FN_PATH" ]; then
  echo "Could not download shared-functions.sh and there is no copy at $SHARED_FN_PATH."
  echo "Fetch it onto this machine, then run this again:"
  echo "  sudo mkdir -p $(dirname "$SHARED_FN_PATH")"
  echo "  sudo wget -O $SHARED_FN_PATH $SHARED_FN_URL"
  exit 1
fi

intelis_require_trusted_shared_fn "$SHARED_FN_PATH"
# shellcheck disable=SC1090
source "$SHARED_FN_PATH"
intelis_require_shared_fn_version 80

# Present is not the same as usable — a truncated copy sources without error and
# defines nothing.
if ! declare -F ask_choice >/dev/null 2>&1; then
  echo "shared-functions.sh at $SHARED_FN_PATH is unusable (truncated or corrupt)."
  echo "Delete it and run this again: sudo rm -f $SHARED_FN_PATH"
  exit 1
fi

require_cmd() { command -v "$1" >/dev/null 2>&1 || { print error "The '$1' command is not installed. Install it, then run this again."; exit 1; }; }

trim() {
  local s=$1
  s="${s#"${s%%[![:space:]]*}"}"
  s="${s%"${s##*[![:space:]]}"}"
  printf '%s' "$s"
}

no_more_input() {
  print error "Ran out of answers. The input ended before the questions did."
  print info  "Run this directly in a terminal: intelis restore"
  exit 1
}

# Which lab gets restored is being CHOSEN at these prompts, so an unanswered
# question must never resolve itself. ask_text and ask_choice fall back to their
# defaults when nobody is there to answer, which is right for setup.sh and wrong
# here: this script overwrites a live database, and a default nobody picked
# would overwrite it with the wrong lab. Checked once, up front, rather than
# after each read.
#
# Guarded at the point a question is actually asked, not once up front. --list
# only reads the destination and prints it, so it stays usable from cron or a
# pipe when the saved settings already answer everything; it fails here only if
# it reaches a question nobody is there to answer.

validate_nonempty() {
  [ -n "$(trim "$1")" ] && return 0
  print error "This cannot be left empty. Type an answer, then press enter."
  return 1
}

validate_full_path() {
  validate_nonempty "$1" || return 1
  case "$(trim "$1")" in
    /*) return 0 ;;
  esac
  print error "'$1' is not a full path. A full path starts with /, for example /var/intelis-restore."
  return 1
}

# ask <var> <prompt> [default] [validator]: kept as the local spelling so every
# call site below reads the same as it always did, now rendered by gum where
# available. The validator defaults to validate_nonempty.
ask() {
  ui_interactive || no_more_input
  local __var=$1 prompt=$2 default=${3:-} validator=${4:-validate_nonempty}
  ask_text "$__var" "$default" "$prompt" "$validator"
  printf -v "$__var" '%s' "$(trim "${!__var}")"
}

# Deliberately not ask_password: that asks twice and compares, which is right
# when a password is being invented and wrong here. These are existing Windows
# and SSH passwords being recalled, and asking twice for one only invites a
# mistyped confirmation of a correct password.
ask_secret() {
  ui_interactive || no_more_input
  local __var=$1 prompt=$2 input
  while true; do
    if [ "$(ui_renderer)" = "gum" ]; then
      # gum clears its box on enter: the question is printed above it, and the
      # answer as ******** below, so neither vanishes from the screen.
      printf '\n \033[1m%s\033[0m\n' "$prompt" >&2
      input=$(gum input --password 2>/dev/null) || input=""
      printf '   \033[1;96m›\033[0m ********\n' >&2
    else
      printf '\n \033[1m%s\033[0m\n > ' "$prompt" >&2
      # One * per character typed, so the operator can see the keyboard works.
      # An older cached shared-functions.sh lacks _read_masked: read hidden then.
      if declare -F _read_masked >/dev/null 2>&1; then
        _read_masked input
      else
        read -r -s input || no_more_input
      fi
      echo >&2
    fi
    [ -n "$input" ] && break
    print warning "The password cannot be empty. Type it, then press enter."
  done
  printf -v "$__var" '%s' "$input"
}

confirm() { ui_interactive || no_more_input; ask_yes_no "$1" no; }

# choose <var> <default-key> <question> <key:label:description>...
# ask_choice with the same refusal to answer itself: its own fallback to the
# default key is right for setup.sh, where every default is safe, and wrong for
# a script that picks which lab's database gets overwritten.
choose() {
  ui_interactive || no_more_input
  ask_choice "$@"
}

cleanup() {
  # Close the shared SSH connection so no stray agent is left behind.
  if [ "${SRC_MODE:-}" = "ssh" ] && [ -n "${SSH_HOST:-}" ]; then
    ssh -o ControlPath="$SSH_CONTROL" -O exit "${SSH_USER}@${SSH_HOST}" 2>/dev/null || true
  fi
  # The copy is on this machine by now, so the share does not need to stay mounted.
  if mountpoint -q "$RESTORE_MOUNT" 2>/dev/null; then
    umount "$RESTORE_MOUNT" 2>/dev/null || true
  fi
  # Ad-hoc SMB credentials are needed only for this run. The backup machine's
  # saved credential file has a different path and is never removed here.
  [ "${REMOVE_RESTORE_CRED:-false}" = true ] && rm -f "$RESTORE_CRED"
  # Only symlinks to the drive; removing them leaves the drive untouched.
  [ -n "${FLAT_TMP:-}" ] && rm -rf "$FLAT_TMP"
  return 0
}
trap cleanup EXIT

# --- preflight ----------------------------------------------------------------

require_cmd rsync
require_cmd awk

# Best-effort, bounded, and never fatal: gum is a nicety here exactly as it is
# in setup.sh, and the plain prompts below are already correct without it.
ensure_gum || true

print header "InteLIS restore"

# --- where is the backup? -----------------------------------------------------

SRC_MODE=""; SSH_USER=""; SSH_HOST=""; SSH_PORT="22"; SSH_KEY=""
SMB_HOST=""; SMB_SHARE=""; SMB_USER=""; SMB_VERS=""
LOCAL_ROOT=""; LOCAL_UUID=""; SRC_BASE=""; FLAT_TMP=""
REMOVE_RESTORE_CRED=false

# On the original machine the backup settings are already known, so there is
# nothing to type. On a replacement machine they are not, so ask.
if [ -f "$CONF_FILE" ]; then
  # shellcheck disable=SC1090
  . "$CONF_FILE"
  SRC_MODE="${DEST_MODE:-}"
  SRC_BASE="${DEST_BASE:-}"
  print info "Using the backup settings already on this machine ($CONF_FILE)."
  case "$SRC_MODE" in
    ssh)   print info "Backup server: ${SSH_USER}@${SSH_HOST}" ;;
    smb)   print info "Windows share: //${SMB_HOST}/${SMB_SHARE}" ;;
    local) print info "Drive: ${LOCAL_ROOT}" ;;
  esac
  # Listing only reads the destination, so there is nothing to agree to. Asking
  # "Fetch the backup from there?" ahead of a --list describes something that is
  # not about to happen, and it stops the listing being usable from anywhere
  # without a person sitting at the keyboard.
  if [ "$ACTION" != "list" ]; then
    confirm "Fetch the backup from there?" || SRC_MODE=""
  fi
fi

if [ -z "$SRC_MODE" ]; then
  choose SRC_MODE ssh "Where is the backup stored?" \
    "ssh:On another Linux machine:Fetched over SSH from a server on the network." \
    "smb:In a shared folder on a Windows machine:Fetched over SMB from a folder shared from Windows." \
    "local:On a USB or external drive plugged into this machine:Read from a drive attached to this machine."
  SRC_BASE=""
fi

# --- connect ------------------------------------------------------------------

SSH_ARGS=()

connect_ssh() {
  if ! command -v ssh >/dev/null 2>&1; then
    print info "Installing the SSH client..."
    apt-get update -y >/dev/null 2>&1 || true
    apt-get install -y openssh-client >/dev/null || { print error "Could not install openssh-client."; exit 1; }
  fi
  # ControlMaster keeps one authenticated connection open, so a password is
  # typed once instead of at every step.
  SSH_ARGS=(-o ControlMaster=auto -o ControlPath="$SSH_CONTROL" -o ControlPersist=10m
            -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10 -p "$SSH_PORT")
  [ -n "$SSH_KEY" ] && [ -f "$SSH_KEY" ] && SSH_ARGS+=(-i "$SSH_KEY")

  while true; do
    if [ -z "$SSH_HOST" ]; then
      ask SSH_USER "Username on the backup server" "${SSH_USER:-}"
      ask SSH_HOST "Hostname or IP of the backup server" ""
      ask SSH_PORT "SSH port" "22"
      SSH_ARGS=(-o ControlMaster=auto -o ControlPath="$SSH_CONTROL" -o ControlPersist=10m
                -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10 -p "$SSH_PORT")
      [ -n "$SSH_KEY" ] && [ -f "$SSH_KEY" ] && SSH_ARGS+=(-i "$SSH_KEY")
    fi
    print info "Connecting to ${SSH_HOST}. If asked, type the password of ${SSH_USER} on that server."
    if ssh -n "${SSH_ARGS[@]}" "${SSH_USER}@${SSH_HOST}" true; then
      print success "Connected"
      break
    fi
    print warning "Could not connect to ${SSH_HOST}. Check the username, the address, the port, and the password."
    confirm "Try different details?" || exit 1
    SSH_HOST=""
  done

  if [ -z "$SRC_BASE" ]; then
    local remote_home
    remote_home="$(ssh -n "${SSH_ARGS[@]}" "${SSH_USER}@${SSH_HOST}" 'printf %s "$HOME"')"
    SRC_BASE="${remote_home}/backups"
  fi
}

try_smb_mount() {
  local cred=$1 v
  mountpoint -q "$RESTORE_MOUNT" && umount "$RESTORE_MOUNT" 2>/dev/null || true
  for v in "${SMB_VERS:-3.1.1}" 3.0 2.1 1.0; do
    if mount -t cifs "//${SMB_HOST}/${SMB_SHARE}" "$RESTORE_MOUNT" \
         -o "credentials=${cred},vers=${v},uid=root,gid=root,iocharset=utf8,ro" 2>/dev/null; then
      return 0
    fi
  done
  return 1
}

connect_smb() {
  print info "Installing the tools needed to read Windows shares..."
  apt-get update -y >/dev/null 2>&1 || true
  apt-get install -y cifs-utils >/dev/null || { print error "Could not install cifs-utils."; exit 1; }

  mkdir -p /etc/intelis "$RESTORE_MOUNT"

  # On the machine that made the backups, the password is already saved. Use it
  # rather than asking for something the operator may not have to hand.
  local saved_cred="${SMB_CRED_FILE:-}"
  if [ -n "$SMB_HOST" ] && [ -n "$SMB_SHARE" ] && [ -n "$saved_cred" ] && [ -f "$saved_cred" ]; then
    if try_smb_mount "$saved_cred"; then
      print success "Connected to //${SMB_HOST}/${SMB_SHARE} using the saved credentials"
      SRC_BASE="${RESTORE_MOUNT}/backups"
      return
    fi
    print warning "The saved credentials no longer work. Asking for them again."
  fi

  local smb_pass
  while true; do
    ask SMB_HOST  "Windows hostname or IP" "${SMB_HOST:-}"
    ask SMB_SHARE "Name of the shared folder" "${SMB_SHARE:-}"
    ui_note "The Windows account that can read that shared folder." \
      "For a domain account, type DOMAIN\\name, for example HEALTH\\backup."
    ask SMB_USER  "Windows username" "${SMB_USER:-}"
    ask_secret smb_pass "Windows password for ${SMB_USER}"

    # mount.cifs does not split DOMAIN\name or DOMAIN/name in a credentials
    # file: the whole string is sent as the user name and Windows refuses it.
    # The domain goes on its own line, as remote-backup.sh writes it.
    local smb_name="$SMB_USER" smb_domain=""
    case "$SMB_USER" in
      *\\*) smb_domain="${SMB_USER%%\\*}"; smb_name="${SMB_USER#*\\}" ;;
      */*)  smb_domain="${SMB_USER%%/*}";  smb_name="${SMB_USER#*/}" ;;
    esac

    umask 077
    printf 'username=%s\npassword=%s\n' "$smb_name" "$smb_pass" > "$RESTORE_CRED"
    if [ -n "$smb_domain" ]; then
      printf 'domain=%s\n' "$smb_domain" >> "$RESTORE_CRED"
    fi
    REMOVE_RESTORE_CRED=true
    chmod 600 "$RESTORE_CRED"
    umask 022

    if try_smb_mount "$RESTORE_CRED"; then
      print success "Connected to //${SMB_HOST}/${SMB_SHARE}"
      break
    fi
    print warning "Could not connect. Check the name, the password, and that the folder is shared."
    rm -f "$RESTORE_CRED"
    confirm "Try again?" || exit 1
    SMB_HOST=""; SMB_SHARE=""; SMB_USER=""
  done
  SRC_BASE="${RESTORE_MOUNT}/backups"
}

connect_local() {
  # A drive chosen from the list at backup setup is mounted from /etc/fstab, and
  # its folder exists even when the drive is unplugged. Connect it first, or the
  # check below would read that empty folder on this machine's own disk.
  if [ -n "$LOCAL_UUID" ] && [ -n "$LOCAL_ROOT" ] && ! mountpoint -q "$LOCAL_ROOT"; then
    mount "$LOCAL_ROOT" >/dev/null 2>&1 || true
    if ! mountpoint -q "$LOCAL_ROOT"; then
      print warning "The backup drive is not plugged in. Plug it in and run this again, or type where the backups are."
      SRC_BASE=""
    fi
  fi
  # The settings file already names the drive on the machine that made the backup.
  if [ -n "$SRC_BASE" ] && [ -d "$SRC_BASE" ]; then
    print success "Reading from $SRC_BASE"
    return
  fi
  local default_root="${LOCAL_ROOT:-}" answer resolved flat rc choice key browse_key
  local -a options=() browse_options=()
  while true; do
    list_local_mounts
    options=()
    for key in "${!LOCAL_MOUNT_PATHS[@]}"; do
      options+=("${key}:${LOCAL_MOUNT_LABELS[$key]}:$(menu_safe "${LOCAL_MOUNT_PATHS[$key]}")")
    done
    options+=("rescan:Look again:Use this after plugging in the drive."
              "browse:Browse folders inside a drive:Open folders until you reach the backup."
              "folder:Drag or type a folder:Use this when you already have the folder open in Files.")

    if [ "${#LOCAL_MOUNT_PATHS[@]}" -eq 0 ]; then
      print warning "No mounted external drive was found. Plug it in, wait a few seconds, then choose Look again."
      choose choice "rescan" "Which drive holds the backup?" "${options[@]}"
    else
      choice=""
      for key in "${!LOCAL_MOUNT_PATHS[@]}"; do
        [ "${LOCAL_MOUNT_PATHS[$key]}" = "$default_root" ] && choice="$key"
      done
      [ -n "$choice" ] || choice=0
      choose choice "$choice" "Which drive holds the backup?" "${options[@]}"
    fi

    case "$choice" in
      rescan) default_root=""; continue ;;
      browse)
        if [ "${#LOCAL_MOUNT_PATHS[@]}" -eq 0 ]; then
          print warning "No mounted external drive was found."
          continue
        fi
        browse_key=0
        if [ "${#LOCAL_MOUNT_PATHS[@]}" -gt 1 ]; then
          browse_options=()
          for key in "${!LOCAL_MOUNT_PATHS[@]}"; do
            browse_options+=("${key}:${LOCAL_MOUNT_LABELS[$key]}:$(menu_safe "${LOCAL_MOUNT_PATHS[$key]}")")
          done
          choose browse_key "0" "Which drive should be browsed?" "${browse_options[@]}"
        fi
        if ! browse_local_folder "${LOCAL_MOUNT_PATHS[$browse_key]}"; then
          default_root=""
          continue
        fi
        answer="$BROWSED_FOLDER"
        ;;
      folder)
        ask answer "Drag the backup folder here from Files, or type its full path" "$default_root"
        answer="$(normalize_path_input "$answer")"
        ;;
      *) answer="${LOCAL_MOUNT_PATHS[$choice]}" ;;
    esac

    rc=0; resolved="$(resolve_local_root "$answer")" || rc=$?
    if [ "$rc" -eq 2 ]; then
      print warning "'$answer' matches more than one drive. Choose the drive from the list."
      default_root=""
      continue
    elif [ "$rc" -ne 0 ]; then
      print warning "'$answer' was not found. Check that the drive is plugged in, then choose Look again."
      default_root=""
      continue
    fi
    case "$resolved/" in
      /var/intelis-restore/*|/root/intelis-restore/*)
        print warning "'$resolved' is where this script puts its copy, not where the backup is. Choose the flash drive."
        default_root=""
        continue ;;
    esac
    LOCAL_ROOT="$resolved"
    # A backups folder copied by hand from an InteLIS machine, as the migration
    # guide describes, holds the dumps directly rather than one folder per lab.
    # Present it as a single lab so the rest of the script reads it unchanged.
    if flat="$(flat_dump_dir "$LOCAL_ROOT")"; then
      FLAT_TMP="$(mktemp -d)"
      # Named after the drive or folder, not "backups" or "db", so the menu and
      # the final "Restore ... now?" show which copy is about to be used.
      local lab_name="$LOCAL_ROOT"
      while case "$(basename "$lab_name")" in backups|db) true ;; *) false ;; esac; do
        lab_name="$(dirname "$lab_name")"
      done
      lab_name="$(basename "$lab_name")"
      mkdir -p "${FLAT_TMP}/${lab_name}/backups"
      ln -s "$flat" "${FLAT_TMP}/${lab_name}/backups/db"
      # The config backups hold the old database password an encrypted dump needs.
      if [ "$(basename "$flat")" = "db" ] && [ -d "$(dirname "$flat")/config" ]; then
        ln -s "$(dirname "$flat")/config" "${FLAT_TMP}/${lab_name}/backups/config"
      fi
      SRC_BASE="$FLAT_TMP"
      print success "Found InteLIS database backups in ${flat}"
      return
    fi
    if [ -d "${LOCAL_ROOT}/backups" ]; then SRC_BASE="${LOCAL_ROOT}/backups"; else SRC_BASE="$LOCAL_ROOT"; fi
    break
  done
  print success "Reading from $SRC_BASE"
}

# lsblk -P escapes spaces and quotes in field values as \xNN. Decode those
# values before showing labels and mount points in the drive menu.
lsblk_field() {
  local re="(^|[[:space:]])${2}=\"([^\"]*)\""
  [[ "$1" =~ $re ]] || return 0
  printf '%b' "${BASH_REMATCH[2]}"
}

menu_safe() { printf '%s' "$1" | tr ':' '-'; }

# Ubuntu's Files app pastes shell-safe paths into a terminal. Remove the outer
# quotes and backslash escaping without evaluating any part of the input.
normalize_path_input() {
  local value=$1 before rest out=""
  case "$value" in
    \'*\'|\"*\") value="${value:1:${#value}-2}" ;;
  esac
  while [[ "$value" == *\\* ]]; do
    before="${value%%\\*}"
    rest="${value#*\\}"
    if [ -z "$rest" ]; then
      out="${out}${before}\\"
      value=""
      break
    fi
    out="${out}${before}${rest:0:1}"
    value="${rest:1}"
  done
  printf '%s' "${out}${value}"
}

declare -a LOCAL_MOUNT_PATHS=() LOCAL_MOUNT_LABELS=()
list_local_mounts() {
  LOCAL_MOUNT_PATHS=(); LOCAL_MOUNT_LABELS=()
  command -v lsblk >/dev/null 2>&1 || return 0

  local line type size label mount display seen existing
  while IFS= read -r line; do
    type="$(lsblk_field "$line" TYPE)"
    size="$(lsblk_field "$line" SIZE)"
    label="$(lsblk_field "$line" LABEL)"
    mount="$(lsblk_field "$line" MOUNTPOINT)"
    case "$type" in part|disk) ;; *) continue ;; esac
    case "$mount" in /media/*|/run/media/*|/mnt/*) ;; *) continue ;; esac
    [ -d "$mount" ] || continue

    seen=false
    for existing in "${LOCAL_MOUNT_PATHS[@]}"; do
      [ "$existing" = "$mount" ] && seen=true
    done
    $seen && continue

    display="${label:-$(basename "$mount")}"
    [ -n "$size" ] && display="${display} (${size})"
    LOCAL_MOUNT_PATHS+=("$mount")
    LOCAL_MOUNT_LABELS+=("$(menu_safe "$display")")
  done < <(lsblk -Ppno TYPE,SIZE,LABEL,MOUNTPOINT 2>/dev/null)
}

BROWSED_FOLDER=""
browse_local_folder() {
  local root=${1%/} current choice default key folder
  local -a folders=() options=()
  [ -n "$root" ] || root="/"
  current="$root"

  while true; do
    folders=()
    while IFS= read -r folder; do
      folders+=("$folder")
    done < <(find "$current" -mindepth 1 -maxdepth 1 -type d ! -name '.*' -print 2>/dev/null | sort)

    options=()
    for key in "${!folders[@]}"; do
      options+=("d${key}:$(menu_safe "$(basename "${folders[$key]}")"):Open this folder.")
    done
    [ "$current" = "$root" ] || options+=("up:Go up:Return to $(menu_safe "$(basename "$(dirname "$current")")").")
    options+=("use:Use this folder:$(menu_safe "$current")"
              "cancel:Stop browsing:Return to the drive list.")

    if folder_looks_like_backup "$current"; then
      default="use"
    elif [ "${#folders[@]}" -gt 0 ]; then
      default="d0"
    else
      default="up"
      [ "$current" = "$root" ] && default="cancel"
    fi

    print info "Current folder: $current"
    choose choice "$default" "Open a folder or use the current one" "${options[@]}"
    case "$choice" in
      use)
        if ! folder_looks_like_backup "$current"; then
          print warning "No InteLIS backup was found directly in this folder."
          confirm "Use this folder anyway?" || continue
        fi
        BROWSED_FOLDER="$current"
        return 0
        ;;
      up) current="$(dirname "$current")" ;;
      cancel) BROWSED_FOLDER=""; return 1 ;;
      d*) current="${folders[${choice#d}]}" ;;
    esac
  done
}

# Mount points of attached drives, where Ubuntu and the backup setup put them.
local_mounts() {
  local mount
  list_local_mounts
  for mount in "${LOCAL_MOUNT_PATHS[@]}"; do
    printf '%s\n' "$mount"
  done
}

# Accepts a full path, or the name of a drive or of a folder on one, since the
# drive's label is what people see and type. A relative name is never tried
# against the current folder: run from the InteLIS folder, "backups" would
# otherwise pick this machine's own backups.
# Returns 2 when the name fits more than one drive: picking the first would
# restore whichever drive happens to be listed first.
resolve_local_root() {
  local answer=${1%/} m lower
  local -a found=()
  case "$answer" in
    /*) [ -d "$answer" ] && { printf '%s' "$answer"; return 0; }; return 1 ;;
  esac
  lower="$(printf '%s' "$answer" | tr '[:upper:]' '[:lower:]')"
  while IFS= read -r m; do
    if [ -d "${m}/${answer}" ]; then
      found+=("${m}/${answer}")
    elif [ "$(basename "$m" | tr '[:upper:]' '[:lower:]')" = "$lower" ]; then
      found+=("$m")
    fi
  done < <(local_mounts)
  [ "${#found[@]}" -eq 0 ] && return 1
  [ "${#found[@]}" -gt 1 ] && return 2
  printf '%s' "${found[0]}"
}

# The main database's dumps, in every form db-tools restores. A dump is named
# after its database: vlsm on most installs, intelis on newer ones. The names
# are listed rather than "anything but interfacing-": the interfacing database
# can be given another name, its dumps share this folder, and restoring one
# over the lab's database would replace the lab's data with instrument tables.
# Safety copies start with pre-restore-, so they never match.
MAIN_DUMP=( \( -name 'vlsm-*' -o -name 'intelis-*' \)
            \( -name '*.sql' -o -name '*.sql.gz' -o -name '*.sql.zst' -o -name '*.sql.gpg'
               -o -name '*.sql.gz.gpg' -o -name '*.sql.zst.gpg' -o -name '*.sql.zip' \) )

# -print -quit, not "| grep -q .": grep exits at the first line, find then dies
# of SIGPIPE on a big folder, and pipefail turns that into "nothing found".
has_main_dumps() {
  [ -n "$(find "$1" -maxdepth 1 -type f "${MAIN_DUMP[@]}" -print -quit 2>/dev/null)" ]
}

# The main-database dumps in a folder, newest first. Sorting names would put
# every vlsm- dump ahead of any intelis- one whatever its date, so this sorts
# on the timestamp db-tools writes into the name (<db>-YYYYMMDD-HHMMSS-...),
# falling back to the modified time. Same ordering as setup.sh.
main_dumps_newest_first() {
  local f key
  find "$1" -maxdepth 1 -type f "${MAIN_DUMP[@]}" 2>/dev/null | while IFS= read -r f; do
    if [[ "$(basename "$f")" =~ -([0-9]{8})-([0-9]{6})- ]]; then
      key="${BASH_REMATCH[1]}${BASH_REMATCH[2]}"
    else
      key="$(date -r "$f" +%Y%m%d%H%M%S)"
    fi
    printf '%s\t%s\n' "$key" "$f"
  done | sort -r | cut -f2-
}

# Prints the folder of dumps when the answer is, or holds, a copy made by hand:
# the whole backups folder, its db folder, or the dump files on their own.
flat_dump_dir() {
  local root=$1 dir
  for dir in "${root}/backups/db" "${root}/db" "$root"; do
    if has_main_dumps "$dir"; then printf '%s' "$dir"; return 0; fi
  done
  return 1
}

# Recognize a drive root, a collection of lab folders, one lab folder, or a
# folder holding dump files. The browser uses this only to suggest its default.
folder_looks_like_backup() {
  local root=$1
  [ -d "${root}/backups" ] && return 0
  flat_dump_dir "$root" >/dev/null && return 0
  [ -n "$(find "$root" -mindepth 2 -maxdepth 3 -type d -path '*/backups/db' -print -quit 2>/dev/null)" ]
}

case "$SRC_MODE" in
  ssh)   connect_ssh ;;
  smb)   connect_smb ;;
  local) connect_local ;;
esac

src_exec() {
  case "$SRC_MODE" in
    ssh) ssh -n "${SSH_ARGS[@]}" "${SSH_USER}@${SSH_HOST}" "$1" ;;
    *)   bash -c "$1" ;;
  esac
}

Q_BASE="$(printf '%q' "$SRC_BASE")"

# --- which lab? ---------------------------------------------------------------

print header "Labs stored at this destination"

src_exec "test -d ${Q_BASE}" 2>/dev/null || { print error "No backups folder found at ${SRC_BASE}."; exit 1; }

mapfile -t FOLDERS < <(src_exec "ls -1 ${Q_BASE} 2>/dev/null" | tr -d '\r' | grep -v '^$' || true)
[ "${#FOLDERS[@]}" -gt 0 ] || { print error "There are no backups in ${SRC_BASE}."; exit 1; }

# Read each folder's metadata once, into both shapes it is needed in: the full
# multi-line listing --list prints, and the one-line-per-lab summary the menu
# shows. Reading it twice would mean a second round of remote commands per lab
# over the same link the backup is about to come down.
declare -a CHOICES=() OPTIONS=()
idx=0
for folder in "${FOLDERS[@]}"; do
  q_folder="$(printf '%q' "${SRC_BASE}/${folder}")"
  meta="$(src_exec "cat ${q_folder}/.lab-meta 2>/dev/null || true" | tr -d '\r')"
  instance="$(printf '%s' "$meta" | awk -F= '/^instance=/{print $2}')"
  host="$(printf '%s' "$meta" | awk -F= '/^hostname=/{print $2}')"
  updated="$(printf '%s' "$meta" | awk -F= '/^updated_at=|^created_at=/{print $2}' | head -1)"
  # Dumps only: db-tools writes a .meta.json beside each one, and it sorts newest.
  newest="$(src_exec "ls -1t ${q_folder}/backups/db 2>/dev/null | grep -E '^(vlsm|intelis)-.*\.sql(\.gz|\.zst|\.zip)?(\.gpg)?$' | head -1 || true" | tr -d '\r')"

  idx=$((idx + 1))
  CHOICES+=("$folder")

  # The menu row has one line for the whole lab, so the fields are joined rather
  # than listed. "no database dumps" stays first when it applies: a folder with
  # nothing restorable in it is the one thing worth knowing before choosing.
  summary=""
  if [ -z "$newest" ]; then
    summary="no database dumps in this folder"
  else
    summary="newest dump ${newest}"
  fi
  [ -n "$instance" ] && summary="${summary} · lab ${instance}${host:+ on ${host}}"
  [ -n "$updated" ]  && summary="${summary} · updated ${updated}"
  OPTIONS+=("${folder}:${folder}:${summary}")

  # --- the long form, for --list ---
  if [ "$ACTION" = "list" ]; then
    printf "  \033[1m%2d)\033[0m %s\n" "$idx" "$folder"
    [ -n "$instance" ] && printf "      lab: %s%s\n" "$instance" "${host:+  (machine: $host)}"
    [ -n "$updated" ]  && printf "      backup last updated: %s\n" "$updated"
    if [ -n "$newest" ]; then
      printf "      newest database dump: %s\n" "$newest"
    else
      printf "      \033[1;93mno database dumps in this folder\033[0m\n"
    fi
    echo
  fi
done

[ "$ACTION" = "list" ] && exit 0

choose CHOSEN "${FOLDERS[0]}" "Which lab should be restored?" "${OPTIONS[@]}"
SRC_DIR="${SRC_BASE}/${CHOSEN}"
print success "Restoring from ${CHOSEN}"

# --- what should come back? ---------------------------------------------------

# A working installation here decides two things below: the audit trail is only
# copied down when it has none, and the database goes straight back into it.
LIS_PATH=""
for candidate in /var/www/intelis /var/www/vlsm; do
  if [ -f "$candidate/configs/config.production.php" ]; then LIS_PATH="$candidate"; break; fi
done

WHAT_OPTIONS=(
  "db:The database, settings and audit trail:The right choice for rebuilding a machine."
  "all:Everything, including uploaded files and attachments:Much larger, and slower over a link."
  "older:An older database backup (choose a date):From the dated history kept at the backup, for undoing a mistake noticed late."
)
# Only where InteLIS runs: it puts back audit-trail files that this machine has
# lost, and leaves the database and settings alone.
[ -n "$LIS_PATH" ] && WHAT_OPTIONS+=("audit:Only the audit trail:Copies back the audit trail files missing here. The database and settings are not changed.")
[ -n "$LIS_PATH" ] && WHAT_OPTIONS+=("deleted:A file deleted or changed in the last 14 days:Puts back one file, or all from one backup. Nothing else is changed.")
choose what db "What should be copied back?" "${WHAT_OPTIONS[@]}"
# shellcheck disable=SC2154  # set by `choose` above, via printf -v
# The config backups are small, and they hold the old database password that
# opens an encrypted dump on a new machine. The audit trail can be gigabytes, but
# it is the only copy of the history archived out of the database. It is left
# behind only when this machine already has one, which is newer.
HIST_FILE=""
# An install that predates the var/ folder kept it at the top, and so does its copy.
AUDIT_SUBPATH=("/var/audit-trail:audit-trail")
if ! src_exec "test -d $(printf '%q' "${SRC_DIR}/var/audit-trail")" 2>/dev/null &&
  src_exec "test -d $(printf '%q' "${SRC_DIR}/audit-trail")" 2>/dev/null; then
  AUDIT_SUBPATH=("/audit-trail:audit-trail")
fi
AUDIT_SUBPATH_ALL=("${AUDIT_SUBPATH[@]}")
AUDIT_COPY_FAILED=false
# The marker is left by a restore of the audit trail that did not finish. The
# backup runner records the size of the audit trail it sent in .lab-meta; an
# installation holding much less than that has lost part of it, and gets the
# backup's copy too (restore_audit_trail then adds only what is missing).
AUDIT_BYTES_BACKUP="$(src_exec "awk -F= '/^audit_bytes=/{print \$2}' $(printf '%q' "${SRC_DIR}/.lab-meta") 2>/dev/null || true" | tr -cd '0-9')" || true
if [ -n "$LIS_PATH" ] && [ ! -e "${LIS_PATH}/var/.audit-trail-restore-incomplete" ] &&
  [ -n "$(find "${LIS_PATH}/var/audit-trail" -type f ! -name .gitkeep -print -quit 2>/dev/null)" ] &&
  ! audit_trail_short_of "$LIS_PATH" "$AUDIT_BYTES_BACKUP"; then
  AUDIT_SUBPATH=()
fi
# --- a deleted or changed file -----------------------------------------------
# Each backup run moves what it deletes or replaces at the destination into
# .deleted/<YYYYMMDD-HHMMSS>/, at the file's own path (see remote-backup.sh).
# This puts chosen files back where they were. A file already there is set
# aside as <name>.before-restore-<time>, never overwritten.
#
# Three things are left out of the list:
#   - the audit trail, in both layouts (var/audit-trail, and audit-trail in a
#     copy of an install from before the var/ folder). "Only the audit trail"
#     restores it without letting an older copy hide a newer one, and copying
#     its files one by one would not.
#   - configs/ and .env. An older copy put back there would quietly switch the
#     lab to old settings. The settings have their own restore, with the
#     database.
if [ "$what" = "deleted" ]; then
  q_deleted="$(printf '%q' "${SRC_DIR}/.deleted")"
  # shellcheck disable=SC2016  # expanded at the destination, not here
  mapfile -t RUNS < <(src_exec "cd ${q_deleted} 2>/dev/null && for d in */; do d=\${d%/}; n=\$(find \"\$d\" \( -path \"\$d/var/audit-trail\" -o -path \"\$d/audit-trail\" -o -path \"\$d/configs\" -o -path \"\$d/.env\" \) -prune -o -type f -print 2>/dev/null | wc -l); [ \"\$n\" -gt 0 ] && printf '%s %s\n' \"\$d\" \"\$n\"; done; true" | tr -d '\r' | grep -E '^[0-9]{8}-[0-9]{6} [0-9]+$' | sort -r || true)
  if [ "${#RUNS[@]}" -eq 0 ]; then
    print info "This backup holds no deleted or changed files from the last 14 days, apart from the audit trail. Nothing was changed."
    exit 0
  fi
  RUN_OPTIONS=()
  for r in "${RUNS[@]}"; do
    stamp="${r%% *}"; n="${r##* }"
    RUN_OPTIONS+=("${stamp}:${stamp:0:4}-${stamp:4:2}-${stamp:6:2} at ${stamp:9:2}h${stamp:11:2} UTC:${n} file(s) deleted or changed by that backup")
  done
  choose RUN "${RUNS[0]%% *}" "Which backup removed the file? Choose the first one after the file was lost." "${RUN_OPTIONS[@]}"
  [[ "$RUN" =~ ^[0-9]{8}-[0-9]{6}$ ]] || { print error "Unknown backup: ${RUN}"; exit 1; }

  q_run="$(printf '%q' "${SRC_DIR}/.deleted/${RUN}")"
  mapfile -t FILES < <(src_exec "cd ${q_run} && find . \( -path ./var/audit-trail -o -path ./audit-trail -o -path ./configs -o -path ./.env \) -prune -o -type f -printf '%P\t%TY-%Tm-%Td %TH:%TM\t%s\n'" | tr -d '\r' | sort || true)
  [ "${#FILES[@]}" -gt 0 ] || { print error "That backup holds no files any more. Nothing was changed."; exit 1; }
  if [ "${#FILES[@]}" -gt 300 ]; then
    print error "That backup removed ${#FILES[@]} files, too many to list. Nothing was changed."
    print info "They are in ${SRC_DIR}/.deleted/${RUN}/, at their own paths. Copy the ones needed from there."
    exit 1
  fi
  FILE_OPTIONS=("all:All ${#FILES[@]} files:Each one goes back to its place.")
  i=0
  for f in "${FILES[@]}"; do
    IFS=$'\t' read -r rel when size <<<"$f"
    # ':' separates the fields of a menu row.
    FILE_OPTIONS+=("${i}:$(printf '%s' "$rel" | tr ':' '-'):${size} bytes, last changed ${when/:/h}")
    i=$((i + 1))
  done
  choose PICK "all" "Which file should be put back?" "${FILE_OPTIONS[@]}"

  PICKED=()
  if [ "$PICK" = "all" ]; then
    for f in "${FILES[@]}"; do PICKED+=("${f%%$'\t'*}"); done
  elif [[ "$PICK" =~ ^[0-9]+$ ]] && [ "$PICK" -lt "${#FILES[@]}" ]; then
    PICKED=("${FILES[$PICK]%%$'\t'*}")
  else
    print error "Unknown choice: ${PICK}"; exit 1
  fi

  echo
  for rel in "${PICKED[@]}"; do printf '  %s\n' "${LIS_PATH}/${rel}"; done
  echo
  print info "A file already at one of these places is kept beside it as <name>.before-restore-<time>."
  confirm "Put back the file(s) listed above?" || { print info "Nothing was changed."; exit 0; }

  RESTORED_AT="$(date +%Y%m%d-%H%M%S)"
  # Each file is copied into a folder only root can open, then moved into place.
  # A name chosen next to the target could already be a symbolic link left by
  # whoever can write that folder, and a copy would follow it.
  mkdir -p /var/intelis-restore && chmod 0750 /var/intelis-restore
  RESTORE_STAGE="$(mktemp -d /var/intelis-restore/deleted-files.XXXXXX)"
  trap 'rm -rf -- "$RESTORE_STAGE"; cleanup' EXIT
  failed=0
  for rel in "${PICKED[@]}"; do
    # The names come from the backup destination. Refuse any that would land
    # outside the installation.
    case "/${rel}/" in
      *"/../"* | *"/./"* | "//"*) print error "Skipped an unsafe path: ${rel}"; failed=$((failed + 1)); continue ;;
    esac
    dst="${LIS_PATH}/${rel}"
    tmp="${RESTORE_STAGE}/$(basename "$dst")"
    rm -f -- "$tmp"
    # Folders that no longer exist are made again, owned like the nearest one
    # that does, so the web server can still write where it could before.
    anc="$(dirname "$dst")"; new_top=""
    while [ ! -d "$anc" ]; do new_top="$anc"; anc="$(dirname "$anc")"; done
    # This runs as root, so a folder on the way that is a symbolic link must not
    # carry the copy outside the installation. The real path of the existing
    # part is checked before anything is created or written.
    real_lis="$(realpath -- "$LIS_PATH")"
    real_anc="$(realpath -- "$anc")"
    if [ "$real_anc" != "$real_lis" ] && [[ "$real_anc" != "$real_lis/"* ]] || [ -L "$dst" ]; then
      print error "Skipped ${rel}: its place on this machine leads outside ${LIS_PATH}."
      failed=$((failed + 1))
      continue
    fi
    mkdir -p "$(dirname "$dst")"
    [ -z "$new_top" ] || chown -R --reference="$anc" -- "$new_top" 2>/dev/null || true
    if [ "$SRC_MODE" = "ssh" ]; then
      ssh_cmd="ssh -o ControlPath=${SSH_CONTROL} -o StrictHostKeyChecking=accept-new -p ${SSH_PORT}"
      [ -n "$SSH_KEY" ] && [ -f "$SSH_KEY" ] && ssh_cmd="${ssh_cmd} -i ${SSH_KEY}"
      # -s keeps a space or quote in the name from being split by the remote shell.
      rsync -stL -e "$ssh_cmd" "${SSH_USER}@${SSH_HOST}:${SRC_DIR}/.deleted/${RUN}/${rel}" "$tmp" 2>/dev/null
    else
      cp -p -- "${SRC_DIR}/.deleted/${RUN}/${rel}" "$tmp" 2>/dev/null
    fi || { rm -f -- "$tmp"; print error "Could not copy ${rel}"; failed=$((failed + 1)); continue; }
    if [ -e "$dst" ]; then
      chown --reference="$dst" -- "$tmp" 2>/dev/null || true
      chmod --reference="$dst" -- "$tmp" 2>/dev/null || true
      # -T: never move into a folder that happens to have the new name.
      mv -T -- "$dst" "${dst}.before-restore-${RESTORED_AT}"
    else
      chown --reference="$anc" -- "$tmp" 2>/dev/null || true
    fi
    # -T replaces the name itself and never follows a link at it.
    mv -T -- "$tmp" "$dst"
    print success "Put back ${rel}"
  done
  [ "$failed" -eq 0 ] || { print error "${failed} file(s) were not put back."; exit 1; }
  exit 0
fi

case "$what" in
  db) SUBPATHS=("/backups/db:db" "/backups/config:config" ${AUDIT_SUBPATH[@]+"${AUDIT_SUBPATH[@]}"}) ;;
  audit)
    # A backup made before the runner recorded audit_bytes gives nothing to
    # compare with here. It is copied down, and restore_audit_trail compares
    # this machine with the copy itself.
    if [ "${#AUDIT_SUBPATH[@]}" -eq 0 ] && [ -n "$AUDIT_BYTES_BACKUP" ]; then
      print success "This installation already has the whole audit trail. Nothing was copied, and nothing was changed."
      exit 0
    fi
    SUBPATHS=("${AUDIT_SUBPATH_ALL[@]}")
    ;;
  older)
    # .history/ holds one dump per day, then one per week (see remote-backup.sh).
    # Only the main database is offered; an interfacing dump can be restored by
    # hand from the same folder.
    q_hist="$(printf '%q' "${SRC_DIR}/.history/db")"
    mapfile -t HIST < <(src_exec "ls -1 ${q_hist} 2>/dev/null" | tr -d '\r' \
      | grep -E '^[A-Za-z0-9._-]+-[0-9]{8}-[0-9]{6}.*\.sql(\.gz|\.zst|\.zip)?(\.gpg)?$' \
      | grep -v -e '^interfacing-' -e '^pre-restore-' | sort -r || true)
    if [ "${#HIST[@]}" -eq 0 ]; then
      print error "There is no dated history in this backup yet. It starts with the first backup made by an updated InteLIS."
      print info  "Run this again and choose 'The database, settings and audit trail' for the newest backup."
      exit 1
    fi
    HIST_OPTIONS=()
    for f in "${HIST[@]}"; do
      stamp="$(printf '%s' "$f" | grep -oE -- '-[0-9]{8}-[0-9]{6}' | head -1)"
      d="${stamp:1:8}"; t="${stamp:10:4}"
      # ':' separates the fields of a menu row, so the time is written 18h00.
      HIST_OPTIONS+=("${f}:${d:0:4}-${d:4:2}-${d:6:2} at ${t:0:2}h${t:2:2}:${f}")
    done
    choose HIST_FILE "${HIST[0]}" "Which date should be restored?" "${HIST_OPTIONS[@]}"
    SUBPATHS=("/.history/config:config" ${AUDIT_SUBPATH[@]+"${AUDIT_SUBPATH[@]}"})
    ;;
  *)  SUBPATHS=(":") ;;
esac

# Keep the configurable location supported by earlier releases, but create a
# new child for every run. Reusing the location itself can leave a newer dump
# from another source behind, and the restore would select that stale file.
ask STAGING_ROOT "Where should the restore folder be created?" "/var/intelis-restore" validate_full_path
case "$STAGING_ROOT" in
  /*) ;;
  *) print error "The restore folder must be an absolute path, starting with /."; exit 1 ;;
esac
[ ! -e "$STAGING_ROOT" ] || [ -d "$STAGING_ROOT" ] || {
  print error "${STAGING_ROOT} exists and is not a folder."
  exit 1
}
mkdir -p "$STAGING_ROOT"
staging_label="$(printf '%s' "$CHOSEN" | tr -cd '[:alnum:]_.-')"
[ -n "$staging_label" ] || staging_label="lab"
STAGING="$(mktemp -d "${STAGING_ROOT%/}/${staging_label}-$(date -u +%Y%m%d-%H%M%S).XXXXXX")"
chmod 0750 "$STAGING"
print info "Using a new restore folder so files from an earlier restore cannot be selected:"
print info "$STAGING"

# --- copy it down -------------------------------------------------------------

print header "Copying the backup to this machine"
print info "This can take a while. Leave this window open."

for pair in "${SUBPATHS[@]}"; do
  from="${pair%%:*}"; to="${pair#*:}"
  mkdir -p "${STAGING}/${to}"
  # Only the dumps are required. An old lab may have no config backups yet.
  required=true
  missing="No settings backups were copied. An encrypted dump may need its key typed in."
  [ "$to" = "config" ] && required=false
  if [ "$to" = "audit-trail" ]; then
    required=false
    missing="The audit trail was not copied. The restore goes on without it."
  fi
  copied=true
  case "$SRC_MODE" in
    ssh)
      ssh_cmd="ssh -o ControlPath=${SSH_CONTROL} -o StrictHostKeyChecking=accept-new -p ${SSH_PORT}"
      [ -n "$SSH_KEY" ] && [ -f "$SSH_KEY" ] && ssh_cmd="${ssh_cmd} -i ${SSH_KEY}"
      # .history/ and .deleted/ are the backup's own past, not part of the
      # installation, and "Everything" would otherwise bring weeks of dumps.
      if ! rsync -rtLz --info=progress2 --exclude=/.history/ --exclude=/.deleted/ -e "$ssh_cmd" \
          "${SSH_USER}@${SSH_HOST}:${SRC_DIR}${from}/" "${STAGING}/${to}/"; then
        $required && { print error "The copy did not finish."; exit 1; }
        print warning "$missing"
        copied=false
      fi
      ;;
    *)
      if ! rsync -rtL --info=progress2 --exclude=/.history/ --exclude=/.deleted/ "${SRC_DIR}${from}/" "${STAGING}/${to}/"; then
        $required && { print error "The copy did not finish."; exit 1; }
        print warning "$missing"
        copied=false
      fi
      ;;
  esac
  # A partial audit trail must not be restored as if it were the whole of it.
  if [ "$to" = "audit-trail" ] && ! $copied; then
    rm -rf -- "${STAGING:?}/audit-trail"
    AUDIT_COPY_FAILED=true
  fi
done
if [ -n "$HIST_FILE" ]; then
  mkdir -p "${STAGING}/db"
  if [ "$SRC_MODE" = "ssh" ]; then
    ssh_cmd="ssh -o ControlPath=${SSH_CONTROL} -o StrictHostKeyChecking=accept-new -p ${SSH_PORT}"
    [ -n "$SSH_KEY" ] && [ -f "$SSH_KEY" ] && ssh_cmd="${ssh_cmd} -i ${SSH_KEY}"
    rsync -tLz --info=progress2 -e "$ssh_cmd" \
      "${SSH_USER}@${SSH_HOST}:${SRC_DIR}/.history/db/${HIST_FILE}" "${STAGING}/db/" ||
      { print error "The copy did not finish."; exit 1; }
  else
    rsync -tL --info=progress2 "${SRC_DIR}/.history/db/${HIST_FILE}" "${STAGING}/db/" ||
      { print error "The copy did not finish."; exit 1; }
  fi
fi
print success "Copied to ${STAGING}"

# --- only the audit trail -----------------------------------------------------

if [ "$what" = "audit" ]; then
  audit_rc=0
  if $AUDIT_COPY_FAILED; then
    audit_rc=1
  else
    restore_audit_trail "${STAGING}/db" "$LIS_PATH" || audit_rc=$?
  fi
  case "$audit_rc" in
    0) ;;
    2) ;; # restore_audit_trail printed the cause and the command that resumes it
    *) print warning "The audit trail could not be copied from the backup, or the backup holds none. Nothing was changed." ;;
  esac
  # A copy that stopped part-way is resumed from the fetched copy, so keep it.
  if [ "$audit_rc" -ne 2 ]; then
    echo
    print info "Remove the fetched copy when it is no longer needed:"
    printf '    sudo rm -rf -- %q\n' "$STAGING"
  fi
  exit "$((audit_rc == 0 ? 0 : 1))"
fi

# --- check the dumps are readable --------------------------------------------
# A backup nobody has opened is a rumour, so verify before telling anyone it worked.

print header "Checking the database backups"

DUMP_DIR="${STAGING}/db"
BAD_DUMPS=()
[ "$what" = "all" ] && DUMP_DIR="${STAGING}/backups/db"

# Nothing to restore means stop here. Going on offered "Restore now?" and then
# failed partway, after the operator had already agreed to replace the database.
if ! has_main_dumps "$DUMP_DIR"; then
  print error "No main database backup was found in what was copied from ${CHOSEN}."
  print info  "Nothing was changed. Check that the folder given holds the backups, then run this again."
  exit 1
else
  ok_count=0; bad_count=0; gpg_count=0
  while IFS= read -r dump; do
    name="$(basename "$dump")"
    case "$name" in
      *.gpg)
        gpg_count=$((gpg_count + 1))
        printf "  🔒 %s (encrypted. The restore needs the key to open it.)\n" "$name"
        ;;
      *.zip)
        # Not tested here: a password-protected zip would stop to ask for the
        # password. db-tools opens it during the restore.
        gpg_count=$((gpg_count + 1))
        printf "  🔒 %s (zip. The restore opens it.)\n" "$name"
        ;;
      *.zst)
        if command -v zstd >/dev/null 2>&1; then
          if zstd -t "$dump" >/dev/null 2>&1; then printf "  ✅ %s\n" "$name"; ok_count=$((ok_count + 1))
          else printf "  ❌ %s is damaged\n" "$name"; bad_count=$((bad_count + 1)); BAD_DUMPS+=("$dump"); fi
        else
          printf "  ➖ %s (install zstd to check this one)\n" "$name"
        fi
        ;;
      *.gz)
        if gzip -t "$dump" 2>/dev/null; then printf "  ✅ %s\n" "$name"; ok_count=$((ok_count + 1))
        else printf "  ❌ %s is damaged\n" "$name"; bad_count=$((bad_count + 1)); BAD_DUMPS+=("$dump"); fi
        ;;
      *.sql)
        if [ -s "$dump" ]; then printf "  ✅ %s\n" "$name"; ok_count=$((ok_count + 1))
        else printf "  ❌ %s is empty\n" "$name"; bad_count=$((bad_count + 1)); BAD_DUMPS+=("$dump"); fi
        ;;
    esac
  done < <(find "$DUMP_DIR" -maxdepth 1 -type f \( -name '*.sql' -o -name '*.sql.gz' -o -name '*.sql.zst' -o -name '*.gpg' -o -name '*.sql.zip' \) | sort)

  echo
  if [ "$bad_count" -gt 0 ]; then
    print error "${bad_count} backup file(s) are damaged and cannot be restored."
    print info  "Try an older backup from the same folder, or check the backup destination's disk."
  elif [ "$ok_count" -eq 0 ] && [ "$gpg_count" -gt 0 ]; then
    print info "All the backups here are encrypted. They are restored with the key, as described below."
  elif [ "$ok_count" -eq 0 ]; then
    print warning "No database backups were found to check."
  else
    print success "${ok_count} backup file(s) checked and readable"
  fi
fi

# --- what to do next ----------------------------------------------------------

print header "What to do next"

if [ -n "$LIS_PATH" ]; then
  # A working installation is already here, so the database can go straight back.
  print info "InteLIS is already installed at ${LIS_PATH}."
  echo
  print warning "Restoring the database REPLACES everything currently in it."
  print info    "A safety copy of the current database is taken first, so this can be undone."
  echo
  # Resolve the exact file before asking for destructive confirmation. The
  # operator sees both the source lab and the dump that is about to replace the
  # live database, including when a damaged newest dump has been skipped.
  newest_dump=""
  if [ -n "$HIST_FILE" ]; then
    newest_dump="${DUMP_DIR}/${HIST_FILE}"
    for bad in ${BAD_DUMPS[@]+"${BAD_DUMPS[@]}"}; do
      [ "$bad" = "$newest_dump" ] && { print error "The chosen backup is damaged. Run this again and choose another date."; exit 1; }
    done
  fi
  [ -n "$newest_dump" ] || while IFS= read -r candidate; do
    damaged=false
    for bad in ${BAD_DUMPS[@]+"${BAD_DUMPS[@]}"}; do
      [ "$bad" = "$candidate" ] && { damaged=true; break; }
    done
    $damaged || { newest_dump="$candidate"; break; }
  done < <(main_dumps_newest_first "$DUMP_DIR")
  if [ -z "$newest_dump" ]; then
    print error "No readable main-database backup (a .sql, .sql.gz, .sql.zst, .gpg or .zip file) was found in ${DUMP_DIR}."
    exit 1
  fi
  print info "Backup file: $(basename "$newest_dump")"
  print info "Target installation: ${LIS_PATH}"
  echo
  # Require the backup name, not a generic yes. This is the last point at which
  # restoring the wrong lab's database over this one is still catchable.
  # A typo asks again instead of ending the run. Only the exact name restores,
  # and an empty answer stops without changing anything.
  restore_confirmation=""
  print info "To restore, type the name exactly as shown. To stop, press enter."
  while true; do
    ask_text restore_confirmation "" "Type ${CHOSEN} to confirm that this is the backup to restore"
    [ -z "$restore_confirmation" ] && break
    [ "$restore_confirmation" = "$CHOSEN" ] && break
    print error "'${restore_confirmation}' does not match ${CHOSEN}. Type it again, or press enter to stop."
  done
  if [ "$restore_confirmation" = "$CHOSEN" ]; then
    # db-tools reads its settings from the current folder and runs as www-data.
    # It writes the safety copy to its profile's output folder (backups/db of
    # the install), not next to the dump being restored.
    chown -R www-data:www-data "$STAGING"
    SAFETY_DIR="${LIS_PATH}/backups/db"
    # Only a safety copy made by this run counts, not one left by an earlier run.
    restore_started=$(mktemp)
    print info "Restoring $(basename "$newest_dump")..."
    if (cd "$LIS_PATH" && sudo -u www-data php vendor/bin/db-tools restore "$newest_dump"); then
      rm -f "$restore_started"
      print success "Database restored"
      if ! (cd "$LIS_PATH" && sudo -u www-data php bin/migrate.php); then
        print error "The database is restored, but its migrations did not finish. Run 'intelis migrate' before using InteLIS."
        exit 1
      fi
      # The settings, signatures, report templates and logos come from the
      # config backups copied down beside the dumps.
      if ! declare -F restore_from_config_backup >/dev/null; then
        print warning "shared-functions.sh is out of date. The restore did not bring back the settings, signatures, report templates or logos."
      elif restore_from_config_backup "$(dirname "$DUMP_DIR")/config" "$LIS_PATH"; then
        (cd "$LIS_PATH" && sudo -u www-data php app/includes/purge-cache.php >/dev/null 2>&1) || true
      else
        print warning "This backup has no settings backup (config-*.tgz). The restore did not bring back the settings, signatures, report templates or logos."
      fi
      if declare -F restore_audit_trail >/dev/null; then
        audit_rc=0
        restore_audit_trail "$DUMP_DIR" "$LIS_PATH" || audit_rc=$?
        if [ "$audit_rc" -eq 1 ] && $AUDIT_COPY_FAILED; then
          print warning "The audit trail could not be copied from the backup, so it was not restored. Run 'intelis restore' again to retry."
        elif [ "$audit_rc" -eq 1 ]; then
          print warning "This backup holds no audit trail. The audit history of the samples was not restored."
        fi
      else
        print warning "shared-functions.sh is out of date. The restore did not bring back the audit trail."
      fi
      print info "Log in and check Admin → System Config."
    else
      print error "The restore did not finish."
      safety_copy=$(find "$SAFETY_DIR" "$DUMP_DIR" -maxdepth 1 -type f -name 'pre-restore-*' -newer "$restore_started" 2>/dev/null | head -1)
      rm -f "$restore_started"
      if [ -n "$safety_copy" ]; then
        print info "A safety copy of the previous database was saved: ${safety_copy}"
        print info "To put it back: cd ${LIS_PATH} && sudo -u www-data php vendor/bin/db-tools restore ${safety_copy}"
      else
        print info "No safety copy was taken, so the database was not changed."
      fi
      exit 1
    fi
  else
    print info "Nothing was changed. To restore by hand later:"
    echo
    echo "    cd ${LIS_PATH} && sudo -u www-data php vendor/bin/db-tools restore ${DUMP_DIR}/<file>"
    echo
  fi
  if [ -n "$(find "$DUMP_DIR" -maxdepth 1 -name 'interfacing-*' -print -quit)" ]; then
    print info "There are interfacing-database backups here too. Restore one separately if that database is in use:"
    echo
    echo "    cd ${LIS_PATH} && sudo -u www-data php vendor/bin/db-tools restore ${DUMP_DIR}/<interfacing-file>"
    echo
  fi
else
  # Bare machine: setup.sh installs the stack and restores in one step.
  print info "InteLIS is not installed on this machine yet."
  # setup.sh imports .sql, .gz and .zst dumps (optionally .gpg), not .zip. When
  # the newest dump is a zip, setup would quietly restore an older one instead,
  # so it has to go in after a plain install.
  mapfile -t newest_first < <(main_dumps_newest_first "$DUMP_DIR")
  if [[ "${newest_first[0]:-}" == *.zip ]]; then
    print info "The newest backup is a .zip file, which the installer cannot read. Install InteLIS first:"
    echo
    echo "    cd ~ && wget -O setup.sh \"https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=\$(date +%s)\" && sudo bash setup.sh"
    echo
    print info "Then run 'intelis restore' again. It restores the newest backup into the new installation."
    echo
    print success "The backup is on this machine, in ${STAGING}"
    exit 0
  fi
  print info "Install it and restore the backup in one step by running:"
  echo
  echo "    cd ~ && wget -O setup.sh \"https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=\$(date +%s)\" \\"
  echo "      && sudo bash setup.sh --restore-from-backup-folder \"${DUMP_DIR}\""
  echo
  if [ -n "$(find "$DUMP_DIR" -maxdepth 1 -name '*.gpg' -print -quit)" ]; then
    print info "These backups are encrypted. Setup opens them with the old database password, read from the"
    print info "settings backups copied alongside. If that fails, ask the STS administrator for a recovery token and add:"
    echo
    echo "      --sts-url https://your-sts.example.org --recovery-token ABCD-EFGH-JKMN-PQRS"
    echo
  fi
  print info "Full instructions: docs/guides/migrating-ubuntu-machines.md"
fi

echo
print success "The backup is on this machine, in ${STAGING}"
print info "After InteLIS is checked, remove only this fetched copy:"
printf '    sudo rm -rf -- %q\n' "$STAGING"
