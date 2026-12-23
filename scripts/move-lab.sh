#!/bin/bash
set -Eeuo pipefail

# Moves a lab to another machine. Run it on the OLD machine:
#   intelis move
#
# On a machine whose intelis command is older than this one, fetch it directly:
#   cd ~
#   wget -O move-lab.sh https://raw.githubusercontent.com/deforay/intelis/master/scripts/move-lab.sh
#   sudo bash move-lab.sh
#
# It offers to update InteLIS, closes the lab so nothing more can be entered,
# and writes everything the lab holds into one encrypted file on a USB drive.
# It then shows a move code. On the new machine, setup.sh --move-file opens the
# file with that code. The lab here stays closed, also after a restart, until
# this is run with --cancel.
#
# Options:
#   --cancel         Reopen the lab on this machine
#   --to <folder>    Write the file into this folder instead of choosing a drive
#   --skip-update    Do not offer to update InteLIS first
#   -p <path>        The installation to move, if this machine has more than one
#   --help           Show usage

trap 'echo -e "\033[1;91m❌ Error:\033[0m the move failed at line $LINENO (status $?)"' ERR

ACTION="move"
LIS_PATH=""
TARGET_DIR=""
SKIP_UPDATE=false
while [ $# -gt 0 ]; do
  case "$1" in
    --cancel)      ACTION="cancel"; shift ;;
    --skip-update) SKIP_UPDATE=true; shift ;;
    --to=*)        TARGET_DIR="${1#*=}"; shift ;;
    --to)          TARGET_DIR="${2:-}"; [ -n "$TARGET_DIR" ] || { echo "--to needs a folder."; exit 2; }; shift 2 ;;
    -p)            LIS_PATH="${2:-}"; [ -n "$LIS_PATH" ] || { echo "-p needs a path."; exit 2; }; shift 2 ;;
    --help|-h)     sed -n '4,/^$/{ /^#/p; }' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *)             echo "Unknown option: $1"; echo "To see the options, run: intelis move --help"; exit 2 ;;
  esac
done

if [ "$(id -u)" -ne 0 ]; then
  echo "This needs administrator rights. Run it again with sudo:"
  echo "    sudo intelis move"
  exit 1
fi

# Nothing here upgrades from a release branch itself, so the lookup
# shared-functions.sh makes when it is sourced is not needed.
_track_given="${INTELIS_TRACK:-}"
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
intelis_require_shared_fn_version 76

# Present is not the same as usable — a truncated copy sources without error and
# defines nothing.
if ! declare -F ask_choice >/dev/null 2>&1; then
  echo "shared-functions.sh at $SHARED_FN_PATH is unusable (truncated or corrupt)."
  echo "Delete it and run this again: sudo rm -f $SHARED_FN_PATH"
  exit 1
fi

log_file="/tmp/intelis-move-$(date +'%Y%m%d-%H%M%S').log"
SELF="intelis move"

# Somebody is at the keyboard, but what this prints goes elsewhere. Backticks
# copied with the command do that, and so does a > or a | after it. The
# questions and the move code would never be seen, so stop before anything is
# changed.
if [ -t 0 ] && ! [ -t 1 ] && ! ui_unattended; then
  {
    print error "The questions and the move code cannot be shown on this screen. Nothing was changed."
    print info "Type the command again without the \` mark before and after it, and with nothing after it such as > or |"
  } >&2
  exit 1
fi

# --- screen layout ------------------------------------------------------------

# A framed text with space around it. The first line is its title.
panel() { # panel <title> <line...>
  local title="$1" line
  shift
  if [ "$(ui_renderer)" = gum ]; then
    { printf '\n'; gum style --border rounded --border-foreground 51 --padding "1 2" --margin "0 2" \
      "$(gum style --bold --foreground 51 "$title")" "" "$@"; printf '\n'; } >&2
    return 0
  fi
  printf '\n  \033[1;96m%s\033[0m\n\n' "$title" >&2
  for line in "$@"; do printf '  %s\n' "$line" >&2; done
  printf '\n' >&2
}

# The heading of one part of the move, with space above and below.
part() { # part <title>
  printf '\n' >&2
  ui_step_next "$1"
  printf '\n' >&2
}

# --- which installation -------------------------------------------------------

if [ -z "$LIS_PATH" ]; then
  LIS_PATH="$(intelis_chosen_primary 2>/dev/null || true)"
  for candidate in /var/www/intelis /var/www/vlsm; do
    [ -n "$LIS_PATH" ] && break
    if intelis_looks_like_install "$candidate"; then LIS_PATH="$candidate"; fi
  done
fi
LIS_PATH="$(readlink -f "${LIS_PATH:-/nonexistent}" 2>/dev/null || true)"
if [ -z "$LIS_PATH" ] || ! intelis_looks_like_install "$LIS_PATH"; then
  print error "No InteLIS installation was found. Give its folder with: ${SELF} -p <path>"
  exit 1
fi

LOCK_FILE="$(move_lock_file "$LIS_PATH")"
SITE_NAME="$(basename "$LIS_PATH")"
# Outside the installation: root writes this page, and in the web server's own
# folders a planted link would decide which file that overwrites.
MOVE_PAGE="/usr/local/share/intelis/moving-${SITE_NAME}.html"
DRIVE_MOUNT=/var/lib/intelis-move/drive
MOVE_CONF="/etc/apache2/conf-available/intelis-moving-${SITE_NAME}.conf"
CRON_MARK="#intelis-move# "

# --- closing and reopening the lab --------------------------------------------

