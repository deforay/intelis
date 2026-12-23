#!/usr/bin/env bash
# Break MySQL the way it breaks in the field: an option line above the first
# [section] heading of my.cnf. MySQL then refuses to read the file and will
# not start.
set -euo pipefail
# Let the scheduled tasks run once, as on a lab machine, or the doctor also
# reports that they never ran. The image may have none: an update pauses them.
ran() { [ -n "$(find /var/www/intelis/var/.cron_heartbeat -mmin -5 2>/dev/null)" ]; }
for _ in $(seq 1 90); do
    ran && break
    sleep 1
done
ran || { echo "prepare: the scheduled tasks did not run" >&2; exit 1; }
cnf="$(readlink -f /etc/mysql/my.cnf)"
printf 'innodb_large_prefix = ON\n' | cat - "$cnf" > /tmp/my.cnf.broken
cat /tmp/my.cnf.broken > "$cnf"
systemctl restart mysql 2>/dev/null && { echo "prepare: mysql still starts" >&2; exit 1; }
echo "prepare: mysql is down"
