<?php
/**
 * Google Wallet (Generic pass): save-link JWT, REST calls, callback verification.
 * All network goes through Outbound::send().
 */
final class Google
{
    private const API = 'https://walletobjects.googleapis.com/walletobjects/v1';
    private const SCOPE = 'https://www.googleapis.com/auth/wallet_object.issuer';

    public static function sa(): array
    {
        $raw = @file_get_contents(Config::path((string)Config::get('google.service_account_json')));
        $j = $raw === false ? null : json_decode($raw, true);
        if (!is_array($j) || empty($j['client_email']) || empty($j['private_key'])) {
            throw new RuntimeException('ملف الـ Service Account غير صالح');
        }
        return $j;
    }
    /** What the admin page shows for Google setup. Never returns the private key. */
    public static function setupStatus(): array
    {
        $path = Config::path((string)(Config::get('google.service_account_json') ?: 'certs/google-service-account.json'));
        $email = ''; $saOk = false;
        if (is_file($path)) {
            $j = json_decode((string)@file_get_contents($path), true);
            if (is_array($j) && !empty($j['client_email']) && !empty($j['private_key']) && @openssl_pkey_get_private((string)$j['private_key'])) {
                $saOk = true; $email = (string)$j['client_email'];
            }
        }
        return [
            'issuerId' => (string)Config::get('google.issuer_id', ''),
            'serviceAccount' => $saOk, 'serviceAccountEmail' => $email,
            'certsWritable' => is_dir(dirname($path)) && is_writable(dirname($path)),
            'ready' => Config::googleEnabled(), 'problems' => Config::googleEnabled() ? [] : Config::googleProblems(),
        ];
    }

    /** Save Issuer ID and/or the service-account JSON key from the admin page. */
    public static function saveSetup(?string $issuerId, ?string $jsonBytes): array
    {
        if ($issuerId === null && $jsonBytes === null) return ['ok' => false, 'error' => 'مفيش حاجة تتحفظ'];
        if ($jsonBytes !== null) {
            if (strlen($jsonBytes) > 20000) return ['ok' => false, 'error' => 'الملف كبير جدًا على إنه مفتاح Service Account.'];
            $j = json_decode($jsonBytes, true);
            if (!is_array($j) || ($j['type'] ?? '') !== 'service_account' || empty($j['client_email']) || empty($j['private_key'])) {
                return ['ok' => false, 'error' => 'ده مش ملف مفتاح Service Account. نزّل مفتاح JSON من Google Cloud (Service accounts ← Keys ← Add key ← JSON).'];
            }
            if (!@openssl_pkey_get_private((string)$j['private_key'])) return ['ok' => false, 'error' => 'المفتاح اللي جوه الملف مش سليم.'];
            $path = Config::path((string)(Config::get('google.service_account_json') ?: 'certs/google-service-account.json'));
            if (!Apple::writeAtomic($path, $jsonBytes)) return ['ok' => false, 'error' => 'مقدرتش أحفظ الملف. فولدر certs مش قابل للكتابة.'];
            @unlink(Config::$privateDir . '/storage/google-token.json');
        }
        if ($issuerId !== null) {
            $issuerId = Util::latinDigits(trim($issuerId));
            if (!preg_match('/^\d{10,25}$/', $issuerId)) return ['ok' => false, 'error' => 'الـ Issuer ID أرقام بس (حوالي 19 رقم).'];
            $php = "<?php\n// Saved from the admin page. Overrides google.issuer_id/enabled in config.php.\nreturn " . var_export(['issuer_id' => $issuerId], true) . ";\n";
            if (!Apple::writeAtomic(Config::googleFile(), $php)) return ['ok' => false, 'error' => 'مقدرتش أحفظ الـ Issuer ID. فولدر storage مش قابل للكتابة.'];
            if (function_exists('opcache_invalidate')) @opcache_invalidate(Config::googleFile(), true);
        }
        return ['ok' => true];
    }

    public static function issuer(): string { return (string)Config::get('google.issuer_id'); }
    public static function classId(): string { return self::issuer() . '.' . Config::get('google.class_suffix', 'patient_card_v1'); }
    public static function objectId(array $p): string { return self::issuer() . '.' . $p['serial']; }
    public static function callbackSecret(): string { return Util::hmac((string)Config::get('app_secret'), 'google-callback', 'v1', 32); }
    public static function callbackUrl(): string { return Config::publicUrl() . '/google/callback/' . self::callbackSecret(); }

