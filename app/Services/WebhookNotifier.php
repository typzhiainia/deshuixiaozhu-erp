<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class WebhookNotifier
{
    public static function validateUrl(string $url): ?string
    {
        [$error] = self::inspectUrl($url);
        return $error;
    }

    /**
     * @return array{0:?string,1:list<string>}
     */
    private static function inspectUrl(string $url): array
    {
        $trimmed = trim($url);
        if ($trimmed === '' || !filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return ['Webhook 地址未配置或格式不正确（需以 http:// 或 https:// 开头）。', []];
        }
        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($trimmed, PHP_URL_HOST));
        $port = parse_url($trimmed, PHP_URL_PORT);
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return ['Webhook 地址仅支持 http:// 或 https:// 协议。', []];
        }
        if ($port !== null && !in_array((int) $port, [80, 443], true)) {
            return ['Webhook 地址仅支持标准 HTTP/HTTPS 端口（80 / 443）。', []];
        }
        $host = trim($host, '[]');
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return ['Webhook 地址禁止指向本机或内网域名。', []];
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!self::isPublicIp($host)) {
                return ['Webhook 地址禁止指向私网、回环或保留 IP。', []];
            }
            return [null, [$host]];
        }
        $ips = [];
        $resolved = @gethostbynamel($host);
        if (is_array($resolved)) {
            foreach ($resolved as $ip) {
                if (!self::isPublicIp($ip)) {
                    return ['Webhook 目标域名解析到内网或保留地址，已拒绝发送。', []];
                }
                $ips[] = $ip;
            }
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    $ip6 = (string) ($rec['ipv6'] ?? '');
                    if ($ip6 !== '') {
                        if (!self::isPublicIp($ip6)) {
                            return ['Webhook 目标域名解析到内网或保留 IPv6 地址，已拒绝发送。', []];
                        }
                        $ips[] = $ip6;
                    }
                }
            }
        }
        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            return ['Webhook 目标域名无法解析为公网 IP，已拒绝发送。', []];
        }
        return [null, $ips];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        // Unwrap IPv4-mapped IPv6 (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:1)
        if (str_contains($ip, ':')) {
            $bin = @inet_pton($ip);
            if ($bin === false || strlen($bin) !== 16) {
                return false;
            }
            if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                $v4 = inet_ntop(substr($bin, 12, 4));
                return is_string($v4) && self::isPublicIp($v4);
            }
            if (substr($bin, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00") {
                return false;
            }
            $firstByte = ord($bin[0]);
            // Block fc00::/7 (ULA), fe80::/10 (link-local), ff00::/8 (multicast)
            if (($firstByte & 0xfe) === 0xfc || ($firstByte === 0xfe && (ord($bin[1]) & 0xc0) === 0x80) || $firstByte === 0xff) {
                return false;
            }
        } else {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }
            // Explicitly block RFC 6598 CGNAT (100.64.0.0/10) and benchmarking (198.18.0.0/15)
            $u = $long & 0xffffffff;
            if (($u >= 0x64400000 && $u <= 0x647fffff) || ($u >= 0xc6120000 && $u <= 0xc613ffff)) {
                return false;
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public static function send(string $text, ?string $overrideUrl = null): array
    {
        $url = trim((string) ($overrideUrl ?? SystemSettings::get('webhook_url')));
        [$err, $ips] = self::inspectUrl($url);
        if ($err) {
            return ['ok' => false, 'status' => null, 'error' => $err];
        }

        $payload = self::formatPayload($url, $text);
        $options = [];
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80));
        if ($ips && !filter_var($host, FILTER_VALIDATE_IP) && defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ips[0]}"]];
        }

        try {
            $response = Http::withoutRedirecting()->withOptions($options)->timeout(5)->asJson()->post($url, $payload);
            if ($response->successful()) {
                return ['ok' => true, 'status' => $response->status(), 'error' => null];
            }
            return ['ok' => false, 'status' => $response->status(), 'error' => '接口返回 HTTP '.$response->status()];
        } catch (Throwable $e) {
            report($e);
            return ['ok' => false, 'status' => null, 'error' => '发送失败，请检查 Webhook 地址与服务器网络连通性。'];
        }
    }

    public static function formatPayload(string $url, string $text): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (str_contains($host, 'feishu.cn') || str_contains($host, 'larksuite.com')) {
            return ['msg_type' => 'text', 'content' => ['text' => $text]];
        }
        if (str_contains($host, 'dingtalk.com') || str_contains($host, 'qyapi.weixin.qq.com')) {
            return ['msgtype' => 'text', 'text' => ['content' => $text]];
        }
        return ['text' => $text, 'content' => $text];
    }
}
