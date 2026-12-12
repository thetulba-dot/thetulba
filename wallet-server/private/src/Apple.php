<?php
/**
 * Apple Wallet: .pkpass building + PKCS#7 signing + update push.
 * Signing follows Apple's "Building a Pass" steps (manifest of SHA-1 hashes, detached PKCS#7 signature,
 * zip) and the same openssl_pkcs7_sign approach used by the established PHP-PKPass library.
 */
final class Apple
{
    /** Authentication token for a pass: derived, never stored, differs from install link and barcode. */
    public static function authToken(string $serial): string
    {
        return Util::hmac((string)Config::get('app_secret'), 'apple-auth', $serial, 32);
    }

    public static function webServiceUrl(): string { return Config::publicUrl() . '/apple'; }
    public static function passTypeId(): string { return (string)Config::get('apple.pass_type_id'); }

    /** pass.json as an array. */
    public static function passJson(array $p, array $program): array
    {
        $clinic = (string)Config::get('clinic_name', 'العيادة');
        $reward = (int)$p['stamps'] >= (int)$program['rewardAt'];
        $secondary = [[
            'key' => 'reward', 'label' => $reward ? 'المكافأة جاهزة' : 'المكافأة',
            'value' => (string)$program['rewardText'],
        ]];
        // One-time gift for finishing treatment. Deliberately no changeMessage and a neutral label:
        // nothing about treatment ever reaches the lock screen.
        if (($p['completion_status'] ?? 'none') === 'ready') {
            $secondary[] = ['key' => 'gift', 'label' => 'هدية خاصة جاهزة', 'value' => (string)($program['completionRewardText'] ?? '')];
        }
        $pass = [
            'formatVersion' => 1,
            'passTypeIdentifier' => self::passTypeId(),
            'teamIdentifier' => (string)Config::get('apple.team_id'),
            'serialNumber' => $p['serial'],
            'organizationName' => $clinic,
            'description' => 'كارت مريض ' . $clinic,
            'logoText' => $clinic,
            'webServiceURL' => self::webServiceUrl(),
            'authenticationToken' => self::authToken($p['serial']),
            'sharingProhibited' => true,
            'backgroundColor' => 'rgb(15,107,99)',
            'foregroundColor' => 'rgb(255,255,255)',
            'labelColor' => 'rgb(214,235,231)',
            'barcodes' => [[
                'format' => 'PKBarcodeFormatQR', 'message' => $p['card_code'], 'messageEncoding' => 'iso-8859-1',
            ]],
            'storeCard' => [
                'headerFields' => [[
                    'key' => 'stamps', 'label' => 'الأختام',
                    'value' => $p['stamps'] . '/' . $program['rewardAt'],
                    'changeMessage' => 'رصيد أختامك الآن %@',
                ]],
                'primaryFields' => [['key' => 'name', 'label' => 'المريض', 'value' => Util::firstName($p['name'])]],
                'secondaryFields' => $secondary,
                'backFields' => [
                    // Changing the value of this field is what makes iOS show the notification.
                    ['key' => 'message', 'label' => 'آخر رسالة من العيادة', 'value' => (string)$p['message'], 'changeMessage' => '%@'],
                    ['key' => 'contact', 'label' => 'تواصل معنا', 'value' => (string)Config::get('clinic_phone', '')],
                    ['key' => 'terms', 'label' => 'شروط البرنامج',
                        'value' => $program['stampsPerVisit'] . ' ختم لكل زيارة. ' . $program['rewardAt'] . ' أختام = ' . $program['rewardText'] . '.'],
                ],
            ],
        ];
        if (!empty($p['next_appt_at'])) {
            $iso = gmdate('c', (int)floor($p['next_appt_at'] / 1000));
            $pass['storeCard']['auxiliaryFields'] = [[
                'key' => 'appt', 'label' => 'موعدك القادم', 'value' => $iso,
                'dateStyle' => 'PKDateStyleMedium', 'timeStyle' => 'PKDateStyleShort',
                'changeMessage' => 'موعدك القادم: %@',
            ]];
            if ($p['next_appt_at'] > Util::now()) $pass['relevantDate'] = $iso;
        }
        return $pass;
    }

