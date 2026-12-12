#!/usr/bin/env bash
# HTTP-level tests against PHP's built-in server: Apple web service, install pages, admin API, guards.
# Usage: tests/http.sh <certs-dir>      (create certs with tests/make-test-certs.sh)
set -uo pipefail
CERTS="$(cd "${1:?usage: http.sh <certs-dir>}" && pwd)"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
SB="$(mktemp -d)"; PORT=8097; BASE="http://127.0.0.1:$PORT"
trap 'kill $SRV $SRV2 2>/dev/null; rm -rf "$SB"' EXIT
mkdir -p "$SB/public" "$SB/private/certs" "$SB/private/storage"
cp -r "$HERE/public/." "$SB/public/"; cp -r "$HERE/private/src" "$SB/private/src"; cp "$HERE/private/admin.html" "$SB/private/admin.html"
cp "$CERTS/pass.p12" "$CERTS/wwdr.pem" "$CERTS/google-service-account.json" "$SB/private/certs/"
echo "<?php return '$SB/private';" > "$SB/public/private-path.php"
cat > "$SB/private/config.php" <<PHP
<?php return [
 'public_url'=>'$BASE','dev_allow_http'=>true,'clinic_name'=>'عيادة','clinic_phone'=>'0100','timezone'=>'Africa/Cairo',
 'admin_key'=>'test-admin-key-0123456789-abcdefghij','app_secret'=>'test-app-secret-0123456789-abcdefghij',
 'db'=>['driver'=>'sqlite','path'=>'storage/t.sqlite'],'install'=>['ttl_days'=>14,'max_downloads'=>3],
 'program'=>['stampsPerVisit'=>1,'rewardAt'=>3,'rewardText'=>'مكافأة','cooldownHours'=>12],
 'apple'=>['enabled'=>true,'team_id'=>'TEAM123456','pass_type_id'=>'pass.com.test.clinic','p12_path'=>'certs/pass.p12','p12_password'=>'secret123','wwdr_path'=>'certs/wwdr.pem'],
 'google'=>['enabled'=>true,'issuer_id'=>'3388000000012345678','service_account_json'=>'certs/google-service-account.json'],
];
PHP
cp "$HERE/tests/router.php" "$SB/router.php"
php -S 127.0.0.1:$PORT -t "$SB/public" "$SB/router.php" >"$SB/server.log" 2>&1 & SRV=$!
sleep 1
PASS=0; FAIL=0
t() { if [ "$2" = "$3" ]; then PASS=$((PASS+1)); echo "  ok   $1"; else FAIL=$((FAIL+1)); echo "  FAIL $1 (expected '$3', got '$2')"; fi; }
tc() { if grep -q -- "$3" <<<"$2"; then PASS=$((PASS+1)); echo "  ok   $1"; else FAIL=$((FAIL+1)); echo "  FAIL $1 (missing '$3' in: ${2:0:200})"; fi; }
tn() { if ! grep -q -- "$3" <<<"$2"; then PASS=$((PASS+1)); echo "  ok   $1"; else FAIL=$((FAIL+1)); echo "  FAIL $1 (unexpected '$3')"; fi; }
K='X-Admin-Key: test-admin-key-0123456789-abcdefghij'
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
jq_() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)"; }

echo "== basics + admin guard"
t "health" "$(code $BASE/health)" 200
t "admin API without key => 401" "$(code $BASE/api/state)" 401
t "admin API with wrong key => 401" "$(code -H 'X-Admin-Key: nope' $BASE/api/state)" 401
t "admin API with key => 200" "$(code -H "$K" $BASE/api/state)" 200
t "Bearer form also accepted" "$(code -H 'Authorization: Bearer test-admin-key-0123456789-abcdefghij' $BASE/api/state)" 200
t "unknown route => 404" "$(code $BASE/nope)" 404
tn "admin.html is not a static file in public/" "$(curl -s $BASE/admin.html)" "WALLET_BOOT"
t "admin.html not served statically => 404" "$(code $BASE/admin.html)" 404
tc "/admin injects a same-origin API path" "$(curl -s $BASE/admin)" 'WALLET_API="\\/api"'
tn "private-path.php leaks nothing (prod: .htaccess denies it)" "$(curl -s $BASE/private-path.php)" "$SB"
t "config.php not under web root" "$(code $BASE/config.php)" 404

