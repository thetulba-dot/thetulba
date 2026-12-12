<?php
/**
 * Hosting readiness check for Apple/Google Wallet passes.
 * Upload to your site, open it once in the browser, then DELETE IT.
 * It prints only yes/no capability results — no paths, no phpinfo, no secrets.
 */
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$rows = [];
function row(&$rows, $name, $ok, $note = '', $needed = true) {
    $rows[] = [$name, $ok, $note, $needed];
}

// 1. PHP version
row($rows, 'إصدار PHP 8.0 أو أحدث', version_compare(PHP_VERSION, '8.0.0', '>='), 'الإصدار: ' . PHP_VERSION);

// 2. Extensions
foreach (['openssl' => 'توقيع الكروت ومفاتيح Google', 'zip' => 'تجميع ملف .pkpass', 'curl' => 'الاتصال بـ Apple و Google', 'json' => '', 'mbstring' => ''] as $ext => $why) {
    row($rows, "extension: $ext", extension_loaded($ext), $why);
}
row($rows, 'قاعدة بيانات (PDO MySQL أو SQLite)', extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite'), 'لتخزين المرضى وتسجيلات الأجهزة');

// 3. Can we actually sign? (RS256 for Google, PKCS7 for Apple)
$signOk = false; $signNote = '';
if (extension_loaded('openssl')) {
    try {
        $key = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key) {
            $sig = '';
            $signOk = openssl_sign('test', $sig, $key, OPENSSL_ALGO_SHA256) && function_exists('openssl_pkcs7_sign');
        } else { $signNote = 'تعذّر إنشاء مفتاح تجريبي (قد تكون إعدادات openssl ناقصة)'; }
    } catch (Throwable $e) { $signNote = 'خطأ أثناء التجربة'; }
}
row($rows, 'التوقيع الرقمي يعمل فعليًا', $signOk, $signNote);

// 4. HTTP/2 support in cURL (required for Apple push)
$h2 = false;
if (function_exists('curl_version') && defined('CURL_VERSION_HTTP2')) {
    $h2 = (bool)(curl_version()['features'] & CURL_VERSION_HTTP2);
}
row($rows, 'cURL يدعم HTTP/2', $h2, 'مطلوب لإرسال الإشعارات عبر Apple (APNs)');

// 5. Outbound connections
function probe($url) {
    if (!function_exists('curl_init')) return [false, 'cURL غير متاح'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_HTTP_VERSION => defined('CURL_HTTP_VERSION_2_0') ? CURL_HTTP_VERSION_2_0 : 0,
        CURLOPT_USERAGENT => 'hosting-check',
    ]);
    curl_exec($ch);
    $errno = curl_errno($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ver = defined('CURLINFO_HTTP_VERSION') ? curl_getinfo($ch, CURLINFO_HTTP_VERSION) : 0;
    curl_close($ch);
    $connected = ($errno === 0 || $code > 0);
    $vname = ($ver == 3 ? 'HTTP/2' : ($ver == 2 ? 'HTTP/1.1' : ($ver ? 'HTTP/1.0' : '—')));
    return [$connected, $connected ? "اتصل ({$vname}، كود {$code})" : "فشل الاتصال (curl خطأ {$errno})"];
}
foreach (['https://api.push.apple.com/' => 'سيرفر إشعارات Apple', 'https://oauth2.googleapis.com/token' => 'تسجيل دخول Google', 'https://walletobjects.googleapis.com/' => 'Google Wallet API'] as $u => $why) {
    [$ok, $note] = probe($u);
    row($rows, 'اتصال خارجي: ' . parse_url($u, PHP_URL_HOST), $ok, $note . ' — ' . $why);
}

