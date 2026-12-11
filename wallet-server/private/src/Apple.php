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
