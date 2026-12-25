/* =====================================================================
   ستاره ماه — Service Worker
   ---------------------------------------------------------------------
   هدف: نصبِ اپ روی اندروید و آیفون + به‌روزرسانیِ خودکار با هر تغییرِ سایت.

   راهبردِ کش، عمداً «شبکه‌اول» برای صفحه‌هاست:
     • هر بار که کاربر صفحه‌ای باز می‌کند، نسخه‌ی تازه از سرور گرفته می‌شود؛
       پس هر تغییری که روی سایت می‌دهید، بی‌درنگ در اپ هم دیده می‌شود.
     • خودِ صفحه‌ها ذخیره نمی‌شوند: روی گوشیِ مشترک نباید صفحه‌ی نفرِ قبلی باز شود.
       اینترنت که قطع باشد، صفحه‌ی «آفلاین» می‌آید.
     • فایل‌های build نامِ هَش‌دار دارند (app-XxYy.js)، پس با هر انتشارِ
       تازه نشانیِ تازه می‌گیرند و کشِ قدیمی خودبه‌خود بی‌اثر می‌شود.
   ===================================================================== */

// با هر تغییرِ راهبردِ کش این عدد بالا می‌رود تا کشِ قدیمی پاک شود.
// v2: فونت‌ها محلی شدند و باید مثلِ دارایی‌های build کش‌اول باشند.
const VERSION = 'v5';   // v5: صفحه‌ها دیگر ذخیره نمی‌شوند؛ عکس‌ها با خروج پاک می‌شوند
const SHELL_CACHE = `starmah-shell-${VERSION}`;
const ASSET_CACHE = `starmah-assets-${VERSION}`;
const MEDIA_CACHE = `starmah-media-${VERSION}`;

/** حداقلِ چیزی که برای نمایشِ صفحه‌ی آفلاین لازم است. */
const SHELL = [
    '/offline.html',
    '/brand/icon-192.png',
    '/manifest.webmanifest',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(SHELL_CACHE)
            .then((c) => c.addAll(SHELL))
            // نصب نباید به‌خاطرِ یک فایلِ گمشده شکست بخورد
            .catch(() => undefined)
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        // پاک‌کردنِ کشِ نسخه‌های قبلی
        const keys = await caches.keys();
        await Promise.all(
            keys.filter((k) => k.startsWith('starmah-') && !k.endsWith(VERSION))
                .map((k) => caches.delete(k))
        );
        await self.clients.claim();
    })());
});

/** آیا این درخواست باید اصلاً از کش عبور کند؟ */
function isCacheable(request, url) {
    if (request.method !== 'GET') return false;
    if (url.origin !== self.location.origin) return false;
    // مسیرهای پویا و حساس هرگز کش نمی‌شوند
    if (/^\/(login|logout|register|password|pay|api)\b/.test(url.pathname)) return false;
    return true;
}

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);

    // ورود و خروج: عکس‌های نفرِ قبلی از این گوشی پاک شود
    if (request.method === 'POST' && /^\/(login|logout)$/.test(url.pathname)) {
        event.waitUntil(caches.delete(MEDIA_CACHE));
        return;
    }

    if (!isCacheable(request, url)) return;

    // صدا/ویدیو مستقیم از شبکه: پخش روی آیفون درخواستِ Range (۲۰۶) می‌خواهد و پاسخِ کش‌شده‌ی کامل
    // یا بازفرستادنِ آن از سرویس‌ورکر باعثِ «پخش نمی‌شود» می‌شد.
    if (request.headers.has('range') || request.destination === 'audio' || request.destination === 'video'
        || /^\/(audio-task-audio|audio-files)\//.test(url.pathname) || /\.(mp3|m4a|mp4|wav|webm|ogg|oga|aac)$/i.test(url.pathname)) return;

    /* ---- ۱) دارایی‌های build و برند: کش‌اول (نامشان هَش‌دار است) ---- */
    // fonts هم مثلِ build نامِ ثابت و محتوای تغییرناپذیر دارد
    if (/^\/(build|brand|fonts)\//.test(url.pathname)) {
        event.respondWith((async () => {
            const cached = await caches.match(request);
            if (cached) return cached;
            try {
                const res = await fetch(request);
                if (res && res.ok) {
                    const c = await caches.open(ASSET_CACHE);
                    c.put(request, res.clone());
                }
                return res;
            } catch {
                return cached || Response.error();
            }
        })());
        return;
    }

    /* ---- ۲) عکس‌های آپلودی: کش‌اول با به‌روزرسانیِ پس‌زمینه (فقط عکس، نه فایل و فیلم) ---- */
    if (url.pathname.startsWith('/storage/')) {
        if (request.destination !== 'image') return;
        event.respondWith((async () => {
            const cached = await caches.match(request);
            const fetching = fetch(request).then((res) => {
                if (res && res.ok) {
                    // رونوشت باید همین‌جا گرفته شود؛ بعد از فرستادنِ پاسخ به صفحه دیگر نمی‌شود
                    const copy = res.clone();
                    caches.open(MEDIA_CACHE).then((c) => c.put(request, copy)).catch(() => undefined);
                }
                return res;
            }).catch(() => cached || Response.error());
            return cached || fetching;
        })());
        return;
    }

    /* ---- ۳) صفحه‌ها: همیشه از شبکه؛ آفلاین فقط صفحه‌ی راهنما ---- */
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(async () => (await caches.match('/offline.html')) || Response.error()));
    }
});

/** پیام از صفحه: «همین حالا فعال شو» (برای دکمه‌ی به‌روزرسانی). */
self.addEventListener('message', (event) => {
    if (event.data === 'SKIP_WAITING') self.skipWaiting();
});