echo "== patients (admin API)"
R=$(curl -s -H "$K" -H 'Content-Type: application/json' -d '{"name":"<img src=x onerror=alert(1)> أحمد علي","phone":"٠١٠٠١٢٣٤٥٦٧٨"}' $BASE/api/patients)
ID=$(echo "$R" | jq_ "d['patient']['id']"); INST=$(echo "$R" | jq_ "d['patient']['installUrl']"); CARD=$(echo "$R" | jq_ "d['patient']['cardCode']")
tc "create returns install URL" "$INST" "$BASE/w/"
t "duplicate phone => 400" "$(code -H "$K" -H 'Content-Type: application/json' -d '{"name":"x y","phone":"+2010012345678"}' $BASE/api/patients)" 400
t "bad body => 400" "$(code -H "$K" -H 'Content-Type: application/json' -d '{"name":"","phone":""}' $BASE/api/patients)" 400
TOKEN="${INST##*/}"

echo "== treatment-completion gift (API)"
t "gift: unknown patient => 404" "$(code -X POST -H "$K" $BASE/api/patients/nope0000/complete)" 404
t "gift: redeem before grant => 400" "$(code -X POST -H "$K" $BASE/api/patients/$ID/complete/redeem)" 400
t "gift: grant => 200" "$(code -X POST -H "$K" $BASE/api/patients/$ID/complete)" 200
t "gift: double grant => 400" "$(code -X POST -H "$K" $BASE/api/patients/$ID/complete)" 400
t "gift: cancel => 200" "$(code -X POST -H "$K" $BASE/api/patients/$ID/complete/cancel)" 200
t "gift: needs admin key" "$(code -X POST $BASE/api/patients/$ID/complete)" 401

echo "== install page"
PAGE=$(curl -s "$INST"); t "landing 200" "$(code $INST)" 200
tc "landing offers Apple" "$PAGE" "apple.pkpass"; tc "landing offers Google" "$PAGE" "/google"
tn "landing never shows the patient name" "$PAGE" "أحمد"
tc "landing tells patients visits are recorded" "$PAGE" "بتسجّل إضافة الكارت وزياراتك"
tc "CSP header on landing" "$(curl -s -D - -o /dev/null $INST)" "Content-Security-Policy"
t "unknown install token => 410" "$(code $BASE/w/AAAAAAAAAAAAAAAAAAAAAAAA)" 410
curl -s -o "$SB/card.pkpass" -D "$SB/h.txt" "$INST/apple.pkpass"
tc "pkpass content-type" "$(cat $SB/h.txt)" "application/vnd.apple.pkpass"
t "pkpass is a zip" "$(unzip -tq $SB/card.pkpass >/dev/null 2>&1; echo $?)" 0
unzip -p "$SB/card.pkpass" pass.json > "$SB/pass.json"
SERIAL=$(python3 -c "import json;print(json.load(open('$SB/pass.json'))['serialNumber'])")
AUTH=$(python3 -c "import json;print(json.load(open('$SB/pass.json'))['authenticationToken'])")
tn "install token not inside pass.json" "$(cat $SB/pass.json)" "$TOKEN"
LOC=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$INST/google"); tc "google link redirects to pay.google.com/gp/v/save/" "$LOC" "302 https://pay.google.com/gp/v/save/"

