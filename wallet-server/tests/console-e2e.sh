#!/usr/bin/env bash
# Browser test of the console in SERVER mode (served by PHP's built-in server).
# Usage: tests/console-e2e.sh <certs-dir>     (needs node + playwright; NODE_PATH may point at them)
set -uo pipefail
CERTS="$(cd "${1:?usage: console-e2e.sh <certs-dir>}" && pwd)"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
SB="$(mktemp -d)"; PORT=8098; BASE="http://127.0.0.1:$PORT"
trap 'kill $SRV 2>/dev/null; rm -rf "$SB"' EXIT
mkdir -p "$SB/public" "$SB/private/certs" "$SB/private/storage"
cp -r "$HERE/public/." "$SB/public/"; cp -r "$HERE/private/src" "$SB/private/src"; cp "$HERE/private/admin.html" "$SB/private/admin.html"
cp "$CERTS/pass.p12" "$CERTS/wwdr.pem" "$CERTS/google-service-account.json" "$SB/private/certs/"
echo "<?php return '$SB/private';" > "$SB/public/private-path.php"
cat > "$SB/private/config.php" <<PHP
<?php return [
 'public_url'=>'$BASE','dev_allow_http'=>true,'clinic_name'=>'عيادة الاختبار','clinic_phone'=>'0100','timezone'=>'Africa/Cairo',
 'admin_key'=>'test-admin-key-0123456789-abcdefghij','app_secret'=>'test-app-secret-0123456789-abcdefghij',
 'db'=>['driver'=>'sqlite','path'=>'storage/t.sqlite'],'install'=>['ttl_days'=>14,'max_downloads'=>3],
 'program'=>['stampsPerVisit'=>1,'rewardAt'=>2,'rewardText'=>'مكافأة','cooldownHours'=>0],
 'apple'=>['enabled'=>true,'team_id'=>'TEAM123456','pass_type_id'=>'pass.com.test.clinic','p12_path'=>'certs/pass.p12','p12_password'=>'secret123','wwdr_path'=>'certs/wwdr.pem'],
 'google'=>['enabled'=>false],
];
PHP
cp "$HERE/tests/router.php" "$SB/router.php"
php -S 127.0.0.1:$PORT -t "$SB/public" "$SB/router.php" >"$SB/server.log" 2>&1 & SRV=$!
sleep 1
BASE="$BASE" SB="$SB" node "$HERE/tests/console-e2e.cjs"
