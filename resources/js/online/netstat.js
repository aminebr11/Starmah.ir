/**
 * «📶 وضعیتِ اتصالِ من» — جمع‌آوریِ عددها و رویدادهای اتصال در همین مرورگر.
 *
 * دو حلقه جدا سنجیده می‌شوند تا معلوم شود مشکل از کجاست:
 *  - سرورِ سایت (همگام‌سازیِ هر ۲ ثانیه): زمانِ رفت‌وبرگشت، زمانِ پردازشِ خودِ سرور (srv)، شکست‌ها و کدشان؛
 *  - سرورِ رسانه (LiveKit): کیفیت، تأخیر، گم‌شدنِ بسته، پهنای ارسال، و هر قطع/وصل با مدتش.
 * خلاصه هر ۱۵ ثانیه و رویدادهای تازه (حداکثر ۱۰ تا) همراهِ همان همگام‌سازی به سرور می‌رود؛ درخواستِ اضافه‌ای نیست.
 */

const st = {
    srt: [],          // آخرین زمان‌های رفت‌وبرگشتِ همگام‌سازی (میلی‌ثانیه)
    srv: [],          // زمانِ پردازشِ سرور برای همان‌ها
    fl: 0,            // شکست‌های همگام‌سازی در این جلسه
    lastFail: null,   // آخرین نوعِ شکست (timeout | net | 508 | …)
    failStreak: 0,
    failSince: 0,
    q: null,          // کیفیتِ رسانه از دیدِ LiveKit
    media: null,      // connected | reconnecting | lost | null (بدونِ رسانه)
    mrt: null,        // رفت‌وبرگشتِ رسانه
    loss: null,       // درصدِ بسته‌های گم‌شده
    up: null,         // پهنای ارسالِ موجود (کیلوبیت بر ثانیه)
    rc: 0,            // چند بار رسانه افتاد
    downAt: 0,
    downSec: 0,       // مجموعِ ثانیه‌های قطعیِ رسانه
    offline: typeof navigator !== 'undefined' && navigator.onLine === false,
    lastNet: 0,
};
let queue = [];
const subs = new Set();
const notify = () => subs.forEach((f) => { try { f(); } catch { /* */ } });

const median = (a) => {
    if (!a.length) return null;
    const s = [...a].sort((x, y) => x - y);
    return s[Math.floor(s.length / 2)];
};
const push = (arr, v, n = 15) => { arr.push(v); if (arr.length > n) arr.shift(); };

/** یک رویدادِ اتصال (نوع‌ها همان OnlineNetEvent::KINDS). */
export function netEvent(k, d) {
    queue.push({ k, t: Date.now(), ...(d != null && d !== '' ? { d: String(d).slice(0, 200) } : {}) });
    if (queue.length > 40) queue = queue.slice(-40);
    notify();
}

/** همگام‌سازی رسید: کلِ زمان و زمانِ پردازشِ سرور. */
export function siteOk(ms, srv) {
    push(st.srt, Math.round(ms));
    if (Number.isFinite(srv)) push(st.srv, srv);
    if (st.failStreak >= 2) netEvent('sync_back', Math.round((Date.now() - st.failSince) / 1000));
    st.failStreak = 0;
    notify();
}

/** همگام‌سازی نرسید: نوعِ خطا از axios. */
export function siteFail(e) {
    const kind = e?.response?.status ? String(e.response.status)
        : e?.code === 'ECONNABORTED' || /timeout/i.test(e?.message || '') ? 'timeout'
            : (typeof navigator !== 'undefined' && navigator.onLine === false) ? 'offline' : 'net';
    st.fl += 1;
    st.lastFail = kind;
    if (!st.failStreak) st.failSince = Date.now();
    st.failStreak += 1;
    netEvent('sync_fail', kind);
    return kind;
}

export function mediaState(s, detail) {
    if (s === st.media) return;
    const prev = st.media;
    st.media = s;
    if (s === 'reconnecting') { st.rc += 1; st.downAt = Date.now(); netEvent('media_reconnecting', detail); }
    else if (s === 'connected' && (prev === 'reconnecting' || prev === 'lost') && st.downAt) {
        const sec = Math.max(0, Math.round((Date.now() - st.downAt) / 1000));
        st.downSec += sec; st.downAt = 0;
        netEvent(prev === 'lost' ? 'media_restart' : 'media_reconnected', sec);
    } else if (s === 'lost') { if (!st.downAt) { st.downAt = Date.now(); st.rc += 1; } netEvent('media_lost', detail); }
    else notify();
}

export function mediaQuality(q) {
    if (!q || q === st.q) return;
    const was = st.q;
    st.q = q;
    // فقط بد شدن و برگشتن ثبت شود، نه هر تکانِ excellent↔good
    if (q === 'poor' || q === 'lost' || was === 'poor' || was === 'lost') netEvent('quality', q);
    else notify();
}

export function mediaStats({ rtt, loss, up } = {}) {
    if (Number.isFinite(rtt)) st.mrt = Math.round(rtt);
    if (Number.isFinite(loss)) st.loss = Math.round(loss * 10) / 10;
    if (Number.isFinite(up)) st.up = Math.round(up);
    notify();
}

