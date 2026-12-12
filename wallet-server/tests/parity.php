<?php
// Loads tests/parity-fixture.json into a fresh database and prints Service::behavior() as JSON.
// Used by tests/parity.cjs to check that the console's demo computation matches the server.
error_reporting(E_ALL);
$root = dirname(__DIR__);
foreach (['Util', 'Config', 'Db', 'Outbound', 'Apple', 'Google', 'Service'] as $f) require_once "$root/private/src/$f.php";
[$_, $fixture, $now] = $argv; $now = (int)$now; $D = 86400000;
$fx = json_decode(file_get_contents($fixture), true);
$sb = sys_get_temp_dir() . '/wallet-parity-' . getmypid(); @mkdir("$sb/storage", 0700, true);
Config::set(['public_url' => 'https://x.example/w', 'timezone' => 'Africa/Cairo', 'app_secret' => str_repeat('s', 32), 'program' => $fx['program'],
    'db' => ['driver' => 'sqlite', 'path' => 'storage/p.sqlite'], 'apple' => ['enabled' => false], 'google' => ['enabled' => false]], $sb, "$root/public");
$db = Db::connect(); $svc = new Service($db);
$ins = function ($type, $p, $ts) use ($db) { $db->run('INSERT INTO events (id, ts, type, patient_id, patient_name, text) VALUES (?,?,?,?,?,?)', [Util::rand(9), $ts, $type, $p['id'], $p['name'], '']); };
$i = 0;
foreach ($fx['patients'] as $f) {
    $p = $svc->createPatient($f['name'], sprintf('0100%07d', ++$i))['patient'];
    $vs = array_map(function ($d) use ($now, $D) { return (int)round($now - $d * $D); }, $f['visits'] ?? []);
    foreach ($vs as $v) $ins('visit', $p, $v);
    $up = ['created_at' => (int)round($now - $f['created'] * $D), 'visits' => count($vs), 'last_visit_at' => $vs ? max($vs) : null,
        'pass_status' => $f['pass'] ?? 'none', 'platform' => $f['platform'] ?? null, 'no_contact' => !empty($f['noContact']) ? 1 : 0,
        'added_at' => isset($f['pass']) ? (int)round($now - $f['created'] * $D) : null];
    $db->run('UPDATE patients SET created_at = ?, visits = ?, last_visit_at = ?, pass_status = ?, platform = ?, no_contact = ?, added_at = ? WHERE id = ?', array_merge(array_values($up), [$p['id']]));
    if (!empty($f['linkOpened'])) $ins('link_opened', $p, $now - 99 * $D);
    foreach ($f['notifs'] ?? [] as $d) $ins('notification', $p, (int)round($now - $d * $D));
    if (isset($f['removed'])) $ins('pass_removed', $p, (int)round($now - $f['removed'] * $D));
    foreach ($f['appts'] ?? [] as $a) $db->run('INSERT INTO appointments (id, patient_id, at, created_at, superseded) VALUES (?,?,?,?,?)', [Util::rand(9), $p['id'], (int)round($now + $a['at'] * $D), $now - 200 * $D, $a['superseded'] ? 1 : 0]);
    foreach ($f['contacts'] ?? [] as $c) $db->run('INSERT INTO contacts (id, patient_id, ts, channel, outcome) VALUES (?,?,?,?,?)', [Util::rand(9), $p['id'], (int)round($now - $c['ago'] * $D), $c['channel'], $c['outcome']]);
}
$b = $svc->behavior($now);
$byName = [];
foreach ($db->patients() as $p) $byName[$p['name']] = $b['patients'][$p['id']];
$b['patients'] = $byName;
echo json_encode($b, JSON_UNESCAPED_UNICODE);
exec('rm -rf ' . escapeshellarg($sb));
