<?php
/** Small helpers. No external dependencies. */
final class Util
{
    public static function now(): int { return (int)floor(microtime(true) * 1000); }

    /** URL-safe random string (n bytes of entropy). */
    public static function rand(int $bytes = 18): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

    /** Derived secret: never stored, never shown to staff. */
    public static function hmac(string $secret, string $context, string $data, int $len = 32): string
    {
        return substr(hash_hmac('sha256', $context . '|' . $data, $secret), 0, $len);
    }

    public static function latinDigits(string $s): string
    {
        $s = strtr($s, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        return strtr($s, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
    }

    /** Returns normalised phone or '' when invalid. */
    public static function normPhone(string $raw): string
    {
        $p = preg_replace('/[\s\-().]/u', '', self::latinDigits($raw));
        return preg_match('/^\+?\d{8,15}$/', $p) ? $p : '';
    }

    /** Compare numbers regardless of +20 / 0 prefix. */
    public static function phoneKey(string $p): string
    {
        return substr(preg_replace('/\D/', '', $p), -9);
    }

    public static function cleanText(string $s, int $max): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        $s = trim($s);
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }

    public static function firstName(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        return $parts[0] ?? '';
    }

    public static function clamp($v, int $lo, int $hi, int $default): int
    {
        if (!is_numeric($v)) return $default;
        return max($lo, min($hi, (int)floor((float)$v)));
    }

    public static function json($data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Length-prefixed concatenation used by Google's signed callbacks (4-byte little endian). */
    public static function lengthValue(string ...$parts): string
    {
        $out = '';
        foreach ($parts as $p) $out .= pack('V', strlen($p)) . $p;
        return $out;
    }
}
