<?php
/**
 * Configuration + readiness report.
 * Nothing is "faked": a platform that is not fully configured reports exactly what is missing
 * and every feature that depends on it stays off.
 */
final class Config
{
    /** @var array */
    private static $cfg = [];
    /** @var string */
    public static $privateDir = '';
    /** @var string */
    public static $publicDir = '';

    public static function load(string $privateDir, string $publicDir): void
    {
        self::$privateDir = rtrim($privateDir, '/\\');
        self::$publicDir = rtrim($publicDir, '/\\');
        $file = self::$privateDir . '/config.php';
        if (!is_file($file)) {
            throw new RuntimeException('ملف الإعدادات private/config.php مش موجود. انسخ config.sample.php إلى config.php وعدّله.');
        }
        $cfg = require $file;
        if (!is_array($cfg)) throw new RuntimeException('ملف config.php لازم يرجّع مصفوفة.');
        // Keys made by the /setup page (no file editing needed) take precedence over config.php.
        $sec = self::secretsFile();
        if (is_file($sec)) {
            $extra = require $sec;
            if (is_array($extra)) foreach (['admin_key', 'app_secret'] as $k) {
                if (isset($extra[$k]) && is_string($extra[$k]) && strlen($extra[$k]) >= 24) $cfg[$k] = $extra[$k];
            }
        }
        // Google settings saved from the admin page (no file editing needed).
        $gf = self::googleFile();
        if (is_file($gf)) {
            $g = require $gf;
            if (is_array($g) && !empty($g['issuer_id'])) {
                $cfg['google'] = array_merge(is_array($cfg['google'] ?? null) ? $cfg['google'] : [], [
                    'enabled' => true, 'issuer_id' => (string)$g['issuer_id'],
                ]);
                if (empty($cfg['google']['service_account_json'])) $cfg['google']['service_account_json'] = 'certs/google-service-account.json';
            }
        }
        self::$cfg = $cfg;
    }

    public static function googleFile(): string { return self::$privateDir . '/storage/google.php'; }

    public static function secretsFile(): string { return self::$privateDir . '/storage/secrets.php'; }

    /** Setup page is open only while the owner has created this empty file in the private folder (via cPanel). */
    public static function setupOpenFile(): string
    {
        foreach (['setup-open', 'setup-open.txt'] as $n) if (is_file(self::$privateDir . '/' . $n)) return self::$privateDir . '/' . $n;
        return '';
    }

    /** Test helper. */
    public static function set(array $cfg, string $privateDir, string $publicDir): void
    {
        self::$cfg = $cfg; self::$privateDir = rtrim($privateDir, '/\\'); self::$publicDir = rtrim($publicDir, '/\\');
    }

