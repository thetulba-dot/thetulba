#!/usr/bin/env bash
# Creates a throw-away certificate chain that stands in for Apple's (root -> "WWDR" -> pass cert),
# plus a fake Google service-account file. For TESTS ONLY — these certs mean nothing to Apple/Google.
set -euo pipefail
OUT="${1:?usage: make-test-certs.sh <output-dir>}"
mkdir -p "$OUT" && cd "$OUT"
openssl req -x509 -newkey rsa:2048 -nodes -keyout root.key -out root.pem -subj "/CN=Test Root CA" -days 30 2>/dev/null
openssl req -newkey rsa:2048 -nodes -keyout wwdr.key -out wwdr.csr -subj "/CN=Test WWDR" 2>/dev/null
printf "basicConstraints=critical,CA:TRUE\nkeyUsage=keyCertSign,cRLSign\n" > ca.ext
openssl x509 -req -in wwdr.csr -CA root.pem -CAkey root.key -CAcreateserial -out wwdr.pem -days 30 -extfile ca.ext 2>/dev/null
openssl req -newkey rsa:2048 -nodes -keyout pass.key -out pass.csr -subj "/CN=Pass Type ID: pass.com.test.clinic/OU=TEAM123456" 2>/dev/null
openssl x509 -req -in pass.csr -CA wwdr.pem -CAkey wwdr.key -CAcreateserial -out pass.pem -days 30 2>/dev/null
openssl pkcs12 -export -inkey pass.key -in pass.pem -certfile wwdr.pem -out pass.p12 -passout pass:secret123 2>/dev/null
openssl genrsa -out sa.key 2048 2>/dev/null
openssl rsa -in sa.key -pubout -out sa.pub 2>/dev/null
python3 - <<'PY'
import json
json.dump({"type":"service_account","client_email":"wallet-test@test-project.iam.gserviceaccount.com","private_key":open("sa.key").read()}, open("google-service-account.json","w"))
PY
echo "certs ready in $OUT"
