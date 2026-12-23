#!/bin/bash

# Source shared functions (for escape_php_string_for_sed). Root's own copy,
# made when the image was built: the one under /var/www/html belongs to
# www-data, and root would run whatever the web app wrote there.
source /usr/local/lib/intelis/shared-functions.sh

# Replace placeholders with actual environment variables
envsubst '${DOMAIN}' </etc/apache2/sites-enabled/000-default.conf >/etc/apache2/sites-enabled/000-default.conf.tmp
mv /etc/apache2/sites-enabled/000-default.conf.tmp /etc/apache2/sites-enabled/000-default.conf

# Add domain to /etc/hosts
echo "127.0.0.1 ${DOMAIN}" >>/etc/hosts

# Which TLS flag the client understands, asked rather than assumed.
#
# "default-mysql-client" is a different program depending on the distribution:
# MariaDB's on Debian, Oracle's on Ubuntu. They disagree on the spelling and
# each rejects the other's — MariaDB wants --skip-ssl, Oracle wants
# --ssl-mode=DISABLED and dropped --skip-ssl in 8.0.
#
# It matters because MariaDB's client verifies the server certificate by
# default since 11.4, and mysql:8.4 generates a self-signed one on first start.
# Every call then fails with "self-signed certificate in certificate chain",
# including the readiness probe — which cannot tell that apart from a server
# still coming up, so it waits forever and the container never gets past
# "Waiting for main MySQL to be ready".
#
# These connections are container-to-container on a private compose network, so
# TLS is turned off rather than provisioning a CA for a check protecting nothing.
#
# Oracle's client also needs --get-server-public-key. With TLS off, MySQL 8.4
# accepts a caching_sha2_password login only over RSA key exchange until the
# password is in the server's cache. The cache is empty on a fresh database and
# after every database restart, so without the key every mysql call here fails
# with "Authentication requires secure connection". The interfacing database is
# then never created. mysqladmin ping never logs in, so the wait loop passes.
if mysqladmin --help 2>/dev/null | grep -q -- '--ssl-mode'; then
    MYSQL_TLS="--ssl-mode=DISABLED --get-server-public-key"
elif mysqladmin --help 2>/dev/null | grep -q -- '--skip-ssl'; then
    MYSQL_TLS="--skip-ssl"
else
    MYSQL_TLS=""
fi
echo "MySQL client TLS option: ${MYSQL_TLS:-(none needed)}"

# Main DB config
main_db_host="intelis-db"
main_db_user="root"
main_db_password="${MYSQL_ROOT_PASSWORD:-default_password}"
main_db_name="${MYSQL_DATABASE:-vlsm}"

# Interfacing DB config — defaults to main DB container
iface_db_host="${INTERFACE_DB_HOST:-$main_db_host}"
iface_db_port="${INTERFACE_DB_PORT:-3306}"
iface_db_user="${INTERFACE_DB_USER:-$main_db_user}"
iface_db_password="${INTERFACE_DB_PASSWORD:-$main_db_password}"
iface_db_name="${INTERFACE_DB_NAME:-interfacing}"
interfacing_enabled="${INTERFACING_ENABLED:-true}"

# Wait for main MySQL to be ready
echo "Waiting for main MySQL to be ready..."
while ! mysqladmin $MYSQL_TLS ping -h"$main_db_host" --silent; do
    sleep 1
done
echo "Main MySQL is ready."

# Persist sql_mode='' to ensure it survives restarts (matches upgrade.sh behavior)
echo "Persisting sql_mode=''..."
mysql $MYSQL_TLS -h "$main_db_host" -u "$main_db_user" -p"$main_db_password" \
    -e "SET PERSIST sql_mode = '';" 2>/dev/null || echo "Warning: SET PERSIST sql_mode failed (non-fatal)"

# Audit Trail v2 triggers are generated later by `composer db:repair` (run after
# `composer post-update`, which executes the migrations that create audit_log).
# The legacy sql/audit-triggers.sql was retired with v2 and is no longer in the
# tree; nothing to import here.

