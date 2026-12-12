<?php
/** Storage layer. PDO + prepared statements only (SQLite by default, MySQL optional). */
final class Db
{
    /** @var PDO */
    public $pdo;
    /** @var string */
    private $driver;

    public function __construct(PDO $pdo, string $driver)
    {
        $this->pdo = $pdo;
        $this->driver = $driver;
    }

    public static function connect(): self
    {
        $driver = (string)Config::get('db.driver', 'sqlite');
        if ($driver === 'mysql') {
            $pdo = new PDO((string)Config::get('db.dsn'), (string)Config::get('db.user'), (string)Config::get('db.pass'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec("SET NAMES utf8mb4");
        } else {
            $path = Config::path((string)(Config::get('db.path') ?: 'storage/wallet.sqlite'));
            $dir = dirname($path);
            if (!is_dir($dir)) @mkdir($dir, 0700, true);
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $driver = 'sqlite';
        }
        $db = new self($pdo, $driver);
        $db->migrate();
        return $db;
    }

    public function migrate(): void
    {
        $big = 'BIGINT';
        $tables = [
            "CREATE TABLE IF NOT EXISTS patients (
                id VARCHAR(40) NOT NULL PRIMARY KEY,
                name VARCHAR(120) NOT NULL,
                phone VARCHAR(24) NOT NULL,
                phone_key VARCHAR(12) NOT NULL,
                install_token VARCHAR(64) NOT NULL,
                install_open INTEGER NOT NULL DEFAULT 1,
                install_expires_at $big NOT NULL DEFAULT 0,
                install_hits INTEGER NOT NULL DEFAULT 0,
                card_code VARCHAR(64) NOT NULL,
                serial VARCHAR(64) NOT NULL,
                pass_status VARCHAR(12) NOT NULL DEFAULT 'none',
                platform VARCHAR(12) NULL,
                added_at $big NULL,
                removed_at $big NULL,
                visits INTEGER NOT NULL DEFAULT 0,
                last_visit_at $big NULL,
                last_notif_at $big NULL,
                stamps INTEGER NOT NULL DEFAULT 0,
                redeemed INTEGER NOT NULL DEFAULT 0,
                last_stamp_at $big NULL,
                next_appt_at $big NULL,
                completion_status VARCHAR(12) NOT NULL DEFAULT 'none',
                treatment_done_at $big NULL,
                completions_redeemed INTEGER NOT NULL DEFAULT 0,
                no_contact INTEGER NOT NULL DEFAULT 0,
                message VARCHAR(300) NOT NULL DEFAULT '',
                message_at $big NULL,
                updated_at $big NOT NULL,
                created_at $big NOT NULL,
                UNIQUE (phone_key), UNIQUE (install_token), UNIQUE (card_code), UNIQUE (serial)
            )",
            "CREATE TABLE IF NOT EXISTS apple_registrations (
                device_id VARCHAR(96) NOT NULL,
                serial VARCHAR(64) NOT NULL,
                push_token VARCHAR(200) NOT NULL,
                created_at $big NOT NULL,
                PRIMARY KEY (device_id, serial)
            )",
            "CREATE TABLE IF NOT EXISTS events (
                id VARCHAR(40) NOT NULL PRIMARY KEY,
                ts $big NOT NULL,
                type VARCHAR(32) NOT NULL,
                patient_id VARCHAR(40) NOT NULL DEFAULT '',
                patient_name VARCHAR(120) NOT NULL DEFAULT '',
                text VARCHAR(400) NOT NULL DEFAULT ''
            )",
            "CREATE TABLE IF NOT EXISTS appointments (
                id VARCHAR(40) NOT NULL PRIMARY KEY,
                patient_id VARCHAR(40) NOT NULL,
                at $big NOT NULL,
                created_at $big NOT NULL,
                superseded INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE IF NOT EXISTS contacts (
                id VARCHAR(40) NOT NULL PRIMARY KEY,
                patient_id VARCHAR(40) NOT NULL,
                ts $big NOT NULL,
                channel VARCHAR(12) NOT NULL,
                outcome VARCHAR(16) NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS settings (k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS throttle (k VARCHAR(120) NOT NULL PRIMARY KEY, n INTEGER NOT NULL, reset_at $big NOT NULL)",
            "CREATE TABLE IF NOT EXISTS callbacks_seen (nonce VARCHAR(128) NOT NULL PRIMARY KEY, ts $big NOT NULL)",
        ];
        foreach ($tables as $sql) $this->pdo->exec($sql);
        // index for the "updated since" query
        try { $this->pdo->exec('CREATE INDEX idx_patients_updated ON patients (updated_at)'); } catch (Throwable $e) { /* exists */ }
        try { $this->pdo->exec('CREATE INDEX idx_events_ts ON events (ts)'); } catch (Throwable $e) { /* exists */ }
    }

    /* ---------- generic helpers ---------- */
    public function one(string $sql, array $args = []): ?array
    {
        $st = $this->pdo->prepare($sql); $st->execute($args);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }
    public function all(string $sql, array $args = []): array
    {
        $st = $this->pdo->prepare($sql); $st->execute($args);
        return $st->fetchAll();
    }
    public function run(string $sql, array $args = []): int
    {
        $st = $this->pdo->prepare($sql); $st->execute($args);
        return $st->rowCount();
    }

    /* ---------- settings ---------- */
    public function getSetting(string $k, $default = null)
    {
        $r = $this->one('SELECT v FROM settings WHERE k = ?', [$k]);
        if (!$r) return $default;
        $d = json_decode($r['v'], true);
        return $d === null ? $default : $d;
    }
    public function setSetting(string $k, $v): void
    {
        $json = json_encode($v, JSON_UNESCAPED_UNICODE);
        if ($this->run('UPDATE settings SET v = ? WHERE k = ?', [$json, $k]) === 0) {
            try { $this->run('INSERT INTO settings (k, v) VALUES (?, ?)', [$k, $json]); }
            catch (Throwable $e) { $this->run('UPDATE settings SET v = ? WHERE k = ?', [$json, $k]); }
        }
    }

    /* ---------- throttle (admin brute-force guard) ---------- */
    public function throttleHit(string $key, int $max, int $windowSec): bool
    {
        $now = Util::now();
        $r = $this->one('SELECT n, reset_at FROM throttle WHERE k = ?', [$key]);
        if (!$r || (int)$r['reset_at'] < $now) {
            $this->run('DELETE FROM throttle WHERE k = ?', [$key]);
            $this->run('INSERT INTO throttle (k, n, reset_at) VALUES (?, 1, ?)', [$key, $now + $windowSec * 1000]);
            return true;
        }
        if ((int)$r['n'] >= $max) return false;
        $this->run('UPDATE throttle SET n = n + 1 WHERE k = ?', [$key]);
        return true;
    }
    public function throttleBlocked(string $key, int $max): bool
    {
        $r = $this->one('SELECT n, reset_at FROM throttle WHERE k = ?', [$key]);
        return $r && (int)$r['reset_at'] >= Util::now() && (int)$r['n'] >= $max;
    }
    public function throttleReset(string $key): void { $this->run('DELETE FROM throttle WHERE k = ?', [$key]); }

    /* ---------- events ---------- */
    public function logEvent(string $type, ?array $patient, string $text = ''): void
    {
        $this->run('INSERT INTO events (id, ts, type, patient_id, patient_name, text) VALUES (?,?,?,?,?,?)', [
            Util::rand(9), Util::now(), $type, $patient['id'] ?? '', $patient['name'] ?? '', Util::cleanText($text, 400),
        ]);
    }
    public function recentEvents(int $limit = 300): array
    {
        $rows = $this->all('SELECT * FROM events ORDER BY ts DESC LIMIT ' . (int)$limit);
        return array_reverse($rows);
    }

    /* ---------- patients ---------- */
    public function patientBy(string $col, string $val): ?array
    {
        if (!in_array($col, ['id', 'install_token', 'card_code', 'serial', 'phone_key'], true)) throw new InvalidArgumentException('bad column');
        return $this->one("SELECT * FROM patients WHERE $col = ?", [$val]);
    }
    public function patients(string $q = ''): array
    {
        if ($q === '') return $this->all('SELECT * FROM patients ORDER BY created_at DESC LIMIT 5000');
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        return $this->all("SELECT * FROM patients WHERE name LIKE ? ESCAPE '\\' OR phone LIKE ? ESCAPE '\\' ORDER BY created_at DESC LIMIT 500", [$like, $like]);
    }
    public function updatePatient(string $id, array $fields): void
    {
        $allowed = ['name', 'phone', 'phone_key', 'install_token', 'install_open', 'install_expires_at', 'install_hits', 'pass_status', 'platform',
            'added_at', 'removed_at', 'visits', 'last_visit_at', 'last_notif_at', 'stamps', 'redeemed', 'last_stamp_at', 'next_appt_at', 'completion_status', 'treatment_done_at', 'completions_redeemed', 'no_contact', 'message', 'message_at', 'updated_at'];
        $sets = []; $args = [];
        foreach ($fields as $k => $v) {
            if (!in_array($k, $allowed, true)) throw new InvalidArgumentException("bad field $k");
            $sets[] = "$k = ?"; $args[] = $v;
        }
        if (!$sets) return;
        $args[] = $id;
        $this->run('UPDATE patients SET ' . implode(', ', $sets) . ' WHERE id = ?', $args);
    }
    public function deletePatient(string $id): void
    {
        $p = $this->patientBy('id', $id);
        if (!$p) return;
        $this->run('DELETE FROM apple_registrations WHERE serial = ?', [$p['serial']]);
        $this->run('DELETE FROM patients WHERE id = ?', [$id]);
        $this->run('DELETE FROM events WHERE patient_id = ?', [$id]);
        $this->run('DELETE FROM appointments WHERE patient_id = ?', [$id]);
        $this->run('DELETE FROM contacts WHERE patient_id = ?', [$id]);
    }
    /** Log once per window (e.g. a patient re-opening the same link several times). */
    public function logEventOnce(string $type, array $patient, string $text, int $windowMs): void
    {
        $seen = $this->one('SELECT id FROM events WHERE patient_id = ? AND type = ? AND ts > ? LIMIT 1', [$patient['id'], $type, Util::now() - $windowMs]);
        if (!$seen) $this->logEvent($type, $patient, $text);
    }

    /* ---------- Apple registrations ---------- */
    public function registrationsFor(string $serial): array
    {
        return $this->all('SELECT * FROM apple_registrations WHERE serial = ?', [$serial]);
    }
    public function removeRegistrationToken(string $pushToken): void
    {
        $this->run('DELETE FROM apple_registrations WHERE push_token = ?', [$pushToken]);
    }
}