export function setOffline(off) {
    if (off === st.offline) return;
    st.offline = off;
    netEvent(off ? 'offline' : 'online');
}

/** آنچه همراهِ همگام‌سازی می‌رود: خلاصه هر ۱۵ ثانیه + حداکثر ۱۰ رویداد. */
export function takePayload() {
    const out = {};
    if (Date.now() - st.lastNet > 15000) {
        st.lastNet = Date.now();
        out.net = {
            ...(st.q ? { q: st.q } : {}),
            ...(st.srt.length ? { srt: median(st.srt), srv: median(st.srv) ?? undefined } : {}),
            ...(st.mrt != null ? { mrt: st.mrt } : {}),
            ...(st.loss != null ? { loss: st.loss } : {}),
            ...(st.up != null ? { up: st.up } : {}),
            rc: st.rc, fl: st.fl,
        };
    }
    if (queue.length) out.ev = queue.splice(0, 10);
    return out;
}

/** نرسید: رویدادها برای دورِ بعد بمانند (خلاصه دوباره ساخته می‌شود). */
export function putBack(p) {
    if (p?.ev?.length) queue = [...p.ev, ...queue].slice(-40);
    if (p?.net) st.lastNet = 0;
}

/** حکمِ ساده برای پنجره و نشان: ok | warn | bad. */
export function verdict() {
    const srt = median(st.srt);
    const srv = median(st.srv);
    const site = st.offline || st.failStreak >= 2 ? 'bad' : st.failStreak || (srt != null && srt > 1500) ? 'warn' : 'ok';
    const media = st.media == null ? null
        : st.media === 'lost' || st.media === 'reconnecting' || st.q === 'lost' || (st.loss != null && st.loss >= 10) ? 'bad'
            : st.q === 'poor' || (st.loss != null && st.loss >= 3) || (st.mrt != null && st.mrt > 400) ? 'warn' : 'ok';
    let tip = '';
    if (st.offline) tip = 'اینترنتِ همین دستگاه قطع است.';
    else if (st.lastFail && /^(508|503|429)$/.test(st.lastFail) && st.failStreak) tip = 'سرورِ سایت زیرِ بار است (خطای ' + st.lastFail + ') — مشکل از اینترنتِ شما نیست.';
    else if (st.lastFail && /^(508|503|429)$/.test(st.lastFail)) tip = 'الان وصل است، ولی پیش‌تر سرورِ سایت چند بار زیرِ بار بود (خطای ' + st.lastFail + ') — آن قطعی‌ها از اینترنتِ شما نبود.';
    else if (srv != null && srv > 1200) tip = 'خودِ سرورِ سایت کند جواب می‌دهد — مشکل از اینترنتِ شما نیست.';
    else if (media === 'bad' && site === 'ok') tip = 'سایت وصل است ولی صدا و تصویر ضعیف است: اینترنت یا مسیر تا سرورِ رسانه.';
    else if (site !== 'ok' && media === 'bad') tip = 'هر دو مسیر ضعیف‌اند → به احتمالِ زیاد اینترنتِ همین دستگاه.';
    else if (st.up != null && st.up < 300) tip = 'پهنای ارسالِ شما کم است؛ دوربین را خاموش کنید.';
    return { ...st, site, media, tip, srt, srv };
}

export function subscribe(fn) { subs.add(fn); return () => subs.delete(fn); }

/** برای آزمایش‌ها */
export function _reset() {
    Object.assign(st, { srt: [], srv: [], fl: 0, lastFail: null, failStreak: 0, failSince: 0, q: null, media: null, mrt: null, loss: null, up: null, rc: 0, downAt: 0, downSec: 0, lastNet: 0 });
    queue = [];
}

/**
 * از یک RTCStatsReport: تأخیر و پهنای ارسال از candidate-pairِ برگزیده،
 * و بسته‌های گم‌شده/رسیده از inbound-rtp (برای محاسبه‌ی درصد با تفاضل).
 */
export function readReport(report, acc) {
    if (!report) return acc;
    report.forEach((s) => {
        if (s.type === 'candidate-pair' && (s.nominated || s.selected) && s.state === 'succeeded') {
            if (Number.isFinite(s.currentRoundTripTime)) acc.rtt = Math.max(acc.rtt ?? 0, s.currentRoundTripTime * 1000);
            if (Number.isFinite(s.availableOutgoingBitrate)) acc.up = Math.max(acc.up ?? 0, s.availableOutgoingBitrate / 1000);
        } else if (s.type === 'inbound-rtp' && !acc.seen.has(s.id)) {
            acc.seen.add(s.id);
            acc.lost += Math.max(0, s.packetsLost || 0);
            acc.recv += s.packetsReceived || 0;
        } else if (s.type === 'remote-inbound-rtp' && Number.isFinite(s.fractionLost)) {
            acc.fl = Math.max(acc.fl ?? 0, s.fractionLost * 100);
            if (Number.isFinite(s.roundTripTime)) acc.rtt = Math.max(acc.rtt ?? 0, s.roundTripTime * 1000);
        }
    });
    return acc;
}