    public static function objectFor(array $p, array $program): array
    {
        $clinic = (string)Config::get('clinic_name', 'العيادة');
        $loc = function (string $v) { return ['defaultValue' => ['language' => 'ar', 'value' => $v]]; };
        $modules = [[
            'id' => 'reward', 'header' => ((int)$p['stamps'] >= (int)$program['rewardAt']) ? 'المكافأة جاهزة' : 'المكافأة',
            'body' => (string)$program['rewardText'],
        ]];
        if (($p['completion_status'] ?? 'none') === 'ready') {
            $modules[] = ['id' => 'gift', 'header' => 'هدية خاصة جاهزة', 'body' => (string)($program['completionRewardText'] ?? '')];
        }
        if (!empty($p['next_appt_at'])) {
            $d = new DateTime('@' . (int)floor($p['next_appt_at'] / 1000));
            $d->setTimezone(new DateTimeZone((string)Config::get('timezone', 'Africa/Cairo')));
            $modules[] = ['id' => 'appt', 'header' => 'موعدك القادم', 'body' => $d->format('Y-m-d H:i')];
        }
        $obj = [
            'id' => self::objectId($p),
            'classId' => self::classId(),
            'state' => 'ACTIVE',
            'cardTitle' => $loc($clinic),
            'header' => $loc(Util::firstName($p['name'])),
            'subheader' => $loc('الأختام ' . $p['stamps'] . '/' . $program['rewardAt']),
            'textModulesData' => $modules,
            'barcode' => ['type' => 'QR_CODE', 'value' => $p['card_code']],
            'hexBackgroundColor' => '#0f6b63',
        ];
        if (strpos(Config::publicUrl(), 'https://') === 0) {
            $obj['logo'] = ['sourceUri' => ['uri' => Config::publicUrl() . '/assets/logo.png']];
        }
        return $obj;
    }

