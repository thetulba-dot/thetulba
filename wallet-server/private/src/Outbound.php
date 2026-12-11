<?php
/**
 * The ONLY place that talks to Apple / Google over the network.
 *  - tests replace Outbound::$handler to assert the exact request shape;
 *  - if the hosting cannot reach Apple (see hosting-check.php), swap this one function for a provider.
 */
final class Outbound
{
    /** @var callable|null  fn(array $request): array */
    public static $handler = null;

    /**
     * @param array $opt  http2 (bool), cert (path), key (path), form (bool, body is array form-encoded)
     * @return array{status:int, body:string, error:?string}
     */
    public static function send(string $method, string $url, array $headers = [], ?string $body = null, array $opt = []): array
    {
        $req = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'opt' => $opt];
        if (self::$handler !== null) return call_user_func(self::$handler, $req);
        return self::curl($req);
    }

    private static function curl(array $r): array
    {
        if (!function_exists('curl_init')) return ['status' => 0, 'body' => '', 'error' => 'curl_unavailable'];
        $host = parse_url($r['url'], PHP_URL_HOST);
        $allowed = ['api.push.apple.com', 'api.sandbox.push.apple.com', 'walletobjects.googleapis.com', 'oauth2.googleapis.com', 'pay.google.com'];
        if (!in_array($host, $allowed, true)) return ['status' => 0, 'body' => '', 'error' => 'host_not_allowed'];
        $ch = curl_init($r['url']);
        $h = [];
        foreach ($r['headers'] as $k => $v) $h[] = $k . ': ' . $v;
        $o = [
            CURLOPT_CUSTOMREQUEST => $r['method'], CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'wallet-server/1.0',
        ];
        if ($r['body'] !== null) $o[CURLOPT_POSTFIELDS] = $r['body'];
        if (!empty($r['opt']['http2']) && defined('CURL_HTTP_VERSION_2_0')) $o[CURLOPT_HTTP_VERSION] = CURL_HTTP_VERSION_2_0;
        if (!empty($r['opt']['cert'])) $o[CURLOPT_SSLCERT] = $r['opt']['cert'];
        if (!empty($r['opt']['key'])) $o[CURLOPT_SSLKEY] = $r['opt']['key'];
        curl_setopt_array($ch, $o);
        $res = curl_exec($ch);
        $err = curl_errno($ch) ? 'curl_' . curl_errno($ch) . ': ' . curl_error($ch) : null;
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => is_string($res) ? $res : '', 'error' => $err];
    }
}
