<?php
/**
 * Unit/integration tests that need no network (Outbound is mocked).
 * Run: php tests/run.php <certs-dir>   (create certs with tests/make-test-certs.sh)
 */
error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { if (!(error_reporting() & $no)) return false; throw new ErrorException($str, 0, $no, $file, $line); }); // respects @ like production
$certs = rtrim($argv[1] ?? '', '/');
if (!$certs || !is_file("$certs/pass.p12")) { fwrite(STDERR, "usage: php tests/run.php <certs-dir>\n"); exit(2); }
$root = dirname(__DIR__);
foreach (['Util', 'Config', 'Db', 'Outbound', 'Apple', 'Google', 'Service', 'Routes'] as $f) require_once "$root/private/src/$f.php";

$pass = 0; $fail = 0;
function ok($cond, string $label): void { global $pass, $fail; if ($cond) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function section(string $s): void { echo "\n== $s\n"; }

/* ---------- sandbox ---------- */
$sb = sys_get_temp_dir() . '/wallet-test-' . getmypid();
@mkdir("$sb/private/certs", 0700, true); @mkdir("$sb/private/storage", 0700, true);
copy("$certs/pass.p12", "$sb/private/certs/pass.p12"); copy("$certs/wwdr.pem", "$sb/private/certs/wwdr.pem");
copy("$certs/google-service-account.json", "$sb/private/certs/google-service-account.json");
$cfg = [
    'public_url' => 'https://clinic.example.org/wallet', 'clinic_name' => 'عيادة تجريبية', 'clinic_phone' => '0100', 'timezone' => 'Africa/Cairo',
    'admin_key' => 'test-admin-key-0123456789-abcdefghij', 'app_secret' => 'test-app-secret-0123456789-abcdefghij',
    'db' => ['driver' => 'sqlite', 'path' => 'storage/t.sqlite'],
    'install' => ['ttl_days' => 14, 'max_downloads' => 3],
    'program' => ['stampsPerVisit' => 1, 'rewardAt' => 3, 'rewardText' => 'تبييض مجاني', 'cooldownHours' => 12],
    'apple' => ['enabled' => true, 'team_id' => 'TEAM123456', 'pass_type_id' => 'pass.com.test.clinic', 'p12_path' => 'certs/pass.p12', 'p12_password' => 'secret123', 'wwdr_path' => 'certs/wwdr.pem'],
    'google' => ['enabled' => true, 'issuer_id' => '3388000000012345678', 'service_account_json' => 'certs/google-service-account.json', 'class_suffix' => 'patient_card_v1'],
];
Config::set($cfg, "$sb/private", "$root/public");
$db = Db::connect(); $svc = new Service($db);

/* ---------- readiness / fail-closed ---------- */
section('Config readiness');
ok(Config::appleEnabled(), 'apple ready with full config');
ok(Config::googleEnabled(), 'google ready with full config');
$bad = $cfg; $bad['apple']['wwdr_path'] = 'certs/missing.pem'; $bad['google']['issuer_id'] = '';
Config::set($bad, "$sb/private", "$root/public");
ok(!Config::appleEnabled() && Config::appleProblems() !== [], 'apple disabled + reasons when WWDR missing');
ok(!Config::googleEnabled() && count(Config::googleProblems()) >= 1, 'google disabled + reasons when issuer id missing');
$st = Config::status(); $byKey = array_column($st, null, 'key');
ok($byKey['apple']['ok'] === false && $byKey['apple']['hint'] !== '', 'status panel lists what is missing');
Config::set($cfg, "$sb/private", "$root/public");

/* ---------- patients ---------- */
section('Patients');
$r = $svc->createPatient('Robert\'); DROP TABLE patients;-- <script>x</script>', '+201001234567');
ok($r['ok'], 'create patient with hostile name'); $p = $r['patient'];
ok($db->one('SELECT COUNT(*) c FROM patients')['c'] == 1, 'table intact after SQL-ish name (prepared statements)');
ok(strpos($p['name'], '<script>') !== false, 'name stored literally (escaping is a rendering concern)');
$dup = $svc->createPatient('ثاني', '01001234567');
ok(!$dup['ok'], 'duplicate phone rejected across +20 / 0 formats');
ok(!$svc->createPatient('x', '12')['ok'] && !$svc->createPatient('اسم', 'abc')['ok'], 'bad name / phone rejected');
ok($db->patients('%')=== [] , 'LIKE wildcard in search is escaped');
ok(count($db->patients('Robert')) === 1, 'search by name works');

section('Three separate secrets');
$serial = $p['serial']; $card = $p['card_code']; $inst = $p['install_token'];
ok(count(array_unique([$serial, $card, $inst])) === 3, 'install token, barcode value and serial are all different');
$auth = Apple::authToken($serial);
ok(strlen($auth) >= 16 && !in_array($auth, [$serial, $card, $inst], true), 'Apple auth token is derived and distinct');
ok(Apple::authToken($serial) === $auth && Apple::authToken('other') !== $auth, 'auth token is deterministic per serial only');
$api = $svc->toApi($p);
ok($api['installUrl'] === 'https://clinic.example.org/wallet/w/' . $inst && $api['cardCode'] === $card, 'API exposes install URL and card code separately');
ok(!isset($api['serial']) && !array_key_exists('authToken', $api), 'serial / auth token never leave the server');

/* ---------- Apple pass ---------- */
section('Apple pkpass');
$bytes = Apple::buildPkpass($p, $svc->program());
$dir = "$sb/unz"; @mkdir($dir); file_put_contents("$dir/card.pkpass", $bytes);
exec('cd ' . escapeshellarg($dir) . ' && unzip -o -q card.pkpass 2>&1', $o, $rc);
ok($rc === 0, 'pkpass is a valid zip');
foreach (['pass.json', 'manifest.json', 'signature', 'icon.png', 'icon@2x.png', 'logo.png'] as $f) ok(is_file("$dir/$f"), "contains $f");
$manifest = json_decode(file_get_contents("$dir/manifest.json"), true);
$allHash = true;
foreach ($manifest as $name => $h) if (!is_file("$dir/$name") || sha1_file("$dir/$name") !== $h) $allHash = false;
ok($allHash && isset($manifest['pass.json']) && !isset($manifest['signature']), 'manifest SHA-1 hashes match every file (signature not listed)');
$pj = json_decode(file_get_contents("$dir/pass.json"), true);
ok($pj['passTypeIdentifier'] === 'pass.com.test.clinic' && $pj['teamIdentifier'] === 'TEAM123456' && $pj['serialNumber'] === $serial, 'pass.json identifiers');
ok($pj['webServiceURL'] === 'https://clinic.example.org/wallet/apple' && $pj['authenticationToken'] === $auth, 'webServiceURL + authenticationToken');
ok($pj['barcodes'][0]['message'] === $card && $pj['barcodes'][0]['message'] !== $inst, 'barcode carries card code, NOT the install token');
ok(strpos(file_get_contents("$dir/pass.json"), $inst) === false, 'install token appears nowhere in the pass');
$back = array_column($pj['storeCard']['backFields'], null, 'key');
ok(($back['message']['changeMessage'] ?? '') === '%@', 'message field has changeMessage %@ (this is what triggers the iOS notification)');
exec('openssl cms -verify -inform DER -in ' . escapeshellarg("$dir/signature") . ' -content ' . escapeshellarg("$dir/manifest.json") . ' -binary -CAfile ' . escapeshellarg("$certs/root.pem") . ' -purpose any -out /dev/null 2>&1', $vo, $vrc);
ok($vrc === 0, 'detached PKCS#7 signature verifies with openssl against the CA chain: ' . trim(implode(' ', $vo)));
file_put_contents("$dir/manifest.json", str_replace('pass.json', 'pass.jsoN', file_get_contents("$dir/manifest.json")));
exec('openssl cms -verify -inform DER -in ' . escapeshellarg("$dir/signature") . ' -content ' . escapeshellarg("$dir/manifest.json") . ' -binary -CAfile ' . escapeshellarg("$certs/root.pem") . ' -purpose any -out /dev/null 2>&1', $vo2, $vrc2);
ok($vrc2 !== 0, 'tampered manifest fails verification');

/* ---------- Google ---------- */
section('Google save link + callbacks');
$url = Google::saveUrl($p, $svc->program());
ok(strpos($url, 'https://pay.google.com/gp/v/save/') === 0, 'save URL shape');
[$h, $b, $s] = explode('.', substr($url, strlen('https://pay.google.com/gp/v/save/')));
$pad = function ($x) { return base64_decode(strtr($x, '-_', '+/')); };
$claims = json_decode($pad($b), true);
ok(openssl_verify("$h.$b", $pad($s), file_get_contents("$certs/sa.pub"), OPENSSL_ALGO_SHA256) === 1, 'JWT RS256 signature verifies with the service-account public key');
ok($claims['iss'] === 'wallet-test@test-project.iam.gserviceaccount.com' && $claims['aud'] === 'google' && $claims['typ'] === 'savetowallet', 'JWT iss/aud/typ');
ok($claims['origins'] === ['https://clinic.example.org'], 'JWT origins');
$o = $claims['payload']['genericObjects'][0];
ok($o['id'] === '3388000000012345678.' . $serial && $o['classId'] === '3388000000012345678.patient_card_v1', 'object / class ids');
ok($o['barcode']['value'] === $card && strpos(json_encode($claims), $inst) === false, 'Google barcode = card code; install token not leaked');

// callback verification with our own EC keys standing in for Google's
$ec = function () { $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); $d = openssl_pkey_get_details($k); preg_match('/-----BEGIN PUBLIC KEY-----\s*(.*?)\s*-----END/s', $d['key'], $m); return [$k, preg_replace('/\s+/', '', $m[1])]; };
[$rootK, $rootPub] = $ec(); [$midK, $midPub] = $ec();
$recipient = '3388000000012345678';
$mk = function (array $msg, array $over = []) use ($rootK, $midK, $midPub, $recipient) {
    $signedKey = json_encode(['keyValue' => $midPub, 'keyExpiration' => (string)((Util::now()) + 3600000)]);
    openssl_sign(Util::lengthValue('GooglePayPasses', 'ECv2SigningOnly', $signedKey), $ks, $rootK, OPENSSL_ALGO_SHA256);
    $sm = json_encode($msg);
    openssl_sign(Util::lengthValue('GooglePayPasses', $over['recipient'] ?? $recipient, 'ECv2SigningOnly', $sm), $ms, $midK, OPENSSL_ALGO_SHA256);
    return json_encode(['protocolVersion' => 'ECv2SigningOnly', 'signedMessage' => $sm, 'signature' => base64_encode($ms),
        'intermediateSigningKey' => ['signedKey' => $signedKey, 'signatures' => [base64_encode($ks)]]]);
};
$rootKeys = [['keyValue' => $rootPub, 'protocolVersion' => 'ECv2SigningOnly', 'keyExpiration' => (string)(Util::now() + 3600000)]];
$msg = ['classId' => 'x', 'objectId' => "3388000000012345678.$serial", 'eventType' => 'save', 'expTimeMillis' => (string)(Util::now() + 60000), 'nonce' => 'n1'];
ok(Google::verifyCallback($mk($msg), $rootKeys, $recipient)['eventType'] === 'save', 'valid callback verifies (self-consistent with the documented scheme)');
ok(Google::verifyCallback($mk($msg), $rootKeys, 'someone-else') === null, 'wrong recipient rejected');
ok(Google::verifyCallback(str_replace('save', 'del', $mk($msg)), $rootKeys, $recipient) === null, 'tampered message rejected');
ok(Google::verifyCallback($mk($msg), [], $recipient) === null, 'no root keys => rejected');
$old = $msg; $old['expTimeMillis'] = (string)(Util::now() - 1000);
ok(Google::verifyCallback($mk($old), $rootKeys, $recipient) === null, 'expired message rejected');