echo "== Apple web service"
TYPE=pass.com.test.clinic; DEV=deviceABC123; PT=$(printf 'ab%.0s' $(seq 1 32))
REG="$BASE/apple/v1/devices/$DEV/registrations/$TYPE/$SERIAL"
t "register without auth => 401" "$(code -X POST -H 'Content-Type: application/json' -d "{\"pushToken\":\"$PT\"}" $REG)" 401
t "register with wrong auth => 401" "$(code -X POST -H 'Authorization: ApplePass wrong' -H 'Content-Type: application/json' -d "{\"pushToken\":\"$PT\"}" $REG)" 401
t "register with wrong pass type => 401" "$(code -X POST -H "Authorization: ApplePass $AUTH" -H 'Content-Type: application/json' -d "{\"pushToken\":\"$PT\"}" "$BASE/apple/v1/devices/$DEV/registrations/pass.other/$SERIAL")" 401
t "register bad push token => 400" "$(code -X POST -H "Authorization: ApplePass $AUTH" -H 'Content-Type: application/json' -d '{"pushToken":"zz"}' $REG)" 400
t "register new => 201" "$(code -X POST -H "Authorization: ApplePass $AUTH" -H 'Content-Type: application/json' -d "{\"pushToken\":\"$PT\"}" $REG)" 201
t "register again => 200" "$(code -X POST -H "Authorization: ApplePass $AUTH" -H 'Content-Type: application/json' -d "{\"pushToken\":\"$PT\"}" $REG)" 200
t "install link closed after first registration => 410" "$(code $INST)" 410
ST=$(curl -s -H "$K" $BASE/api/state)
t "patient now active on iOS" "$(echo "$ST" | jq_ "[p for p in d['patients'] if p['id']=='$ID'][0]['pass']+'/'+[p for p in d['patients'] if p['id']=='$ID'][0]['platform']")" "active/ios"
tc "pass_added event logged" "$ST" '"type":"pass_added"'
LIST=$(curl -s "$BASE/apple/v1/devices/$DEV/registrations/$TYPE?passesUpdatedSince=0")
tc "updatable list contains the serial" "$LIST" "$SERIAL"
LU=$(echo "$LIST" | jq_ "d['lastUpdated']")
t "nothing newer => 204" "$(code "$BASE/apple/v1/devices/$DEV/registrations/$TYPE?passesUpdatedSince=$LU")" 204
t "unknown device => 204" "$(code "$BASE/apple/v1/devices/unknown/registrations/$TYPE?passesUpdatedSince=0")" 204
t "get pass without auth => 401" "$(code $BASE/apple/v1/passes/$TYPE/$SERIAL)" 401
t "get pass with auth => 200" "$(code -H "Authorization: ApplePass $AUTH" $BASE/apple/v1/passes/$TYPE/$SERIAL)" 200
t "get pass If-Modified-Since in future => 304" "$(code -H "Authorization: ApplePass $AUTH" -H 'If-Modified-Since: Wed, 01 Jan 2200 00:00:00 GMT' $BASE/apple/v1/passes/$TYPE/$SERIAL)" 304
sleep 0.01
CI=$(curl -s -H "$K" -H 'Content-Type: application/json' -d "{\"code\":\"$CARD\"}" $BASE/api/checkin)
tc "check-in stamps" "$CI" '"stamped":true'
LIST2=$(curl -s "$BASE/apple/v1/devices/$DEV/registrations/$TYPE?passesUpdatedSince=$LU")
tc "after check-in the pass shows up as updated" "$LIST2" "$SERIAL"
t "second scan same day => no stamp" "$(curl -s -H "$K" -H 'Content-Type: application/json' -d "{\"code\":\"$CARD\"}" $BASE/api/checkin | jq_ "d['stamped']")" False
t "install token is NOT accepted as check-in code" "$(code -H "$K" -H 'Content-Type: application/json' -d "{\"code\":\"$TOKEN\"}" $BASE/api/checkin)" 404
t "log endpoint 200" "$(code -X POST -H 'Content-Type: application/json' -d '{"logs":["x"]}' $BASE/apple/v1/log)" 200

echo "== behaviour signals"
EVS=$(curl -s -H "$K" $BASE/api/state | python3 -c "import sys,json; d=json.load(sys.stdin); import collections; c=collections.Counter(e['type'] for e in d['events'] if e['patientId']=='$ID'); print(c['link_opened'], c['pass_downloaded'], c['pass_fetched'])")
t "landing opened twice => link_opened logged once" "$(echo $EVS | cut -d' ' -f1)" 1
t "pkpass download logged once" "$(echo $EVS | cut -d' ' -f2)" 1
t "iPhone fetching the updated card is logged" "$(echo $EVS | cut -d' ' -f3)" 1
BH=$(curl -s -H "$K" $BASE/api/state | jq_ "d['behavior']['patients']['$ID']['linkOpened'], d['behavior']['funnel']['registered'] >= 1")
t "behaviour block in state" "$BH" "True True"

