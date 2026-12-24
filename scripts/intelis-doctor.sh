#!/bin/bash
set -Eeuo pipefail

# Works out why InteLIS will not open in the browser, says so in plain language,
# and offers to repair what is safe to repair.
#
# To use this script:
#   sudo intelis doctor
#
# That command does not exist on every machine, and a machine whose web server
# is broken is exactly the machine that cannot be updated to get it. So this
# runs on its own, straight from the internet, on a machine of any age:
#
#   sudo bash -c "$(wget -qO- https://raw.githubusercontent.com/deforay/intelis/master/scripts/intelis-doctor.sh)"
#
# or, where curl is installed instead of wget:
#
#   sudo bash -c "$(curl -fsSL https://raw.githubusercontent.com/deforay/intelis/master/scripts/intelis-doctor.sh)"
#
# Note that is `bash -c "$(…)"`, not `… | bash`. Piping would hand this script
# its own text as the answers to the questions it asks below.
#
# Run in a terminal, it explains what it found and asks before changing
# anything. Run anywhere else (a cron line, a remote command) it only reports.
#
# This is the web side: the server, PHP, the files it serves and who may read
# them. The database has its own script, and this one fetches and runs it when
# the answer turns out to lie there, so that one command is enough to start from
# either symptom.
#
# Options:
#   --check     Only look and report. Never change anything, even when asked to
#   --yes       Apply every safe repair without asking. For unattended use
#   --quiet     Print the verdict and the report path, nothing else
#   --help      Show usage
#
# It always writes a full report to /var/log/intelis-doctor-<timestamp>.log.

# ------------------------------------------------------------------------------
# This runs on a machine that is already in trouble, so every probe below is
# individually guarded and none of them may abort the run. The ERR trap is for
# genuine bugs in this script, not for a grep that found nothing.
# ------------------------------------------------------------------------------

trap 'echo "intelis doctor stopped unexpectedly at ${BASH_SOURCE[0]:-intelis-doctor.sh} line $LINENO (status $?). Send the newest /var/log/intelis-doctor-*.log file when asking for help."' ERR

MODE=ask          # ask | check | yes
QUIET=false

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
RAW_BASE="https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF}/scripts"

# Spelled out here rather than read back out of "$0", because the whole point of
# the invocation above is that there is no file on disk to read.
usage() {
  cat <<'USAGE'
Finds out why InteLIS does not open in the browser, and offers to repair it.

  sudo intelis doctor

Where that command does not exist:

  sudo bash -c "$(wget -qO- https://raw.githubusercontent.com/deforay/intelis/master/scripts/intelis-doctor.sh)"

Options:
  --check   Only look and report. Change nothing
  --yes     Apply every safe repair without asking
  --quiet   Print the verdict and the report path, nothing else
  --help    Show this

If the trouble turns out to be the database, this fetches and runs the database
doctor itself. To go straight there: sudo intelis fix-database
A full report is always written to /var/log/intelis-doctor-<timestamp>.log.
USAGE
}

while [ $# -gt 0 ]; do
  case "$1" in
    --check|--report-only|--dry-run) MODE=check ;;
    --yes|-y)                        MODE=yes ;;
    --quiet|-q)                      QUIET=true ;;
    --help|-h)                       usage; exit 0 ;;
    "") : ;;
    *) echo "Unknown option: $1"; echo "Try --help"; exit 2 ;;
  esac
  shift
done

# Nothing here can be answered by somebody who is not there. A run with no
# terminal reports and stops rather than making changes nobody chose.
if [ "$MODE" = ask ] && [ ! -t 0 ]; then
  MODE=check
fi

# Every check below assumes an Ubuntu lab server (apt, systemd, Apache), and
# shared-functions.sh needs bash 4 for associative arrays. Anywhere else, such as
# a Mac with bash 3.2, sourcing it dies on `declare -A` before a word is said.
if [ "$(uname -s)" != Linux ] || [ "${BASH_VERSINFO[0]}" -lt 4 ]; then
  echo "intelis doctor checks Linux servers only, and this machine is $(uname -s) with bash ${BASH_VERSION}."
  exit 1
fi

if [ "$EUID" -ne 0 ]; then
  echo "This needs administrator rights. Run: sudo intelis doctor"
  exit 1
fi

export DEBIAN_FRONTEND=noninteractive
export NEEDRESTART_MODE=a

# --- shared helpers -----------------------------------------------------------
#
# print and the gum-aware prompt layer come from shared-functions.sh, so this
# script asks its questions the way setup.sh and the backup setup do.
#
# Unlike those, it may not insist on having them. A machine whose web server is
# broken is often a machine with no working network either, and a doctor that
# refuses to run without a download is a doctor that is absent exactly when it
# is wanted. So the fetch is best-effort and plain equivalents stand in.
#
# INTELIS_TRACK is pinned before sourcing: shared-functions.sh resolves the
# ref labs follow at source time with an untimed `git ls-remote`, and nothing
# here upgrades anything, so that lookup would be pure latency on a bad link.
INTELIS_TRACK="${INTELIS_TRACK:-master}"

SHARED_FN_PATH="/usr/local/lib/intelis/shared-functions.sh"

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
# defines nothing.
fetch_shared_fn() {
  local dest="$1" url="$2" tmp
  mkdir -p "$(dirname "$dest")" 2>/dev/null || return 1
  tmp="$(mktemp "${dest}.XXXXXX" 2>/dev/null)" || return 1
  if download_to "$tmp" "$url" && [ -s "$tmp" ] && grep -q '^ask_choice()' "$tmp"; then
    chmod 0644 "$tmp"
    mv -f "$tmp" "$dest"
    return 0
  fi
  rm -f "$tmp"
  return 1
}

# --check promises to change nothing, and shared-functions.sh is sourced by every
# InteLIS maintenance script -- refreshing it here would quietly re-version all of
# them during a report-only run. In check mode fetch to a throwaway copy instead,
# and fall back to whatever is already installed if that fails.
if [ "$MODE" = check ]; then
  SHARED_FN_TMP="$(mktemp 2>/dev/null || true)"
  if [ -n "${SHARED_FN_TMP:-}" ] && fetch_shared_fn "$SHARED_FN_TMP" "${RAW_BASE}/shared-functions.sh"; then
    trap 'rm -f "$SHARED_FN_TMP"' EXIT
    SHARED_FN_PATH="$SHARED_FN_TMP"
  elif [ -n "${SHARED_FN_TMP:-}" ]; then
    rm -f "$SHARED_FN_TMP"
  fi
else
  fetch_shared_fn "$SHARED_FN_PATH" "${RAW_BASE}/shared-functions.sh" || true
fi

HAVE_SHARED=false
# A copy another account could have changed is not loaded: the doctor carries
# on with its own helpers, as it does with no copy at all.
if [ -r "$SHARED_FN_PATH" ] && intelis_shared_fn_trusted "$SHARED_FN_PATH"; then
  # shellcheck disable=SC1090
  source "$SHARED_FN_PATH" 2>/dev/null || true
  # Present is not the same as usable — a truncated copy sources without error
  # and defines nothing.
  declare -F ask_yes_no >/dev/null 2>&1 && declare -F print >/dev/null 2>&1 && HAVE_SHARED=true
fi

if ! $HAVE_SHARED; then
  print() {
    local type=${1:-info}; shift || true
    local message=${1:-};  shift || true
    case "$type" in
      error)   printf "\033[1;91m❌ Error:\033[0m %s\n" "$message" ;;
      success) printf "\033[1;92m✅ Success:\033[0m %s\n" "$message" ;;
      warning) printf "\033[1;93m⚠️  Warning:\033[0m %s\n" "$message" ;;
      info)    printf "\033[1;96mℹ️  Info:\033[0m %s\n" "$message" ;;
      header)
        printf "\n\033[1;96m%s\033[0m\n" "$message"
        printf "\033[1;96m%s\033[0m\n" "${message//?/-}"
        ;;
      *)       printf "%s\n" "$message" ;;
    esac
  }
  ask_yes_no() {
    local prompt="$1" default="${2:-no}" answer
    [ -t 0 ] || { [ "$default" = yes ] && return 0 || return 1; }
    while true; do
      printf '%s (y/n) [default: %s]: ' "$prompt" "$default"
      read -r answer || { [ "$default" = yes ] && return 0 || return 1; }
      case "${answer,,}" in
        y|yes) return 0 ;;
        n|no) return 1 ;;
        "") [ "$default" = yes ]; return ;;
        *) printf "'%s' is not an answer. Type y or n, then press enter.\n" "$answer" ;;
      esac
    done
  }
  ui_renderer() { echo plain; }
  ensure_gum()  { return 1; }
fi

# gum is a nicety here exactly as it is in setup.sh: every prompt below is
# already correct without it, so its absence is never fatal and never delays.
ensure_gum || true

# Not `ui_renderer 2>/dev/null`: ui_renderer looks at stderr to decide whether
# gum can draw, so sending stderr away always answered plain.
using_gum() { [ "$(ui_renderer || echo plain)" = "gum" ]; }

# --- output -------------------------------------------------------------------
#
# One layout for both doctors, because the database doctor runs inside this
# one: a verdict card, a checklist, then the repairs. The card is drawn by hand
# rather than with gum, so it looks the same on a machine without gum.

if [ -t 1 ] && [ -z "${NO_COLOR:-}" ]; then
  C_OK=$'\033[1;92m'; C_BAD=$'\033[1;91m'; C_WARN=$'\033[1;93m'; C_INFO=$'\033[1;96m'
  C_BOLD=$'\033[1m'; C_DIM=$'\033[2m'; C_OFF=$'\033[0m'
else
  C_OK=""; C_BAD=""; C_WARN=""; C_INFO=""; C_BOLD=""; C_DIM=""; C_OFF=""
fi

print() {
  local type=${1:-info}; shift || true
  local message=${1:-}
  case "$type" in
    error)   printf '  %s✘%s  %s\n' "$C_BAD" "$C_OFF" "$message" ;;
    success) printf '  %s✔%s  %s\n' "$C_OK" "$C_OFF" "$message" ;;
    warning) printf '  %s!%s  %s\n' "$C_WARN" "$C_OFF" "$message" ;;
    info)    printf '  %s›%s  %s\n' "$C_INFO" "$C_OFF" "$message" ;;
    step)    printf '  %s→%s  %s\n' "$C_INFO" "$C_OFF" "$message" ;;
    header)  printf '\n%s%s%s\n' "$C_BOLD" "$message" "$C_OFF" ;;
    *)       printf '%s\n' "$message" ;;
  esac
}

# Long sentences, wrapped and indented to sit under the text of a line above.
print_wrapped() { # print_wrapped <text>
  printf '%s\n' "$1" | fold -s -w 70 | sed 's/^/     /'
}

CARD_WIDTH=66

# printf pads by bytes and the marks are several bytes each, so padding counts
# characters instead.
pad_to() { # pad_to <width> <text>
  local n
  n="$(printf '%s' "$2" | LC_ALL=C.UTF-8 wc -m 2>/dev/null || printf '%s' "${#2}")"
  printf '%s%*s' "$2" $(( $1 > n ? $1 - n : 0 )) ''
}

card() { # card <ok|bad|warn> <title> [paragraph...]
  local tone="$1" title="$2" color mark rule="" line first=true
  shift 2
  case "$tone" in
    ok)  color="$C_OK";   mark="✔" ;;
    bad) color="$C_BAD";  mark="✘" ;;
    *)   color="$C_WARN"; mark="!" ;;
  esac
  rule="$(printf '─%.0s' $(seq 1 "$CARD_WIDTH"))"

  printf '\n%s╭%s╮%s\n' "$color" "$rule" "$C_OFF"
  while IFS= read -r line; do
    if $first; then line="${mark} ${line}"; first=false; else line="  ${line}"; fi
    printf '%s│%s %s%s%s %s│%s\n' "$color" "$C_OFF" "$color" "$(pad_to $((CARD_WIDTH - 2)) "$line")" "$C_OFF" "$color" "$C_OFF"
  done < <(printf '%s\n' "$title" | fold -s -w $((CARD_WIDTH - 6)))
  for paragraph in "$@"; do
    [ -n "$paragraph" ] || continue
    printf '%s│%s %s %s│%s\n' "$color" "$C_OFF" "$(pad_to $((CARD_WIDTH - 2)) "")" "$color" "$C_OFF"
    while IFS= read -r line; do
      printf '%s│%s %s %s│%s\n' "$color" "$C_OFF" "$(pad_to $((CARD_WIDTH - 2)) "  ${line}")" "$color" "$C_OFF"
    done < <(printf '%s\n' "$paragraph" | fold -s -w $((CARD_WIDTH - 6)))
  done
  printf '%s╰%s╯%s\n' "$color" "$rule" "$C_OFF"
}