    /** RS256 JWT signed with the service-account private key. */
    public static function jwt(array $claims, string $privateKeyPem): string
    {
        $h = Util::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $b = Util::b64url(json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $sig = '';
        if (!openssl_sign($h . '.' . $b, $sig, $privateKeyPem, OPENSSL_ALGO_SHA256)) throw new RuntimeException('فشل توقيع JWT');
        return $h . '.' . $b . '.' . Util::b64url($sig);
    }

    /** "Add to Google Wallet" link (fat JWT: the object is created when the user saves it). */
    public static function saveUrl(array $p, array $program): string
    {
        $sa = self::sa();
        $claims = [
            'iss' => $sa['client_email'], 'aud' => 'google', 'typ' => 'savetowallet', 'iat' => time(),
            'origins' => [Config::origin()],
            'payload' => ['genericObjects' => [self::objectFor($p, $program)]],
        ];
        return 'https://pay.google.com/gp/v/save/' . self::jwt($claims, $sa['private_key']);
    }

    /** OAuth2 access token (service account JWT-bearer grant), cached on disk until it expires. */
    public static function accessToken(): ?string
    {
        $cache = Config::$privateDir . '/storage/google-token.json';
        $c = is_file($cache) ? json_decode((string)file_get_contents($cache), true) : null;
        if (is_array($c) && ($c['exp'] ?? 0) > time() + 60) return $c['token'];
        $sa = self::sa();
        $now = time();
        $assertion = self::jwt(['iss' => $sa['client_email'], 'scope' => self::SCOPE, 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600], $sa['private_key']);
        $res = Outbound::send('POST', 'https://oauth2.googleapis.com/token', ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion]));
        $j = json_decode($res['body'], true);
        if ($res['status'] !== 200 || empty($j['access_token'])) return null;
        @file_put_contents($cache, json_encode(['token' => $j['access_token'], 'exp' => $now + (int)($j['expires_in'] ?? 3000)]));
        @chmod($cache, 0600);
        return $j['access_token'];
    }

    /** @return array{ok:bool,status:int,reason:string,json:mixed} */
    public static function api(string $method, string $path, ?array $body = null): array
    {
        $tok = self::accessToken();
        if (!$tok) return ['ok' => false, 'status' => 0, 'reason' => 'auth_failed', 'json' => null];
        $res = Outbound::send($method, self::API . $path,
            ['Authorization' => 'Bearer ' . $tok, 'Content-Type' => 'application/json'],
            $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $j = json_decode($res['body'], true);
        $reason = $res['error'] ?: (is_array($j) && isset($j['error']['message']) ? (string)$j['error']['message'] : '');
        return ['ok' => $res['status'] >= 200 && $res['status'] < 300, 'status' => $res['status'], 'reason' => $reason, 'json' => $j];
    }

    /** Create (or update) the pass class once. */
    public static function ensureClass(): array
    {
        $body = ['id' => self::classId(), 'callbackOptions' => ['url' => self::callbackUrl()]];
        $r = self::api('POST', '/genericClass', $body);
        if ($r['status'] === 409) $r = self::api('PATCH', '/genericClass/' . rawurlencode(self::classId()), ['callbackOptions' => $body['callbackOptions']]);
        return $r;
    }

    /** Refresh stamps / appointment on an already-saved object. 404 = patient has not saved it yet. */
    public static function patchObject(array $p, array $program): array
    {
        $o = self::objectFor($p, $program);
        $patch = ['header' => $o['header'], 'subheader' => $o['subheader'], 'textModulesData' => $o['textModulesData']];
        return self::api('PATCH', '/genericObject/' . rawurlencode($o['id']), $patch);
    }

    /** Message on the pass; Google shows it as a notification (subject to Google's own limits). */
    public static function addMessage(array $p, string $header, string $body): array
    {
        return self::api('POST', '/genericObject/' . rawurlencode(self::objectId($p)) . '/addMessage',
            ['message' => ['header' => $header, 'body' => $body, 'messageType' => 'TEXT']]);
    }

    /* ---------- callbacks (save / delete) ---------- */

    private static function spkiPem(string $b64): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split($b64, 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** Google's root signing keys, cached 6h. @return array list of ['keyValue'=>..., 'protocolVersion'=>..., 'keyExpiration'=>ms] */
    public static function rootKeys(): array
    {
        $cache = Config::$privateDir . '/storage/google-root-keys.json';
        if (is_file($cache) && filemtime($cache) > time() - 6 * 3600) {
            $j = json_decode((string)file_get_contents($cache), true);
            if (is_array($j['keys'] ?? null)) return $j['keys'];
        }
        $res = Outbound::send('GET', 'https://pay.google.com/gp/m/issuer/keys');
        $j = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($j['keys'] ?? null)) return [];
        @file_put_contents($cache, $res['body']); @chmod($cache, 0600);
        return $j['keys'];
    }

    /**
     * Verify an ECv2SigningOnly message (Google "Add and delete callbacks").
     * Returns the decoded message {classId, objectId, eventType, expTimeMillis, nonce} or null if it does not verify.
     */
    public static function verifyCallback(string $raw, array $rootKeys, string $recipientId): ?array
    {
        $env = json_decode($raw, true);
        if (!is_array($env) || ($env['protocolVersion'] ?? '') !== 'ECv2SigningOnly') return null;
        $sender = 'GooglePayPasses'; $proto = 'ECv2SigningOnly';
        $ik = $env['intermediateSigningKey'] ?? null;
        if (!is_array($ik) || !isset($ik['signedKey'], $ik['signatures'], $env['signature'], $env['signedMessage'])) return null;

        // 1) intermediate key must be signed by one of Google's root keys
        $keyBytes = Util::lengthValue($sender, $proto, (string)$ik['signedKey']);
        $ok = false;
        foreach ($rootKeys as $rk) {
            if (($rk['protocolVersion'] ?? '') !== $proto || (int)($rk['keyExpiration'] ?? 0) < Util::now()) continue;
            $pub = openssl_pkey_get_public(self::spkiPem((string)$rk['keyValue']));
            if (!$pub) continue;
            foreach ((array)$ik['signatures'] as $s) {
                $sig = base64_decode((string)$s, true);
                if ($sig !== false && openssl_verify($keyBytes, $sig, $pub, OPENSSL_ALGO_SHA256) === 1) { $ok = true; break 2; }
            }
        }
        if (!$ok) return null;
        $signedKey = json_decode((string)$ik['signedKey'], true);
        if (!is_array($signedKey) || (int)($signedKey['keyExpiration'] ?? 0) < Util::now()) return null;

        // 2) message must be signed by the intermediate key
        $pub = openssl_pkey_get_public(self::spkiPem((string)($signedKey['keyValue'] ?? '')));
        $sig = base64_decode((string)$env['signature'], true);
        if (!$pub || $sig === false) return null;
        $msgBytes = Util::lengthValue($sender, $recipientId, $proto, (string)$env['signedMessage']);
        if (openssl_verify($msgBytes, $sig, $pub, OPENSSL_ALGO_SHA256) !== 1) return null;

        // 3) message content + freshness
        $msg = json_decode((string)$env['signedMessage'], true);
        if (!is_array($msg) || (int)($msg['expTimeMillis'] ?? 0) < Util::now()) return null;
        return $msg;
    }
}