    /** @return string zip bytes (.pkpass) */
    public static function buildPkpass(array $p, array $program): string
    {
        $json = json_encode(self::passJson($p, $program), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $files = ['pass.json' => $json];
        $assets = Config::$publicDir . '/assets/';
        $map = ['icon.png' => 'icon.png', 'icon@2x.png' => 'icon@2x.png', 'icon@3x.png' => 'icon@3x.png',
            'logo.png' => 'logo-pass.png', 'logo@2x.png' => 'logo-pass@2x.png', 'logo@3x.png' => 'logo-pass@3x.png'];
        foreach ($map as $inZip => $file) {
            $c = @file_get_contents($assets . $file);
            if ($c === false) { if ($inZip === 'icon.png') throw new RuntimeException('icon.png ناقص'); continue; }
            $files[$inZip] = $c;
        }
        $manifest = [];
        foreach ($files as $name => $content) $manifest[$name] = sha1($content);
        $manifestJson = json_encode((object)$manifest, JSON_UNESCAPED_SLASHES);
        $signature = self::sign($manifestJson);

        $tmp = tempnam(self::tmpDir(), 'pkpass');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('تعذّر إنشاء ملف zip');
        $zip->addFromString('signature', $signature);
        $zip->addFromString('manifest.json', $manifestJson);
        foreach ($files as $name => $content) $zip->addFromString($name, $content);
        $zip->close();
        $bytes = file_get_contents($tmp);
        @unlink($tmp);
        if ($bytes === false || $bytes === '') throw new RuntimeException('ملف pkpass فاضي');
        return $bytes;
    }

    private static function tmpDir(): string
    {
        $d = Config::$privateDir . '/storage/tmp';
        if (!is_dir($d)) @mkdir($d, 0700, true);
        return $d;
    }

    /* ================= certificate setup from the admin page (no Mac needed) =================
       The private key is created on the server and never leaves it: only the certificate request does. */
    public static function setupPaths(): array
    {
        return [
            'key' => Config::path((string)(Config::get('apple.key_pem_path') ?: 'certs/pass-key.pem')),
            'cert' => Config::path((string)(Config::get('apple.cert_pem_path') ?: 'certs/pass-cert.pem')),
            'wwdr' => Config::path((string)(Config::get('apple.wwdr_path') ?: 'certs/wwdr.pem')),
        ];
    }
    private static function writeAtomic(string $path, string $data): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
        $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) { @unlink($tmp); return false; }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
        return true;
    }
    /** Create the key once (never overwritten through the API) and return a certificate request for it. */
    public static function csr(): array
    {
        if (!extension_loaded('openssl')) return ['ok' => false, 'error' => 'امتداد openssl غير متاح على الاستضافة.'];
        $p = self::setupPaths(); $created = false;
        if (!is_file($p['key'])) {
            $dir = dirname($p['key']);
            if (!is_dir($dir)) @mkdir($dir, 0700, true);
            if (!is_writable($dir)) return ['ok' => false, 'error' => 'فولدر certs مش قابل للكتابة على الاستضافة.'];
            $k = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $pem = '';
            if (!$k || !@openssl_pkey_export($k, $pem)) { while (openssl_error_string() !== false); return ['ok' => false, 'error' => 'الاستضافة رفضت إنشاء المفتاح (إعدادات openssl). جرّب الخطة البديلة في README.']; }
            $fh = @fopen($p['key'], 'x');                        // exclusive: never replace an existing key
            if (!$fh) return ['ok' => false, 'error' => 'تعذّر حفظ المفتاح.'];
            fwrite($fh, $pem); fclose($fh); @chmod($p['key'], 0600); $created = true;
        }
        $key = @openssl_pkey_get_private('file://' . $p['key'], (string)Config::get('apple.key_password', ''));
        if (!$key) return ['ok' => false, 'error' => 'تعذّر قراءة المفتاح الموجود.'];
        // ASCII-only subject (Apple ignores it; the clinic name is Arabic)
        $csr = @openssl_csr_new(['commonName' => 'Wallet Pass Type ID', 'countryName' => 'EG'], $key, ['digest_alg' => 'sha256']);
        $out = '';
        if (!$csr || !@openssl_csr_export($csr, $out)) { while (openssl_error_string() !== false); return ['ok' => false, 'error' => 'الاستضافة رفضت إنشاء طلب الشهادة (إعدادات openssl).']; }
        return ['ok' => true, 'csr' => $out, 'created' => $created];
    }
    private static function toPem(string $bytes): ?string
    {
        if (strpos($bytes, '-----BEGIN CERTIFICATE-----') !== false) {
            if (!preg_match('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $bytes, $m)) return null;
            $pem = $m[0] . "\n";
        } else {
            $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($bytes), 64, "\n") . "-----END CERTIFICATE-----\n";
        }
        return @openssl_x509_read($pem) ? $pem : null;
    }
    /** Install the .cer Apple issued ('pass') or Apple's intermediate ('wwdr'). Nothing is written unless every check passes. */
    public static function installCert(string $kind, string $bytes): array
    {
        if (!in_array($kind, ['pass', 'wwdr'], true)) return ['ok' => false, 'error' => 'نوع الشهادة غير معروف.'];
        if ($bytes === '' || strlen($bytes) > 20000) return ['ok' => false, 'error' => 'الملف فاضي أو كبير جدًا على إنه شهادة.'];
        $pem = self::toPem($bytes);
        if ($pem === null) return ['ok' => false, 'error' => 'الملف ده مش شهادة (.cer).'];
        $info = openssl_x509_parse($pem) ?: [];
        if ((int)($info['validTo_time_t'] ?? 0) < time()) return ['ok' => false, 'error' => 'الشهادة منتهية الصلاحية.'];
        $p = self::setupPaths();
        if ($kind === 'pass') {
            if (!is_file($p['key'])) return ['ok' => false, 'error' => 'لازم تعمل طلب الشهادة الأول (الخطوة 1).'];
            $key = @openssl_pkey_get_private('file://' . $p['key'], (string)Config::get('apple.key_password', ''));
            if (!$key || !@openssl_x509_check_private_key($pem, $key)) return ['ok' => false, 'error' => 'الشهادة دي مش معمولة بطلب الشهادة اللي على السيرفر. نزّل طلب الشهادة من هنا وارفعه لـ Apple تاني.'];
            // a stored WWDR that did not issue this cert is stale: drop it after the cert is saved
            $dropWwdr = is_file($p['wwdr']) && @openssl_x509_verify($pem, (string)file_get_contents($p['wwdr'])) !== 1;
        } else {
            if (!is_file($p['cert'])) return ['ok' => false, 'error' => 'ارفع شهادة الـ Pass Type ID الأول (الخطوة 3).'];
            $pub = @openssl_pkey_get_public($pem);
            if (!$pub || @openssl_x509_verify((string)file_get_contents($p['cert']), $pub) !== 1) return ['ok' => false, 'error' => 'دي مش شهادة Apple WWDR اللي أصدرت شهادتك. نزّل Worldwide Developer Relations - G4.'];
        }
        if (!self::writeAtomic($kind === 'pass' ? $p['cert'] : $p['wwdr'], $pem)) return ['ok' => false, 'error' => 'تعذّر حفظ الملف (فولدر certs مش قابل للكتابة).'];
        if (!empty($dropWwdr)) @unlink($p['wwdr']);
        return ['ok' => true, 'setup' => self::setupStatus()];
    }
    /** Pass Type ID / Team ID as written in the installed cert (field layout from Apple's certs; shown, never trusted blindly). */
    public static function certIdentity(): ?array
    {
        $f = self::setupPaths()['cert'];
        if (!is_file($f)) return null;
        $i = @openssl_x509_parse((string)file_get_contents($f));
        if (!$i) return null;
        $s = $i['subject'] ?? [];
        $pt = (string)($s['UID'] ?? '');
        if ($pt === '' && preg_match('/Pass Type ID:\s*(\S+)/', (string)($s['CN'] ?? ''), $m)) $pt = $m[1];
        $ou = $s['OU'] ?? ''; if (is_array($ou)) $ou = (string)reset($ou);
        return ['passTypeId' => $pt ?: null, 'teamId' => $ou ?: null, 'validTo' => (int)($i['validTo_time_t'] ?? 0) * 1000];
    }
    public static function setupStatus(): array
    {
        $p = self::setupPaths();
        $keyOk = is_file($p['key']); $certOk = is_file($p['cert']); $wwdrOk = is_file($p['wwdr']);
        $match = false; $issued = false;
        if ($keyOk && $certOk) {
            $k = @openssl_pkey_get_private('file://' . $p['key'], (string)Config::get('apple.key_password', ''));
            $match = $k && @openssl_x509_check_private_key((string)file_get_contents($p['cert']), $k);
        }
        if ($certOk && $wwdrOk) {
            $pub = @openssl_pkey_get_public((string)file_get_contents($p['wwdr']));
            $issued = $pub && @openssl_x509_verify((string)file_get_contents($p['cert']), $pub) === 1;
        }
        $id = self::certIdentity();
        $cfgPt = (string)Config::get('apple.pass_type_id', ''); $cfgTeam = (string)Config::get('apple.team_id', '');
        return [
            'certsWritable' => is_dir(dirname($p['key'])) ? is_writable(dirname($p['key'])) : is_writable(Config::$privateDir),
            'keyExists' => $keyOk, 'certExists' => $certOk, 'certMatchesKey' => (bool)$match, 'wwdrExists' => $wwdrOk, 'wwdrIssuedCert' => (bool)$issued,
            'certIdentity' => $id, 'config' => ['passTypeId' => $cfgPt, 'teamId' => $cfgTeam, 'usesPem' => (string)Config::get('apple.cert_pem_path', '') !== ''],
            'mismatch' => $id ? array_values(array_filter([
                ($id['passTypeId'] && $cfgPt !== $id['passTypeId']) ? 'pass_type_id' : null,
                ($id['teamId'] && $cfgTeam !== $id['teamId']) ? 'team_id' : null])) : [],
        ];
    }

    /** Make sure PEM files exist for signing and for APNs client-cert auth. @return array{0:string,1:string,2:string} */
    public static function pems(): array
    {
        $certPem = Config::path((string)Config::get('apple.cert_pem_path', ''));
        if ($certPem && is_file($certPem)) {
            return [$certPem, Config::path((string)Config::get('apple.key_pem_path', '')) ?: $certPem, (string)Config::get('apple.key_password', '')];
        }
        $p12 = Config::path((string)Config::get('apple.p12_path', ''));
        $dir = Config::$privateDir . '/storage';
        $outCert = $dir . '/apple-cert.pem'; $outKey = $dir . '/apple-key.pem';
        if (is_file($outCert) && is_file($outKey) && filemtime($outCert) >= filemtime($p12)) return [$outCert, $outKey, ''];
        $bin = file_get_contents($p12);
        $certs = [];
        if ($bin === false || !openssl_pkcs12_read($bin, $certs, (string)Config::get('apple.p12_password', ''))) {
            throw new RuntimeException('تعذّر قراءة شهادة p12. تأكد من كلمة السر. لو الشهادة قديمة التشفير حوّلها إلى PEM (شوف README).');
        }
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        file_put_contents($outCert, $certs['cert']); chmod($outCert, 0600);
        file_put_contents($outKey, $certs['pkey']); chmod($outKey, 0600);
        return [$outCert, $outKey, ''];
    }

    /** Detached PKCS#7 signature (DER) of the manifest. */
    public static function sign(string $manifestJson): string
    {
        [$cert, $key, $keyPass] = self::pems();
        $wwdr = Config::path((string)Config::get('apple.wwdr_path'));
        $mf = tempnam(self::tmpDir(), 'mf'); $sg = tempnam(self::tmpDir(), 'sg');
        file_put_contents($mf, $manifestJson);
        try {
            $ok = openssl_pkcs7_sign($mf, $sg, 'file://' . $cert, ['file://' . $key, $keyPass], [], PKCS7_BINARY | PKCS7_DETACHED, $wwdr);
            if (!$ok) throw new RuntimeException('فشل توقيع الكارت: ' . (openssl_error_string() ?: ''));
            $smime = file_get_contents($sg);
        } finally { @unlink($mf); @unlink($sg); }
        if (!preg_match('/filename="smime\.p7s"\r?\n\r?\n(.*?)\r?\n------/s', (string)$smime, $m)) {
            throw new RuntimeException('صيغة التوقيع غير متوقعة');
        }
        $der = base64_decode(trim($m[1]), true);
        if ($der === false || $der === '') throw new RuntimeException('التوقيع فاضي');
        return $der;
    }

    /** One APNs request (empty payload). Wallet then calls our web service for the changed pass. */
    public static function push(string $pushToken): array
    {
        if (!preg_match('/^[0-9a-fA-F]{32,200}$/', $pushToken)) return ['ok' => false, 'status' => 0, 'reason' => 'bad_token'];
        [$cert, $key] = self::pems();
        $host = (string)Config::get('apple.apns_host', 'api.push.apple.com');
        $res = Outbound::send('POST', 'https://' . $host . '/3/device/' . $pushToken,
            ['apns-topic' => self::passTypeId(), 'content-type' => 'application/json'], '{}',
            ['http2' => true, 'cert' => $cert, 'key' => $key]);
        $reason = '';
        if ($res['body'] !== '') { $j = json_decode($res['body'], true); $reason = is_array($j) ? (string)($j['reason'] ?? '') : ''; }
        if ($res['error']) $reason = $res['error'];
        return ['ok' => $res['status'] === 200, 'status' => $res['status'], 'reason' => $reason];
    }

    /** Push to every device registered for a serial. @return array{configured:bool,registered:int,pushed:int,failed:array} */
    public static function pushSerial(Db $db, string $serial): array
    {
        if (!Config::appleEnabled()) return ['configured' => false, 'registered' => 0, 'pushed' => 0, 'failed' => []];
        $regs = $db->registrationsFor($serial);
        $out = ['configured' => true, 'registered' => count($regs), 'pushed' => 0, 'failed' => []];
        foreach ($regs as $r) {
            try { $res = self::push($r['push_token']); } catch (Throwable $e) { $res = ['ok' => false, 'status' => 0, 'reason' => 'exception']; }
            if ($res['ok']) { $out['pushed']++; continue; }
            $out['failed'][] = $res['reason'] ?: ('http_' . $res['status']);
            // Apple says the token is dead: stop sending to it.
            if ($res['status'] === 410 || in_array($res['reason'], ['BadDeviceToken', 'Unregistered', 'DeviceTokenNotForTopic'], true)) {
                $db->removeRegistrationToken($r['push_token']);
            }
        }
        return $out;
    }
}