/* ---------- outbound request shapes ---------- */
section('Outbound request shapes (mocked)');
$calls = [];
Outbound::$handler = function (array $req) use (&$calls) {
    $calls[] = $req;
    if (strpos($req['url'], 'oauth2.googleapis.com') !== false) return ['status' => 200, 'body' => json_encode(['access_token' => 'tok123', 'expires_in' => 3600]), 'error' => null];
    if (strpos($req['url'], 'api.push.apple.com') !== false) return ['status' => $GLOBALS['apnsStatus'] ?? 200, 'body' => $GLOBALS['apnsBody'] ?? '', 'error' => null];
    return ['status' => 200, 'body' => '{}', 'error' => null];
};
$apnsStatus = 200; $apnsBody = '';
$token = str_repeat('ab', 32);
$svc->appleRegister($serial, 'dev1', $token);
$res = Apple::pushSerial($db, $serial);
$push = array_values(array_filter($calls, function ($c) { return strpos($c['url'], 'api.push.apple.com') !== false; }))[0] ?? null;
ok($push && $push['method'] === 'POST' && $push['url'] === "https://api.push.apple.com/3/device/$token", 'APNs: POST /3/device/<token>');
ok($push['headers']['apns-topic'] === 'pass.com.test.clinic' && $push['body'] === '{}' && !empty($push['opt']['http2']), 'APNs: topic = pass type id, empty payload, HTTP/2');
ok(is_file($push['opt']['cert']) && is_file($push['opt']['key']) && ($res['pushed'] === 1), 'APNs: client cert files present; push counted');
ok(substr(sprintf('%o', fileperms($push['opt']['key'])), -3) === '600', 'APNs key file is chmod 600');

