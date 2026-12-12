<?php
/** HTTP layer: public install pages, Apple web service, Google callback, admin API. */
final class Routes
{
    /** @var Db */
    private static $db;
    /** @var Service */
    private static $svc;

    public static function dispatch(Db $db, string $method, string $uri): void
    {
        self::$db = $db;
        self::$svc = new Service($db);
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');

        $path = self::path($uri);
        $m = [];
        if ($path === '/health') { Util::json(['ok' => true]); return; }
        if ($path === '/admin') { self::adminPage(); return; }
        if (preg_match('#^/w/([A-Za-z0-9_-]{16,64})(/apple\.pkpass|/google)?$#', $path, $m) && $method === 'GET') { self::install($m[1], $m[2] ?? ''); return; }
        if (strpos($path, '/apple/v1/') === 0) { self::appleService($method, substr($path, strlen('/apple/v1')) ); return; }
        if (preg_match('#^/google/callback/([a-f0-9]{32})$#', $path, $m) && $method === 'POST') { self::googleCallback($m[1]); return; }
        if (strpos($path, '/api/') === 0) { self::api($method, substr($path, 4)); return; }
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
    }

    public static function path(string $uri): string
    {
        $p = parse_url($uri, PHP_URL_PATH);
        $p = is_string($p) ? $p : '/';
        $base = Config::basePath();
        if ($base !== '' && strpos($p, $base) === 0) $p = substr($p, strlen($base));
        $p = preg_replace('#^/index\.php#', '', $p);
        return '/' . trim((string)$p, '/');
    }