# Set up interfacing database if enabled
if [ "$interfacing_enabled" = "true" ]; then
    # If interfacing DB is on a different host, wait for it separately
    if [ "$iface_db_host" != "$main_db_host" ]; then
        echo "Waiting for interfacing MySQL ($iface_db_host:$iface_db_port) to be ready..."
        while ! mysqladmin $MYSQL_TLS ping -h"$iface_db_host" -P"$iface_db_port" --silent; do
            sleep 1
        done
        echo "Interfacing MySQL is ready."
    fi

    # Create the interfacing database if it doesn't exist
    mysql $MYSQL_TLS -h "$iface_db_host" -P "$iface_db_port" -u "$iface_db_user" -p"$iface_db_password" \
        -e "CREATE DATABASE IF NOT EXISTS \`$iface_db_name\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"

    # Import interface-init.sql if the interfacing DB is empty
    iface_tables=$(mysql $MYSQL_TLS -h "$iface_db_host" -P "$iface_db_port" -u "$iface_db_user" -p"$iface_db_password" \
        -sse "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$iface_db_name';")
    if [ "$iface_tables" -eq 0 ] && [ -f /var/www/html/sql/interface-init.sql ]; then
        echo "Importing interface-init.sql..."
        mysql $MYSQL_TLS -h "$iface_db_host" -P "$iface_db_port" -u "$iface_db_user" -p"$iface_db_password" \
            "$iface_db_name" </var/www/html/sql/interface-init.sql
    fi
fi

# Update config.production.php with database credentials
config_file="/var/www/html/configs/config.production.php"
source_file="/var/www/html/configs/config.production.dist.php"

if [ ! -e "$config_file" ]; then
    echo "Creating config.production.php from dist template..."
    cp "$source_file" "$config_file"
    chown www-data:www-data "$config_file"
else
    echo "File config.production.php already exists. Skipping."
fi

# Escape passwords for sed replacement and PHP single-quoted strings
escaped_main_password=$(escape_php_string_for_sed "$main_db_password")
escaped_iface_password=$(escape_php_string_for_sed "$iface_db_password")

# Update main database config
sed -i "s|\$systemConfig\['database'\]\['host'\]\s*=.*|\$systemConfig['database']['host'] = '$main_db_host';|" "$config_file"
sed -i "s|\$systemConfig\['database'\]\['username'\]\s*=.*|\$systemConfig['database']['username'] = '$main_db_user';|" "$config_file"
sed -i "s|\$systemConfig\['database'\]\['password'\]\s*=.*|\$systemConfig['database']['password'] = '$escaped_main_password';|" "$config_file"
sed -i "s|\$systemConfig\['database'\]\['db'\]\s*=.*|\$systemConfig['database']['db'] = '$main_db_name';|" "$config_file"

# Update interfacing database config
sed -i "s|\$systemConfig\['interfacing'\]\['enabled'\]\s*=.*|\$systemConfig['interfacing']['enabled'] = $interfacing_enabled;|" "$config_file"
sed -i "s|\$systemConfig\['interfacing'\]\['database'\]\['host'\]\s*=.*|\$systemConfig['interfacing']['database']['host'] = '$iface_db_host';|" "$config_file"
sed -i "s|\$systemConfig\['interfacing'\]\['database'\]\['username'\]\s*=.*|\$systemConfig['interfacing']['database']['username'] = '$iface_db_user';|" "$config_file"
sed -i "s|\$systemConfig\['interfacing'\]\['database'\]\['password'\]\s*=.*|\$systemConfig['interfacing']['database']['password'] = '$escaped_iface_password';|" "$config_file"
sed -i "s|\$systemConfig\['interfacing'\]\['database'\]\['db'\]\s*=.*|\$systemConfig['interfacing']['database']['db'] = '$iface_db_name';|" "$config_file"
sed -i "s|\$systemConfig\['interfacing'\]\['database'\]\['port'\]\s*=.*|\$systemConfig['interfacing']['database']['port'] = $iface_db_port;|" "$config_file"

# Put the intelis command on PATH, the way setup.sh and upgrade.sh do on an
# Ubuntu install. Nothing did it here, so a Docker instance was the one kind of
# installation where the documented command did not exist — `intelis check`,
# `intelis backup status` and the rest all answered "command not found", and
# every guide and job aid that names them was wrong for this install method.
#
# A symlink rather than a copy, so a bind-mounted checkout runs the file the
# developer is editing.
chmod +x /var/www/html/intelis 2>/dev/null || true
ln -sf /var/www/html/intelis /usr/local/bin/intelis

# The privileged command runner. On Ubuntu, install-runner.sh puts this in place
# with a systemd timer; a container has no systemd, so the file is installed here
# and cron.sh drives it. Without it a Docker instance can receive a root command
# from the STS and then has nothing able to execute it.
if [ -f /var/www/html/scripts/intelis-runner.sh ]; then
    install -m 0755 /var/www/html/scripts/intelis-runner.sh /usr/local/bin/intelis-runner
fi