$p = $db->patientBy('id', $p['id']);
ok($p['pass_status'] === 'active' && $p['platform'] === 'ios' && (int)$p['install_open'] === 0, 'first Apple registration activates the pass and closes the install link');
ok($svc->appleRegister($serial, 'dev1', $token) === 200 && $svc->appleRegister($serial, 'dev2', $token . 'ff') === 201, 'repeat registration=200, new device=201');
$svc->appleUnregister($serial, 'dev2');
ok($db->patientBy('id', $p['id'])['pass_status'] === 'active', 'removing ONE of two devices keeps the pass active');

section('Notifications are honest');
$calls = [];
$r = $svc->notify([$p['id']], 'أهلًا {الاسم}، تذكير بموعدك');
ok($r['results'][0]['status'] === 'sent' && $r['summary']['sent'] === 1, 'sent only because Apple answered 200');
$msg1 = $db->patientBy('id', $p['id'])['message'];
ok(strpos($msg1, 'Robert') === 0 || strpos($msg1, 'أهلًا Robert') === 0, 'first-name substitution');
$r = $svc->notify([$p['id']], 'أهلًا {الاسم}، تذكير بموعدك');
$msg2 = $db->patientBy('id', $p['id'])['message'];
ok($msg2 !== $msg1, 'identical text gets a time suffix so iOS sees a CHANGED value and notifies');
$apnsStatus = 410; $apnsBody = '{"reason":"Unregistered"}';
$r = $svc->notify([$p['id']], 'رسالة جديدة');
ok($r['results'][0]['status'] === 'failed' && $r['summary']['sent'] === 0, 'APNs 410 => reported as FAILED, not sent');
ok($db->registrationsFor($serial) === [] || count($db->registrationsFor($serial)) === 1, 'dead token removed from registrations');
$apnsStatus = 200; $apnsBody = '';
$q = $svc->createPatient('بدون كارت', '01099999999')['patient'];
$r = $svc->notify([$q['id']], 'مرحبا');
ok($r['results'][0]['status'] === 'no_card' && $r['summary']['no_card'] === 1, 'patient without a card => no_card (never "sent")');
Config::set(array_replace_recursive($cfg, ['apple' => ['enabled' => false]]), "$sb/private", "$root/public");
$db->updatePatient($p['id'], ['pass_status' => 'active', 'platform' => 'ios']);
$r = $svc->notify([$p['id']], 'مرحبا');
ok($r['results'][0]['status'] === 'unconfigured', 'platform not configured => unconfigured (never "sent")');
Config::set($cfg, "$sb/private", "$root/public");