echo "== drifting patients: visit by id, contact log, do-not-contact"
t "visit by id => 200" "$(code -X POST -H "$K" $BASE/api/patients/$ID/visit)" 200
t "visit by unknown id => 404" "$(code -X POST -H "$K" $BASE/api/patients/nope0000/visit)" 404
t "contact bad outcome => 400" "$(code -X POST -H "$K" -H 'Content-Type: application/json' -d '{"channel":"call","outcome":"x"}' $BASE/api/patients/$ID/contact)" 400
t "contact => 200" "$(code -X POST -H "$K" -H 'Content-Type: application/json' -d '{"channel":"whatsapp","outcome":"no_answer"}' $BASE/api/patients/$ID/contact)" 200
t "contact needs admin key" "$(code -X POST -H 'Content-Type: application/json' -d '{"channel":"call","outcome":"booked"}' $BASE/api/patients/$ID/contact)" 401
t "decline => 200" "$(code -X POST -H "$K" -H 'Content-Type: application/json' -d '{"channel":"call","outcome":"declined"}' $BASE/api/patients/$ID/contact)" 200
t "state shows noContact" "$(curl -s -H "$K" $BASE/api/state | jq_ "[p['noContact'] for p in d['patients'] if p['id']=='$ID'][0], d['behavior']['patients']['$ID']['lastContact']['outcome']")" "True declined"
t "notify an opted-out patient => opted_out, not sent" "$(curl -s -H "$K" -H 'Content-Type: application/json' -d "{\"patientIds\":[\"$ID\"],\"message\":\"x\"}" $BASE/api/notifications | jq_ "d['results'][0]['status'], d['summary']['sent']")" "opted_out 0"
t "allow contact again => 200" "$(code -X POST -H "$K" $BASE/api/patients/$ID/contact/allow)" 200

echo "== notification is honest when Apple cannot be reached"
N=$(curl -s -H "$K" -H 'Content-Type: application/json' -d "{\"patientIds\":[\"$ID\"],\"message\":\"تذكير {الاسم}\"}" $BASE/api/notifications)
t "no network => status failed (never 'sent')" "$(echo "$N" | jq_ "d['results'][0]['status']")" failed
t "summary.sent = 0" "$(echo "$N" | jq_ "d['summary']['sent']")" 0
tc "notify_failed logged" "$(curl -s -H "$K" $BASE/api/state)" '"type":"notify_failed"'

echo "== appointments / program / redeem / reissue"
t "PATCH appointment ok" "$(code -X PATCH -H "$K" -H 'Content-Type: application/json' -d '{"nextApptAt":4000000000000}' $BASE/api/patients/$ID)" 200
t "PATCH bad date => 400" "$(code -X PATCH -H "$K" -H 'Content-Type: application/json' -d '{"nextApptAt":5}' $BASE/api/patients/$ID)" 400
t "redeem before target => 400" "$(code -X POST -H "$K" $BASE/api/patients/$ID/redeem)" 400
t "program update" "$(curl -s -X PUT -H "$K" -H 'Content-Type: application/json' -d '{"rewardAt":5,"rewardText":"جلسة تنظيف","stampsPerVisit":2,"cooldownHours":0}' $BASE/api/program | jq_ "d['program']['rewardAt']")" 5
R2=$(curl -s -X POST -H "$K" $BASE/api/patients/$ID/reissue); NEWINST=$(echo "$R2" | jq_ "d['patient']['installUrl']")
tc "re-issue returns a fresh link" "$NEWINST" "$BASE/w/"; t "new link works" "$(code $NEWINST)" 200

echo "== unregister flips status"
t "unregister => 200" "$(code -X DELETE -H "Authorization: ApplePass $AUTH" $REG)" 200
ST=$(curl -s -H "$K" $BASE/api/state)
t "patient removed" "$(echo "$ST" | jq_ "[p for p in d['patients'] if p['id']=='$ID'][0]['pass']")" removed
tc "pass_removed event logged" "$ST" '"type":"pass_removed"'

echo "== Google callback is untrusted unless verified"
SECRET=$(php -r "require '$SB/private/src/Util.php'; echo Util::hmac('test-app-secret-0123456789-abcdefghij','google-callback','v1',32);")
t "wrong secret => 404" "$(code -X POST -d '{}' $BASE/google/callback/00000000000000000000000000000000)" 404
t "forged callback => 200 (ack) ..." "$(code -X POST -d '{"signedMessage":"{\"eventType\":\"save\"}"}' $BASE/google/callback/$SECRET)" 200
ST=$(curl -s -H "$K" $BASE/api/state)
tc "... but only a log row is written" "$ST" '"type":"callback_unverified"'
t "... and no patient became android" "$(echo "$ST" | jq_ "len([p for p in d['patients'] if p['platform']=='android'])")" 0

