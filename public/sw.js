/* 得水小筑 ERP Service Worker：静态资源加速 + 断网提示 + 升级自动清缓存 */
const CACHE_NAME = 'deshui-erp-static-v2';
const STATIC_ASSETS = [
    '/assets/favicon.svg',
    '/manifest.webmanifest',
];

const OFFLINE_HTML = `<!doctype html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>当前离线 · 得水小筑 ERP</title>
<style>
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font:15px/1.6 system-ui,-apple-system,sans-serif;background:#f4f7f5;color:#16241c;padding:24px}
.card{max-width:360px;background:#fff;border:1px solid #d5e2da;border-radius:16px;padding:28px 24px;text-align:center;box-shadow:0 10px 30px rgba(15,31,22,.08)}
h1{font-size:18px;margin:0 0 8px}p{font-size:14px;color:#52675b;margin:0 0 18px}
button{padding:9px 20px;border:0;border-radius:10px;background:#0b7a3c;color:#fff;font-size:14px;font-weight:600;cursor:pointer}
</style></head><body><div class="card"><h1>网络暂时不可用</h1><p>请检查手机网络或 Wi-Fi 连接后重试，未提交的数据请稍后再操作。</p><button onclick="location.reload()">重新加载</button></div></body></html>`;

self.addEventListener('install', event => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then(cache => cache.addAll(STATIC_ASSETS))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', event => {
    event.waitUntil(
        caches.keys()
            .then(keys => Promise.all(keys.filter(k => k !== CACHE_NAME).map(k => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', event => {
    const req = event.request;
    if (req.method !== 'GET') return;

    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;
    if (url.pathname.startsWith('/api/') || url.pathname === '/app-version') return;

    // Manifest 使用网络优先策略，避免更新后长期停留在旧缓存
    if (url.pathname === '/manifest.webmanifest') {
        event.respondWith(
            fetch(req).then(resp => {
                if (resp && resp.status === 200 && resp.type === 'basic') {
                    const copy = resp.clone();
                    caches.open(CACHE_NAME).then(cache => cache.put(req, copy));
                }
                return resp;
            }).catch(() => caches.match(req).then(cached => cached || new Response('', { status: 504 })))
        );
        return;
    }

    // 仅缓存静态资源（CSS/JS/SVG），避免缓存业务数据或 CSRF Token
    if (url.pathname.startsWith('/assets/')) {
        event.respondWith(
            caches.match(req).then(cached => {
                const network = fetch(req).then(resp => {
                    if (resp && resp.status === 200 && resp.type === 'basic') {
                        const copy = resp.clone();
                        caches.open(CACHE_NAME).then(cache => cache.put(req, copy));
                    }
                    return resp;
                }).catch(() => cached || new Response('', { status: 504 }));
                return cached || network;
            })
        );
        return;
    }

    // 页面导航始终网络优先，仅在完全断网时展示离线提示页
    if (req.mode === 'navigate') {
        event.respondWith(
            fetch(req).catch(() => new Response(OFFLINE_HTML, {
                status: 503,
                headers: { 'Content-Type': 'text/html; charset=utf-8' },
            }))
        );
    }
});