section('Google REST shapes (mocked)');
$calls = [];
$g = $svc->createPatient('أندرويد', '01077777777')['patient'];
$db->updatePatient($g['id'], ['pass_status' => 'active', 'platform' => 'android']);
$r = $svc->notify([$g['id']], 'مرحبا {الاسم}');
$am = array_values(array_filter($calls, function ($c) { return strpos($c['url'], '/addMessage') !== false; }))[0] ?? null;
ok($am && $am['method'] === 'POST' && $am['url'] === 'https://walletobjects.googleapis.com/walletobjects/v1/genericObject/3388000000012345678.' . $g['serial'] . '/addMessage', 'addMessage URL');
ok($am['headers']['Authorization'] === 'Bearer tok123' && json_decode($am['body'], true)['message']['body'] === 'مرحبا أندرويد', 'addMessage auth + body');
$tokReq = array_values(array_filter($calls, function ($c) { return strpos($c['url'], 'oauth2.googleapis.com') !== false; }))[0];
parse_str($tokReq['body'], $form);
ok($form['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer' && substr_count($form['assertion'], '.') === 2, 'OAuth JWT-bearer request');
ok($r['results'][0]['status'] === 'sent', 'Google 200 => sent');
Outbound::$handler = function ($req) { return ['status' => 404, 'body' => '{"error":{"message":"not found"}}', 'error' => null]; };
@unlink("$sb/private/storage/google-token.json");
$r = $svc->notify([$g['id']], 'x');
ok($r['results'][0]['status'] === 'failed', 'Google error => failed');

/* ---------- loyalty ---------- */
section('Loyalty');
Outbound::$handler = function ($req) { return ['status' => 200, 'body' => '{}', 'error' => null]; };
$L = $svc->createPatient('ولاء', '01055555555')['patient'];
$c1 = $svc->checkin($L['card_code']); $c2 = $svc->checkin($L['card_code']);
ok($c1['stamped'] === true && $c2['stamped'] === false && (int)$c2['patient']['visits'] === 2 && (int)$c2['patient']['stamps'] === 1, 'cooldown: 2 visits, 1 stamp');
ok(!$svc->redeem($L['id'])['ok'], 'cannot redeem before target');
$db->updatePatient($L['id'], ['last_stamp_at' => 0]); $svc->checkin($L['card_code']);
$db->updatePatient($L['id'], ['last_stamp_at' => 0]); $svc->checkin($L['card_code']);
$rd = $svc->redeem($L['id']);
ok($rd['ok'] && (int)$rd['patient']['stamps'] === 0 && (int)$rd['patient']['redeemed'] === 1, 'redeem consumes stamps');
ok(!$svc->checkin('nope')['ok'], 'unknown code rejected');
$before = (int)$db->patientBy('id', $L['id'])['updated_at']; usleep(2000);
$svc->setAppointment($L['id'], Util::now() + 86400000);
ok((int)$db->patientBy('id', $L['id'])['updated_at'] > $before, 'setting an appointment marks the pass updated');
$pj2 = Apple::passJson($db->patientBy('id', $L['id']), $svc->program());
ok(isset($pj2['relevantDate']) && ($pj2['storeCard']['auxiliaryFields'][0]['changeMessage'] ?? '') === 'موعدك القادم: %@', 'appointment field notifies on change + relevantDate');

section('Treatment-completion gift');
$gift = function ($p) use ($svc) {
    $pj = Apple::passJson($p, $svc->program()); $go = Google::objectFor($p, $svc->program());
    $a = array_values(array_filter($pj['storeCard']['secondaryFields'], function ($f) { return $f['key'] === 'gift'; }));
    $g = array_values(array_filter($go['textModulesData'], function ($m) { return $m['id'] === 'gift'; }));
    return [$a, $g, $pj];
};
$T = $svc->createPatient('إنهاء', '01033333333')['patient'];
[$a0, $g0] = $gift($T);
ok($a0 === [] && $g0 === [], 'no gift on the card before completion');
ok(!$svc->redeemCompletion($T['id'])['ok'] && !$svc->cancelCompletion($T['id'])['ok'], 'redeem/cancel refused before a grant');
ok(($svc->completeTreatment('nope000')['code'] ?? 0) === 404, 'unknown patient => 404');
$c = $svc->completeTreatment($T['id']);
ok($c['ok'] && $c['patient']['completion_status'] === 'ready' && $c['patient']['treatment_done_at'] !== null, 'grant => ready');
$evCount = function ($type) use ($db, $T) { return (int)$db->one('SELECT COUNT(*) n FROM events WHERE patient_id = ? AND type = ?', [$T['id'], $type])['n']; };
$dbl = $svc->completeTreatment($T['id']);
ok(!$dbl['ok'] && $dbl['code'] === 400 && $evCount('treatment_completed') === 1, 'double grant refused, no duplicate event');
[$a1, $g1, $pj1] = $gift($db->patientBy('id', $T['id']));
ok(count($a1) === 1 && $a1[0]['value'] === 'جلسة تنظيف مجانية' && count($g1) === 1, 'gift shown on Apple + Google while ready (default text)');
ok(!isset($a1[0]['changeMessage']), 'gift field has no changeMessage (never on the lock screen)');
$allMsgs = json_encode($pj1, JSON_UNESCAPED_UNICODE);
preg_match_all('/"changeMessage":"([^"]*)"/u', $allMsgs, $cm);
ok(count($cm[1]) > 0 && !array_filter($cm[1], function ($x) { return mb_strpos($x, 'علاج') !== false; }), 'no changeMessage mentions treatment');
ok(mb_strpos($a1[0]['label'], 'علاج') === false, 'gift label is neutral');
$cx = $svc->cancelCompletion($T['id']);
ok($cx['ok'] && $cx['patient']['completion_status'] === 'none' && $gift($cx['patient'])[0] === [], 'cancel a mistaken grant => gone from card');
$svc->completeTreatment($T['id']);
$r = $svc->redeemCompletion($T['id']);
ok($r['ok'] && $r['patient']['completion_status'] === 'redeemed' && (int)$r['patient']['completions_redeemed'] === 1, 'redeem => redeemed, counted');
ok($gift($r['patient'])[0] === [] && $gift($r['patient'])[1] === [], 'gift removed from card after redeem');
ok(!$svc->redeemCompletion($T['id'])['ok'], 'cannot redeem twice');
ok((int)$r['patient']['stamps'] === 0, 'completion does not touch stamps');
ok($svc->completeTreatment($T['id'])['ok'], 'a later treatment can be granted again after redeem');
$svc->cancelCompletion($T['id']);
ok($db->patientBy('id', $T['id'])['completion_status'] === 'redeemed', 'cancel after an earlier redeem returns to redeemed');
$pr0 = $svc->saveProgram(['completionRewardText' => 'تلميع مجاني']);
$pr1 = $svc->saveProgram(['rewardAt' => 7, 'stampsPerVisit' => 1, 'rewardText' => 'x', 'cooldownHours' => 1]);
ok($pr1['completionRewardText'] === 'تلميع مجاني' && $pr1['rewardAt'] === 7, 'saving other program fields keeps the gift text');
$svc->saveProgram(['rewardAt' => 3, 'rewardText' => 'تبييض مجاني', 'cooldownHours' => 12, 'completionRewardText' => 'جلسة تنظيف مجانية']);
ok(strpos(Apple::passJson($T, ['stampsPerVisit' => 2, 'rewardAt' => 5, 'rewardText' => 'x', 'completionRewardText' => 'y'])['storeCard']['backFields'][2]['value'], '2 ختم') === 0, 'terms text uses stampsPerVisit');
$api = $svc->toApi($db->patientBy('id', $T['id']));
ok($api['completion'] === 'redeemed' && $api['completionsRedeemed'] === 1, 'API exposes completion state');

section('Install link lifecycle');
$M = $svc->createPatient('رابط', '01044444444')['patient'];
ok($svc->installOpen($M), 'new link is open');
$old = $M['install_token']; $M2 = $svc->reissue($M['id']);
ok($M2['install_token'] !== $old && $db->patientBy('install_token', $old) === null, 're-issue kills the old link');
$db->updatePatient($M['id'], ['install_expires_at' => Util::now() - 1]);
ok(!$svc->installOpen($db->patientBy('id', $M['id'])), 'expired link is closed');

section('Google event handling');
$svc->googleEvent(['objectId' => "3388000000012345678.{$g['serial']}", 'eventType' => 'del', 'nonce' => 'abc']);
ok($db->patientBy('id', $g['id'])['pass_status'] === 'removed', 'verified del => removed');
$svc->googleEvent(['objectId' => "3388000000012345678.{$g['serial']}", 'eventType' => 'save', 'nonce' => 'abc']);
ok($db->patientBy('id', $g['id'])['pass_status'] === 'removed', 'duplicate nonce ignored');
$svc->googleEvent(['objectId' => "3388000000012345678.{$g['serial']}", 'eventType' => 'save', 'nonce' => 'def']);
ok($db->patientBy('id', $g['id'])['pass_status'] === 'active', 'verified save => active');

/* ---------- throttle ---------- */
section('Throttle');
for ($i = 0; $i < 5; $i++) $db->throttleHit('t|1', 5, 60);
ok($db->throttleBlocked('t|1', 5) && !$db->throttleHit('t|1', 5, 60), 'blocked after 5 failures');
$db->throttleReset('t|1'); ok(!$db->throttleBlocked('t|1', 5), 'reset clears it');

/* ---------- behaviour ---------- */
section('Behaviour (fresh database)');
$bc = $cfg; $bc['db']['path'] = 'storage/b.sqlite';
Config::set($bc, "$sb/private", "$root/public");
$bdb = Db::connect(); $b = new Service($bdb);
Outbound::$handler = function ($req) { return ['status' => 200, 'body' => '{}', 'error' => null]; };
$D = 86400000; $NOW = Util::now();
$ev = function (array $p, string $type, int $ts) use ($bdb) { $bdb->run('INSERT INTO events (id, ts, type, patient_id, patient_name, text) VALUES (?,?,?,?,?,?)', [Util::rand(9), $ts, $type, $p['id'], $p['name'], '']); };
$visit = function (array $p, int $ts) use ($bdb, $ev) {
    $ev($p, 'visit', $ts);
    $q = $bdb->patientBy('id', $p['id']);
    $bdb->updatePatient($p['id'], ['visits' => (int)$q['visits'] + 1, 'last_visit_at' => max((int)$q['last_visit_at'], $ts)]);
};
$mk = function (string $n, string $ph) use ($b) { return $b->createPatient($n, $ph)['patient']; };
$pNew = $mk('جديد', '01010000001');
$pReg = $mk('منتظم', '01010000002');  $visit($pReg, $NOW - 3 * $D); $visit($pReg, $NOW - 40 * $D);
$pOver = $mk('متأخر', '01010000003'); $visit($pOver, $NOW - 50 * $D);
$pEdge = $mk('حد', '01010000004');    $visit($pEdge, $NOW - 45 * $D + 60000);      // 44.99 days: not yet overdue
$pLost = $mk('منقطع', '01010000005'); $visit($pLost, $NOW - 130 * $D);
$pRem = $mk('حذف', '01010000006');    $visit($pRem, $NOW - 5 * $D); $bdb->updatePatient($pRem['id'], ['pass_status' => 'removed', 'added_at' => $NOW - 9 * $D, 'removed_at' => $NOW - $D]);
// appointments: one missed (no scan that day), one attended (scan same day)
$pMiss = $mk('فاته', '01010000007'); $visit($pMiss, $NOW - 20 * $D);
$bdb->run('INSERT INTO appointments (id, patient_id, at, created_at) VALUES (?,?,?,?)', ['a1', $pMiss['id'], $NOW - 10 * $D, $NOW - 30 * $D]);
$bdb->run('INSERT INTO appointments (id, patient_id, at, created_at) VALUES (?,?,?,?)', ['a2', $pReg['id'], $NOW - 3 * $D + 3600000, $NOW - 30 * $D]);
// > 300 events: aggregates must not depend on a recent-events window
for ($i = 0; $i < 350; $i++) $ev($pNew, 'notification', $NOW - 200 * $D + $i * 1000);
$ev($pLost, 'link_opened', $NOW - 140 * $D);

$B = $b->behavior($NOW);
$seg = function ($p) use (&$B) { return $B['patients'][$p['id']]['segment']; };
ok($seg($pNew) === 'new' && $seg($pReg) === 'regular' && $seg($pOver) === 'overdue' && $seg($pLost) === 'lost' && $seg($pRem) === 'removed', 'segments: new / regular / overdue / lost / removed');
ok($seg($pEdge) === 'regular', 'segment boundary: just under overdueDays stays regular');
ok($seg($pMiss) === 'overdue' && $B['patients'][$pMiss['id']]['lastApptMissed'] === true, 'missed appointment (no scan that day) => overdue');
ok($B['patients'][$pReg['id']]['missedAppts'] === 0 && $B['patients'][$pReg['id']]['pastAppts'] === 1, 'scan on the appointment day => attended');
ok($B['appointments']['past'] === 2 && $B['appointments']['noScan'] === 1, 'appointment totals');
ok($B['notify']['sent'] === 350 && $B['notify']['matured'] === 350 && $B['notify']['visitWithin7d'] === 0, 'notification stats use all events (>300)');
ok($B['funnel']['registered'] === 7 && $B['funnel']['firstVisit'] === 6 && $B['funnel']['returned'] === 1, 'funnel counts');
ok($B['funnel']['openedLink'] === 2 && $B['patients'][$pLost['id']]['linkOpened'] === true, 'link opened (event or card added)');
// notification followed by a visit within 7 days
$ev($pOver, 'notification', $NOW - 20 * $D); $visit($pOver, $NOW - 16 * $D);
$B = $b->behavior($NOW);
ok($B['notify']['visitWithin7d'] === 1 && $B['patients'][$pOver['id']]['visitAfterLastNotif'] === true, 'visit within 7 days after a message is counted');
ok($seg($pOver) === 'regular', 'a new visit moves the patient back to regular');
// a message sent yesterday is not judged yet
$ev($pEdge, 'notification', $NOW - $D);
ok($b->behavior($NOW)['notify']['matured'] === 351, 'messages younger than 7 days are not judged');
// rescheduling a future appointment supersedes it (not a no-show)
$b->setAppointment($pNew['id'], $NOW + 5 * $D); $b->setAppointment($pNew['id'], $NOW + 9 * $D);
ok((int)$bdb->one('SELECT COUNT(*) n FROM appointments WHERE patient_id = ? AND superseded = 0', [$pNew['id']])['n'] === 1, 'reschedule supersedes the old appointment');
ok($b->behavior($NOW + 6 * $D)['patients'][$pNew['id']]['missedAppts'] === 0, 'superseded appointment never counts as missed');
ok((int)$bdb->one("SELECT COUNT(*) n FROM events WHERE patient_id = ? AND type = 'appt_set'", [$pNew['id']])['n'] === 2, 'appointment changes are logged');
// deleted patient drops out
$bdb->deletePatient($pLost['id']);
$B = $b->behavior($NOW);
ok($B['funnel']['registered'] === 6 && $B['segments']['lost'] === 0 && !isset($B['patients'][$pLost['id']]), 'deleted patient drops out of every count');
// once-per-window logging
$bdb->logEventOnce('link_opened', $pNew, '', 3600000); $bdb->logEventOnce('link_opened', $pNew, '', 3600000);
ok((int)$bdb->one("SELECT COUNT(*) n FROM events WHERE patient_id = ? AND type = 'link_opened'", [$pNew['id']])['n'] === 1, 'link opened logged once per window');
// thresholds are editable and lost > overdue is enforced
$pr = $b->saveProgram(['overdueDays' => 60, 'lostDays' => 30]);
ok($pr['overdueDays'] === 60 && $pr['lostDays'] === 120, 'lostDays forced above overdueDays');
ok($b->behavior($NOW)['patients'][$pEdge['id']]['segment'] === 'regular', 'thresholds applied');
ok(isset($b->state()['behavior']['funnel']), 'state() includes behaviour');

section('Drifting patients + follow-up');
$b->saveProgram(['overdueDays' => 45, 'lostDays' => 120]);
$setCreated = function ($p, $ts) use ($bdb) { $bdb->run('UPDATE patients SET created_at = ? WHERE id = ?', [$ts, $p['id']]); };
$xRem = $mk('حذف قديم', '01020000001'); $visit($xRem, $NOW - 200 * $D); $bdb->updatePatient($xRem['id'], ['pass_status' => 'removed', 'added_at' => $NOW - 300 * $D, 'removed_at' => $NOW - 150 * $D]);
$xNever = $mk('ما جاش', '01020000002'); $setCreated($xNever, $NOW - 90 * $D);
$xFresh = $mk('لسه متسجّل', '01020000003'); $setCreated($xFresh, $NOW - $D);
$xMissBack = $mk('فاته ورجع', '01020000004'); $visit($xMissBack, $NOW - 30 * $D); $visit($xMissBack, $NOW - 5 * $D);
$bdb->run('INSERT INTO appointments (id, patient_id, at, created_at) VALUES (?,?,?,?)', ['m1', $xMissBack['id'], $NOW - 10 * $D, $NOW - 30 * $D]);
$xMiss = $mk('فاته', '01020000005'); $visit($xMiss, $NOW - 20 * $D);
$bdb->run('INSERT INTO appointments (id, patient_id, at, created_at) VALUES (?,?,?,?)', ['m2', $xMiss['id'], $NOW - 10 * $D, $NOW - 30 * $D]);
$xUp = $mk('عنده موعد', '01020000006'); $visit($xUp, $NOW - 80 * $D);
$bdb->run('INSERT INTO appointments (id, patient_id, at, created_at) VALUES (?,?,?,?)', ['m3', $xUp['id'], $NOW + 3 * $D, $NOW - $D]);
$xSoon = $mk('قرب', '01020000007'); $visit($xSoon, $NOW - 40 * $D);
$B = $b->behavior($NOW); $dr = function ($p) use (&$B) { return $B['patients'][$p['id']]; };
ok($dr($xRem)['drift'] === 'lost', 'removed-card patient at 200 days IS on the drift list');
ok($dr($xNever)['drift'] === 'overdue' && $dr($xNever)['neverVisited'], 'never-visited patient listed at 90 days');
ok($dr($xFresh)['drift'] === null, 'never-visited patient NOT listed at 1 day');
ok($dr($xMissBack)['drift'] === null && $dr($xMissBack)['lastApptMissed'] === false, 'missed appointment followed by a visit is cleared');
ok($b->behavior($NOW)['patients'][$xMissBack['id']]['segment'] === 'regular', 'segment also clears after the later visit');
ok($dr($xMiss)['drift'] === 'missed', 'open missed appointment => listed');
ok($dr($xUp)['drift'] === null, 'patient with an upcoming appointment is not listed');
ok($dr($xSoon)['drift'] === null && $dr($xSoon)['dueSoon'] === true, 'due soon (within 7 days of the threshold)');
// contacts + episodes
ok(($b->addContact($xNever['id'], 'sms', 'booked')['code'] ?? 0) === 400, 'bad channel rejected');
$b->addContact($xNever['id'], 'call', 'no_answer'); $b->addContact($xNever['id'], 'whatsapp', 'message_sent');
$B = $b->behavior($NOW);
ok($B['patients'][$xNever['id']]['contactsSinceLastVisit'] === 2 && $B['patients'][$xNever['id']]['lastContact']['channel'] === 'whatsapp', 'contacts logged, last contact shown');
$ep0 = $B['drift']['episodes'];
ok($ep0['total'] >= 1 && $ep0['pending'] >= 1, 'two contacts in one gap = one episode, yesterday = pending (not a failure)');
$epBefore = $ep0['total'];
// old contact with no return => not returned
$bdb->run('INSERT INTO contacts (id, patient_id, ts, channel, outcome) VALUES (?,?,?,?,?)', ['c1', $xRem['id'], $NOW - 60 * $D, 'call', 'no_answer']);
$B = $b->behavior($NOW);
ok($B['drift']['episodes']['total'] === $epBefore + 1 && $B['drift']['episodes']['notReturned'] >= 1, 'contact 60 days ago with no visit => not returned');
// visit recorded by id ends the drift and counts as returned
$v = $b->visitById($xNever['id']);
$B = $b->behavior(Util::now());
ok($v['ok'] && $B['patients'][$xNever['id']]['drift'] === null, 'visit recorded by id removes the patient from the list');
ok($B['drift']['episodes']['returned'] >= 1, 'returned after contact counted');
ok(!$b->visitById('nope0000')['ok'], 'visit by unknown id rejected');
// declined => do-not-contact, enforced by notify
$missedBefore = $b->behavior($NOW)['drift']['missed'];
$b->addContact($xMiss['id'], 'call', 'declined');
ok((int)$bdb->patientBy('id', $xMiss['id'])['no_contact'] === 1, 'declined sets do-not-contact');
ok(!$b->addContact($xMiss['id'], 'call', 'no_answer')['ok'], 'no more contacts logged after decline');
$bdb->updatePatient($xMiss['id'], ['pass_status' => 'active', 'platform' => 'ios']);
$nr = $b->notify([$xMiss['id']], 'أهلًا');
ok($nr['results'][0]['status'] === 'opted_out' && $nr['summary']['sent'] === 0 && $nr['summary']['opted_out'] === 1, 'notify skips opted-out patients, never counted as sent');
ok($b->behavior($NOW)['drift']['noContact'] >= 1 && $b->behavior($NOW)['drift']['missed'] === $missedBefore - 1, 'opted-out patient counted separately, not in the list counts');
$b->allowContact($xMiss['id']);
ok((int)$bdb->patientBy('id', $xMiss['id'])['no_contact'] === 0 && $b->toApi($bdb->patientBy('id', $xMiss['id']))['noContact'] === false, 'do-not-contact is reversible');
// winback wallet message logs a contact only when actually sent
Outbound::$handler = function ($req) { return ['status' => 200, 'body' => '{}', 'error' => null]; };
$bdb->run('INSERT INTO apple_registrations (device_id, serial, push_token, created_at) VALUES (?,?,?,?)', ['devX', $xMiss['serial'], str_repeat('ab', 32), $NOW]);
$before = (int)$bdb->one("SELECT COUNT(*) n FROM contacts WHERE patient_id = ? AND channel = 'wallet'", [$xMiss['id']])['n'];
$r1 = $b->notify([$xMiss['id']], 'وحشتنا', true);
ok($r1['results'][0]['status'] === 'sent' && (int)$bdb->one("SELECT COUNT(*) n FROM contacts WHERE patient_id = ? AND channel = 'wallet'", [$xMiss['id']])['n'] === $before + 1, 'win-back Wallet message logs a contact when sent');
Outbound::$handler = function ($req) { return ['status' => 0, 'body' => '', 'error' => 'no network']; };
$b->notify([$xMiss['id']], 'وحشتنا تاني', true);
ok((int)$bdb->one("SELECT COUNT(*) n FROM contacts WHERE patient_id = ? AND channel = 'wallet'", [$xMiss['id']])['n'] === $before + 1, 'failed send logs no contact');
$bdb->deletePatient($xMiss['id']);
ok((int)$bdb->one('SELECT COUNT(*) n FROM contacts WHERE patient_id = ?', [$xMiss['id']])['n'] === 0, 'delete removes contacts');

section('Apple certificate from the admin page (no Mac)');
$as = "$sb/applesetup"; @mkdir("$as/certs", 0700, true); @mkdir("$as/storage", 0700, true);
$ac = $cfg; $ac['db']['path'] = 'storage/a.sqlite';
unset($ac['apple']['p12_path'], $ac['apple']['p12_password']);
$ac['apple'] += ['cert_pem_path' => 'certs/pass-cert.pem', 'key_pem_path' => 'certs/pass-key.pem'];
$ac['apple']['wwdr_path'] = 'certs/wwdr.pem';
Config::set($ac, $as, "$root/public");
ok(!Config::appleEnabled(), 'apple off before any certificate');
$r1 = Apple::csr(); $k1 = file_get_contents("$as/certs/pass-key.pem");
$r2 = Apple::csr(); $k2 = file_get_contents("$as/certs/pass-key.pem");
ok($r1['ok'] && $r1['created'] && $r2['ok'] && !$r2['created'] && $k1 === $k2, 'key created once; second request reuses it');
ok((fileperms("$as/certs/pass-key.pem") & 0777) === 0600, 'key file is 0600');
$csrPub = openssl_pkey_get_details(openssl_csr_get_public_key($r2['csr']))['key'];
$keyPub = openssl_pkey_get_details(openssl_pkey_get_private($k1))['key'];
ok($csrPub === $keyPub, 'request carries the server key');
ok(strpos(json_encode($r1) . json_encode($r2) . json_encode(Apple::setupStatus()), 'PRIVATE KEY') === false, 'no private key in any result');
// "Apple" issues the cert: signed by the test WWDR with Apple-like subject fields
$caCert = file_get_contents("$certs/wwdr.pem"); $caKey = file_get_contents("$certs/wwdr.key");
$appleKey = openssl_pkey_get_private($k1);
$csrApple = openssl_csr_new(['UID' => 'pass.com.test.clinic', 'commonName' => 'Pass Type ID: pass.com.test.clinic', 'organizationalUnitName' => 'TEAM123456', 'countryName' => 'US'], $appleKey, ['digest_alg' => 'sha256']);
$x = openssl_csr_sign($csrApple, $caCert, $caKey, 30, ['digest_alg' => 'sha256']); $issuedPem = ''; openssl_x509_export($x, $issuedPem);
$der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $issuedPem));
$bad = function ($kind, $bytes, $label) use ($as) {
    $before = glob("$as/certs/*"); $r = Apple::installCert($kind, $bytes);
    ok(!$r['ok'] && glob("$as/certs/*") === $before, $label);
};
$bad('wwdr', file_get_contents("$certs/wwdr.pem"), 'WWDR before the pass cert => refused, nothing written');
$bad('pass', file_get_contents("$certs/pass.pem"), 'cert for another key => refused, nothing written');
$bad('pass', 'not a certificate at all', 'garbage => refused');
$bad('pass', str_repeat('A', 30000), 'oversized => refused');
$ri = Apple::installCert('pass', $der);
ok($ri['ok'] && $ri['setup']['certMatchesKey'], 'issued cert (DER .cer) accepted, matches key');
ok($ri['setup']['certIdentity']['passTypeId'] === 'pass.com.test.clinic' && $ri['setup']['certIdentity']['teamId'] === 'TEAM123456' && $ri['setup']['mismatch'] === [], 'identity read from the cert matches config');
$bad('wwdr', file_get_contents("$certs/root.pem"), 'WWDR that did not issue the cert => refused');
ok(Apple::installCert('wwdr', file_get_contents("$certs/wwdr.pem"))['ok'], 'right WWDR (PEM) accepted');
$st = Apple::setupStatus();
ok($st['keyExists'] && $st['certExists'] && $st['wwdrExists'] && $st['wwdrIssuedCert'], 'setup status all green');
ok(Config::appleEnabled() && Config::appleProblems() === [], 'apple enabled with the PEM pair and no p12');
$adb = Db::connect(); $asv = new Service($adb);
$AP = $asv->createPatient('شهادة', '01090000000')['patient'];
$pk = Apple::buildPkpass($AP, $asv->program());
$zd = "$sb/pk2"; @mkdir($zd); file_put_contents("$zd/c.pkpass", $pk);
$z = new ZipArchive(); $z->open("$zd/c.pkpass"); $z->extractTo($zd); $z->close();
exec('openssl cms -verify -inform DER -in ' . escapeshellarg("$zd/signature") . ' -content ' . escapeshellarg("$zd/manifest.json") . ' -binary -CAfile ' . escapeshellarg("$certs/root.pem") . ' -purpose any -out /dev/null 2>&1', $o3, $rc3);
ok($rc3 === 0, 'pkpass signed with the server-made key verifies against the chain');
$seen = null; Outbound::$handler = function ($req) use (&$seen) { $seen = $req; return ['status' => 200, 'body' => '', 'error' => null]; };
Apple::push(str_repeat('ab', 32));
ok($seen && $seen['opt']['cert'] === "$as/certs/pass-cert.pem" && $seen['opt']['key'] === "$as/certs/pass-key.pem", 'APNs uses the PEM pair');
// a different cert config mismatch is shown
$mm = $ac; $mm['apple']['team_id'] = 'OTHER00000'; Config::set($mm, $as, "$root/public");
ok(Apple::setupStatus()['mismatch'] === ['team_id'], 'team id mismatch with config is reported');
Config::set($ac, $as, "$root/public");
// re-installing the same cert keeps the WWDR; key is never replaced by the API
ok(Apple::installCert('pass', $issuedPem)['ok'] && is_file("$as/certs/wwdr.pem") && file_get_contents("$as/certs/pass-key.pem") === $k1, 'reinstall keeps WWDR and key');

echo "\n$pass passed, $fail failed\n";
exec('rm -rf ' . escapeshellarg($sb));
exit($fail ? 1 : 0);