# The app writes its logs as www-data. Anything root created here first — a log
# file from an earlier start, or a freshly bind-mounted directory — it cannot
# then chmod, and every log call fails with "Operation not permitted" and falls
# back to stderr. Cheap to make sure before anything runs.
# The scheduled tasks run as www-data too, and write to backups/.
mkdir -p /var/www/html/var/logs /var/www/html/var/cache /var/www/html/var/temporary /var/www/html/backups
chown -R www-data:www-data /var/www/html/var /var/www/html/backups 2>/dev/null || true

# Navigate to the application directory
cd /var/www/html/

# Clean up stale cache and compiled files (matches upgrade.sh cleanup)
rm -f var/cache/CompiledContainer.php 2>/dev/null || true
rm -f startup.php && touch startup.php 2>/dev/null || true
rm -f public/test.php 2>/dev/null || true

# The image installs vendor/ during the build, but docker-compose bind-mounts the
# source over /var/www/html and hides it. On a fresh clone — where the host has
# no vendor/ at all — the container therefore has none either, and every command
# below dies on a missing autoloader. Install it once, into the mount.
if [ ! -f vendor/autoload.php ]; then
    echo "vendor/ is missing (bind mount over the image's copy). Installing..."
    # sudo is not in this image, so composer runs as root and vendor/ is handed
    # to www-data afterwards — root-owned files there would be unwritable by the
    # account that has to replace them on the next install.
    COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --no-interaction --no-progress
    chown -R www-data:www-data vendor 2>/dev/null || true
fi

# Run composer post-update (superset of post-install: purge-cache + migrate + fixes)
composer post-update

# Run database repairs
composer db:repair 2>/dev/null || true

# Run any run-once scripts.
#
# Each script self-guards against re-execution and signals its outcome through
# its exit code (see App\Utilities\RunOnceUtility):
#   0 = ran this start-up, 3 = already applied (silent skip), other = failure.
# Already-applied scripts stay silent; a single summary at the end confirms the
# run-once machinery actually ran.
if [ -d run-once ]; then
    run_once_ran=0
    run_once_skipped=0
    run_once_failed=0
    run_once_bg=0
    run_once_bg_running=0
    mkdir -p var/logs 2>/dev/null || true
    # Ask once which background scripts still have work, so finished ones are
    # neither launched nor named. If the check fails, fall back to launching
    # them all; each still skips itself when already done.
    bg_check_ok=1
    bg_pending=$(php bin/run-once-pending.php 2>/dev/null) || bg_check_ok=0
    for script in run-once/*.php; do
        [ -f "$script" ] || continue
        # Scripts tagged "@run-once-background" are launched detached so a long
        # migration never blocks container start-up. They own their own
        # concurrency + skip logic, so we fire and forget.
        if grep -q '@run-once-background' "$script"; then
            if [ "$bg_check_ok" -eq 1 ]; then
                if printf '%s\n' "$bg_pending" | grep -qxF "running $(basename "$script")"; then
                    run_once_bg_running=$((run_once_bg_running + 1))
                    echo "Run-once script still running from an earlier launch: $script"
                    continue
                fi
                if ! printf '%s\n' "$bg_pending" | grep -qxF "launch $(basename "$script")"; then
                    run_once_skipped=$((run_once_skipped + 1))
                    continue
                fi
            fi
            bg_log="var/logs/$(basename "${script%.php}")-$(date +%Y%m%d-%H%M%S).log"
            nohup php "$script" >>"$bg_log" 2>&1 &
            run_once_bg=$((run_once_bg + 1))
            echo "Launched run-once script in background: $script (log: $bg_log)"
            continue
        fi
        php "$script"
        run_once_rc=$?
        case "$run_once_rc" in
            0)
                run_once_ran=$((run_once_ran + 1))
                echo "Ran run-once script: $script"
                ;;
            3) run_once_skipped=$((run_once_skipped + 1)) ;;
            *)
                run_once_failed=$((run_once_failed + 1))
                echo "Warning: $script exited with status $run_once_rc"
                ;;
        esac
    done
    echo "Run-once: ${run_once_ran} ran, ${run_once_skipped} already applied, ${run_once_bg} launched in background, ${run_once_bg_running} still running, ${run_once_failed} failed."
fi

# Start the cron service
service cron start

# Start Apache in the foreground.
#
# apache2-foreground is a helper that ships with the official PHP images; on
# Ubuntu the binary is started directly. Any stale pid file from an ungraceful
# stop is cleared first, since apache2 refuses to start over one.
rm -f "${APACHE_PID_FILE:-/var/run/apache2/apache2.pid}"
exec apache2ctl -D FOREGROUND
