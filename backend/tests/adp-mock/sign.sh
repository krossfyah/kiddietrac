#!/bin/sh
# Mock ADP (TEST ONLY): play "ADP issues a certificate for the CSR". Usage: sign.sh <run-dir> <csr-file> <out-cert> [days]
set -e
D="$1"
openssl x509 -req -in "$2" -CA "$D/ca.pem" -CAkey "$D/ca.key" -CAcreateserial -out "$3" -days "${4:-730}" 2>/dev/null
echo "signed $3"
