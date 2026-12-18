#!/usr/bin/env bash
# Trust the stand-in STS's certificate, as a lab machine trusts a real STS's
# public certificate. record-casts copies the authority's certificate here.
set -euo pipefail
cp /tmp/sts-ca.crt /usr/local/share/ca-certificates/casts-sts.crt
update-ca-certificates >/dev/null 2>&1
curl -fsS -o /dev/null https://sts.example.org/ || { echo "prepare: the STS does not answer over https" >&2; exit 1; }
echo "prepare: the STS answers at https://sts.example.org"
