<?php
/**
 * Front controller. Upload the `public` folder contents to your web folder (e.g. public_html/wallet).
 * The `private` folder must live OUTSIDE the web root; tell this file where via private-path.php.
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');

function wallet_fail(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
        . '<body dir="rtl" style="font:17px/1.7 Segoe UI,Tahoma,sans-serif;max-width:560px;margin:40px auto;padding:0 16px">'
        . '<h2>الخدمة غير جاهزة</h2><p>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p>';
    exit;
}

$privateFile = __DIR__ . '/private-path.php';
$private = is_file($privateFile) ? require $privateFile : __DIR__ . '/../private';
$priv = is_string($private) ? realpath($private) : false;
if ($priv === false || !is_dir($priv)) wallet_fail(503, 'مجلد private مش موجود. اضبط مساره في الملف private-path.php.');

// Refuse to run when secrets would be reachable from the web.
$doc = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
if ($doc !== false && ($priv === $doc || strpos($priv . DIRECTORY_SEPARATOR, $doc . DIRECTORY_SEPARATOR) === 0)) {
    wallet_fail(503, 'مجلد private موجود جوّه مجلد الموقع العام، وده معناه إن الإعدادات والشهادات ممكن تتفتح من المتصفح. انقله خارج public_html (مثلًا بجانبه) وعدّل private-path.php.');
}

foreach (['Util', 'Config', 'Db', 'Outbound', 'Apple', 'Google', 'Service', 'Routes'] as $f) require_once $priv . '/src/' . $f . '.php';

try {
    Config::load($priv, __DIR__);
    Routes::dispatch(Db::connect(), $_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
} catch (Throwable $e) {
    if (class_exists('Config') && Config::$privateDir) Routes::logError($e);
    wallet_fail(500, $e instanceof RuntimeException ? $e->getMessage() : 'حصل خطأ داخلي.');
}