row() { # row <ok|bad|warn|skip> <label> <detail>
  local mark color
  case "$1" in
    ok)   mark="✔"; color="$C_OK" ;;
    bad)  mark="✘"; color="$C_BAD" ;;
    warn) mark="!"; color="$C_WARN" ;;
    *)    mark="·"; color="$C_DIM" ;;
  esac
  printf '  %-14s %s%s%s  %s\n' "$2" "$color" "$mark" "$C_OFF" "$3"
}

# The verdict card names the most serious finding, and the rest are listed
# under the checklist. With nothing found, there is no problems section at all.
headline_index() {
  local i
  for i in "${!FINDING_SEVERITIES[@]}"; do
    [ "${FINDING_SEVERITIES[$i]}" = critical ] && { echo "$i"; return; }
  done
  echo 0
}

render_other_problems() {
  local first="$1" i shown=false
  for i in "${!FINDING_TITLES[@]}"; do
    [ "$i" = "$first" ] && continue
    $shown || { print header "Also wrong"; shown=true; }
    case "${FINDING_SEVERITIES[$i]}" in
      critical) print error   "${FINDING_TITLES[$i]}" ;;
      *)        print warning "${FINDING_TITLES[$i]}" ;;
    esac
    print_wrapped "${FINDING_DETAILS[$i]}"
  done
}

report_findings() {
  local i
  for i in "${!FINDING_TITLES[@]}"; do
    report "FINDING [${FINDING_SEVERITIES[$i]}/${FINDING_KEYS[$i]}] ${FINDING_TITLES[$i]} :: ${FINDING_DETAILS[$i]}"
  done
}

say() { $QUIET || print "$@"; }

# Repairs that install packages are the slow part of any run. Without a spinner
# that is a silent minute, which reads as a hang to the person waiting.
#
# The command's output is discarded here, not by the caller. Every caller used
# to write `spin ... >/dev/null 2>&1`, which discarded the title and the
# spinner along with it, so the silent minute was exactly what the operator got.
spin() { # spin <title> <command...>
  local title="$1"; shift
  if using_gum && [ "$QUIET" = false ]; then
    # gum shows the title and spinner on stderr and keeps the command's output
    # to itself. Redirecting gum hides the spinner.
    gum spin --spinner dot --title "$title" -- "$@"
  else
    say info "$title"
    "$@" >/dev/null 2>&1
  fi
}

# --- report -------------------------------------------------------------------

REPORT="/var/log/intelis-doctor-$(date +%Y%m%d%H%M%S).log"
( umask 077 && : >"$REPORT" ) 2>/dev/null ||
  { REPORT="/tmp/intelis-doctor-$(date +%Y%m%d%H%M%S).log"; ( umask 077 && : >"$REPORT" ) 2>/dev/null || true; }
chmod 600 "$REPORT" 2>/dev/null || true

# One report on the machine, not a pile of them. The report exists to be sent
# and then to stop existing, so every earlier one goes now.
for old in /var/log/intelis-doctor-*.log /tmp/intelis-doctor-*.log; do
  [ -f "$old" ] || continue
  [ "$old" = "$REPORT" ] && continue
  rm -f -- "$old" 2>/dev/null || true
done

# The whole point of the report is that it gets sent somewhere: attached to an
# email, or photographed, or forwarded over WhatsApp from a lab. So nothing
# secret may reach it. The application config holds the database password and is
# swept up by any read of the install directory.
redact() {
  sed -E \
    -e 's/^([[:space:]]*(pass|password|passwd|encryption_password)[[:space:]]*=[[:space:]]*).*/\1[removed]/I' \
    -e 's/(--password=)[^[:space:]]*/\1[removed]/Ig' \
    -e 's/(MYSQL_PWD=)[^[:space:]]*/\1[removed]/Ig' \
    -e "s/(['\"]password['\"][[:space:]]*=>[[:space:]]*)['\"][^'\"]*['\"]/\1'[removed]'/Ig" \
    2>/dev/null || cat
}

report() { printf '%s\n' "$*" | redact >>"$REPORT" 2>/dev/null || true; }

report_cmd() {
  local label="$1"; shift
  {
    echo
    echo "--- ${label} ---"
    "$@" 2>&1 || true
  } 2>/dev/null | redact >>"$REPORT" 2>/dev/null || true
}

# --- findings -----------------------------------------------------------------
#
# Each finding carries the key of the repair that answers it, so the repair step
# below is a lookup rather than a match on the wording of a sentence.

FINDING_KEYS=()
FINDING_SEVERITIES=()
FINDING_TITLES=()
FINDING_DETAILS=()
FIXES_APPLIED=()
FIXES_OFFERED=0

finding() { # finding <severity> <fix-key> <title> <detail>
  FINDING_SEVERITIES+=("$1")
  FINDING_KEYS+=("$2")
  FINDING_TITLES+=("$3")
  FINDING_DETAILS+=("$4")
}

has_finding() { # has_finding <fix-key>
  local key
  for key in ${FINDING_KEYS[@]+"${FINDING_KEYS[@]}"}; do
    [ "$key" = "$1" ] && return 0
  done
  return 1
}

# Asks before a repair. Anything other than yes or no is asked again. The
# shared ask_yes_no takes the default on a typo, so a stray key read as no and
# the operator saw "Skipped" for a repair they meant to accept.
doctor_confirm() { # doctor_confirm <question>
  local answer
  if [ "$(ui_renderer)" = gum ]; then
    ask_yes_no "$1" no
    return
  fi
  while true; do
    read -r -p "$1 Type y for yes or n for no, then press enter [y/N]: " answer || return 1
    case "${answer,,}" in
      y|yes) return 0 ;;
      ""|n|no) return 1 ;;
      *) print warning "'${answer}' is not an answer. Type y or n." ;;
    esac
  done
}

run_fix() { # run_fix <description> <function> [args...]
  local description="$1"; shift
  FIXES_OFFERED=$((FIXES_OFFERED + 1))

  if [ "$MODE" = check ]; then
    print step "Can be repaired: ${description}"
    return 1
  fi

  print step "${description}"
  if [ "$MODE" = ask ] && ! doctor_confirm "     Do this now?"; then
    print plain "     Skipped. Nothing was changed."
    return 1
  fi

  if "$@"; then
    FIXES_APPLIED+=("$description")
    print success "Done."
    report "FIX APPLIED: ${description}"
    return 0
  fi

  print error "That repair did not work. The details are in ${REPORT}."
  report "FIX FAILED: ${description}"
  return 1
}

# --- facts --------------------------------------------------------------------

find_install_path() {
  local p
  for p in /var/www/intelis /var/www/vlsm /var/www/html/intelis /var/www/html/vlsm; do
    [ -f "$p/configs/config.production.php" ] && [ -d "$p/public" ] && { echo "$p"; return 0; }
  done
  return 1
}

# Ubuntu 24.04 and older carry PHP 8.4. Ubuntu 26.04 dropped it and ships 8.5
# instead. Getting this wrong is its own failure mode: asking apt for a version
# the release does not have installs nothing and looks like the repair simply
# did not work.
default_php_version() {
  local release
  release="$(lsb_release -rs 2>/dev/null || echo "")"
  [ -z "$release" ] && { echo "8.4"; return; }
  if [ "$(printf '%s\n' "26.04" "$release" | sort -V | head -n1)" = "26.04" ]; then
    echo "8.5"
  else
    echo "8.4"
  fi
}

# What Apache is actually loaded with right now, which is the only version whose
# absence explains the symptom.
apache_php_module_version() {
  local f
  for f in /etc/apache2/mods-enabled/php*.load; do
    [ -e "$f" ] || continue
    basename "$f" .load | sed 's/^php//'
    return 0
  done
  return 1
}

# The PHP branch Apache hands requests to through PHP-FPM, from the enabled
# php<version>-fpm conf.
fpm_php_version() {
  local f
  for f in /etc/apache2/conf-enabled/php*-fpm.conf; do
    [ -e "$f" ] || continue
    basename "$f" .conf | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm$/\1/p'
    return 0
  done
  return 1
}

# Every PHP branch Apache hands requests to through PHP-FPM, one per line: the
# enabled php<version>-fpm confs, and sites that name a php-fpm socket
# themselves.
fpm_php_versions() {
  local f
  {
    for f in /etc/apache2/conf-enabled/php*-fpm.conf; do
      [ -e "$f" ] || continue
      basename "$f" .conf | sed -n 's/^php\([0-9][0-9]*\.[0-9][0-9]*\)-fpm$/\1/p'
    done
    fpm_site_php_versions
  } | sort -u || true
}

# The PHP branches enabled sites hand PHP to themselves: a SetHandler,
# ProxyPass or ProxyPassMatch (any case) to a unix:/run/php/...fpm.sock or
# /var/run/php/...fpm.sock socket, the unversioned php-fpm.sock counted as the
# branch it points to. No match is an empty answer, never an error: this runs
# under set -e with an ERR trap.
fpm_site_php_versions() {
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

# The one PHP branch sites hand PHP to, when there is exactly one and no
# server-wide php-fpm conf named it. Fails when there are none or several.
fpm_single_site_version() {
  local versions
  versions="$(fpm_site_php_versions)"
  [ -n "$versions" ] && [ "$(printf '%s\n' "$versions" | wc -l)" -eq 1 ] || return 1
  printf '%s\n' "$versions"
}

# How Apache runs PHP: mod_php, fpm or none. An enabled php<version>.load means
# mod_php, an enabled php<version>-fpm conf or a site with a php-fpm socket
# means fpm, and a server with both reports mod_php. The same rule as
# php_web_handler in shared-functions.sh, kept here because the doctor has to
# run with an older copy of that file.
web_handler() {
  if apache_php_module_version >/dev/null; then echo mod_php
  elif [ -n "$(fpm_php_versions)" ]; then echo fpm
  else echo none
  fi
}

# True when a package is installed. dpkg -s also succeeds for one that was
# removed but not purged (its config files are left), which is not installed.
pkg_installed() {
  [ "$(dpkg-query -W -f='${db:Status-Status}' "$1" 2>/dev/null)" = "installed" ]
}

# The way to repair a server Apache cannot run PHP on. A repair never changes
# how a server runs PHP: it restores the mode the server runs now. With
# neither enabled (an Ubuntu upgrade switches the MPM and leaves mod_php off)
# it is mod_php, as it always was, unless php-fpm is installed and mod_php is
# not, which only a server that ran PHP-FPM has.
handler_to_repair() {
  case "$HANDLER" in
    mod_php|fpm) echo "$HANDLER" ;;
    *)
      if pkg_installed "php${TARGET_PHP}-fpm" &&
        ! pkg_installed "libapache2-mod-php${TARGET_PHP}"; then
        echo fpm
      else
        echo mod_php
      fi
      ;;
  esac
}

cli_php_version() { php -r 'echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;' 2>/dev/null || return 1; }

# What InteLIS cannot run without, as extension:package, where the package is
# apt's php<version>-<package>. "-" means the extension is built into PHP itself,
# so there is nothing to install when it is absent. The list is every ext-*
# required by composer.json and the production packages in composer.lock, plus
# the MySQL drivers. Keep it in step with both.
REQUIRED_EXTENSIONS=(
  mysqli:mysql pdo:common pdo_mysql:mysql mbstring:mbstring curl:curl gd:gd
  intl:intl zip:zip bcmath:bcmath xml:xml dom:xml simplexml:xml xmlreader:xml
  xmlwriter:xml gettext:common fileinfo:common sodium:common ctype:common
  iconv:common openssl:- json:- zlib:- filter:- hash:- libxml:-
)

active_mpm() {
  local f
  for f in /etc/apache2/mods-enabled/mpm_*.load; do
    [ -e "$f" ] || continue
    basename "$f" .load
    return 0
  done
  return 1
}

# The DocumentRoots a file declares, without quotes or trailing slashes, so
# "/var/www/intelis/public/" names the same folder as /var/www/intelis/public.
doc_roots_in() { # doc_roots_in <file|directory>
  grep -rhi '^[[:space:]]*DocumentRoot' "$1" 2>/dev/null |
    awk '{print $2}' | tr -d '"'"'" | sed 's#/*$##' | grep . || true
}

# Two spellings of one folder: a symlinked install path is still this install.
same_dir() {
  [ "$(readlink -f -- "$1" 2>/dev/null || echo "$1")" = "$(readlink -f -- "$2" 2>/dev/null || echo "$2")" ]
}

