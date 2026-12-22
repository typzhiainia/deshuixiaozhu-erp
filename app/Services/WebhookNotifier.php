<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class WebhookNotifier
{
    public static function validateUrl(string $url): ?string
    {
        $trimmed = trim($url);
        if ($trimmed === '' || !filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return 'Webhook 地址未配置或格式不正确（需以 http:// 或 https:// 开头）。';
        }
        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($trimmed, PHP_URL_HOST));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return 'Webhook 地址仅支持 http:// 或 https:// 协议。';
        }
        $host = trim($host, '[]');
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'Webhook 地址禁止指向本机或内网域名。';
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'Webhook 地址禁止指向私网、回环或保留 IP。';
            }
            return null;
        }
        $resolved = @gethostbynamel($host);
        if (is_array($resolved)) {
            foreach ($resolved as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return 'Webhook 目标域名解析到内网或保留地址，已拒绝发送。';
                }
            }
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    $ip6 = (string) ($rec['ipv6'] ?? '');
                    if ($ip6 !== '' && !filter_var($ip6, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        return 'Webhook 目标域名解析到内网或保留 IPv6 地址，已拒绝发送。';
                    }
                }
            }
        }
        return null;
    }

    public static function send(string $text, ?string $overrideUrl = null): array
    {
        $url = trim((string) ($overrideUrl ?? SystemSettings::get('webhook_url')));
        if ($err = self::validateUrl($url)) {
            return ['ok' => false, 'status' => null, 'error' => $err];
        }

        $payload = self::formatPayload($url, $text);

        try {
            $response = Http::withoutRedirecting()->timeout(5)->asJson()->post($url, $payload);
            if ($response->successful()) {
                return ['ok' => true, 'status' => $response->status(), 'error' => null];
            }
            return ['ok' => false, 'status' => $response->status(), 'error' => '接口返回 HTTP '.$response->status()];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => null, 'error' => '发送失败：'.$e->getMessage()];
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