    private static function header(string $name): string
    {
        $k = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        foreach ([$k, 'REDIRECT_' . $k] as $key) if (!empty($_SERVER[$key])) return (string)$_SERVER[$key];
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $h => $v) if (strcasecmp($h, $name) === 0) return (string)$v;
        }
        return '';
    }

    private static function body(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, 65536);
        $j = json_decode($raw === false ? '' : $raw, true);
        return is_array($j) ? $j : [];
    }

    private static function html(string $body, int $code = 200, string $title = ''): void
    {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
        header('Cache-Control: no-store');
        $clinic = htmlspecialchars((string)Config::get('clinic_name', 'العيادة'), ENT_QUOTES, 'UTF-8');
        echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . htmlspecialchars($title ?: $clinic, ENT_QUOTES, 'UTF-8') . '</title><style>'
            . 'body{margin:0;background:#edf2f0;color:#1c2b2d;font:17px/1.7 "Segoe UI",Tahoma,sans-serif;display:grid;place-items:center;min-height:100vh;padding:16px}'
            . '.c{background:#fbfdfc;border:1px solid #d3dfdc;border-radius:14px;padding:24px;max-width:420px;width:100%;text-align:center}'
            . 'h1{font-size:22px;margin:0 0 6px}p{margin:0 0 14px;color:#51666a}'
            . 'a.b{display:block;background:#0f6b63;color:#fff;text-decoration:none;font-weight:700;padding:14px;border-radius:10px;margin:10px 0}'
            . 'a.b.alt{background:#fff;color:#0f6b63;border:2px solid #0f6b63}'
            . '</style></head><body><div class="c">' . $body . '</div></body></html>';
    }

    /* ================= public install page ================= */
    private static function install(string $token, string $action): void
    {
        $svc = self::$svc;
        $p = self::$db->patientBy('install_token', $token);
        if (!$p || !$svc->installOpen($p)) {
            self::html('<h1>الرابط انتهى</h1><p>اطلب رابط جديد من استقبال العيادة.</p>', 410);
            return;
        }
        $apple = Config::appleEnabled(); $google = Config::googleEnabled();
        if ($action === '/apple.pkpass' || $action === '/google') {
            $max = Util::clamp(Config::get('install.max_downloads', 10), 1, 100, 10);
            if ((int)$p['install_hits'] >= $max) {
                self::$db->updatePatient($p['id'], ['install_open' => 0]);
                self::html('<h1>الرابط انتهى</h1><p>اطلب رابط جديد من استقبال العيادة.</p>', 410);
                return;
            }
            self::$db->updatePatient($p['id'], ['install_hits' => (int)$p['install_hits'] + 1]);
        }
        if ($action === '/apple.pkpass' || $action === '/google') {
            self::$db->logEventOnce('pass_downloaded', $p, $action === '/google' ? 'Android' : 'iPhone', 600000);
        } else {
            self::$db->logEventOnce('link_opened', $p, '', 6 * 3600000);
        }
        if ($action === '/apple.pkpass') {
            if (!$apple) { self::html('<h1>غير متاح حاليًا</h1><p>إضافة الكارت لـ Apple Wallet غير مفعّلة.</p>', 503); return; }
            try { $bytes = Apple::buildPkpass($p, $svc->program()); }
            catch (Throwable $e) { self::logError($e); self::html('<h1>حصلت مشكلة</h1><p>تعذّر إنشاء الكارت. حاول مرة تانية أو كلّم العيادة.</p>', 500); return; }
            header('Content-Type: application/vnd.apple.pkpass');
            header('Content-Disposition: attachment; filename="card.pkpass"');
            header('Content-Length: ' . strlen($bytes));
            header('Cache-Control: no-store');
            echo $bytes;
            return;
        }
        if ($action === '/google') {
            if (!$google) { self::html('<h1>غير متاح حاليًا</h1><p>إضافة الكارت لـ Google Wallet غير مفعّلة.</p>', 503); return; }
            try { $url = Google::saveUrl($p, $svc->program()); }
            catch (Throwable $e) { self::logError($e); self::html('<h1>حصلت مشكلة</h1><p>تعذّر إنشاء الكارت. حاول مرة تانية أو كلّم العيادة.</p>', 500); return; }
            header('Cache-Control: no-store');
            header('Location: ' . $url, true, 302);
            return;
        }
        // landing page: only offer platforms that really work
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        $isIos = (bool)preg_match('/iPhone|iPad|iPod/i', $ua); $isAndroid = (bool)preg_match('/Android/i', $ua);
        $base = Config::publicUrl() . '/w/' . $token;
        $btns = [];
        if ($apple) $btns['apple'] = '<a class="b' . ($isAndroid ? ' alt' : '') . '" href="' . $base . '/apple.pkpass">إضافة إلى Apple Wallet</a>';
        if ($google) $btns['google'] = '<a class="b' . ($isIos ? ' alt' : '') . '" href="' . $base . '/google">إضافة إلى Google Wallet</a>';
        if ($isAndroid) $btns = array_reverse($btns, true);
        $clinic = htmlspecialchars((string)Config::get('clinic_name', 'العيادة'), ENT_QUOTES, 'UTF-8');
        $body = '<h1>' . $clinic . '</h1><p>أضف كارت العيادة لمحفظة موبايلك. هتوصلك المواعيد والمكافآت من غير ما تنزّل أي تطبيق.</p>'
            . '<p style="font-size:14px">العيادة بتسجّل إضافة الكارت وزياراتك لما الاستقبال يمسحه، عشان تتابع مواعيدك ومكافآتك.</p>'
            . ($btns ? implode('', $btns) : '<p>الخدمة غير مفعّلة حاليًا. كلّم العيادة.</p>');
        self::html($body);
    }

    /* ================= Apple PassKit web service ================= */
    private static function appleAuth(string $serial): bool
    {
        $h = self::header('Authorization');
        if (stripos($h, 'ApplePass ') !== 0) return false;
        return hash_equals(Apple::authToken($serial), trim(substr($h, 10)));
    }
    private static function empty(int $code): void { http_response_code($code); }

    private static function appleService(string $method, string $rest): void
    {
        if (!Config::appleEnabled()) { self::empty(503); return; }
        $db = self::$db; $m = [];
        $type = Apple::passTypeId();
        // POST|DELETE /devices/{dev}/registrations/{passType}/{serial}
        if (preg_match('#^/devices/([^/]{1,96})/registrations/([^/]+)/([A-Za-z0-9_-]{6,64})$#', $rest, $m)) {
            [, $dev, $pt, $serial] = $m;
            if ($pt !== $type || !$db->patientBy('serial', $serial) || !self::appleAuth($serial)) { self::empty(401); return; }
            if ($method === 'POST') {
                $b = self::body(); $tok = (string)($b['pushToken'] ?? '');
                if (!preg_match('/^[0-9a-fA-F]{32,200}$/', $tok)) { self::empty(400); return; }
                self::empty(self::$svc->appleRegister($serial, $dev, $tok)); return;
            }
            if ($method === 'DELETE') { self::$svc->appleUnregister($serial, $dev); self::empty(200); return; }
            self::empty(405); return;
        }
        // GET /devices/{dev}/registrations/{passType}?passesUpdatedSince=
        if ($method === 'GET' && preg_match('#^/devices/([^/]{1,96})/registrations/([^/]+)$#', $rest, $m)) {
            [, $dev, $pt] = $m;
            if ($pt !== $type) { self::empty(401); return; }
            $since = isset($_GET['passesUpdatedSince']) && ctype_digit((string)$_GET['passesUpdatedSince']) ? (int)$_GET['passesUpdatedSince'] : 0;
            $rows = $db->all('SELECT p.serial, p.updated_at FROM apple_registrations r JOIN patients p ON p.serial = r.serial
                              WHERE r.device_id = ? AND p.updated_at > ?', [$dev, $since]);
            if (!$rows) { self::empty(204); return; }
            $last = 0; $serials = [];
            foreach ($rows as $r) { $serials[] = $r['serial']; $last = max($last, (int)$r['updated_at']); }
            Util::json(['serialNumbers' => $serials, 'lastUpdated' => (string)$last]);
            return;
        }
        // GET /passes/{passType}/{serial}
        if ($method === 'GET' && preg_match('#^/passes/([^/]+)/([A-Za-z0-9_-]{6,64})$#', $rest, $m)) {
            [, $pt, $serial] = $m;
            $p = $db->patientBy('serial', $serial);
            if ($pt !== $type || !$p || !self::appleAuth($serial)) { self::empty(401); return; }
            $mod = (int)floor((int)$p['updated_at'] / 1000);
            $ims = self::header('If-Modified-Since');
            if ($ims !== '' && ($t = strtotime($ims)) !== false && $t >= $mod) { self::empty(304); return; }
            try { $bytes = Apple::buildPkpass($p, self::$svc->program()); }
            catch (Throwable $e) { self::logError($e); self::empty(500); return; }
            header('Content-Type: application/vnd.apple.pkpass');
            $db->logEventOnce('pass_fetched', $p, '', 600000);   // the iPhone pulled the updated card
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mod) . ' GMT');
            header('Content-Length: ' . strlen($bytes));
            echo $bytes;
            return;
        }
        // POST /log
        if ($method === 'POST' && $rest === '/log') {
            if ($db->throttleHit('applelog|' . ($_SERVER['REMOTE_ADDR'] ?? '?'), 30, 3600)) {
                $b = self::body();
                foreach (array_slice((array)($b['logs'] ?? []), 0, 5) as $l) error_log('[wallet apple-log] ' . Util::cleanText((string)$l, 300));
            }
            self::empty(200); return;
        }
        self::empty(404);
    }

    /* ================= Google callback ================= */
    private static function googleCallback(string $secret): void
    {
        $db = self::$db;
        if (!hash_equals(Google::callbackSecret(), $secret)) { http_response_code(404); return; }
        $raw = file_get_contents('php://input', false, null, 0, 65536) ?: '';
        $msg = null;
        if (Config::googleEnabled() && Config::get('google.verify_callbacks', true)) {
            try { $msg = Google::verifyCallback($raw, Google::rootKeys(), Google::issuer()); } catch (Throwable $e) { $msg = null; }
        }
        if ($msg) { self::$svc->googleEvent($msg); http_response_code(200); return; }
        // Not verified: never change state, only leave a (rate-limited) log row.
        if ($db->throttleHit('gcb-unverified', 50, 3600)) $db->logEvent('callback_unverified', null, 'Google callback لم يتم التحقق منه');
        http_response_code(200);
    }

    /* ================= admin ================= */
    private static function adminPage(): void
    {
        $f = Config::$privateDir . '/admin.html'; // lives in private/: never reachable as a static file
        if (!is_file($f)) { http_response_code(404); echo 'admin.html missing'; return; }
        $boot = '<script>window.WALLET_API=' . json_encode(Config::basePath() . '/api') . ';</script>';
        $html = str_replace('<!--WALLET_BOOT-->', $boot, (string)file_get_contents($f));
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
        header('Cache-Control: no-store');
        echo $html;
    }

    private static function requireAdmin(): void
    {
        $db = self::$db;
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '?');
        $tk = 'adminfail|' . $ip;
        $cfgKey = (string)Config::get('admin_key', '');
        if (strlen($cfgKey) < 24 || stripos($cfgKey, 'CHANGE') !== false) { Util::json(['error' => 'مفتاح الإدارة غير مضبوط في config.php'], 503); exit; }
        if ($db->throttleBlocked($tk, 5)) { header('Retry-After: 900'); Util::json(['error' => 'محاولات كتير. جرّب بعد ربع ساعة.'], 429); exit; }
        $key = self::header('X-Admin-Key');
        if ($key === '' && stripos(self::header('Authorization'), 'Bearer ') === 0) $key = trim(substr(self::header('Authorization'), 7));
        if ($key === '' || !hash_equals(hash('sha256', $cfgKey), hash('sha256', $key))) {
            $db->throttleHit($tk, 5, 900);
            Util::json(['error' => 'غير مصرح'], 401); exit;
        }
        $db->throttleReset($tk);
    }

    private static function api(string $method, string $rest): void
    {
        self::requireAdmin();
        $svc = self::$svc; $db = self::$db; $m = [];
        try {
            if ($method === 'GET' && $rest === '/state') { Util::json($svc->state()); return; }
            if ($method === 'GET' && $rest === '/status') { Util::json(['status' => Config::status()]); return; }

            if ($method === 'POST' && $rest === '/patients') {
                $b = self::body();
                $r = $svc->createPatient((string)($b['name'] ?? ''), (string)($b['phone'] ?? ''));
                if (!$r['ok']) { Util::json(['error' => $r['error']], 400); return; }
                Util::json(['patient' => $svc->toApi($r['patient'])], 201); return;
            }
            if (preg_match('#^/patients/([A-Za-z0-9_-]{6,64})(/reissue|/redeem|/complete|/complete/redeem|/complete/cancel|/visit|/contact|/contact/allow)?$#', $rest, $m)) {
                $id = $m[1]; $sub = $m[2] ?? '';
                if ($method === 'DELETE' && $sub === '') { $db->deletePatient($id); Util::json(['ok' => true]); return; }
                if ($method === 'PATCH' && $sub === '') {
                    $b = self::body();
                    $ts = array_key_exists('nextApptAt', $b) && $b['nextApptAt'] !== null ? (int)$b['nextApptAt'] : null;
                    if ($ts !== null && ($ts < 946684800000 || $ts > 4102444800000)) { Util::json(['error' => 'تاريخ غير صالح'], 400); return; }
                    $p = $svc->setAppointment($id, $ts);
                    $p ? Util::json(['patient' => $svc->toApi($p)]) : Util::json(['error' => 'غير موجود'], 404); return;
                }
                if ($method === 'POST' && $sub === '/reissue') {
                    $p = $svc->reissue($id);
                    $p ? Util::json(['patient' => $svc->toApi($p)]) : Util::json(['error' => 'غير موجود'], 404); return;
                }
                if ($method === 'POST' && in_array($sub, ['/complete', '/complete/redeem', '/complete/cancel'], true)) {
                    $fn = ['/complete' => 'completeTreatment', '/complete/redeem' => 'redeemCompletion', '/complete/cancel' => 'cancelCompletion'][$sub];
                    $r = $svc->$fn($id);
                    $r['ok'] ? Util::json(['patient' => $svc->toApi($r['patient'])]) : Util::json(['error' => $r['error']], $r['code']); return;
                }
                if ($method === 'POST' && $sub === '/visit') {
                    $r = $svc->visitById($id);
                    $r['ok'] ? Util::json(['stamped' => $r['stamped'], 'patient' => $svc->toApi($r['patient'])]) : Util::json(['error' => $r['error']], 404); return;
                }
                if ($method === 'POST' && ($sub === '/contact' || $sub === '/contact/allow')) {
                    $b = self::body();
                    $r = $sub === '/contact' ? $svc->addContact($id, (string)($b['channel'] ?? ''), (string)($b['outcome'] ?? '')) : $svc->allowContact($id);
                    $r['ok'] ? Util::json(['patient' => $svc->toApi($r['patient'])]) : Util::json(['error' => $r['error']], $r['code']); return;
                }
                if ($method === 'POST' && $sub === '/redeem') {
                    $r = $svc->redeem($id);
                    $r['ok'] ? Util::json(['patient' => $svc->toApi($r['patient'])]) : Util::json(['error' => $r['error']], 400); return;
                }
            }
            if ($method === 'POST' && $rest === '/checkin') {
                $b = self::body();
                $r = $svc->checkin((string)($b['code'] ?? ''));
                $r['ok'] ? Util::json(['stamped' => $r['stamped'], 'patient' => $svc->toApi($r['patient'])]) : Util::json(['error' => $r['error']], 404); return;
            }
            if ($method === 'POST' && $rest === '/notifications') {
                $b = self::body();
                $ids = array_values(array_filter((array)($b['patientIds'] ?? []), 'is_string'));
                $msg = (string)($b['message'] ?? '');
                if (!$ids || trim($msg) === '') { Util::json(['error' => 'اختار مرضى واكتب رسالة'], 400); return; }
                Util::json($svc->notify($ids, $msg, !empty($b['winback']))); return;
            }
            if ($method === 'PUT' && $rest === '/program') { Util::json(['program' => $svc->saveProgram(self::body())]); return; }
            if ($method === 'GET' && $rest === '/apple/setup') { Util::json(['setup' => Apple::setupStatus()]); return; }
            if ($method === 'POST' && $rest === '/apple/csr') {
                $r = Apple::csr();
                $r['ok'] ? Util::json(['csr' => $r['csr'], 'created' => $r['created'], 'setup' => Apple::setupStatus()]) : Util::json(['error' => $r['error']], 400); return;
            }
            if ($method === 'POST' && $rest === '/apple/cert') {
                $b = self::body();
                $bytes = base64_decode((string)($b['data'] ?? ''), true);
                $r = Apple::installCert((string)($b['kind'] ?? ''), $bytes === false ? '' : $bytes);
                $r['ok'] ? Util::json(['setup' => $r['setup']]) : Util::json(['error' => $r['error']], 400); return;
            }
            if ($method === 'POST' && $rest === '/google/setup-class') {
                if (!Config::googleEnabled()) { Util::json(['error' => 'Google Wallet غير مجهّز', 'problems' => Config::googleProblems()], 400); return; }
                $r = Google::ensureClass();
                Util::json(['ok' => $r['ok'], 'status' => $r['status'], 'reason' => $r['reason']], $r['ok'] ? 200 : 502); return;
            }
            Util::json(['error' => 'غير موجود'], 404);
        } catch (Throwable $e) {
            self::logError($e);
            Util::json(['error' => 'خطأ داخلي'], 500);
        }
    }

    public static function logError(Throwable $e): void
    {
        $f = Config::$privateDir . '/storage/error.log';
        @file_put_contents($f, date('c') . ' ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n", FILE_APPEND | LOCK_EX);
    }
}