# The site Apache serves this install from. When no enabled site points at the
# install, there is no answer: falling back to another site's folder put the
# probe in Apache's welcome page folder, PHP ran it there, and a machine that
# showed "Not Found" for InteLIS was reported healthy.
apache_doc_root() {
  local roots root
  roots="$(doc_roots_in /etc/apache2/sites-enabled/)"
  [ -n "$roots" ] || return 1

  if [ -n "${INSTALL_PATH:-}" ]; then
    while IFS= read -r root; do
      same_dir "$root" "${INSTALL_PATH}/public" && { echo "$root"; return 0; }
    done <<<"$roots"
    return 1
  fi

  root="$(printf '%s\n' "$roots" | head -n1)"
  [ -n "$root" ] && { echo "$root"; return 0; }
  return 1
}

# The conf file whose DocumentRoot is $1, and the ServerName it declares. Needed
# because requests to 127.0.0.1 land on the DEFAULT vhost: without a matching
# Host header, a probe file written into the InteLIS docroot is fetched from
# some other site, which reads as a broken InteLIS when it is nothing of the kind.
apache_vhost_file_for_root() {
  local root="$1" f r
  [ -n "$root" ] || return 1
  for f in /etc/apache2/sites-enabled/*; do
    [ -f "$f" ] || continue
    while IFS= read -r r; do
      [ -n "$r" ] && same_dir "$r" "$root" && { echo "$f"; return 0; }
    done <<<"$(doc_roots_in "$f")"
  done
  return 1
}

apache_server_name() {
  local f name
  f="$(apache_vhost_file_for_root "$1" || true)"
  [ -n "$f" ] || return 1
  name="$(grep -i '^[[:space:]]*ServerName' "$f" 2>/dev/null |
          head -n1 | awk '{print $2}' | tr -d '"'"'" || true)"
  [ -n "$name" ] && { echo "${name%%:*}"; return 0; }
  return 1
}

# Every name a site file answers to: its ServerName and all its ServerAliases.
apache_site_names() { # apache_site_names <file>
  grep -iE '^[[:space:]]*(ServerName|ServerAlias)[[:space:]]' "$1" 2>/dev/null |
    awk '{for (i = 2; i <= NF; i++) print $i}' | tr -d '"'"'" | sed 's/:[0-9]*$//' |
    awk 'NF && !seen[$0]++' || true
}

# Requests by IP address, and any name no site claims, go to the first site
# Apache loads: the alphabetically first file in sites-enabled.
default_site_file() {
  LC_ALL=C ls -1 /etc/apache2/sites-enabled/*.conf 2>/dev/null | head -n 1
}

# The default site is Apache's own welcome page, or there is none. Only then is
# it safe to hand the default site to InteLIS: anything else is serving
# something a person put there.
default_site_is_stock() {
  local f root
  f="$(default_site_file || true)"
  [ -n "$f" ] || return 0
  while IFS= read -r root; do
    [ -n "$root" ] || continue
    same_dir "$root" /var/www/html || return 1
  done <<<"$(doc_roots_in "$f")"
  return 0
}

port_80_owner() {
  ss -lntpH 2>/dev/null | awk '$4 ~ /:80$/ {print $NF; exit}' |
    grep -oE 'users:\(\("[^"]+' | sed 's/.*"//' || true
}

# curl is not on every Ubuntu server install and wget is not on every desktop
# one, so neither may be assumed.
http_get() { # http_get <url> [host] -> body on stdout
  local url="$1" host="${2:-}"
  if command -v curl >/dev/null 2>&1; then
    if [ -n "$host" ]; then
      curl -sS --max-time 15 -H "Host: ${host}" -o - "$url" 2>/dev/null
    else
      curl -sS --max-time 15 -o - "$url" 2>/dev/null
    fi
  elif command -v wget >/dev/null 2>&1; then
    if [ -n "$host" ]; then
      wget -qO- --timeout=15 --header="Host: ${host}" "$url" 2>/dev/null
    else
      wget -qO- --timeout=15 "$url" 2>/dev/null
    fi
  else
    return 2
  fi
}

# Where this machine's site redirects a plain-HTTP request, when that is HTTPS:
# prints "<name> <port>", or nothing. A site with a certificate usually sends
# every http:// request to https://, so the probe has to follow it to see PHP.
https_redirect_target() { # https_redirect_target <path> [host]
  command -v curl >/dev/null 2>&1 || return 1
  local loc hostport name port=443
  # Plain HTTP to this machine on purpose: the question is where it redirects.
  loc="$(curl -sS --noproxy '*' -o /dev/null -w '%{redirect_url}' --max-time 15 ${2:+-H "Host: $2"} "http://127.0.0.1$1" 2>/dev/null || true)" # NOSONAR
  case "$loc" in https://*) ;; *) return 1 ;; esac
  hostport="${loc#https://}"
  hostport="${hostport%%/*}"
  name="${hostport%%:*}"
  [ "$hostport" != "$name" ] && port="${hostport##*:}"
  case "$port" in ''|*[!0-9]*) return 1 ;; esac
  [ -n "$name" ] || return 1
  printf '%s %s' "$name" "$port" # NOSONAR: a host name and port from an https:// redirect, no protocol here
}

# GET over HTTPS from this machine itself: --resolve sends the request to
# 127.0.0.1 under the site's own name, and --noproxy keeps a configured proxy
# from carrying it off the box. -k because the question is whether PHP answers,
# not whether the certificate is valid.
https_local() { # https_local <name> <port> <path> [curl options...]
  local name="$1" port="$2" path="$3"
  shift 3
  curl -sS -k --noproxy '*' --max-time 15 --resolve "${name}:${port}:127.0.0.1" "$@" "https://${name}:${port}${path}" 2>/dev/null
}

# Only ever asked about this machine, so a configured proxy is bypassed.
http_status() { # http_status <url> [host] -> three-digit code, or empty
  local url="$1" host="${2:-}"
  if command -v curl >/dev/null 2>&1; then
    if [ -n "$host" ]; then
      curl -sS --noproxy '*' -o /dev/null -w '%{http_code}' --max-time 15 -H "Host: ${host}" "$url" 2>/dev/null
    else
      curl -sS --noproxy '*' -o /dev/null -w '%{http_code}' --max-time 15 "$url" 2>/dev/null
    fi
  elif command -v wget >/dev/null 2>&1; then
    # wget has no --write-out. With -S it prints the status line to stderr, and
    # it exits non-zero on 4xx/5xx -- piping discards that exit status, which is
    # what we want, since an error code is the answer here rather than a failure.
    # Without this branch a wget-only machine got an empty status, so InteLIS
    # returning HTTP 500 read exactly like a healthy site.
    if [ -n "$host" ]; then
      wget -S -O /dev/null --no-proxy --timeout=15 --header="Host: ${host}" "$url" 2>&1
    else
      wget -S -O /dev/null --no-proxy --timeout=15 "$url" 2>&1
    fi | awk '/^[[:space:]]*HTTP\//{code=$2} END{if (code) print code}'
  else
    return 2
  fi
}

web_user() {
  local u
  for u in www-data apache2 apache; do
    id -u "$u" >/dev/null 2>&1 && { echo "$u"; return 0; }
  done
  echo "www-data"
}

mysql_unit_name() {
  local unit
  for unit in mysql mariadb mysqld; do
    # MariaDB installs mysql.service as an alias of mariadb.service. The journal
    # files entries under the real name only, so an alias reads as an empty log.
    if systemctl list-unit-files "${unit}.service" 2>/dev/null |
       awk -v u="${unit}.service" '$1 == u && $2 != "alias" { found = 1 } END { exit !found }'; then
      echo "$unit"; return 0
    fi
  done
  echo "mysql"
}

APACHE_INSTALLED=false
command -v apache2 >/dev/null 2>&1 && APACHE_INSTALLED=true

INSTALL_PATH="$(find_install_path || true)"
DOC_ROOT="$(apache_doc_root || true)"
[ -z "$DOC_ROOT" ] && [ -n "$INSTALL_PATH" ] && DOC_ROOT="${INSTALL_PATH}/public"
WEB_USER="$(web_user)"
TARGET_PHP="$(apache_php_module_version || fpm_php_version || fpm_single_site_version || cli_php_version || default_php_version)"
MPM="$(active_mpm || echo none)"
HANDLER="$(web_handler)"
DB_UNIT="$(mysql_unit_name)"

report "=== InteLIS doctor: $(date +'%F %T') ==="
report "install=${INSTALL_PATH:-none} docroot=${DOC_ROOT:-none} php=${TARGET_PHP} handler=${HANDLER} mpm=${MPM} webuser=${WEB_USER} mode=${MODE} gum=$(ui_renderer || echo plain)"
report_cmd "host" uname -a
report_cmd "os" lsb_release -a
report_cmd "php cli" php -v
report_cmd "apache modules" apache2ctl -M
report_cmd "apache vhosts" apache2ctl -S
report_cmd "apache config test" apache2ctl -t
report_cmd "apache status" systemctl status apache2 --no-pager -l
report_cmd "apache error log (120 lines)" tail -n 120 /var/log/apache2/error.log
report_cmd "mods-enabled" ls -l /etc/apache2/mods-enabled
report_cmd "conf-enabled" ls -l /etc/apache2/conf-enabled
report_cmd "sites-enabled" ls -l /etc/apache2/sites-enabled
report_cmd "php packages" dpkg -l "libapache2-mod-php*" "php*-cli" "php*-fpm"
report_cmd "php-fpm status" systemctl status "php${TARGET_PHP}-fpm" --no-pager -l
report_cmd "php-switch log (40 lines)" tail -n 40 /var/log/php-switch.log
report_cmd "listening sockets" ss -lntp
report_cmd "database service" systemctl is-active "$DB_UNIT"
report_cmd "disk" df -h / /var /var/www
[ -n "$INSTALL_PATH" ] && report_cmd "install dir" ls -ld "$INSTALL_PATH" "$INSTALL_PATH/public" "$INSTALL_PATH/var"

$QUIET || printf '\n%sInteLIS doctor%s  ·  %s  ·  %s\n' "$C_BOLD" "$C_OFF" "$(hostname 2>/dev/null || echo this machine)" "$(date '+%d %b %Y %H:%M')"

# --- is there a web server at all ---------------------------------------------

if ! $APACHE_INSTALLED; then
  print error "There is no web server installed on this machine."
  print info  "If this machine is meant to run InteLIS, InteLIS setup never finished,"
  print plain "     or the web server package was removed. Run InteLIS setup again."
  print plain "     Do not install a web server by hand."
  report "VERDICT: apache not installed"
  exit 1
fi

if [ -z "$INSTALL_PATH" ]; then
  print warning "No InteLIS installation was found under /var/www."
  print plain   "     The checks below still apply to the web server itself."
  report "note: no install path found"
fi

APACHE_UP=false
systemctl is-active --quiet apache2 2>/dev/null && APACHE_UP=true


# --- checks -------------------------------------------------------------------

# The one test that settles the argument. Everything else below explains this
# answer; none of it replaces it.
#
# The probe also says which PHP the web server is running and which required
# extensions it failed to load. Asking the CLI would not do: Apache has its own
# conf.d, and after a PHP update its workers can be running the old core, which
# then cannot load the new extension files. Either way PHP itself runs, the
# site fails, and only the web server's own answer shows why.
PROBE_RESULT=unknown
PROBE_STATUS=""
PROBE_PHP_VERSION=""
PROBE_MISSING=""
check_probe() {
  local probe body line exts=() entry

  PROBE_PHP_VERSION=""
  PROBE_MISSING=""

  if [ -z "$DOC_ROOT" ] || [ ! -d "$DOC_ROOT" ]; then
    PROBE_RESULT=no-docroot
    return
  fi

  for entry in "${REQUIRED_EXTENSIONS[@]}"; do exts+=("'${entry%%:*}'"); done

  probe="${DOC_ROOT}/.intelis-doctor-probe.php"
  # Never follow a symlink left at that name, and never leave the file behind.
  [ -L "$probe" ] && { PROBE_RESULT=unknown; return; }
  # Only a new file: root must not write through a link put there meanwhile.
  rm -f -- "$probe" 2>/dev/null
  (umask 022; set -C; printf '<?php $m = []; foreach ([%s] as $e) { if (!extension_loaded($e)) { $m[] = $e; } } echo "INTELIS_PHP_OK|", PHP_VERSION, "|", implode(",", $m), "|";' \
    "$(IFS=,; printf '%s' "${exts[*]}")" >"$probe") 2>/dev/null || { PROBE_RESULT=unwritable; return; }

  # 127.0.0.1 reaches the DEFAULT vhost. Send the InteLIS vhost's ServerName so
  # the probe is answered by the site being diagnosed rather than by whatever
  # else this machine happens to serve.
  local host
  host="$(apache_server_name "$DOC_ROOT" || true)"
  report "probe host=${host:-<default vhost>}"

  body="$(http_get "http://127.0.0.1/.intelis-doctor-probe.php" "$host" || true)"
  report_cmd "probe response" printf '%s\n' "$body"

  # Redirected to HTTPS: follow it here, or a healthy site with a certificate
  # reads as "no known cause" and a broken one hides behind the redirect.
  local https_target="" https_name="" https_port=""
  if ! printf '%s' "$body" | grep -q 'INTELIS_PHP_OK'; then
    https_target="$(https_redirect_target "/.intelis-doctor-probe.php" "$host" || true)"
    if [ -n "$https_target" ]; then
      https_name="${https_target% *}"
      https_port="${https_target#* }"
      report "probe redirected to https://${https_name}:${https_port}, following it on this machine"
      body="$(https_local "$https_name" "$https_port" "/.intelis-doctor-probe.php" || true)"
      report_cmd "probe response (https)" printf '%s\n' "$body"
    fi
  fi
  rm -f -- "$probe" 2>/dev/null || true

  if [ -z "$body" ]; then
    PROBE_RESULT=unreachable
  elif printf '%s' "$body" | grep -q 'INTELIS_PHP_OK'; then
    PROBE_RESULT=php-runs
    line="$(printf '%s' "$body" | grep -o 'INTELIS_PHP_OK|[^|]*|[^|]*|' | head -n 1 || true)"
    PROBE_PHP_VERSION="$(printf '%s' "$line" | cut -d'|' -f2)"
    PROBE_MISSING="$(printf '%s' "$line" | cut -d'|' -f3)"
    report "probe php=${PROBE_PHP_VERSION:-unknown} missing=${PROBE_MISSING:-none}"
  elif printf '%s' "$body" | grep -q '<?php'; then
    PROBE_RESULT=source-served
  else
    PROBE_RESULT=other
  fi

  if [ -n "$https_name" ]; then
    PROBE_STATUS="$(https_local "$https_name" "$https_port" "/" -o /dev/null -w '%{http_code}' || true)"
  else
    PROBE_STATUS="$(http_status "http://127.0.0.1/" "$host" || true)" # NOSONAR: this machine's own site, over the plain HTTP it serves
  fi
  report "site status=${PROBE_STATUS:-unknown}"
}

check_php_handler() {
  local mods
  mods="$(apache2ctl -M 2>/dev/null || true)"

  # Under PHP-FPM, Apache hands PHP to the php-fpm service through
  # proxy_fcgi. No PHP module is loaded, and that is correct.
  if [ "$HANDLER" = "fpm" ]; then
    if ! grep -q 'proxy_fcgi_module' <<<"$mods"; then
      finding critical handler \
        "Apache is not able to run PHP, so it sends the page's code to the browser instead." \
        "PHP-FPM is set up, but the Apache module that passes requests to it (proxy_fcgi) is not loaded."
    else
      local ver stopped=""
      while read -r ver; do
        [ -n "$ver" ] || continue
        systemctl is-active --quiet "php${ver}-fpm" 2>/dev/null || stopped="${stopped:+${stopped}, }php${ver}-fpm"
      done < <(fpm_php_versions)
      if [ -n "$stopped" ]; then
        finding critical fpm \
          "PHP is not running, so the pages it serves fail." \
          "Apache passes pages to ${stopped}, and that service is stopped."
      fi
    fi
    return
  fi

  if printf '%s' "$mods" | grep -q 'php[0-9._]*_module'; then
    return
  fi

  # mod_php will not load under the event or worker MPM, and Ubuntu ships event
  # as the default. The .load file is not even created while one of those is
  # active, so enabling the PHP module first quietly does nothing — which is why
  # this is checked and repaired as one thing rather than two.
  if [ "$(handler_to_repair)" = "fpm" ]; then
    finding critical handler \
      "Apache is not able to run PHP, so it sends the page's code to the browser instead." \
      "PHP-FPM is installed, but Apache is not set up to pass pages to it."
  elif [ "$MPM" != "mpm_prefork" ]; then
    finding critical handler \
      "Apache is not able to run PHP, so it sends the page's code to the browser instead." \
      "The ${MPM} worker is in use, and PHP can only run under mpm_prefork. This is the usual state after an Ubuntu upgrade."
  else
    finding critical handler \
      "Apache is not able to run PHP, so it sends the page's code to the browser instead." \
      "The PHP module for Apache is not loaded."
  fi
}

check_php_packages() {
  local pkg candidate

  if [ "$(handler_to_repair)" = "fpm" ]; then
    pkg="php${TARGET_PHP}-fpm"
  else
    pkg="libapache2-mod-php${TARGET_PHP}"
  fi
  pkg_installed "$pkg" && return 0

  candidate="$(apt-cache policy "$pkg" 2>/dev/null | awk '/Candidate:/ {print $2}' || true)"
  if [ -z "$candidate" ] || [ "$candidate" = "(none)" ]; then
    finding critical php_repo \
      "The PHP packages this machine needs are not available to install." \
      "apt has no ${pkg}. An Ubuntu release upgrade switches off the PHP repository. Then there is nothing to install, and every repair looks like it failed. The repair below switches it back on."
  else
    finding critical handler \
      "The PHP the web server runs is not installed." \
      "${pkg} is missing. It is available and can be installed now."
  fi
}

check_maintenance_marker() {
  local marker conf

  [ -n "$INSTALL_PATH" ] || return 0
  marker="${INSTALL_PATH}/public/.maintenance"

  if [ -f "$marker" ]; then
    finding critical maintenance \
      "The site is still showing the update page." \
      "An update was interrupted and left its marker behind, so every page is turned away. Nothing is wrong with the machine. The repair below removes the marker."
  fi

  for conf in /etc/apache2/conf-enabled/intelis-maintenance-*.conf; do
    [ -e "$conf" ] || continue
    finding critical maintenance \
      "Apache is still configured to turn every visitor away for an update." \
      "$(basename "$conf") is enabled. An interrupted update left it in place."
    break
  done
}

check_config_valid() {
  local out
  out="$(apache2ctl -t 2>&1 || true)"
  if ! printf '%s' "$out" | grep -qi 'Syntax OK'; then
    finding critical config \
      "The web server's configuration has an error in it, so it does not start." \
      "$(printf '%s' "$out" | head -n 2 | tr '\n' ' ')"
  fi
}

check_foreign_server() {
  local owner
  owner="$(port_80_owner || true)"
  [ -z "$owner" ] && return 0
  [ "$owner" = "apache2" ] && return 0
  finding critical foreign \
    "Another program has taken the address the site is served on." \
    "Port 80 is held by ${owner}, not by Apache. While that is running, nothing Apache is configured to do reaches the browser."
}

# Is any enabled site serving this install? Without one, Apache answers every
# request with its welcome page or "Not Found", whatever PHP and the files are
# like, so nothing else below can be judged.
INSTALL_VHOST=""
check_vhost() {
  [ -n "$INSTALL_PATH" ] || return 0
  INSTALL_VHOST="$(apache_vhost_file_for_root "${INSTALL_PATH}/public" || true)"
  report "install site=${INSTALL_VHOST:-none} default site=$(default_site_file || echo none)"
  [ -n "$INSTALL_VHOST" ] && return 0
  finding critical vhost \
    "Apache is not serving InteLIS." \
    "No enabled site points at ${INSTALL_PATH}/public, so the browser gets the Apache welcome page or \"Not Found\" instead of InteLIS."
}

# Names the InteLIS site answers to that this machine cannot look up, so typing
# http://intelis/ in its browser fails with "Server Not Found". Only one-word
# names: a name with a dot belongs in DNS, and writing a real domain into
# /etc/hosts is how a lab was once cut off from its STS.
MISSING_NAMES=""
check_hosts_names() {
  local name first
  [ -n "$INSTALL_VHOST" ] || return 0
  while IFS= read -r name; do
    [[ "$name" =~ ^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?$ ]] || continue
    [ "$name" = localhost ] && continue
    getent hosts "$name" >/dev/null 2>&1 && continue
    MISSING_NAMES+="${MISSING_NAMES:+ }${name}"
  done <<<"$(apache_site_names "$INSTALL_VHOST")"
  report "names this machine cannot look up: ${MISSING_NAMES:-none}"
  [ -n "$MISSING_NAMES" ] || return 0
  first="${MISSING_NAMES%% *}"
  finding warning hosts \
    "This computer does not know the name ${MISSING_NAMES// / or }." \
    "InteLIS answers to it, but typing ${first} in the browser here fails with \"Server Not Found\". The repair adds the name to /etc/hosts."
}

check_permissions() {
  local dir
  [ -n "$INSTALL_PATH" ] || return 0

  if ! sudo -n -u "$WEB_USER" test -r "${INSTALL_PATH}/public/index.php" </dev/null 2>/dev/null; then
    finding critical permissions \
      "The web server is not allowed to read the site's files." \
      "${WEB_USER} cannot read ${INSTALL_PATH}/public/index.php."
    return
  fi

  for dir in var public/uploads; do
    [ -d "${INSTALL_PATH}/${dir}" ] || continue
    if ! sudo -n -u "$WEB_USER" test -w "${INSTALL_PATH}/${dir}" </dev/null 2>/dev/null; then
      finding warning permissions \
        "The web server cannot write to the folders it has to write to." \
        "${WEB_USER} cannot write to ${INSTALL_PATH}/${dir}. Pages load, but saving, caching and uploads fail."
      return
    fi
  done
}

check_disk() {
  local avail_kb target=/var
  avail_kb="$(df -Pk "$target" 2>/dev/null | awk 'NR==2 {print $4}' || true)"
  [ -z "$avail_kb" ] && return 0
  if [ "$avail_kb" -lt 262144 ]; then
    finding critical disk \
      "This machine has almost no disk space left." \
      "$(df -h "$target" 2>/dev/null | awk 'NR==2 {print $4}') free on ${target}. The web server and PHP both stop working correctly before it reaches zero."
  fi
}

# The scheduler runs sync, sample codes, backups and the health checks. When it
# stops, the site still opens, so this is never the headline, but nothing else
# says so: the health check is one of the tasks that stopped. ScheduledTasks.php
# touches var/.cron_heartbeat every minute. An upgrade pauses it on purpose with
# var/cron-paused, which cron.sh honours for 30 minutes.
SCHEDULER_STATE=unchecked   # ok | twice | stale | never | paused | unchecked
SCHEDULER_MINUTES=0

# Says whether cron runs, and whether root's crontab starts this install's tasks.
scheduler_line_saved() {
  # As www-data, or as root where www-data cannot do all the tasks need yet.
  crontab -l 2>/dev/null | awk -v path="${INSTALL_PATH%/}" '
    /^[ \t]*#/ { next }
    {
      gsub(/[ \t]+/, " ")
      sub(/^ /, "")
      sub(/ \/usr\/sbin\/runuser -u www-data -- \.\/cron\.sh/, " ./cron.sh")
      sub("/ && \\./cron", " \\&\\& ./cron")
      if (index($0, "* * * * * cd " path " && ./cron.sh") != 1) next
      # Not a line for another environment, as in "./cron.sh staging"
      rest = substr($0, 1 + length("* * * * * cd " path " && ./cron.sh"))
      if (rest ~ /^( production)? *([0-9]*[>&;|#]|$)/) found = 1
    }
    END { exit !found }'
}
# How many lines start this install's tasks, in root's crontab and www-data's.
# Offline, the shared function may be an older copy without scheduler_lines.
scheduler_line_count() {
  declare -F scheduler_lines >/dev/null || { echo 1; return 0; }
  { crontab -l 2>/dev/null; crontab -u www-data -l 2>/dev/null; } | scheduler_lines "$INSTALL_PATH" | grep -c . || true
}
scheduler_entry() {
  if ! systemctl is-active --quiet cron 2>/dev/null; then
    echo "The cron service is not running."
  elif scheduler_line_saved; then
    echo "Their line is in root's crontab."
  else
    echo "Their line is missing from root's crontab."
  fi
}

check_scheduler() {
  local heartbeat paused now last
  [ -n "$INSTALL_PATH" ] || return 0

  heartbeat="${INSTALL_PATH}/var/.cron_heartbeat"
  paused="${INSTALL_PATH}/var/cron-paused"
  now="$(date +%s)"
  if [ -f "$paused" ] && [ $(( now - $(stat -c %Y "$paused" 2>/dev/null || echo 0) )) -lt 1800 ]; then
    SCHEDULER_STATE=paused
    return 0
  fi
  if [ ! -f "$heartbeat" ]; then
    SCHEDULER_STATE=never
    finding warning scheduler \
      "Scheduled tasks have never run on this machine." \
      "Sync with the central server, sample codes, backups and health checks do not happen until they do. $(scheduler_entry)"
    return 0
  fi
  last="$(stat -c %Y "$heartbeat" 2>/dev/null || echo "$now")"
  SCHEDULER_MINUTES=$(( (now - last) / 60 ))
  if [ "$SCHEDULER_MINUTES" -ge 15 ]; then
    SCHEDULER_STATE=stale
    finding warning scheduler \
      "Scheduled tasks stopped ${SCHEDULER_MINUTES} minutes ago." \
      "Sync with the central server, sample codes, backups and health checks wait until they run again. $(scheduler_entry)"
  elif [ "$(scheduler_line_count)" -gt 1 ]; then
    SCHEDULER_STATE=twice
    finding warning scheduler \
      "Every scheduled task runs more than once." \
      "$(scheduler_line_count) lines in the crontabs of root and www-data start them. There must be one, which starts cron.sh from root's crontab."
  else
    SCHEDULER_STATE=ok
  fi
}

# Result emails and support requests go through the mail server in the config
# file. bin/check-mail-server.php logs in to it and disconnects. It sends no
# email. It runs as the web server's user, so any cache file it writes belongs
# to that user. It runs only when the database answers and the install has the
# script. Older installs do not have it.
MAIL_STATE=unchecked   # ok | refused | notset | unchecked
MAIL_DETAIL=""
check_mail() {
  local script out code=0
  [ -n "$INSTALL_PATH" ] || return 0
  [ "$DB_STATE" = running ] || return 0
  script="${INSTALL_PATH}/bin/check-mail-server.php"
  [ -f "$script" ] || return 0
  command -v php >/dev/null 2>&1 || return 0

  local run=(php "$script")
  command -v runuser >/dev/null 2>&1 && [ "$(id -u)" -eq 0 ] && run=(runuser -u "$(web_user)" -- "${run[@]}")
  command -v timeout >/dev/null 2>&1 && run=(timeout 90 "${run[@]}")
  out="$(cd "$INSTALL_PATH" && "${run[@]}" 2>/dev/null)" || code=$?
  MAIL_DETAIL="${out##*$'\n'}"

  case "$code" in
    0) MAIL_STATE=ok ;;
    3) MAIL_STATE=notset ;;
    1)
      MAIL_STATE=refused
      finding warning mail \
        "The mail server does not accept InteLIS's login." \
        "InteLIS cannot send result emails or support requests. ${MAIL_DETAIL} Check adminEmailHost, adminEmailPort, adminEmailEncryption, adminEmailUserName and adminEmailPassword in ${INSTALL_PATH}/configs/config.production.php."
      ;;
    *) MAIL_STATE=unchecked ;;
  esac
}

# Runs on the probe's answer, so only once PHP is known to run at all. A web
# server still on the PHP it started with, after the packages under it were
# updated, is the one case where a restart is the whole repair; apt does not
# restart Apache, and mod_php workers spawned afterwards fail to load the new
# extension files.
php_fault() { has_finding stale || has_finding extensions || has_finding builtin; }

check_php_extensions() {
  local installed shown entry ext builtin="" installable=""
  # -n skips every ini file, so a broken conf.d cannot print a startup warning
  # into the version and make it look like an update.
  installed="$("/usr/bin/php${TARGET_PHP}" -n -r 'echo PHP_VERSION;' 2>/dev/null || true)"
  report "installed php=${installed:-unknown}"

  if [ -n "$installed" ] && [ -n "$PROBE_PHP_VERSION" ] && [ "$installed" != "$PROBE_PHP_VERSION" ]; then
    finding critical stale \
      "PHP was updated, but the web server is still running the old copy." \
      "The web server runs PHP ${PROBE_PHP_VERSION} and the installed PHP is ${installed}. Until it restarts, parts of PHP fail to load and pages stop working at random. The repair below restarts it."
    return
  fi

  [ -n "$PROBE_MISSING" ] || return 0

  # An extension built into PHP has no package, so installing cannot bring it
  # back. Offering that repair would only end in "That did not work".
  for entry in "${REQUIRED_EXTENSIONS[@]}"; do
    ext="${entry%%:*}"
    case ",${PROBE_MISSING}," in *",${ext},"*) ;; *) continue ;; esac
    if [ "${entry##*:}" = "-" ]; then
      builtin="${builtin:+${builtin}, }${ext}"
    else
      installable="${installable:+${installable}, }${ext}"
    fi
  done
  if [ -n "$builtin" ]; then
    finding critical builtin \
      "This PHP was built without parts InteLIS needs." \
      "The web server's PHP ${PROBE_PHP_VERSION} has no ${builtin}. These are part of PHP itself, so the PHP packages have to be reinstalled by a person."
  fi
  [ -n "$installable" ] || return 0

  shown="The web server's PHP ${PROBE_PHP_VERSION} has not loaded: ${installable}."
  case ",${PROBE_MISSING}," in
    *,mysqli,*) shown="${shown} Without mysqli, neither InteLIS nor phpMyAdmin can reach the database, however healthy the database is." ;;
  esac
  finding critical extensions \
    "PHP is missing parts InteLIS needs." \
    "$shown"
}

# Bounded, because a server that is frozen rather than stopped accepts the
# connection and never answers, and an unbounded ping waits with it forever.
# A valid [client] option the tool does not know (max_allowed_packet is the
# usual one) makes mysqladmin exit before it connects, which would read as a
# dead server. So that refusal is retried without the option files.
db_answers() {
  local out rc=0
  out="$(timeout -k 3 10 mysqladmin --connect-timeout=5 ping 2>&1)" || rc=$?
  case "$out" in
    *"unknown variable"*|*"unknown option"*)
      timeout -k 3 10 mysqladmin --no-defaults --connect-timeout=5 ping >/dev/null 2>&1
      return
      ;;
  esac
  return "$rc"
}

# The database is somebody else's script to diagnose. All this decides is
# whether to go and get it.
# --- updates ------------------------------------------------------------------
#
# Labs follow the stable branch, and a release is a commit: the version number
# moves only with schema changes, so two installs can share one and differ by
# weeks of fixes. The commit in VERSION.txt is compared with the tip of stable.
# People see a version and dates. The hashes go to the report only.

UPDATE_STATE=unknown   # current | behind | ahead | diverged | differs | offline | unstamped
UPDATE_BEHIND_BY=""
INSTALLED_SHA=""
STABLE_SHA=""
INSTALLED_VERSION=""
INSTALLED_DATE=""
STABLE_DATE=""

check_update() {
  local cmp parsed
  [ -n "$INSTALL_PATH" ] || { UPDATE_STATE=unstamped; return 0; }
  INSTALLED_VERSION="$(php -r '$j = json_decode((string) @file_get_contents($argv[1]), true); echo $j["version"] ?? "";' \
    "${INSTALL_PATH}/composer.json" 2>/dev/null || true)"

  INSTALLED_SHA="$(head -n 1 "${INSTALL_PATH}/VERSION.txt" 2>/dev/null | tr -d '\r\n ' || true)"
  [[ "$INSTALLED_SHA" =~ ^[0-9a-f]{40}$ ]] || { UPDATE_STATE=unstamped; return 0; }

  # Anonymous and never interactive, as resolve_intelis_ref does it: a stored
  # credential that has expired would otherwise prompt on the terminal.
  if command -v git >/dev/null 2>&1; then
    STABLE_SHA="$(GIT_TERMINAL_PROMPT=0 timeout -k 2 8 git -c credential.helper= \
      ls-remote https://github.com/deforay/intelis.git refs/heads/stable 2>/dev/null | awk '{print $1; exit}' || true)"
  fi
  [[ "$STABLE_SHA" =~ ^[0-9a-f]{40}$ ]] || { UPDATE_STATE=offline; return 0; }

  # Different is not behind: a lab hotfixed from master is ahead of stable.
  # GitHub's compare says which, how far, and the dates people can read.
  # Without it the direction is unknown, and nothing is offered: updating a
  # hotfixed lab to stable would remove the hotfix.
  cmp="$(http_get "https://api.github.com/repos/deforay/intelis/compare/${INSTALLED_SHA}...${STABLE_SHA}" || true)"
  parsed="$(printf '%s' "$cmp" | php -r '
    $j = json_decode(stream_get_contents(STDIN), true);
    if (!is_array($j) || !isset($j["status"])) { exit; }
    $day = static fn ($d) => $d ? date("j M Y", strtotime($d)) : "";
    $commits = $j["commits"] ?? [];
    $last = $commits ? end($commits) : null;
    echo $j["status"], "|", $j["ahead_by"] ?? "", "|",
      $day($j["base_commit"]["commit"]["committer"]["date"] ?? ""), "|",
      $day($last["commit"]["committer"]["date"] ?? ""), "|";
  ' 2>/dev/null || true)"

  if [ "$INSTALLED_SHA" = "$STABLE_SHA" ]; then
    UPDATE_STATE=current
  else
    case "$(printf '%s' "$parsed" | cut -d'|' -f1)" in
      ahead) UPDATE_STATE=behind ;;
      # Both sides have commits the other lacks: a hotfix taken before stable
      # moved on. An update would drop the hotfix, so that is a person's call.
      diverged) UPDATE_STATE=diverged ;;
      behind) UPDATE_STATE=ahead ;;
      identical) UPDATE_STATE=current ;;
      *) UPDATE_STATE=differs ;;
    esac
  fi
  UPDATE_BEHIND_BY="$(printf '%s' "$parsed" | cut -d'|' -f2)"
  INSTALLED_DATE="$(printf '%s' "$parsed" | cut -d'|' -f3)"
  STABLE_DATE="$(printf '%s' "$parsed" | cut -d'|' -f4)"
  report "update: state=${UPDATE_STATE} installed=${INSTALLED_SHA} (${INSTALLED_VERSION:-?}, ${INSTALLED_DATE:-?}) stable=${STABLE_SHA} (${STABLE_DATE:-?}) behind_by=${UPDATE_BEHIND_BY:-?}"
}

has_dispatcher() {
  local cmd
  cmd="$(command -v intelis 2>/dev/null || true)"
  [ -n "$cmd" ] && grep -q '^cmd_update()' "$cmd" 2>/dev/null
}

# What to tell a person to type. Where `intelis` is still the Composer wrapper,
# `intelis update` would run composer, so the commands are brought up to date
# first, as the update guide does it.
print_update_advice() {
  if has_dispatcher; then
    print info "To install it, run: intelis update"
  else
    print info "To install it, first bring the InteLIS commands up to date:"
    printf '       sudo bash -c "$(wget -qO- https://raw.githubusercontent.com/deforay/intelis/master/scripts/bootstrap.sh)"\n'
    print plain "     Then run: intelis update"
  fi
}

update_row() {
  local v="${INSTALLED_VERSION:-version unknown}"
  case "$UPDATE_STATE" in
    current) row ok "InteLIS" "${v}, up to date" ;;
    ahead)   row ok "InteLIS" "${v}, newer than the current release" ;;
    behind)
      if [ -n "$STABLE_DATE" ] && [ "$INSTALLED_DATE" = "$STABLE_DATE" ]; then
        row warn "InteLIS" "${v}, a newer update from ${STABLE_DATE} is available"
      elif [ -n "$INSTALLED_DATE" ] && [ -n "$STABLE_DATE" ]; then
        row warn "InteLIS" "${v} from ${INSTALLED_DATE}, an update from ${STABLE_DATE} is available"
      else
        row warn "InteLIS" "${v}, an update is available"
      fi ;;
    diverged) row warn "InteLIS" "${v}, has changes the current release does not, so it is not updated here" ;;
    differs) row skip "InteLIS" "${v}, could not compare with the current release" ;;
    offline) row skip "InteLIS" "${v}, update check needs an internet connection" ;;
    *)       row skip "InteLIS" "${v}, update status not recorded" ;;
  esac
}

DB_STATE=unknown
check_database() {
  if ! systemctl is-active --quiet "$DB_UNIT" 2>/dev/null; then
    DB_STATE=stopped
    finding critical database \
      "The database is not running." \
      "InteLIS cannot show any page without it, even when the web server is healthy. The database section below says why it stopped."
    return
  fi
  # systemd says active for a server that is running and no longer answering.
  # mysqladmin ping answers for a live server even with wrong credentials, so a
  # failure here means the server itself is stuck.
  if command -v mysqladmin >/dev/null 2>&1 && ! db_answers; then
    DB_STATE=hung
    finding critical database \
      "The database is running but not answering." \
      "It needs restarting. InteLIS cannot show a single page until it answers."
    return
  fi
  DB_STATE=running
}

# The database doctor answers the database finding further down, so on its own
# that finding leaves nothing to list under the repairs.
only_database_finding() { [ ${#FINDING_KEYS[@]} -eq 1 ] && has_finding database; }

# A lab closed by "intelis move" is meant to turn everyone away and run no
# jobs. Every check below would call that broken, and a repair would open it.
MOVE_LOCK="/etc/intelis/moving/$(printf '%s' "${INSTALL_PATH#/}" | tr '/' '_')"
if [ -n "$INSTALL_PATH" ] && [ -f "$MOVE_LOCK" ]; then
  print warning "InteLIS is closed on this machine because the lab is moving to another one. Nothing is broken."
  print info "Use InteLIS on the new machine. To stop the move and open it here again, run: sudo intelis move --cancel"
  report "closed for a move: ${MOVE_LOCK}"
  exit 0
fi

check_config_valid
check_foreign_server
check_vhost
check_hosts_names
check_php_packages
check_php_handler
check_maintenance_marker
check_permissions
check_disk
check_scheduler
check_database
check_mail
# Without a site for the install, the probe would be answered by some other site.
$APACHE_UP && ! has_finding vhost && check_probe
check_update

if ! $APACHE_UP && ! has_finding config; then
  finding critical start \
    "The web server is installed but not running." \
    "Nothing is listening for the browser to connect to."
fi

case "$PROBE_RESULT" in
  source-served)
    # apache2ctl -M reads the configuration on disk, not what the running server
    # actually loaded. A server that was never restarted after the configuration
    # was corrected passes every check above and still serves source — which is
    # the state a real lab was left in after switch-php had already done its job.
    # The probe is the only thing that can tell the two apart.
    if ! has_finding handler && ! has_finding php_repo; then
      finding critical stale \
        "Apache is set up correctly but has not picked it up yet." \
        "The configuration on disk is right, but the running server still uses the old one. The repair below restarts it."
    fi
    ;;
  php-runs)
    check_php_extensions
    # PHP works and the site still fails: that is the application's own error,
    # and on these machines it is the database far more often than not. Unless
    # PHP cannot reach it at all, in which case the database is not the fault
    # and its doctor would only report that it is healthy.
    if [ -n "$PROBE_STATUS" ] && [ "$PROBE_STATUS" -ge 500 ] 2>/dev/null && ! has_finding database && ! php_fault; then
      finding critical database \
        "The site runs, but InteLIS itself is returning an error." \
        "http://127.0.0.1/ answered ${PROBE_STATUS}. The web server works, so the fault is inside InteLIS itself. The most common cause is the database."
    fi
    ;;
  unreachable)
    if ! has_finding foreign && ! has_finding start; then
      finding critical unreachable \
        "The web server is running but did not answer." \
        "A request to http://127.0.0.1/ got nothing back. A firewall or a broken virtual host causes this."
    fi
    ;;
  no-docroot)
    finding warning docroot \
      "Apache is not pointed at the InteLIS files." \
      "No usable DocumentRoot was found in the enabled sites. The site cannot be served until one names ${INSTALL_PATH:-the install}/public."
    ;;
esac

report "probe=${PROBE_RESULT}"

# --- verdict ------------------------------------------------------------------

render_checks() {
  local free
  if has_finding config; then row bad "Web server" "its configuration has an error"
  elif has_finding foreign; then row bad "Web server" "another program holds port 80"
  elif $APACHE_UP; then row ok "Web server" "running"
  else row bad "Web server" "stopped"
  fi

  if has_finding php_repo || has_finding handler; then row bad "PHP" "the web server cannot run it"
  elif has_finding fpm; then row bad "PHP" "php-fpm is stopped"
  elif [ "$PROBE_RESULT" = source-served ]; then row bad "PHP" "shown as code instead of run"
  elif has_finding stale; then row bad "PHP" "updated, the web server still runs the old copy"
  elif [ -n "$PROBE_MISSING" ]; then row bad "PHP" "missing ${PROBE_MISSING//,/, }"
  elif [ "$PROBE_RESULT" = php-runs ]; then row ok "PHP" "${PROBE_PHP_VERSION}, all ${#REQUIRED_EXTENSIONS[@]} extensions loaded"
  else row skip "PHP" "not checked"
  fi

  if has_finding permissions; then row bad "Files" "the web server cannot use them"
  elif has_finding maintenance; then row warn "Files" "the update page is still on"
  elif has_finding docroot || has_finding vhost; then row warn "Files" "the web server is not pointed at them"
  elif [ -z "$INSTALL_PATH" ]; then row warn "Files" "no InteLIS install under /var/www"
  else row ok "Files" "readable and writable"
  fi

  free="$(df -h /var 2>/dev/null | awk 'NR==2 {print $4}' || true)"
  if has_finding disk; then row bad "Disk" "only ${free:-?} free"
  else row ok "Disk" "${free:-?} free"
  fi

  case "$SCHEDULER_STATE" in
    ok)     row ok   "Scheduled tasks" "running" ;;
    twice)  row warn "Scheduled tasks" "started by more than one crontab line" ;;
    paused) row ok   "Scheduled tasks" "paused by an update" ;;
    stale)  row warn "Scheduled tasks" "stopped ${SCHEDULER_MINUTES} minutes ago" ;;
    never)  row warn "Scheduled tasks" "never ran" ;;
    *)      row skip "Scheduled tasks" "not checked" ;;
  esac

  case "$MAIL_STATE" in
    ok)      row ok   "Mail server" "accepts the login" ;;
    notset)  row skip "Mail server" "not set up" ;;
    refused) row warn "Mail server" "does not accept the login" ;;
    *)       row skip "Mail server" "not checked" ;;
  esac

  case "$DB_STATE" in
    running) row ok  "Database" "running" ;;
    stopped) row bad "Database" "stopped" ;;
    hung)    row bad "Database" "running, not answering" ;;
    *)       row skip "Database" "not checked" ;;
  esac

  if has_finding vhost; then row bad "Site" "Apache shows another site instead"
  elif [ -z "$PROBE_STATUS" ] || [ "$PROBE_STATUS" = 000 ]; then
    if $APACHE_UP; then row bad "Site" "no answer"; else row skip "Site" "not checked"; fi
  elif [ "$PROBE_STATUS" -ge 500 ] 2>/dev/null; then row bad "Site" "error ${PROBE_STATUS}"
  elif has_finding hosts; then row warn "Site" "opens, but not as http://${MISSING_NAMES%% *}/ here" # NOSONAR: an address shown to the operator, not a request
  else row ok "Site" "opens"
  fi

  update_row
}

report_findings

if ! $QUIET || [ ${#FINDING_TITLES[@]} -gt 0 ]; then
  if [ ${#FINDING_TITLES[@]} -eq 0 ]; then
    if [ "$PROBE_RESULT" = php-runs ]; then
      card ok "InteLIS is working." "The web server, PHP and the database all answered."
      report "VERDICT: healthy"
    else
      card warn "The site did not answer as expected." \
        "None of the known causes matched. Send the report below when asking for help."
      report "VERDICT: no known cause matched"
    fi
  else
    HEADLINE="$(headline_index)"
    MORE=""
    [ ${#FINDING_TITLES[@]} -gt 1 ] && MORE="Also wrong: $(( ${#FINDING_TITLES[@]} - 1 )) more, listed below."
    if [ "${FINDING_SEVERITIES[$HEADLINE]}" = critical ]; then TONE=bad; else TONE=warn; fi
    card "$TONE" "${FINDING_TITLES[$HEADLINE]}" "${FINDING_DETAILS[$HEADLINE]}" "$MORE"
  fi
  printf '\n'
  render_checks
  [ ${#FINDING_TITLES[@]} -gt 1 ] && render_other_problems "$HEADLINE"
  if [ ${#FINDING_TITLES[@]} -eq 0 ] && [ "$UPDATE_STATE" = behind ]; then
    printf '\n'
    print info "An update is available."
    print_update_advice
  fi
  # PHP 8.4 still works, so this is a suggestion, not a problem. The move is
  # the operator's choice, made with --php 8.5.
  if [[ "${PROBE_PHP_VERSION:-}" == 8.4.* ]] && declare -F php_84_support_notice >/dev/null; then
    printf '\n'
    print info "$(php_84_support_notice)"
    if has_dispatcher; then
      print plain "     Move this server to PHP 8.5 with: intelis update --php 8.5"
    else
      print plain "     To move this server to PHP 8.5, first bring the InteLIS commands up to date:"
      printf '       sudo bash -c "$(wget -qO- https://raw.githubusercontent.com/deforay/intelis/master/scripts/bootstrap.sh)"\n'
      print plain "     Then run: intelis update --php 8.5"
    fi
  fi
fi

# --- repairs ------------------------------------------------------------------

fix_start_apache() {
  systemctl start apache2 >/dev/null 2>&1 || return 1
  sleep 2
  systemctl is-active --quiet apache2
}

# PHP comes from packages.sury.org. The ondrej PPA it used to come from is
# frozen, so its source file is removed rather than restored. Self-contained
# (not use_sury_repo from shared-functions.sh) because the doctor runs without
# that file when the network is down.
fix_php_repo() {
  local keyring=/usr/share/keyrings/debsuryorg-archive-keyring.gpg f tmp codename
  codename="$(lsb_release -sc 2>/dev/null)" || return 1
  [ -n "$codename" ] || return 1
  rm -f /etc/apt/sources.list.d/ondrej-ubuntu-php-*
  if [ ! -s "$keyring" ]; then
    tmp="$(mktemp --suffix=.deb)" || return 1
    spin "Downloading the PHP repository key..." \
      curl --proto =https -fsSL --max-time 60 --retry 3 -o "$tmp" https://packages.sury.org/debsuryorg-archive-keyring.deb &&
      spin "Installing the PHP repository key..." dpkg -i "$tmp"
    f=$?
    rm -f "$tmp"
    [ "$f" -eq 0 ] || return 1
  fi
  echo "deb [signed-by=${keyring}] https://packages.sury.org/php/ ${codename} main" \
    >/etc/apt/sources.list.d/sury-php.list
  spin "Refreshing the package list..." apt-get update -y || return 1
  TARGET_PHP="$(default_php_version)"
  return 0
}

# The order here is the whole repair. mpm_prefork has to be enabled before the
# PHP module, because the module's .load file is not created while the event or
# worker MPM is active — which is what makes the same commands in the other
# order appear to succeed and change nothing.
fix_php_handler() {
  if [ "$(handler_to_repair)" = "fpm" ]; then
    fix_php_fpm_handler
    return
  fi

  spin "Installing PHP ${TARGET_PHP} for the web server..." \
    apt-get install -y "libapache2-mod-php${TARGET_PHP}" || true

  if [ "$(active_mpm || echo none)" != "mpm_prefork" ]; then
    a2dismod -f mpm_event mpm_worker >/dev/null 2>&1 || true
    a2enmod mpm_prefork >/dev/null 2>&1 || return 1
  fi

  a2enmod "php${TARGET_PHP}" >/dev/null 2>&1 || return 1
  update-alternatives --set php "/usr/bin/php${TARGET_PHP}" >/dev/null 2>&1 || true

  apache2ctl -t >/dev/null 2>&1 || return 1
  systemctl restart apache2 >/dev/null 2>&1 || return 1
  sleep 2
  apache2ctl -M 2>/dev/null | grep -q 'php[0-9._]*_module'
}

# Apache runs PHP through PHP-FPM: the php-fpm service, the proxy_fcgi and
# setenvif modules, and the php<version>-fpm conf that hands .php files to
# the service. mpm_event is used where no PHP module is enabled, because
# mod_php does not load under it.
fix_php_fpm_handler() {
  local i sock="/run/php/php${TARGET_PHP}-fpm.sock"
  spin "Installing PHP ${TARGET_PHP} for the web server..." \
    apt-get install -y "php${TARGET_PHP}-fpm" || true

  systemctl enable "php${TARGET_PHP}-fpm" >/dev/null 2>&1 || true
  systemctl restart "php${TARGET_PHP}-fpm" >/dev/null 2>&1 || return 1
  for i in 1 2 3 4 5 6 7 8 9 10; do
    [ -S "$sock" ] && break
    sleep 1
  done
  [ -S "$sock" ] || return 1

  a2enmod proxy_fcgi setenvif >/dev/null 2>&1 || return 1
  a2enconf "php${TARGET_PHP}-fpm" >/dev/null 2>&1 || return 1
  if ! apache_php_module_version >/dev/null && [ "$(active_mpm || echo none)" != "mpm_event" ]; then
    a2dismod -f mpm_prefork mpm_worker >/dev/null 2>&1 || true
    a2enmod mpm_event >/dev/null 2>&1 || return 1
  fi

  apache2ctl -t >/dev/null 2>&1 || return 1
  systemctl restart apache2 >/dev/null 2>&1 || return 1
  sleep 2
  grep -q 'proxy_fcgi_module' < <(apache2ctl -M 2>/dev/null)
}

fix_php_fpm() {
  restart_fpm_if_used
}

# Install what is absent, then switch each module on for every SAPI. The switch
# is the half that is usually lost: a module's mods-available/<name>.ini is
# created through ucf, which remembers a deletion and will not recreate it on a
# reinstall, so it is copied back from the package's own template. Built-in
# extensions have no package, and a PHP missing one of those is not something
# installing can repair.
fix_php_extensions() {
  local entry ext pkg ini template pkgs=() modules=()

  for entry in "${REQUIRED_EXTENSIONS[@]}"; do
    ext="${entry%%:*}"; pkg="${entry##*:}"
    case ",${PROBE_MISSING}," in *",${ext},"*) ;; *) continue ;; esac
    [ "$pkg" = "-" ] && continue
    pkgs+=("php${TARGET_PHP}-${pkg}")
    modules+=("$ext")
  done
  [ ${#pkgs[@]} -gt 0 ] || return 1

  spin "Installing the missing parts of PHP..." \
    apt-get install -y "${pkgs[@]}" || return 1

  for ext in "${modules[@]}"; do
    ini="/etc/php/${TARGET_PHP}/mods-available/${ext}.ini"
    if [ ! -f "$ini" ]; then
      template="$(find /usr/share/php${TARGET_PHP}-* -name "${ext}.ini" -type f 2>/dev/null | head -n 1 || true)"
      [ -n "$template" ] && cp "$template" "$ini" 2>/dev/null
    fi
    [ -f "$ini" ] && phpenmod -v "$TARGET_PHP" -s ALL "$ext" >/dev/null 2>&1
  done

  apache2ctl -t >/dev/null 2>&1 || return 1
  restart_fpm_if_used || return 1
  systemctl restart apache2 >/dev/null 2>&1 || return 1
  sleep 2
  systemctl is-active --quiet apache2
}

# Under PHP-FPM the PHP workers are php-fpm's, not Apache's, so a new PHP
# build or a newly enabled extension needs php-fpm restarted: every branch
# Apache hands requests to. Nothing to do under mod_php.
restart_fpm_if_used() {
  local ver rc=0
  [ "$HANDLER" = "fpm" ] || return 0
  while read -r ver; do
    [ -n "$ver" ] || continue
    systemctl restart "php${ver}-fpm" >/dev/null 2>&1 || rc=1
  done < <(fpm_php_versions)
  sleep 1
  while read -r ver; do
    [ -n "$ver" ] || continue
    systemctl is-active --quiet "php${ver}-fpm" || rc=1
  done < <(fpm_php_versions)
  return "$rc"
}

# Deliberately a restart and not a reload: a reload keeps existing worker
# processes, and those are the ones running without PHP.
fix_stale() {
  restart_fpm_if_used || return 1
  systemctl restart apache2 >/dev/null 2>&1 || return 1
  sleep 2
  systemctl is-active --quiet apache2
}

fix_maintenance() {
  local conf
  [ -n "$INSTALL_PATH" ] && rm -f -- \
    "${INSTALL_PATH}/public/.maintenance" \
    "${INSTALL_PATH}/public/.intelis-maintenance.html" 2>/dev/null || true

  for conf in /etc/apache2/conf-enabled/intelis-maintenance-*.conf; do
    [ -e "$conf" ] || continue
    a2disconf "$(basename "$conf" .conf)" >/dev/null 2>&1 || true
  done

  systemctl reload apache2 >/dev/null 2>&1 || systemctl restart apache2 >/dev/null 2>&1 || true
  return 0
}

fix_permissions() {
  [ -n "$INSTALL_PATH" ] || return 1
  local dir failed=0
  # Offline, the shared functions may be an older copy without this check.
  if ! declare -F hand_over_config >/dev/null; then
    print warning "The repair needs the newest InteLIS tools. Connect this machine to the internet and run it again."
    return 1
  fi
  # www-data can put a link in place of any folder here. only_inside looks where
  # each file really is before root changes it.
  for dir in var public/uploads; do
    [ -d "${INSTALL_PATH}/${dir}" ] || continue
    find "${INSTALL_PATH}/${dir}" \( -type d -o -type f \) -print0 |
      only_inside "$INSTALL_PATH" own "$WEB_USER" 2>/dev/null || failed=1
    # A folder linked to another disk is not touched above. The message does not
    # say where the link leads: www-data may have made it.
    if ! sudo -n -u "$WEB_USER" test -w "${INSTALL_PATH}/${dir}" </dev/null 2>/dev/null; then
      print warning "${WEB_USER} still cannot write to ${INSTALL_PATH}/${dir}. Make that folder writable for ${WEB_USER}, then run this again."
      failed=1
    fi
  done
  # The files themselves only have to be readable; ownership of the tree as a
  # whole is deliberately left alone, because updates run as a different account.
  find "${INSTALL_PATH}/public" \( -type d -o -type f \) -print0 |
    only_inside "$INSTALL_PATH" read "$WEB_USER" 2>/dev/null || true
  return "$failed"
}

# Puts the tasks' line back in root's crontab, as an update does, and starts cron.
# Offline, the shared function may be an older copy. Before version 64 it ran the
# tasks as root, so the repair then waits for a connection.
fix_scheduler() {
  [ -n "$INSTALL_PATH" ] || return 1
  declare -F setup_intelis_cron >/dev/null && [ "${SHARED_FN_VERSION:-0}" -ge 64 ] || return 1
  setup_intelis_cron "$INSTALL_PATH" >/dev/null 2>&1 || return 1
  # Until www-data can run the tasks, their line can still be an older one
  scheduler_line_saved || [ "$(scheduler_line_count)" -ge 1 ] || return 1
  [ -x "${INSTALL_PATH}/cron.sh" ] || return 1
  systemctl enable --now cron >/dev/null 2>&1 || return 1
  systemctl is-active --quiet cron || return 1
  # Last, so that a second line somebody has to remove does not leave cron stopped
  [ "$(scheduler_line_count)" -le 1 ]
}

fix_stop_foreign() {
  local owner
  owner="$(port_80_owner || true)"
  [ -z "$owner" ] && return 1
  systemctl stop "$owner" >/dev/null 2>&1 || return 1
  systemctl disable "$owner" >/dev/null 2>&1 || true
  systemctl restart apache2 >/dev/null 2>&1 || true
  return 0
}

# Pointing Apache at the install is default-host-setup.sh's job, so run it
# rather than write a site here: the one from the same commit as this script,
# else, with no network, the copy each update installs for root. Never the
# install's own copy: root runs it, and the web server's account can change it.
# Usage: locate_host_setup <empty file to download into, made by the caller,
# who removes it: this runs in $(...), where nothing it sets reaches the caller>
HOST_SETUP_TMP=""
locate_host_setup() {
  local tmp="$1" installed="/usr/local/bin/intelis-host-setup" found=x
  if [ -n "$tmp" ] && download_to "$tmp" "${RAW_BASE}/default-host-setup.sh" &&
     [ -s "$tmp" ] && head -n1 "$tmp" | grep -q '^#!'; then
    echo "$tmp"; return 0
  fi
  if [ -f "$installed" ] && [ ! -L "$installed" ] && grep -q 'assume_yes' "$installed" 2>/dev/null; then
    # A file it cannot inspect counts against it
    found="$(find "$installed" -maxdepth 0 \( ! -user 0 -o -perm -g+w -o -perm -o+w \) -print 2>/dev/null)" || found=x
  fi
  if [ -z "$found" ]; then
    echo "$installed"; return 0
  fi
  return 1
}

# The site keeps the name the install is known by, and answers to both intelis
# and vlsm either way.
fix_vhost() {
  local script name=intelis rc=0
  [ -n "$INSTALL_PATH" ] || return 1
  [ "$(basename "$INSTALL_PATH")" = vlsm ] && name=vlsm
  HOST_SETUP_TMP="$(mktemp /tmp/intelis-host-setup.XXXXXX 2>/dev/null)" || HOST_SETUP_TMP=""
  if ! script="$(locate_host_setup "$HOST_SETUP_TMP")"; then
    [ -n "$HOST_SETUP_TMP" ] && rm -f -- "$HOST_SETUP_TMP"
    print error "The site setup script could not be downloaded. Check this machine's internet connection."
    return 1
  fi
  report "running ${script} -p ${INSTALL_PATH} -n ${name} -y"
  bash "$script" -p "$INSTALL_PATH" -n "$name" -y || rc=$?
  [ -n "$HOST_SETUP_TMP" ] && rm -f -- "$HOST_SETUP_TMP"
  [ "$rc" -eq 0 ] || return 1
  [ -n "$(apache_vhost_file_for_root "${INSTALL_PATH}/public" || true)" ]
}

# Only the one-word names check_hosts_names collected. The shared helper also
# refuses a name that already resolves to another machine.
fix_hosts() {
  local name rc=0
  for name in $MISSING_NAMES; do
    if declare -F hosts_file_add_local >/dev/null 2>&1; then
      hosts_file_add_local "$name" || rc=1
    else
      printf '127.0.0.1 %s # added by intelis doctor\n' "$name" >>/etc/hosts || rc=1
    fi
  done
  return "$rc"
}

# Fetch the database doctor rather than reimplementing any part of it. Same
# order the intelis command uses: the copy installed on the machine, then the
# internet. Never the install's own copy: root runs it, and the web server's
# account can change it.
locate_database_doctor() {
  local installed="/usr/local/bin/intelis-fix-database"

  local found=x
  if [ -f "$installed" ] && [ ! -L "$installed" ] && [ -x "$installed" ] && [ -s "$installed" ]; then
    # A file it cannot inspect counts against it
    found="$(find "$installed" -maxdepth 0 \( ! -user 0 -o -perm -g+w -o -perm -o+w \) -print 2>/dev/null)" || found=x
  fi
  if [ -z "$found" ]; then
    echo "$installed"; return 0
  fi

  local tmp
  tmp="$(mktemp "${installed}.XXXXXX" 2>/dev/null)" || return 1
  if download_to "$tmp" "${RAW_BASE}/mysql-doctor.sh" && [ -s "$tmp" ] && head -n1 "$tmp" | grep -q '^#!'; then
    # Only the copy just written: if it cannot replace the one refused above,
    # that one is still what sits at the path, so nothing is run.
    if chmod 0755 "$tmp" && mv -f "$tmp" "$installed"; then
      echo "$installed"; return 0
    fi
  fi
  rm -f "$tmp"
  return 1
}

run_database_doctor() {
  local script pass=()
  if ! script="$(locate_database_doctor)"; then
    print error "The database doctor could not be downloaded. Check this machine's internet connection."
    print info  "Once it is online: sudo intelis fix-database"
    return 1
  fi
  case "$MODE" in
    check) pass+=(--check) ;;
    yes)   pass+=(--yes) ;;
  esac
  $QUIET && pass+=(--quiet)
  report "handing over to the database doctor: ${script}"
  bash "$script" ${pass[@]+"${pass[@]}"}
}

DB_DOCTOR_RAN=false
DB_DOCTOR_RC=0

if [ ${#FINDING_TITLES[@]} -gt 0 ] && ! only_database_finding; then
  print header "Repairs"

  if has_finding vhost; then
    if default_site_is_stock; then
      run_fix "Point Apache at ${INSTALL_PATH} and make it the site this machine opens by name and by address." fix_vhost || true
    else
      # The default site serves something a person put there. Replacing it is
      # their decision, and never one for an unattended run.
      print warning "Apache's default site serves $(doc_roots_in "$(default_site_file)" | head -n1), not InteLIS."
      print plain   "     Making InteLIS the default site replaces it. If that site is not needed, run:"
      print plain   "     sudo bash -c \"\$(wget -qO- https://raw.githubusercontent.com/deforay/intelis/master/scripts/default-host-setup.sh)\" default-host-setup -p ${INSTALL_PATH}"
      report "NOT OFFERED: default site is not stock ($(default_site_file || echo none))"
    fi
  fi
  has_finding hosts       && { run_fix "Add ${MISSING_NAMES// / and } to /etc/hosts so this computer can open the site by name." fix_hosts || true; }
  has_finding maintenance && { run_fix "Take the site out of update mode." fix_maintenance || true; }
  has_finding stale       && { run_fix "Restart the web server so it picks up its settings." fix_stale || true; }
  has_finding php_repo    && { run_fix "Restore the PHP repository so the packages can be installed." fix_php_repo || true; }
  has_finding handler     && { run_fix "Make Apache able to run PHP again." fix_php_handler || true; }
  has_finding fpm         && { run_fix "Start PHP (php-fpm) again." fix_php_fpm || true; }
  has_finding extensions  && { run_fix "Install and switch on the parts of PHP that are missing, then restart the web server." fix_php_extensions || true; }
  has_finding permissions && { run_fix "Give the web server access to the folders it needs." fix_permissions || true; }
  has_finding start       && { run_fix "Start the web server." fix_start_apache || true; }
  has_finding scheduler   && { run_fix "Start the scheduled tasks again." fix_scheduler || true; }

  if has_finding foreign; then
    print warning "Stopping another program that holds port 80 is a decision for a person."
    print plain   "     If it is a web server that was installed by mistake, it is safe to stop."
    print plain   "     If it was installed on purpose, stopping it breaks whatever uses it."
    # That decision cannot be made unattended. run_fix only prompts in ask mode,
    # so under --yes this would stop AND disable whatever holds port 80 -- and
    # `disable` does not come back on reboot. A machine deliberately serving
    # something else on port 80 would be taken offline by a tool the operator
    # ran to diagnose a different problem. Report it and move on instead.
    if [ "$MODE" = yes ]; then
      print warning "Skipped: unattended mode does not stop another program. To decide, run: sudo intelis doctor"
      report "SKIPPED (unattended): stop the program holding port 80"
    else
      run_fix "Stop it and let Apache have the address." fix_stop_foreign || true
    fi
  fi

  if has_finding config; then
    print header "Needs a person"
    print warning "The web server's own configuration is broken. A guessed edit can make it"
    print plain   "     worse, so this script does not change it. The file and line are:"
    print plain   ""
    apache2ctl -t 2>&1 | head -n 5 || true
    print plain   ""
    print plain   "     Send ${REPORT} and ask for help."
  fi

  if has_finding docroot; then
    print info  "Apache is not pointed at the InteLIS files."
    print plain "     To fix it, run InteLIS setup again. Setup writes that virtual host"
    print plain "     correctly. A hand edit is easy to get wrong, so this script does not do it."
  fi

  if has_finding builtin; then
    print info  "PHP itself is incomplete, and installing extensions cannot repair that."
    print plain "     Reinstall PHP with: sudo switch-php ${TARGET_PHP} --force"
  fi

  if has_finding disk; then
    print header "What is filling the disk"
    du -h -d 1 /var/log /var/www 2>/dev/null | sort -h | tail -n 10 || true
    print info "This script does not delete anything. A person has to decide what to remove."
  fi

  if [ "$FIXES_OFFERED" -eq 0 ] && ! has_finding database; then
    print info "There is nothing this script can safely do on its own. What is written above says what is needed."
  fi
fi

# --- did it work --------------------------------------------------------------

# Only looks. Starting the web server is a repair of its own, offered and
# agreed to above, and a re-check must not do it behind a declined question.
recheck_site() {
  APACHE_UP=false
  systemctl is-active --quiet apache2 2>/dev/null && APACHE_UP=true
  PROBE_RESULT=unknown
  PROBE_STATUS=""
  $APACHE_UP || { report "recheck: web server not running"; return 0; }
  DOC_ROOT="$(apache_doc_root || true)"
  [ -z "$DOC_ROOT" ] && [ -n "$INSTALL_PATH" ] && DOC_ROOT="${INSTALL_PATH}/public"
  check_probe
  report "probe after fixes=${PROBE_RESULT} status=${PROBE_STATUS:-none}"
}

[ ${#FIXES_APPLIED[@]} -gt 0 ] && recheck_site

# --- the database ---------------------------------------------------------------
#
# Run last, and only once the web side is settled: its own findings are far
# easier to read when they are not interleaved with Apache's.

if has_finding database ||
   { [ "$PROBE_RESULT" = php-runs ] && [ -z "$PROBE_MISSING" ] && { [ ${#FIXES_APPLIED[@]} -gt 0 ] || ! php_fault; } &&
     [ -n "$PROBE_STATUS" ] && [ "$PROBE_STATUS" -ge 500 ] 2>/dev/null; }; then
  # One doctor to the person running it: the database half asks its own
  # questions before it changes anything, so there is no question here.
  DB_DOCTOR_RAN=true
  INTELIS_DOCTOR_EMBEDDED=1 run_database_doctor || DB_DOCTOR_RC=$?
  [ "$MODE" = check ] || recheck_site
fi

RECOVERED=false
site_opens() {
  [ "$PROBE_RESULT" = php-runs ] && [ -z "$PROBE_MISSING" ] &&
    [ -n "$PROBE_STATUS" ] && [ "$PROBE_STATUS" != 000 ] && [ "$PROBE_STATUS" -lt 500 ] 2>/dev/null
}

# --- update -------------------------------------------------------------------
#
# Offered only where an update is a plausible fix: the web server, PHP and the
# database all work and InteLIS itself still answers with an error, which is a
# bug or an unfinished migration. With any of those broken the update needs
# what is missing and stops part way, which is how labs end up stranded
# mid-migration. Never unattended: it changes far more than any repair above.

# A command root runs: a regular file, not a link, not empty, owned by root
# and writable by no other account. A file it cannot inspect counts against it.
root_only_command() {
  local f="$1" found=x
  if [ -f "$f" ] && [ ! -L "$f" ] && [ -s "$f" ]; then
    found="$(find "$f" -maxdepth 0 \( ! -user 0 -o -perm -g+w -o -perm -o+w \) -print 2>/dev/null)" || found=x
  fi
  [ -z "$found" ]
}

# On older machines `intelis` is still the Composer wrapper, where "update"
# means composer update. Only the dispatcher that has an update command of its
# own is trusted with it, and otherwise the updater is run directly. The
# dispatcher updates the install it is run from, so it runs from this one.
#
# Either command only when it is root's alone: on older machines
# /usr/local/bin/intelis is a link into the install, which the web server's
# account can change.
run_update() {
  local dispatcher
  dispatcher="$(command -v intelis 2>/dev/null || true)"
  if has_dispatcher && [ -n "$INSTALL_PATH" ] && root_only_command "$dispatcher"; then
    ( cd "$INSTALL_PATH" && "$dispatcher" update )
  elif root_only_command /usr/local/bin/intelis-update && [ -n "$INSTALL_PATH" ]; then
    bash /usr/local/bin/intelis-update -p "$INSTALL_PATH"
  else
    print error "This machine has no update command that only root can change. Install it with:"
    print plain "     sudo bash -c \"\$(wget -qO- https://raw.githubusercontent.com/deforay/intelis/master/scripts/bootstrap.sh)\""
    return 1
  fi
}

if [ "$UPDATE_STATE" = behind ] && [ "$MODE" != check ] &&
   [ "$PROBE_RESULT" = php-runs ] && [ -z "$PROBE_MISSING" ] && { [ ${#FIXES_APPLIED[@]} -gt 0 ] || ! php_fault; } &&
   ! has_finding disk &&
   [ -n "$PROBE_STATUS" ] && [ "$PROBE_STATUS" -ge 500 ] 2>/dev/null && db_answers &&
   ! { $DB_DOCTOR_RAN && [ "$DB_DOCTOR_RC" -ne 0 ]; }; then
  # A ping proves the server is alive, not that InteLIS can log in. The database
  # doctor's result says that, and anything it left unresolved comes first.
  print header "Update"
  print_wrapped "The web server, PHP and the database are working, and InteLIS still returns an error. An update often fixes errors inside InteLIS itself."
  if [ "$MODE" = yes ]; then
    print info "Skipped: unattended runs do not install updates."
    print_update_advice
    report "SKIPPED (unattended): update offered"
  else
    FIXES_OFFERED=$((FIXES_OFFERED + 1))
    print step "Update InteLIS to the current release."
    if doctor_confirm "     Do this now?"; then
      if run_update; then
        FIXES_APPLIED+=("Update InteLIS")
        report "FIX APPLIED: update"
      else
        print error "The update did not finish. Its own messages above say why."
        report "FIX FAILED: update"
      fi
      recheck_site
    else
      print plain "     Skipped. Nothing was changed."
    fi
  fi
fi



if [ ${#FINDING_TITLES[@]} -gt 0 ]; then
  if [ "$MODE" = check ]; then
    card warn "Nothing was changed." "This run only looked. To let it repair what it can, run: sudo intelis doctor"
  elif [ ${#FIXES_APPLIED[@]} -eq 0 ] && ! $DB_DOCTOR_RAN; then
    card bad "Nothing was repaired." "Send the report below when asking for help."
    report "VERDICT: nothing repaired"
  elif $DB_DOCTOR_RAN && [ "$DB_DOCTOR_RC" -ne 0 ] && db_answers; then
    card bad "The database still needs attention." \
      "The database section above says what is wrong. Send both reports below when asking for help."
    report "VERDICT: database unresolved (${DB_DOCTOR_RC})"
  elif $DB_DOCTOR_RAN && ! db_answers; then
    card bad "The database still does not start." \
      "The database section above says why. Send both reports below when asking for help."
    report "VERDICT: database still down"
  elif site_opens; then
    card ok "InteLIS is working again." "Reload the page in the browser."
    RECOVERED=true
    report "VERDICT: recovered"
  elif [ -n "$PROBE_MISSING" ] && has_finding stale && ! has_finding extensions; then
    # The restart was the only repair on offer, because the old PHP could not be
    # told apart from a missing extension. Now it can.
    card warn "The restart worked. PHP still has not loaded: ${PROBE_MISSING//,/, }" \
      "Run sudo intelis doctor again to repair that."
    report "VERDICT: extensions missing after restart, rerun offered"
  else
    case "$PROBE_RESULT" in
      source-served) card bad "The server still shows PHP code instead of running it." \
                       "Send the report below when asking for help." ;;
      php-runs)      if [ -n "$PROBE_MISSING" ]; then
                       card bad "PHP still has not loaded: ${PROBE_MISSING//,/, }" \
                         "Send the report below when asking for help."
                     else
                       card bad "InteLIS still does not open (error ${PROBE_STATUS:-unknown})." \
                         "Send the report below when asking for help."
                     fi ;;
      *)             card bad "The site still does not answer." \
                       "Send the report below when asking for help." ;;
    esac
    report "VERDICT: unresolved after fixes"
  fi
fi

# The database doctor has just printed its own report path and put its own copy
# in the operator's folder. Printing a second set of instructions on top of that
# is how somebody ends up sending the wrong file.
if $DB_DOCTOR_RAN; then
  printf '\n'
  print info "Site report: ${REPORT}"
  exit 0
fi

# /var/log cannot be opened from the desktop, and the person who has to send
# this file is not going to copy it out with a terminal command. So put a copy
# where they can see it: their own folder, owned by them, named plainly and
# ending in .txt so it opens with a double click and attaches like any document.
HANDOFF=""
if [ -n "${SUDO_USER:-}" ] && [ "$SUDO_USER" != "root" ]; then
  USER_HOME="$(getent passwd "$SUDO_USER" 2>/dev/null | cut -d: -f6 || true)"
  if [ -n "$USER_HOME" ] && [ -d "$USER_HOME" ]; then
    for dir in "$USER_HOME/Desktop" "$USER_HOME"; do
      [ -d "$dir" ] || continue
      TARGET="${dir}/site-report.txt"

      # This is root writing into a directory the operator can write to, so the
      # destination is not to be trusted. A symlink left at that name would
      # otherwise have root copy over whatever it points at and then hand
      # ownership of it away. Only ever replace a plain file.
      if [ -L "$TARGET" ] || { [ -e "$TARGET" ] && [ ! -f "$TARGET" ]; }; then
        continue
      fi
      rm -f -- "$TARGET" 2>/dev/null || true

      if install -m 600 -o "$SUDO_USER" -- "$REPORT" "$TARGET" 2>/dev/null; then
        HANDOFF="$TARGET"
        break
      fi
    done

    for dir in "$USER_HOME/Desktop" "$USER_HOME"; do
      STALE="${dir}/site-report.txt"
      [ "$STALE" = "$HANDOFF" ] && continue
      [ -f "$STALE" ] && [ ! -L "$STALE" ] && rm -f -- "$STALE" 2>/dev/null
    done
  fi
fi

printf '\n'
# A healthy run has nothing to send, so the instructions for sending stay out.
if [ ${#FINDING_TITLES[@]} -eq 0 ] || $RECOVERED; then
  print info "Report: ${HANDOFF:-$REPORT}"
elif [ -n "$HANDOFF" ]; then
  print info "Report: ${HANDOFF}"
  print_wrapped "Attach this file when asking for help. It is in the Files app, in the home folder or on the Desktop. Passwords have been removed from it."
else
  print info "Report: ${REPORT}"
  print_wrapped "Send this file when asking for help. Passwords have been removed from it."
fi

exit 0
