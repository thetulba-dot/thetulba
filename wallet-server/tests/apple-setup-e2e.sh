#!/usr/bin/env bash
# Browser test: Apple certificate made from the admin page (no Mac). Usage: tests/apple-setup-e2e.sh <certs-dir>
set -uo pipefail
CERTS="$(cd "${1:?usage: apple-setup-e2e.sh <certs-dir>}" && pwd)"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
SB="$(mktemp -d)"; PORT=8096; BASE="http://127.0.0.1:$PORT"
trap 'kill $SRV 2>/dev/null; rm -rf "$SB"' EXIT
mkdir -p "$SB/public" "$SB/private/certs" "$SB/private/storage"
cp -r "$HERE/public/." "$SB/public/"; cp -r "$HERE/private/src" "$SB/private/src"; cp "$HERE/private/admin.html" "$SB/private/admin.html"
echo "<?php return '$SB/private';" > "$SB/public/private-path.php"
cat > "$SB/private/config.php" <<PHP
<?php return [
 'public_url'=>'$BASE','dev_allow_http'=>true,'clinic_name'=>'عيادة','clinic_phone'=>'0100','timezone'=>'Africa/Cairo',
 'admin_key'=>'test-admin-key-0123456789-abcdefghij','app_secret'=>'test-app-secret-0123456789-abcdefghij',
 'db'=>['driver'=>'sqlite','path'=>'storage/t.sqlite'],
 'apple'=>['enabled'=>true,'team_id'=>'TEAM123456','pass_type_id'=>'pass.com.test.clinic','cert_pem_path'=>'certs/pass-cert.pem','key_pem_path'=>'certs/pass-key.pem','wwdr_path'=>'certs/wwdr.pem'],
 'google'=>['enabled'=>false],
];
PHP
cp "$HERE/tests/router.php" "$SB/router.php"
php -S 127.0.0.1:$PORT -t "$SB/public" "$SB/router.php" >"$SB/server.log" 2>&1 & SRV=$!
sleep 1
BASE="$BASE" SB="$SB" CERTS="$CERTS" node "$HERE/tests/apple-setup-e2e.cjs"