    public static function get(string $path, $default = null)
    {
        $v = self::$cfg;
        foreach (explode('.', $path) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) return $default;
            $v = $v[$k];
        }
        return $v;
    }

    /** Resolve a path from config relative to the private folder (absolute paths allowed). */
    public static function path(string $p): string
    {
        if ($p === '') return '';
        if ($p[0] === '/' || preg_match('/^[A-Za-z]:[\\\\\/]/', $p)) return $p;
        return self::$privateDir . '/' . $p;
    }

    /** https is required; plain http only for localhost testing with 'dev_allow_http' => true. */
    public static function httpsOk(): bool
    {
        $u = self::publicUrl();
        if (strpos($u, 'https://') === 0) return true;
        $host = (string)parse_url($u, PHP_URL_HOST);
        return (bool)self::get('dev_allow_http', false) && in_array($host, ['127.0.0.1', 'localhost'], true);
    }

    public static function publicUrl(): string { return rtrim((string)self::get('public_url', ''), '/'); }
    public static function origin(): string
    {
        $u = parse_url(self::publicUrl());
        return $u && isset($u['scheme'], $u['host']) ? $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') : '';
    }
    public static function basePath(): string
    {
        $p = parse_url(self::publicUrl(), PHP_URL_PATH);
        return is_string($p) ? rtrim($p, '/') : '';
    }

    public static function appleEnabled(): bool { return (bool)self::get('apple.enabled', false) && self::appleProblems() === []; }
    public static function googleEnabled(): bool { return (bool)self::get('google.enabled', false) && self::googleProblems() === []; }

    /** @return string[] human-readable (Arabic) list of what stops Apple from working. */
    public static function appleProblems(): array
    {
        $p = [];
        if (!self::get('apple.enabled', false)) return ['Apple Wallet مش مفعّل في config.php (apple.enabled).'];
        if (!extension_loaded('openssl')) $p[] = 'امتداد openssl غير متاح على الاستضافة.';
        if (!class_exists('ZipArchive')) $p[] = 'امتداد zip غير متاح على الاستضافة.';
        if (!self::get('apple.team_id')) $p[] = 'apple.team_id ناقص (Team ID من حساب Apple Developer).';
        if (!self::get('apple.pass_type_id')) $p[] = 'apple.pass_type_id ناقص.';
        if (!self::httpsOk()) $p[] = 'public_url لازم يبدأ بـ https:// (Apple بتشترط ده).';
        $wwdr = self::path((string)self::get('apple.wwdr_path', ''));
        if (!$wwdr || !is_file($wwdr)) $p[] = 'شهادة Apple WWDR (apple.wwdr_path) مش موجودة.';
        $p12 = self::path((string)self::get('apple.p12_path', ''));
        $cert = self::path((string)self::get('apple.cert_pem_path', ''));
        if (!(($p12 && is_file($p12)) || ($cert && is_file($cert)))) {
            $p[] = 'شهادة الـ Pass Type ID مش موجودة (apple.p12_path أو apple.cert_pem_path).';
        } elseif ($cert && is_file($cert)) {
            $key = self::path((string)self::get('apple.key_pem_path', '')) ?: $cert;
            $k = is_file($key) ? @openssl_pkey_get_private('file://' . $key, (string)self::get('apple.key_password', '')) : false;
            if (!$k) $p[] = 'مفتاح الشهادة (apple.key_pem_path) مش موجود أو مش مقروء.';
            elseif (!@openssl_x509_check_private_key((string)file_get_contents($cert), $k)) $p[] = 'شهادة Apple مش متطابقة مع المفتاح.';
        }
        if (!function_exists('curl_init')) $p[] = 'cURL غير متاح (لازم لإرسال الإشعارات).';
        elseif (!defined('CURL_HTTP_VERSION_2_0') || !(curl_version()['features'] & CURL_VERSION_HTTP2)) {
            $p[] = 'cURL على الاستضافة لا يدعم HTTP/2 (لازم لإشعارات Apple).';
        }
        return $p;
    }

    /** @return string[] */
    public static function googleProblems(): array
    {
        $p = [];
        if (!self::get('google.enabled', false)) return ['Google Wallet مش مفعّل في config.php (google.enabled).'];
        if (!extension_loaded('openssl')) $p[] = 'امتداد openssl غير متاح على الاستضافة.';
        if (!self::get('google.issuer_id')) $p[] = 'google.issuer_id ناقص (Issuer ID من Google Pay & Wallet Console).';
        $sa = self::path((string)self::get('google.service_account_json', ''));
        if (!$sa || !is_file($sa)) $p[] = 'ملف الـ Service Account (google.service_account_json) مش موجود.';
        if (!self::httpsOk()) $p[] = 'public_url لازم يبدأ بـ https://.';
        if (!function_exists('curl_init')) $p[] = 'cURL غير متاح.';
        return $p;
    }

    /** Checklist shown in the admin status panel. */
    public static function status(): array
    {
        $rows = [];
        $add = function (string $key, bool $ok, string $label, string $hint = '') use (&$rows) {
            $rows[] = ['key' => $key, 'ok' => $ok, 'label' => $label, 'hint' => $ok ? '' : $hint];
        };
        $add('admin_key', strlen((string)self::get('admin_key', '')) >= 24 && stripos((string)self::get('admin_key'), 'CHANGE') === false,
            'مفتاح الإدارة قوي', 'افتح صفحة /setup لتجهيز المفاتيح، أو غيّر admin_key في config.php لنص عشوائي طويل.');
        $add('app_secret', strlen((string)self::get('app_secret', '')) >= 24 && stripos((string)self::get('app_secret'), 'CHANGE') === false,
            'app_secret قوي', 'افتح صفحة /setup لتجهيز المفاتيح، أو غيّر app_secret في config.php.');
        $add('https', self::httpsOk(), 'الموقع على HTTPS', 'public_url لازم يبدأ بـ https://');
        $ap = self::appleProblems();
        $add('apple', $ap === [], 'Apple Wallet جاهز', implode(' ', $ap));
        $gp = self::googleProblems();
        $add('google', $gp === [], 'Google Wallet جاهز', implode(' ', $gp));
        return $rows;
    }
}
