#!/usr/bin/env bash
#
# Runs inside the stand-in STS container, as root: turns a fresh InteLIS
# install into the STS a lab connects to in the sts-setup recording.
#
# Usage: sts-server.sh
#
# The STS is real InteLIS code, so every answer the lab gets in the recording
# is the answer a real STS gives. This script only sets the scene:
#   - it serves https://sts.example.org, the address the guide uses, with a
#     certificate from a throwaway authority the lab container then trusts
#   - it makes the install an STS with one testing lab
#   - it creates a setup key for that lab, as the STS administrator would
#
# Prints the setup key, formatted as the STS shows it, as its last line.
# The authority's certificate is left at /casts-ca/ca.crt for the lab.
set -euo pipefail

root=/var/www/intelis
host=sts.example.org
lab_name="Central Reference Laboratory"

# --- A certificate for sts.example.org, from a throwaway authority ----------
mkdir -p /casts-ca
cd /casts-ca
openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=Recording Test CA" \
    -keyout ca.key -out ca.crt >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -subj "/CN=${host}" \
    -keyout server.key -out server.csr >/dev/null 2>&1
printf 'subjectAltName=DNS:%s\n' "$host" > san.ext
openssl x509 -req -in server.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 30 \
    -extfile san.ext -out server.crt >/dev/null 2>&1

# --- Serve the install over https, for that name ----------------------------
site="$(grep -l "DocumentRoot ${root}/public" /etc/apache2/sites-enabled/*.conf | head -n 1)"
[ -n "$site" ] || { echo "sts-server.sh: no Apache site serves ${root}/public" >&2; exit 1; }
# The site's own directives, minus its address line and the name lines, inside
# an https block for the STS name.
{
    echo "<VirtualHost *:443>"
    echo "    ServerName ${host}"
    echo "    SSLEngine on"
    echo "    SSLCertificateFile /casts-ca/server.crt"
    echo "    SSLCertificateKeyFile /casts-ca/server.key"
    sed -n '/<VirtualHost/,/<\/VirtualHost>/p' "$site" |
        sed '1d;$d' | grep -vE '^\s*(ServerName|ServerAlias)\b'
    echo "</VirtualHost>"
} > /etc/apache2/sites-available/casts-sts-ssl.conf
a2enmod -q ssl >/dev/null
a2ensite -q casts-sts-ssl >/dev/null
systemctl restart apache2

# --- An STS with one lab ----------------------------------------------------
mysql vlsm <<SQL
UPDATE system_config SET value = 'remoteuser' WHERE name = 'sc_user_type';
INSERT INTO facility_details
    (vlsm_instance_id, facility_name, facility_code, facility_type, status)
VALUES (
    COALESCE((SELECT vlsm_instance_id FROM s_vlsm_instance LIMIT 1), 'sts'),
    '${lab_name}', 'CRL-01', 2, 'active'
);
SQL

# The system config is read through a cache: clear it, or the install still
# answers as a lab. As www-data, here and below: a cache file root leaves behind
# is one the web pages cannot clear, and they then read old settings.
sudo -u www-data php -r '
require "'"$root"'/bootstrap.php";
\App\Registries\ContainerRegistry::get(\App\Utilities\FileCacheUtility::class)->clear();
' >/dev/null

# --- A setup key for the lab, as the STS administrator creates it -----------
sudo -u www-data php -r '
require "'"$root"'/bootstrap.php";
use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Services\STS\SetupKeyService;
$db = ContainerRegistry::get(DatabaseService::class);
$db->whereEq("facility_name", "'"$lab_name"'");
$labId = (int) $db->getValue("facility_details", "facility_id");
if ($labId <= 0) {
    fwrite(STDERR, "sts-server.sh: the lab was not added\n");
    exit(1);
}
echo ContainerRegistry::get(SetupKeyService::class)->create($labId, "sts-admin"), PHP_EOL;
'
