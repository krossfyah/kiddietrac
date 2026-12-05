#!/bin/sh
# Mock ADP (TEST ONLY): a throwaway CA, the mock's server certificate (127.0.0.1) and the CA copy KiddieTrac trusts for
# test_base calls (storage/app/adp-mock/ca.pem). Usage: setup.sh <run-dir> <backend-dir>
set -e
D="$1"; B="$2"
mkdir -p "$D" && cd "$D"
umask 077
openssl req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.pem -days 30 -subj "/CN=KiddieTrac mock ADP test CA" 2>/dev/null
openssl req -newkey rsa:2048 -nodes -keyout server.key -out server.csr -subj "/CN=127.0.0.1" 2>/dev/null
printf 'subjectAltName=IP:127.0.0.1\n' > san.ext
openssl x509 -req -in server.csr -CA ca.pem -CAkey ca.key -CAcreateserial -out server.pem -days 30 -extfile san.ext 2>/dev/null
mkdir -p "$B/storage/app/adp-mock" && cp ca.pem "$B/storage/app/adp-mock/ca.pem" && chmod 644 "$B/storage/app/adp-mock/ca.pem"
echo "mock CA ready in $D"