write_move_page() {
  mkdir -p "$(dirname "$MOVE_PAGE")"
  chmod 0755 "$(dirname "$MOVE_PAGE")"
  cat > "$MOVE_PAGE" <<'HTML'
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>This lab is moving</title>
<style>
* { box-sizing:border-box; }
body { font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; background:#eef2f7; color:#1f2937; margin:0;
  min-height:100vh; display:flex; align-items:center; justify-content:center; padding:1.5rem; line-height:1.55; }
.card { background:#fff; width:100%; max-width:720px; border-radius:16px; box-shadow:0 10px 40px rgba(15,23,42,.12); overflow:hidden; }
h1 { font-size:1.3rem; margin:0; padding:28px 32px; color:#1e3a8a; background:#eff6ff; border-bottom:1px solid #e5e7eb; }
.body { padding:20px 32px 24px; }
code { background:#f1f5f9; border:1px solid #e5e7eb; border-radius:6px; padding:2px 8px; }
[hidden] { display:none !important; }
</style></head>
<body><div class="card">
<div id="en" lang="en"><h1>This lab is moving to a new computer</h1><div class="body">
<p>InteLIS is closed on this computer, so that nothing is entered here and lost.</p>
<p>Use InteLIS on the new computer. If it is not ready yet, write new work on paper and enter it there later.</p>
<p>For the person moving the lab: to stop the move and reopen InteLIS here, run <code>sudo intelis move --cancel</code></p>
</div></div>
<div id="fr" lang="fr" hidden><h1>Ce laboratoire passe sur un nouvel ordinateur</h1><div class="body">
<p>InteLIS est fermé sur cet ordinateur, afin que rien n'y soit saisi puis perdu.</p>
<p>Utilisez InteLIS sur le nouvel ordinateur. S'il n'est pas encore prêt, notez le travail sur papier et saisissez-le ensuite sur le nouvel ordinateur.</p>
<p>Pour la personne chargée du déplacement : pour l'annuler et rouvrir InteLIS ici, exécutez <code>sudo intelis move --cancel</code></p>
</div></div>
</div><script>
if ((navigator.language || '').toLowerCase().indexOf('fr') === 0) {
  document.documentElement.lang = 'fr';
  document.title = 'Ce laboratoire change d\'ordinateur';
  document.getElementById('en').hidden = true;
  document.getElementById('fr').hidden = false;
}
</script></body></html>
HTML
  chmod 0644 "$MOVE_PAGE"
}

# A restart, not a reload: it also starts a web server that was down, and one
# the update has just replaced can fail to reload.
restart_apache() {
  apache2ctl configtest >/dev/null 2>&1 || return 1
  # systemd refuses a service restarted five times in ten seconds, and would
  # leave the lab shut after a few quick attempts.
  systemctl reset-failed apache2 2>/dev/null || true
  systemctl restart apache2
}

# Every folder path Apache serves this lab from: its own, and any link to it. A
# rule for one path does not cover the same folder reached by another.
served_paths() {
  local path
  {
    printf '%s\n' "${LIS_PATH}/public"
    cat /etc/apache2/sites-enabled/* /etc/apache2/conf-enabled/* 2>/dev/null | tr -d '"' |
      awk 'tolower($1) == "documentroot" { print $2 } tolower($1) == "alias" { print $3 }' |
      while read -r path; do
        path="${path%/}"
        if [ "$(readlink -f "$path" 2>/dev/null)" = "${LIS_PATH}/public" ]; then printf '%s\n' "$path"; fi
      done
  } | sort -u
}

# Asks the web server for a file only this lab has, by every name, port and
# address prefix it could be served under. Closed means that some of them
# answer with the closed page and none of them hands over the file.
site_is_closed() {
  local probe token name port scheme prefix url code body closed=false open=false
  local -a files=()
  body="${WORK}/probe.out"
  token="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
  # Written by the account that owns the folder. Root writing there by name
  # could be led to another file by a link put in its place.
  # shellcheck disable=SC2016
  probe="$(cd / && runuser -u www-data -- sh -c 'umask 022
    f="$1/intelis-probe-$2.txt"; set -C; printf %s "$3" >"$f" && printf %s "$f"' _ \
    "${LIS_PATH}/public" "$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')" "$token")" || return 1
  mapfile -t files < <(find -L /etc/apache2/sites-enabled /etc/apache2/conf-enabled -maxdepth 1 -type f 2>/dev/null)
  while read -r name; do
    while read -r port; do
      while read -r prefix; do
        for scheme in http https; do
          url="${scheme}://${name}:${port}${prefix%/}/$(basename "$probe")"
          code="$(curl -skL --max-redirs 3 --max-time 10 --connect-to "::127.0.0.1:" -o "$body" -w '%{http_code}' "$url" 2>/dev/null || true)"
          if [ "$code" = 503 ]; then closed=true; fi
          if [ "$code" != 000 ] && grep -qsF "$token" "$body"; then
            open=true
            print error "InteLIS still answers at ${scheme}://${name}:${port}${prefix%/}/"
          fi
          rm -f "$body"
        done
      done < <({ echo /; cat "${files[@]}" | tr -d '"' | awk 'tolower($1) == "alias" { print $2 }'; } | sort -u)
    done < <({ printf '80\n443\n'; cat "${files[@]}" | grep -ioE '<VirtualHost[^>]*' | grep -oE ':[0-9]+' | tr -d ':'; } | sort -u)
  done < <({
    printf 'localhost\nintelis\n127.0.0.1\n'
    cat "${files[@]}" | awk 'tolower($1) == "servername" || tolower($1) == "serveralias" { for (i = 2; i <= NF; i++) print $i }' |
      sed 's#^https*://##; s/:[0-9]*$//' | grep -E '^[A-Za-z0-9._-]+$'
  } | sort -u)
  rm -f "$probe"
  $closed && ! $open
}

# The scheduled jobs, however this machine starts them: a line in root's
# crontab, a systemd timer, or both. What is stopped is recorded in the lock
# file, so reopening starts only what ran before.
stop_jobs() {
  local current changed timer
  current="$(crontab -l 2>/dev/null || true)"
  changed="$(printf '%s\n' "$current" | awk -v path="$LIS_PATH" -v mark="$CRON_MARK" '
    !/^[[:space:]]*#/ && index($0, "cd " path " ") && index($0, "cron.sh") { print mark $0; next } { print }')"
  if [ "$changed" != "$current" ]; then
    printf '%s\n' "$changed" | crontab - || return 1
  fi
  for timer in intelis intelis-scheduler "intelis-${SITE_NAME}"; do
    grep -qsxF "WorkingDirectory=${LIS_PATH}" "/etc/systemd/system/${timer}.service" || continue
    if systemctl is-enabled --quiet "${timer}.timer" 2>/dev/null; then
      printf 'timer=%s\n' "$timer" >>"$LOCK_FILE"
      systemctl disable --now "${timer}.timer" >/dev/null 2>&1 || return 1
    fi
    ! systemctl is-active --quiet "${timer}.timer" || return 1
  done
}

start_jobs() {
  local current timer rc=0
  current="$(crontab -l 2>/dev/null || true)"
  if grep -qF "$CRON_MARK" <<<"$current"; then
    printf '%s\n' "$current" | awk -v path="$LIS_PATH" -v mark="$CRON_MARK" '
      index($0, mark) == 1 && index($0, "cd " path " ") { print substr($0, length(mark) + 1); next } { print }' | crontab - || rc=1
  fi
  while read -r timer; do
    [ -n "$timer" ] || continue
    systemctl enable --now "${timer}.timer" >/dev/null 2>&1 || rc=1
  done < <(sed -n 's/^timer=//p' "$LOCK_FILE" 2>/dev/null)
  return "$rc"
}

close_lab() {
  mkdir -p "$(dirname "$LOCK_FILE")"
  # Kept when it is there: it lists the timers to start again.
  [ -s "$LOCK_FILE" ] || printf 'path=%s\nclosed_at=%s\n' "$LIS_PATH" "$(date -Iseconds)" >"$LOCK_FILE"
  write_move_page
  # Redirect rather than RewriteRule: the rewrite rules in public/.htaccess
  # replace the ones given here, and add to a Redirect.
  cat > "$MOVE_CONF" <<EOF_CONF
# Written by "intelis move". Closes ${LIS_PATH} while the lab moves to another
# machine. "intelis move --cancel" removes it.
Alias "/.intelis-moving-${SITE_NAME}.html" "${MOVE_PAGE}"
<Directory "$(dirname "$MOVE_PAGE")">
    Require all granted
</Directory>
EOF_CONF
  local path
  while read -r path; do
    cat >> "$MOVE_CONF" <<EOF_CONF
<Directory "${path}">
    ErrorDocument 503 "/.intelis-moving-${SITE_NAME}.html"
    RedirectMatch 503 "^/"
</Directory>
EOF_CONF
  done < <(served_paths)
  a2enconf -q "$(basename "$MOVE_CONF" .conf)" >/dev/null 2>>"$log_file"
  if ! restart_apache || ! site_is_closed; then
    print error "The web server did not close the site."
    return 1
  fi
  stop_jobs || { print error "The scheduled jobs could not be stopped."; return 1; }
  log_action "Lab closed for a move: ${LIS_PATH}"
}

reopen_lab() {
  a2disconf -q "$(basename "$MOVE_CONF" .conf)" >/dev/null 2>&1 || true
  rm -f "$MOVE_CONF" "$MOVE_PAGE"
  if start_jobs; then
    rm -f "$LOCK_FILE"
    log_action "Lab reopened: ${LIS_PATH}"
  else
    # The lock lists what still has to start, so it stays for the next try.
    print error "The scheduled jobs did not start again. Run: sudo ${SELF} --cancel"
    restart_apache || true
    return 1
  fi
  restart_apache && return 0
  print error "InteLIS is no longer closed, but the web server did not start. Run: sudo intelis doctor"
  return 1
}

# --- cancel -------------------------------------------------------------------

if [ "$ACTION" = "cancel" ]; then
  if ! lab_is_moving "$LIS_PATH"; then
    print info "This lab is not closed for a move. Nothing was changed."
    exit 0
  fi
  print warning "If the new machine is already in use, do NOT reopen this one. The same lab would then run on two machines, and their data would conflict."
  if ui_interactive && ! ask_yes_no "Reopen InteLIS on this machine?" "no"; then
    print info "Nothing was changed. The lab here stays closed."
    exit 0
  fi
  reopen_lab || exit 1
  print success "InteLIS is open on this machine again."
  print info "Do not use the move file any more. It does not hold what is entered from now on."
  exit 0
fi

# --- before anything is closed ------------------------------------------------

for tool in gpg zstd tar crontab lsblk findmnt mysql mysqldump curl a2enconf; do
  command -v "$tool" >/dev/null 2>&1 && continue
  case "$tool" in
    gpg|zstd|curl) print info "Installing ${tool}..."; apt-get install -y "${tool/gpg/gnupg}" >/dev/null 2>&1 || true ;;
  esac
  command -v "$tool" >/dev/null 2>&1 || { print error "The '${tool}' command is missing on this machine. Nothing was changed."; exit 1; }
done

CONFIG_FILE="${LIS_PATH}/configs/config.production.php"
WORK=""
MOUNTED_HERE=""
CLOSED_HERE=false
PART_DIR=""
STEP_PID=""

# Anything short of a finished, checked move file reopens the lab: closed with
# no file to restore, it could work on neither machine.
finish() {
  local rc=$?
  trap - ERR EXIT INT TERM
  [ -z "$STEP_PID" ] || { pkill -P "$STEP_PID" 2>/dev/null; kill "$STEP_PID" 2>/dev/null; } || true
  [ -z "$PART_DIR" ] || rm -rf "$PART_DIR" || true
  [ -z "$WORK" ] || rm -rf "$WORK" || true
  if [ -n "$MOUNTED_HERE" ]; then umount "$MOUNTED_HERE" 2>/dev/null || true; fi
  if $CLOSED_HERE; then
    echo
    print warning "The move did not finish. Reopening InteLIS on this machine."
    if reopen_lab; then print info "InteLIS is open here again, and nothing was lost."; fi
    print info "Log file: ${log_file}"
  fi
  exit "$rc"
}
trap finish EXIT
trap 'exit 130' INT TERM

# The settings are PHP, and the web server's account can change them, so that
# account reads them and never root. What comes back is checked here as well: a
# line break in a value would add lines of its own to the files it goes into.
config_value() { # config_value <dotted key>
  local value
  # shellcheck disable=SC2016
  value="$(cd / && runuser -u www-data -- php -r '
    error_reporting(0);
    $v = include $argv[1];
    foreach (explode(".", $argv[2]) as $k) { $v = is_array($v) ? ($v[$k] ?? "") : ""; }
    echo is_scalar($v) ? trim((string) $v) : "";' "$CONFIG_FILE" "$1")" || return 1
  [[ "$value" != *[[:cntrl:]]* ]] || return 0
  printf '%s' "$value"
}

write_db_login() { # write_db_login <file> <config prefix>
  local port
  port="$(config_value "$2.port")"
  [[ "$port" =~ ^[0-9]{1,5}$ ]] || port=""
  : >"$1"; chmod 600 "$1"
  {
    printf '[client]\nhost=%s\nuser=%s\npassword=%s\n' "$(mysql_cnf_quote "$(config_value "$2.host")")" \
      "$(mysql_cnf_quote "$(config_value "$2.username")")" "$(mysql_cnf_quote "$(config_value "$2.password")")"
    [ -z "$port" ] || printf 'port=%s\n' "$port"
  } >>"$1"
}

# One long step with a running clock. Its output goes to the log. STEP_DONE is
# what to say at the end, when that is not the label.
run_step() { # run_step <label> <command...>
  local label="$1" rc
  shift
  rm -f "${WORK}/.rc"
  (
    trap - ERR EXIT INT TERM
    set +e
    "$@" >>"$log_file" 2>&1
    echo $? >"${WORK}/.rc"
  ) &
  STEP_PID=$!
  wait_with_progress "$label" "$STEP_PID" || exit 130
  STEP_PID=""
  rc="$(cat "${WORK}/.rc" 2>/dev/null || echo 1)"
  if [ "$rc" -ne 0 ]; then
    print error "${label}: failed. Details: ${log_file}"
    return 1
  fi
  print success "${STEP_DONE:-$label}"
}

umask 077
mkdir -p /var/lib/intelis-move
chmod 700 /var/lib/intelis-move
WORK="$(mktemp -d /var/lib/intelis-move/work.XXXXXX)"
umask 022

# Read again after an update, which may change them.
read_settings() {
  local re='^[A-Za-z0-9_][A-Za-z0-9_$-]*$'
  DB_LOGIN="${WORK}/main.cnf"
  DB_NAME="$(config_value database.db)"
  DB_NAME="${DB_NAME:-vlsm}"
  write_db_login "$DB_LOGIN" database
  TOOL_LOGIN="${WORK}/interfacing.cnf"
  TOOL_DB=""
  case "$(config_value interfacing.enabled)" in
    1|true|yes)
      TOOL_DB="$(config_value interfacing.database.db)"
      write_db_login "$TOOL_LOGIN" interfacing.database ;;
  esac
  if ! [[ "$DB_NAME" =~ $re ]] || { [ -n "$TOOL_DB" ] && ! [[ "$TOOL_DB" =~ $re ]]; }; then
    print error "The database name in ${CONFIG_FILE} is not one this command can use. Nothing was changed."
    exit 1
  fi
}
db() { mysql --defaults-file="$DB_LOGIN" -Nse "$1"; }
tool_db() { mysql --defaults-file="$TOOL_LOGIN" -Nse "$1"; }

read_settings
if ! db "SELECT 1 FROM \`${DB_NAME}\`.system_config LIMIT 1" >/dev/null 2>>"$log_file"; then
  print error "The database could not be read, so there is nothing to move yet. Run: intelis fix-database"
  exit 1
fi
case "$(db "SELECT value FROM \`${DB_NAME}\`.system_config WHERE name = 'sc_user_type'")" in remoteuser|stsmode)
  print error "This machine is a central server (STS). This command moves a lab only."
  exit 1 ;;
esac
# The key to what the database holds encrypted. Left behind, those values could
# never be read again, and only a plain file goes into the move file.
if [ -L "${LIS_PATH}/var/key.storage" ] || { [ -e "${LIS_PATH}/var/key.storage" ] && [ ! -s "${LIS_PATH}/var/key.storage" ]; }; then
  print error "${LIS_PATH}/var/key.storage is a link or is empty, so the lab's encryption key cannot be moved. Contact support. Nothing was changed."
  exit 1
fi

# The copy holds plain files only. A folder kept elsewhere through a link would
# be left behind without a word.
linked="$(find "${LIS_PATH}/var" "${LIS_PATH}/public/uploads" "${LIS_PATH}/var/audit-trail" "${LIS_PATH}/audit-trail" -maxdepth 0 -type l 2>/dev/null
  find "${LIS_PATH}/var" -maxdepth 1 \( -name '*.storage' -o -name 'audit-trail-older-copy*' \) -type l 2>/dev/null
  find "${LIS_PATH}/public/uploads" "${LIS_PATH}/var/audit-trail" "${LIS_PATH}/audit-trail" "${LIS_PATH}/var/audit-trail-older-copy"* -mindepth 1 -type l ! -xtype l 2>/dev/null)" || true
if [ -n "$linked" ]; then
  print error "These are links to another place, so they would not be moved: $(tr '\n' ' ' <<<"$linked")"
  print info "Replace each link with the folder or file it points to, then run this again. Nothing was changed."
  exit 1
fi

# gum is used when this machine has it. It is not installed here: a download on a
# slow line would hold up the move.
if ui_interactive; then clear || true; fi

if lab_is_moving "$LIS_PATH"; then
  print header "Move this lab to a new machine"
  print info "This lab is already closed for a move, since $(sed -n 's/^closed_at=//p' "$LOCK_FILE")."
  again="file"
  ask_choice again file "What do you want to do?" \
    "file:Make a new move file:With a new code, for example when the code or the drive was lost." \
    "reopen:Reopen InteLIS here:The lab stays on this machine." \
    "stop:Nothing:Leave the lab closed."
  case "$again" in
    reopen) rm -rf "$WORK"; WORK=""; trap - EXIT; exec bash "$0" -p "$LIS_PATH" --cancel ;;
    stop)   exit 0 ;;
  esac
  ALREADY_CLOSED=true
else
  ALREADY_CLOSED=false
  panel "Move this lab to a new machine" \
    "1. InteLIS is updated on this machine." \
    "2. You choose a USB drive." \
    "3. InteLIS closes here, and the whole lab is copied to the drive." \
    "4. You write down a code. The new machine asks for it." \
    "" \
    "This machine keeps everything." \
    "Start when nobody needs to enter results, with a USB drive ready."
  if ui_interactive && ! ask_yes_no "Start now?" "yes"; then
    print info "Nothing was changed."
    exit 0
  fi
fi

# --- 1. update ----------------------------------------------------------------

# With no update to offer, its part is not counted.
if $SKIP_UPDATE || $ALREADY_CLOSED; then ui_steps_total 3; else ui_steps_total 4; fi

# Whether the installed code is the newest commit of the branch this machine
# follows. An update writes its commit to VERSION.txt before it changes the
# database, so the database must be at the newest migration too. When anything is
# not known, the answer is no.
is_up_to_date() {
  local installed newest ref migration
  case "${_track_given:-latest}" in
    latest|stable) ref=refs/heads/stable ;;
    master)        ref=refs/heads/master ;;
    v[0-9]*)       ref="refs/tags/${_track_given}" ;;
    *)             return 1 ;;
  esac
  installed="$(head -c 40 "${LIS_PATH}/VERSION.txt" 2>/dev/null || true)"
  [[ "$installed" =~ ^[0-9a-f]{40}$ ]] || return 1
  # The last line: a tag with a message lists itself first, then its commit (^{}).
  newest="$(GIT_TERMINAL_PROMPT=0 timeout -k 2 20 git -c credential.helper= \
    ls-remote "$MASTER_GIT_URL" "$ref" "${ref}^{}" 2>/dev/null | tail -n 1 | cut -c1-40 || true)"
  [ "$installed" = "$newest" ] || return 1
  migration="$(find "${LIS_PATH}/sys/migrations" -name '*.sql' -exec basename {} .sql \; 2>/dev/null | sort -V | tail -n 1 || true)"
  [ -n "$migration" ] &&
    [ "$(db "SELECT value FROM \`${DB_NAME}\`.system_config WHERE name = 'sc_version'" 2>/dev/null || true)" = "$migration" ]
}

# The updater keeps the old code to go back to when an update fails. That takes
# seconds, unless its folder is on another disk than InteLIS: then every file is
# copied, so it is left out.
keeps_old_code_quickly() {
  local folder=/var/intelis-rollback
  [ -d "$folder" ] || folder=/var
  [ "$(stat -L -c %d "$folder")" = "$(stat -L -c %d "$LIS_PATH")" ]
}

if ! $SKIP_UPDATE && ! $ALREADY_CLOSED && is_up_to_date; then
  part "Update InteLIS"
  print success "InteLIS is already up to date."
elif ! $SKIP_UPDATE && ! $ALREADY_CLOSED; then
  part "Update InteLIS"
  ui_note "The old and new machines must run the same version." \
    "The lab stays open during the update."
  echo >&2
  if ask_yes_no "Update InteLIS now?" "yes"; then
    print info "This can take several minutes. Do not close this window."
    echo
    update_ok=false
    if download_file /usr/local/bin/intelis-update "https://raw.githubusercontent.com/deforay/intelis/${INTELIS_SCRIPTS_REF}/scripts/upgrade.sh"; then
      chmod 0755 /usr/local/bin/intelis-update
      # The branch this machine follows is the updater's to choose. InteLIS only,
      # not the Ubuntu packages (-s): this machine is about to be switched off.
      # Its output goes to the log, so it must not ask anything.
      update_options=(-s)
      keeps_old_code_quickly || update_options+=(-N)
      if STEP_DONE="InteLIS is up to date." run_step "InteLIS is being updated" \
        env -u INTELIS_TRACK ${_track_given:+"INTELIS_TRACK=${_track_given}"} INTELIS_UNATTENDED=1 \
        bash /usr/local/bin/intelis-update "${update_options[@]}" -p "$LIS_PATH"; then
        update_ok=true
      fi
    fi
    if $update_ok; then
      read_settings
    else
      print warning "The update did not finish. The lab is still open and nothing was moved."
      print info "The new machine can bring the data up to date itself, so the move can go on without it."
      ask_yes_no "Move the lab without updating?" "no" || exit 1
    fi
  fi
fi

# --- 2. where the file goes ---------------------------------------------------

part "Choose the USB drive"

# Roughly what the file takes, in KB. The databases compress to well under a
# third of their size. The rest is stored nearly as it is.
# Digits only: a folder name can hold a line break, and bash would run a command
# found in a number it calculates with.
size_of() { du -sk -- "$1" 2>/dev/null | awk 'NR == 1 && $1 ~ /^[0-9]+$/ {print $1}' || true; }
DUMP_KB="$(db "SELECT CEIL(COALESCE(SUM(data_length), 0) / 3072) FROM information_schema.tables WHERE table_schema IN ('${DB_NAME}', '${TOOL_DB:-${DB_NAME}}')")"
AUDIT_KB=0
for folder in "${LIS_PATH}/audit-trail" "${LIS_PATH}/var/audit-trail"*; do
  folder_kb="$(size_of "$folder")"
  AUDIT_KB=$((AUDIT_KB + ${folder_kb:-0}))
done
UPLOADS_KB="$(size_of "${LIS_PATH}/public/uploads")"
NEED_KB=$((${DUMP_KB:-0} + ${AUDIT_KB:-0} + ${UPLOADS_KB:-0} + 102400))
human() { numfmt --from-unit=1024 --to=iec --suffix=B "$1"; }

# Says what is wrong with a folder, or nothing when the file fits there.
folder_problem() {
  local free fs probe dir
  [ -d "$1" ] || { echo "The folder $1 does not exist."; return 0; }
  # Whoever can write to a folder above can put another one in its place.
  dir="$(readlink -f "$1")"
  while [ "$dir" != / ]; do
    if [ "$(stat -c %U "$dir")" = www-data ] || { [ ! -k "$dir" ] && (cd / && runuser -u www-data -- test -w "$dir"); }; then
      echo "The web server can change files in ${dir}. Use a folder outside the web site."
      return 0
    fi
    dir="$(dirname "$dir")"
  done
  if ! probe="$(mktemp "$1/.intelis-writetest.XXXXXX" 2>/dev/null)"; then echo "$1 cannot be written to. The drive may be write-protected."; return 0; fi
  rm -f "$probe"
  fs="$(findmnt -no FSTYPE -T "$1" 2>/dev/null || true)"
  if [[ "$fs" == vfat || "$fs" == msdos ]] && [ "$NEED_KB" -gt 3600000 ]; then
    echo "The drive is formatted as FAT32, which cannot hold a file of 4 GB or more, and this lab needs about $(human "$NEED_KB"). Use another drive, or reformat this one as exFAT in the Disks app (this erases it)."
    return 0
  fi
  free="$(df -Pk "$1" | awk 'NR == 2 {print $4}')"
  [ "$free" -ge "$NEED_KB" ] || echo "There is only $(human "$free") free, and this lab needs about $(human "$NEED_KB")."
}

# The folder of the chosen drive: where the desktop already opened it, or a
# mount of this script's own, taken off again at the end.
open_drive() { # open_drive <uuid>
  local where opts=nosuid,nodev,noexec
  where="$(findmnt -rno TARGET -S "UUID=$1" 2>/dev/null | head -n 1 || true)"
  if [ -n "$where" ]; then
    TARGET_DIR="$(printf '%b' "$where")"
  else
    case "${DRIVE_FS[$1]}" in vfat|exfat|ntfs|ntfs3) opts+=",uid=0,gid=0,umask=077" ;; esac
    mkdir -p "$DRIVE_MOUNT"
    mount -o "$opts" "UUID=$1" "$DRIVE_MOUNT" 2>>"$log_file" || return 1
    TARGET_DIR="$DRIVE_MOUNT"
  fi
  MOUNTED_HERE="$TARGET_DIR"
}

if [ -n "$TARGET_DIR" ]; then
  # Resolved once, so the folder that is checked is the one that is written to.
  TARGET_DIR="$(readlink -f -- "$TARGET_DIR" 2>/dev/null || printf '%s' "$TARGET_DIR")"
  problem="$(folder_problem "$TARGET_DIR")"
  [ -z "$problem" ] || { print error "$problem"; exit 1; }
elif ! ui_interactive; then
  print error "Nobody is here to choose a drive. Give a folder with: ${SELF} --to <folder>"
  exit 1
else
  while true; do
    list_drives
    options=()
    for key in "${DRIVE_KEYS[@]}"; do options+=("${key}:${DRIVE_LABEL[$key]}:${DRIVE_DESC[$key]}"); done
    options+=("rescan:Look again:After plugging the drive in." "stop:Stop:Nothing is changed.")
    [ "${#DRIVE_KEYS[@]}" -gt 0 ] || print warning "No USB drive was found. Plug one in, then choose Look again."
    choice=rescan
    ask_choice choice "${DRIVE_KEYS[0]:-rescan}" "Which drive should the lab be copied to? Nothing on it is erased." "${options[@]}"
    case "$choice" in
      rescan) continue ;;
      stop)   print info "Nothing was changed."; exit 0 ;;
    esac
    if ! open_drive "$choice"; then print warning "The drive could not be opened. Choose another."; continue; fi
    problem="$(folder_problem "$TARGET_DIR")"
    [ -z "$problem" ] && break
    print warning "$problem"
    [ "$TARGET_DIR" != "$DRIVE_MOUNT" ] || umount "$DRIVE_MOUNT" 2>/dev/null || true
    MOUNTED_HERE=""
  done
fi

free_here="$(df -Pk "$WORK" | awk 'NR == 2 {print $4}')"
if [ "$free_here" -lt $((DUMP_KB + 524288)) ]; then
  print error "This machine has only $(human "$free_here") free and needs about $(human $((DUMP_KB + 524288))) for a short time. Free up space, then run this again."
  exit 1
fi

# --- 3. close the lab ---------------------------------------------------------

part "Close and copy the lab"

if [ -n "$TOOL_DB" ] && ui_interactive; then
  ui_note "This lab uses the Interface Tool. It writes analyzer results into the" \
    "database by itself, so close it on every computer it runs on." \
    "Open it again only when it is connected to the new machine."
  echo >&2
  until ask_yes_no "Is the Interface Tool closed everywhere?" "yes"; do :; done
fi

if ! $ALREADY_CLOSED; then
  CLOSED_HERE=true
  close_lab || exit 1
  print success "InteLIS is closed on this machine. Anyone who opens it reads that the lab is moving."
elif ! close_lab; then
  # A power cut can leave the lock without the rest of the closing.
  print error "InteLIS could not be closed fully on this machine, so no move file was made. Run: sudo intelis doctor"
  exit 1
fi

# Jobs already running, and pages already being saved, finish first.
jobs_running() {
  local pid
  for pid in $(pgrep -x 'php[0-9.]*' 2>/dev/null || true); do
    case "$(readlink "/proc/${pid}/cwd" 2>/dev/null || true)/" in "${LIS_PATH}/"*) return 0 ;; esac
  done
  [ "$(db "SELECT COUNT(*) FROM information_schema.processlist WHERE db = '${DB_NAME}' AND command <> 'Sleep' AND id <> CONNECTION_ID()")" != 0 ]
}
wait_for_jobs() {
  local waited=0 quiet=0
  while [ "$quiet" -lt 3 ]; do
    if jobs_running; then quiet=0; else quiet=$((quiet + 1)); fi
    waited=$((waited + 2))
    [ "$waited" -lt 1800 ] || { echo "Jobs were still running after 30 minutes."; return 1; }
    sleep 2
  done
}
run_step "Waiting for running jobs to finish" wait_for_jobs || exit 1

if [ -n "$TOOL_DB" ]; then
  while true; do
    tools="$(tool_db "SELECT DISTINCT SUBSTRING_INDEX(host, ':', 1) FROM information_schema.processlist WHERE db = '${TOOL_DB}' AND id <> CONNECTION_ID()" 2>>"$log_file" | paste -sd ' ' - || true)"
    [ -n "$tools" ] || break
    print warning "The Interface Tool is still connected from: ${tools}"
    ui_interactive && ask_yes_no "Close it there, then check again?" "yes" || exit 1
  done
fi

# --- 4. copy everything -------------------------------------------------------

dump_database() { # dump_database <login file> <database> <output file>
  # The options db-tools uses for the routine backups, which setup restores.
  mysqldump --defaults-file="$1" --single-transaction --no-tablespaces --skip-lock-tables --skip-add-locks \
    --routines --triggers --events --add-drop-table "$2" | zstd -T0 -q -6 >"$3"
}

STAMP="$(date -u +%Y%m%d-%H%M%S)"
STAGE="${WORK}/stage"
mkdir -p "${STAGE}/backups/db" "${STAGE}/backups/config"

counts="$(move_table_counts "$DB_NAME" --defaults-file="$DB_LOGIN")"
run_step "Copying the database" dump_database "$DB_LOGIN" "$DB_NAME" "${STAGE}/backups/db/vlsm-${STAMP}-move.sql.zst" || exit 1
if [ -n "$TOOL_DB" ]; then
  run_step "Copying the Interface Tool database" dump_database "$TOOL_LOGIN" "$TOOL_DB" "${STAGE}/backups/db/interfacing-${STAMP}-move.sql.zst" || exit 1
fi
# The lab is closed, so nothing should have changed. If something did, a
# program is writing to the database directly, and the copy may miss records.
if [ "$counts" != "$(move_table_counts "$DB_NAME" --defaults-file="$DB_LOGIN")" ]; then
  print error "Records were still being added while the database was copied. Another program is using it. Close it, then run this again."
  exit 1
fi

# The settings and uploads in the archive layout restore_from_config_backup
# reads. Regular files only: a link could point anywhere on either machine.
copy_settings() {
  local list="${WORK}/uploads.list"
  : >"${WORK}/uploads-included.txt"
  (cd "${LIS_PATH}/public" && find uploads -type f -print0) >"$list" || return 1
  tar -czf "${STAGE}/backups/config/config-${STAMP}.tgz" -C "$WORK" ./uploads-included.txt \
    -C "${LIS_PATH}/configs" ./config.production.php -C "${LIS_PATH}/public" --null -T "$list"
}
run_step "Copying the settings, signatures and logos" copy_settings || exit 1

{
  printf 'format=1\ncreated=%s\nmachine=%s\nversion=%s\nsts_url=%s\n' "$(date -Iseconds)" "$(hostname)" \
    "$(db "SELECT value FROM \`${DB_NAME}\`.system_config WHERE name = 'sc_version'")" "$(config_value remoteURL)"
  # So the new machine keeps it, and nobody has to choose and record another.
  if [ "$(config_value database.username)" = root ]; then printf 'mysql_root_password=%s\n' "$(config_value database.password)"; fi
  find "${LIS_PATH}/var" -maxdepth 1 -name '*.storage' -type f -printf 'key=%f\n'
  sed 's/^/rows./' <<<"$counts"
} >"${STAGE}/move.txt"

CODE="$(move_code_new)"
CLEAN_CODE="$(move_code_clean "$CODE")"
FILE_NAME="lab-move-$(hostname -s | tr -cd 'A-Za-z0-9-')-$(date +%Y%m%d-%H%M%S).intelis"
# Written in a folder only root can enter, and moved out when it is finished:
# nothing else on this machine can swap the file while root writes it.
# Readable by all once it is out: only the code opens it, and the person at the
# new machine has to be able to copy it.
umask 022
PART_DIR="$(mktemp -d "${TARGET_DIR}/.intelis-move.XXXXXX")"
PART_FILE="${PART_DIR}/${FILE_NAME}"

write_move_file() {
  local list="${WORK}/files.list"
  local -a rename=()
  # key.storage opens the secrets the database holds encrypted.
  (cd "$LIS_PATH" && find var -maxdepth 1 -name '*.storage' -type f -print0 &&
    if [ -d var/audit-trail ]; then find var/audit-trail -type f ! -name .gitkeep -print0; fi &&
    find var -path 'var/audit-trail-older-copy*' -type f -print0) >"$list" || return 1
  # Where older versions kept the history. The new machine looks for it in var/.
  # When both folders hold history, this one travels beside the other, and the
  # new machine adds what the other lacks.
  if [ -d "${LIS_PATH}/audit-trail" ]; then
    (cd "$LIS_PATH" && find audit-trail -type f ! -name .gitkeep -print0) >>"$list" || return 1
    rename=(--transform 's,^audit-trail/,var/audit-trail/,')
    if [ -n "$(find "${LIS_PATH}/var/audit-trail" -type f ! -name .gitkeep -print -quit 2>/dev/null)" ]; then
      rename=(--transform "s,^audit-trail/,var/audit-trail-older-copy-${STAMP}/,")
    fi
  fi
  (cd "$LIS_PATH" && tar -cf - ${rename[@]+"${rename[@]}"} --null -T "$list" -C "$STAGE" move.txt backups) |
    move_encrypt "$CLEAN_CODE" >"$PART_FILE" || return 1
  sync "$PART_FILE"
}
# Read back from the drive itself: the copy still in memory says nothing about
# what the drive kept.
check_move_file() {
  dd if="$PART_FILE" iflag=nocache count=0 status=none 2>/dev/null || true
  move_file_verify "$PART_FILE" "$CLEAN_CODE"
}
run_step "Writing the encrypted move file" write_move_file || { print info "The drive may be full or faulty. Try another one."; exit 1; }
run_step "Reading the file back to check it" check_move_file || { print info "The drive did not keep the file correctly. Use another one."; exit 1; }
mv -fT "$PART_FILE" "${TARGET_DIR}/${FILE_NAME}"
rmdir "$PART_DIR"
PART_DIR=""
sync -f "$TARGET_DIR"
FILE_SIZE="$(du -h "${TARGET_DIR}/${FILE_NAME}" | cut -f1)"

# From here the file is whole, so the lab stays closed.
CLOSED_HERE=false
log_action "Move file written: ${TARGET_DIR}/${FILE_NAME} (${FILE_SIZE})"

unplug=false
if [ -n "$MOUNTED_HERE" ] && umount "$MOUNTED_HERE" 2>/dev/null; then unplug=true; fi
MOUNTED_HERE=""

part "Write down the move code"
print success "Move file: ${FILE_NAME} (${FILE_SIZE})"
# On stdin: an argument would show the code in the process list. The code is
# shown nowhere else, so when gum fails it is printed plainly.
echo
if ! { [ "$(ui_renderer)" = gum ] && printf 'Move code:  %s' "$CODE" |
  gum style --border double --border-foreground 226 --padding "1 4" --margin "0 2" --bold; }; then
  printf '   \033[1mMove code:\033[0m   \033[1;93m%s\033[0m\n' "$CODE"
fi
echo
ui_note "Write the code on paper now. The new machine asks for it." \
  "Do not save it on the USB drive: whoever finds both can read the patients' data." \
  "If the code is lost, run ${SELF} here again. It makes a new file and code."

if ui_interactive; then
  typed_code_matches() {
    [ "$(move_code_clean "$1" || true)" = "$CLEAN_CODE" ] && return 0
    print error "That is not the code. It is: ${CODE}"
    return 1
  }
  # shellcheck disable=SC2034  # ask_text needs a variable to fill
  typed=""
  ask_text typed "" "Type the code from your paper, to check it" typed_code_matches
  print success "The code on your paper is right."
fi

echo
echo "What to do next:"
if $unplug; then echo "  1. Unplug the USB drive."; else echo "  1. Take the file from ${TARGET_DIR}. If that is a USB drive, eject it first."; fi
echo "  2. Switch this machine off, and keep it as it is."
echo "  3. Plug the drive into the new machine. Open a terminal there and run:"
echo "       cd ~ && wget -O setup.sh \"https://raw.githubusercontent.com/deforay/intelis/master/scripts/setup.sh?v=\$(date +%s)\""
echo "       sudo bash setup.sh"
echo "     Setup finds the lab on the drive and asks for the move code."
echo "     When the lab is restored, setup deletes the file from the drive."
echo
print info "InteLIS stays closed here, also after a restart. To reopen it: sudo ${SELF} --cancel"
if ui_interactive && $unplug; then
  echo
  print info "Take a photo of the steps above before switching off."
  if ask_yes_no "Is the USB drive unplugged, and should this machine switch off now?" "no"; then
    rm -rf "$WORK"
    systemctl poweroff
  fi
fi