echo "== delete + guard against private folder inside web root"
t "delete patient" "$(code -X DELETE -H "$K" $BASE/api/patients/$ID)" 200
mkdir -p "$SB/public2/priv"; cp -r "$SB/private/." "$SB/public2/priv/"; cp "$SB/public/index.php" "$SB/public2/"
echo "<?php return '$SB/public2/priv';" > "$SB/public2/private-path.php"
php -S 127.0.0.1:8098 -t "$SB/public2" "$SB/router.php" >/dev/null 2>&1 & SRV2=$!; sleep 1
G=$(curl -s -w '|%{http_code}' http://127.0.0.1:8098/health)
tc "refuses to boot when private is inside the web root (503)" "$G" "|503"
tc "... with a clear Arabic message" "$G" "مجلد private"

echo "== Google setup from the admin page"
GS=$(curl -s -H "$K" $BASE/api/google/setup)
tc "google setup status" "$GS" '"issuerId":"3388000000012345678"'
tc "service account recognised" "$GS" '"serviceAccount":true'
tn "private key never returned" "$GS" "PRIVATE KEY"
t "bad issuer => 400" "$(code -H "$K" -H 'Content-Type: application/json' -d '{"issuerId":"abc"}' $BASE/api/google/setup)" 400
t "not a service account file => 400" "$(code -H "$K" -H 'Content-Type: application/json' -d "{\"data\":\"$(echo -n '{"type":"x"}' | base64 -w0)\"}" $BASE/api/google/setup)" 400
t "upload valid service account => 200" "$(code -H "$K" -H 'Content-Type: application/json' -d "{\"data\":\"$(base64 -w0 "$CERTS/google-service-account.json")\"}" $BASE/api/google/setup)" 200
t "save issuer (Arabic digits ok) => 200" "$(code -H "$K" -H 'Content-Type: application/json' -d '{"issuerId":"٣٣٨٨٠٠٠٠٠٠٠٩٩٩٩٩٩٩٩"}' $BASE/api/google/setup)" 200
tc "issuer from admin page overrides config.php" "$(curl -s -H "$K" $BASE/api/google/setup)" '"issuerId":"3388000000099999999"'
t "google settings file is 0600" "$(stat -c %a "$SB/private/storage/google.php")" 600
t "google setup needs admin key" "$(code $BASE/api/google/setup)" 401

echo "== /setup page: keys without editing config.php"
t "setup closed without setup-open file => 403" "$(code $BASE/setup)" 403
t "setup POST closed => 403" "$(code -X POST $BASE/setup)" 403
touch "$SB/private/setup-open"
tc "setup open shows the button" "$(curl -s $BASE/setup)" "اعمل المفتاح"
t "cross-site POST refused" "$(code -X POST -H 'Origin: https://evil.example' $BASE/setup)" 403
APP_BEFORE=$(curl -s -H "$K" $BASE/api/state | md5sum)
R=$(curl -s -X POST $BASE/setup); NK=$(grep -o '<div class="k">[^<]*' <<<"$R" | sed 's/.*>//')
t "new admin key shown (40 chars)" "${#NK}" 40
t "setup-open removed => closed again" "$(code $BASE/setup)" 403
t "secrets file is 0600" "$(stat -c %a "$SB/private/storage/secrets.php")" 600
t "secrets not reachable from web" "$(code $BASE/storage/secrets.php)" 404
sleep 1
t "new key works" "$(code -H "X-Admin-Key: $NK" $BASE/api/state)" 200
t "old config.php key no longer works" "$(code -H "$K" $BASE/api/state)" 401
APP1=$(php -r 'echo (require $argv[1])["app_secret"];' "$SB/private/storage/secrets.php")
touch "$SB/private/setup-open"; curl -s -o /dev/null -X POST $BASE/setup
APP2=$(php -r 'echo (require $argv[1])["app_secret"];' "$SB/private/storage/secrets.php")
t "rerun keeps app_secret (installed cards keep updating)" "$APP1" "$APP2"
K="X-Admin-Key: $(php -r 'echo (require $argv[1])["admin_key"];' "$SB/private/storage/secrets.php")"

echo "== brute force throttle (last: it locks this IP)"
for i in 1 2 3 4 5; do curl -s -o /dev/null -H 'X-Admin-Key: bad' $BASE/api/state; done
t "6th attempt with the CORRECT key is locked out => 429" "$(code -H "$K" $BASE/api/state)" 429
touch "$SB/private/setup-open"; R=$(curl -s -X POST $BASE/setup); NK=$(grep -o '<div class="k">[^<]*' <<<"$R" | sed 's/.*>//')
tc "setup key is letters+digits only (one long-press copies it)" "$NK" '^[0-9a-f]\{40\}$'
sleep 1
t "making a new key at /setup lifts the lockout" "$(code -H "X-Admin-Key: $NK" $BASE/api/state)" 200

echo; echo "$PASS passed, $FAIL failed"; [ $FAIL -eq 0 ]