// 6. Environment
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
row($rows, 'الصفحة مفتوحة عبر HTTPS', $https, 'Apple تشترط HTTPS على رابط الخدمة');
row($rows, 'مجلد الموقع قابل للكتابة', is_writable(__DIR__), 'لحفظ ملفات مؤقتة (الشهادات تُحفظ خارج المجلد العام)', false);
row($rows, 'max_execution_time', true, ini_get('max_execution_time') . ' ثانية', false);
row($rows, 'memory_limit', true, ini_get('memory_limit'), false);
$rewrite = function_exists('apache_get_modules') ? in_array('mod_rewrite', apache_get_modules(), true) : null;
row($rows, 'mod_rewrite (روابط /v1/... و /w/...)', $rewrite === null ? true : $rewrite, $rewrite === null ? 'مش قادر أتأكد من هنا — بنجرّبه عند الربط' : '', false);

// 7. Wallet package layout (when this file sits in public_html/wallet next to the uploaded package)
$home = dirname(__DIR__, 2);
row($rows, 'فولدر wallet-private موجود برّه الموقع العام', is_dir($home . '/wallet-private'), 'لازم يكون جنب public_html مش جواه (بعد فك ملف الـ zip)', false);
row($rows, 'فولدر wallet-private/storage قابل للكتابة', is_writable($home . '/wallet-private/storage'), 'قاعدة البيانات بتتحفظ فيه', false);
row($rows, 'فولدر wallet-private/certs قابل للكتابة', is_writable($home . '/wallet-private/certs'), 'الشهادات بتتحفظ فيه', false);
row($rows, 'اسم فولدر الموقع العام public_html', basename((string)realpath($_SERVER['DOCUMENT_ROOT'] ?? '')) === 'public_html', 'لو "لا" قولّي اسمه إيه', false);

$bad = array_filter($rows, fn($r) => $r[3] && !$r[1]);
// two random strings to paste into config.php (admin_key, app_secret). Shown only on this page, never stored.
$rand = fn() => rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
$k1 = $rand(); $k2 = $rand();
?><!DOCTYPE html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>فحص الاستضافة</title>
<style>body{font:16px/1.6 "Segoe UI",Tahoma,sans-serif;max-width:760px;margin:24px auto;padding:0 16px;color:#1c2b2d}
table{width:100%;border-collapse:collapse}td{padding:8px;border-bottom:1px solid #d3dfdc;vertical-align:top}
.ok{color:#0f6b63;font-weight:700}.no{color:#b8442f;font-weight:700}.n{color:#51666a;font-size:14px}
.box{padding:12px;border-radius:8px;margin:16px 0}.g{background:#d6ebe7}.r{background:#f7ddd6}.w{background:#fbeccb}</style></head>
<body>
<h1>فحص الاستضافة لكروت Wallet</h1>
<div class="box w"><b>مهم:</b> احذف الملف ده من الاستضافة بعد ما تنسخ النتيجة.</div>
<div class="box <?= $bad ? 'r' : 'g' ?>"><?= $bad ? 'في ' . count($bad) . ' بند ناقص من الأساسيات.' : 'كل الأساسيات متوفرة.' ?></div>
<table>
<?php foreach ($rows as [$name, $ok, $note, $needed]): ?>
<tr><td><?= htmlspecialchars($name) ?><?= $needed ? '' : ' <span class="n">(اختياري)</span>' ?></td>
<td class="<?= $ok ? 'ok' : 'no' ?>"><?= $ok ? 'نعم' : 'لا' ?></td>
<td class="n"><?= htmlspecialchars($note) ?></td></tr>
<?php endforeach; ?>
</table>
<p class="n">صوّر الجدول ده وابعته (هو نعم/لا بس، مفيهوش أسرار).</p>
<div class="box w"><b>نصّين عشوائيين لملف config.php</b> (ما تبعتهمش لحد):<br>
admin_key: <code dir="ltr" style="user-select:all;word-break:break-all"><?= $k1 ?></code><br>
app_secret: <code dir="ltr" style="user-select:all;word-break:break-all"><?= $k2 ?></code><br>
<span class="n">انسخهم في ملاحظة على موبايلك قبل ما تقفل الصفحة. كل ما تفتحها بيطلع نصّين جداد.</span></div>
</body></html>
