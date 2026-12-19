<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class WebhookNotifier
{
    public static function send(string $text, ?string $overrideUrl = null): array
    {
        $url = trim((string) ($overrideUrl ?? SystemSettings::get('webhook_url')));
        if ($url === '' || !preg_match('/^https?:\/\//i', $url)) {
            return ['ok' => false, 'status' => null, 'error' => 'Webhook 地址未配置或格式不正确（需以 http:// 或 https:// 开头）。'];
        }

        $payload = self::formatPayload($url, $text);

        try {
            $response = Http::timeout(5)->asJson()->post($url, $payload);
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
