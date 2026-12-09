import { useRef, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import Mascot from '@/Components/Mascot';
import { fa } from '@/online/parts';
import { readReport } from '@/online/netstat';
import '@/../css/online.css';

/**
 * «🔍 آزمایشِ اتصالِ کلاس» — روی همین دستگاه، قدم‌به‌قدم:
 * تنظیمِ سایت ← این دستگاه تا سرورِ سایت (تأخیر، پایداری، سرعتِ آپلود/دانلود) ← سرورِ سایت تا سرورِ رسانه (و کلیدها)
 * ← این دستگاه تا سرورِ رسانه ← اتصالِ صدا/تصویر ← میکروفون ← کیفیتِ ۱۵ ثانیه‌ای ← مسیرِ پشتیبان (TURN) ← «🧭 نتیجه».
 * هر قدم که قرمز شود، دلیل و راهِ درست کردنش را به فارسی می‌گوید؛ نتیجه با عدد می‌گوید کدام حلقه ضعیف است.
 */
const withTimeout = (p, ms, msg) => Promise.race([p, new Promise((_, rej) => setTimeout(() => rej(new Error(msg)), ms))]);
const ICON = { wait: '⚪', run: '⏳', ok: '✅', bad: '❌', warn: '⚠️', skip: '➖' };
const KIND = { host: 'مستقیم', srflx: 'مستقیم (از پشتِ NAT)', prflx: 'مستقیم', relay: 'از راهِ TURN' };

export default function Check({ mode, wanted, url, ice, isAdmin, back }) {
    const lk = mode === 'livekit';
    const steps = lk
        ? [['mode', '⚙️ تنظیمِ سایت'], ['site', '🌐 این دستگاه ← سرورِ سایت (سرعت و پایداری)'], ['server', '🖥️ سرورِ سایت ← سرورِ رسانه و کلیدها'], ['reach', '📶 این دستگاه ← سرورِ رسانه'], ['rtc', '🎧 مسیرِ صدا و تصویر'], ['mic', '🎤 میکروفون و ارسالِ صدا'], ['quality', '📊 کیفیتِ صدا و تصویر (۱۵ ثانیه)'], ['turn', '🛟 مسیرِ پشتیبان (TURN) برای اینترنت‌های سخت‌گیر']]
        : [['mode', '⚙️ تنظیمِ سایت'], ['site', '🌐 این دستگاه ← سرورِ سایت (سرعت و پایداری)'], ['rtc', '🌐 سرورهای اتصال (STUN/TURN)'], ['mic', '🎤 میکروفون']];
    const m = useRef({});          // عددهای اندازه‌گیری‌شده (برای «🧭 نتیجه» و گزارش)
    const [verdict, setVerdict] = useState(null);
    const [res, setRes] = useState({});
    const [running, setRunning] = useState(false);
    const [done, setDone] = useState(false);
    const log = useRef([]);

    const set = (k, status, msg) => {
        if (status !== 'run') log.current.push(`${ICON[status]} ${steps.find((s) => s[0] === k)?.[1]}: ${msg || ''}`);
        m.current.status = { ...(m.current.status || {}), [k]: status };
        setRes((r) => ({ ...r, [k]: { status, msg } }));
    };

    const run = async () => {
        setRunning(true); setDone(false); setRes({}); setVerdict(null); log.current = []; m.current = {};
        let room = null; let mic = null; let LK = null; let srv = null; let cam = null; let paint = null;
        try {
            // ۱) تنظیمِ سایت
            if (lk) set('mode', 'ok', `سرورِ رسانه‌ی LiveKit: ${url}`);
            else if (wanted === 'livekit') set('mode', 'bad', 'در ادمینِ کل LiveKit انتخاب شده ولی نشانی/کلید/رمز کامل نیست؛ فعلاً حالتِ داخلی به کار می‌رود.');
            else set('mode', 'warn', 'سایت روی حالتِ «داخلی» است (بدونِ سرورِ رسانه). اگر LiveKit دارید، در ادمینِ کل ← کلاسِ آنلاین آن را انتخاب و ذخیره کنید.');

            // ۲) این دستگاه ← سرورِ سایت: ۱۰ درخواستِ کوچک + آپلود + دانلود
            set('site', 'run', 'در حالِ سنجش…');
            const s1 = await siteTest((t) => set('site', 'run', t));
            m.current.site = s1;
            set('site', s1.level, s1.text);

            if (lk) {
                // ۲) سرورِ سایت ← LiveKit و درستیِ کلیدها
                set('server', 'run');
                try { srv = (await axios.post(route('online.check.server'))).data; } catch (e) { srv = { ok: false, message: `سایت جواب نداد (${e?.response?.status || 'شبکه'}).` }; }
                set('server', srv.ok ? 'ok' : 'bad', srv.message);

                // ۳) این دستگاه ← LiveKit (DNS، SSL، فیلتر)
                set('reach', 'run');
                const http = srv.http || String(url).replace(/^ws(s?):\/\//i, 'http$1://');
                if (window.location.protocol === 'https:' && /^ws:\/\//i.test(url)) {
                    set('reach', 'bad', 'نشانیِ سرور باید با wss:// شروع شود (سایت روی https است). در ادمینِ کل اصلاح کنید.');
                } else {
                    const t0 = performance.now();
                    try {
                        const ctl = new AbortController(); const tm = setTimeout(() => ctl.abort(), 9000);
                        const r = await fetch(`${http}/`, { cache: 'no-store', signal: ctl.signal });
                        clearTimeout(tm);
                        const txt = (await r.text()).trim();
                        if (r.ok && txt !== 'OK') set('reach', 'bad', `این دستگاه به ${http} رسید ولی جواب از LiveKit نبود؛ دامنه احتمالاً به سرورِ دیگری (مثلاً هاستِ سایت) هم اشاره می‌کند. رکوردهای A را در cPanel ← Zone Editor بررسی کنید.`);
                        else set('reach', r.ok ? 'ok' : 'bad', r.ok ? `جواب داد در ${fa(Math.round(performance.now() - t0))} میلی‌ثانیه (${txt.slice(0, 10)})` : `جوابِ ناجور (کد ${fa(r.status)})`);
                    } catch (e) {
                        set('reach', 'bad', `این دستگاه به ${http} نمی‌رسد. روی همین گوشی این نشانی را در مرورگر باز کنید؛ باید «OK» ببینید. اگر باز نشد: DNS (رکوردِ A)، گواهیِ SSL یا محدودیتِ اینترنتِ این خط. (${e?.name === 'AbortError' ? 'زمان تمام شد' : e?.message || e})`);
                    }
                }

                // ۴) اتصالِ واقعی به اتاقِ آزمایش
                set('rtc', 'run');
                if (!srv.token) {
                    set('rtc', 'skip', 'چون مرحله‌ی سرور کامل نشد، آزمایش نشد.');
                } else {
                    try {
                        LK = await import('livekit-client');
                        room = new LK.Room({ adaptiveStream: false, dynacast: false });
                        m.current.drops = 0;
                        room.on(LK.RoomEvent.Reconnecting, () => { m.current.drops += 1; });
                        const t0 = performance.now();
                        await withTimeout(room.connect(srv.url, srv.token, { autoSubscribe: false }), 25000, 'زمان تمام شد');
                        const how = await pathOf(room);
                        m.current.ice = iceOf(room);   // برای آزمایشِ «فقط TLS» در قدمِ پشتیبان
                        m.current.rtc = { ok: true, sec: (performance.now() - t0) / 1000, how };
                        set('rtc', 'ok', `وصل شد در ${f1((performance.now() - t0) / 1000)} ثانیه${how ? ` · مسیر: ${how}` : ''}`);
                    } catch (e) {
                        const m = String(e?.message || e).replace(/eyJ[\w.-]+/g, '…');
                        const hint = /signal|websocket|401|unauthori|token/i.test(m)
                            ? 'اتصالِ اولیه (wss) برقرار نشد: نشانی، SSL یا کلید/رمز را بررسی کنید.'
                            : 'اتصالِ اولیه برقرار شد ولی مسیرِ صدا/تصویر نه: در فایروالِ VPS و پنلِ فروشنده این‌ها باز باشد: UDP ‏50000–60000، TCP ‏7881، UDP ‏3478 و TCP ‏5349.';
                        set('rtc', 'bad', `${hint} (${m.slice(0, 140)})`);
                        bump({ rtc: { ok: false } });
                        try { room?.disconnect(); } catch { /* */ } room = null;
                    }
                }
            } else {
                // حالتِ داخلی: آیا STUN/TURN از این دستگاه جواب می‌دهند؟
                set('rtc', 'run');
                try {
                    const kinds = await gather(ice);
                    const hasTurn = (ice || []).some((s) => [].concat(s.urls).some((u) => /^turns?:/i.test(u)));
                    if (kinds.relay) set('rtc', 'ok', `STUN و TURN هر دو جواب دادند (${fa(kinds.relay)} مسیرِ TURN).`);
                    else if (kinds.srflx) set('rtc', hasTurn ? 'warn' : 'ok', hasTurn ? 'STUN جواب داد ولی TURN نه؛ نشانی/نام/رمزِ TURN یا پورت‌هایش را بررسی کنید. روی اینترنتِ همراه ممکن است وصل نشود.' : 'STUN جواب داد. برای اینترنتِ همراه یک سرورِ TURN هم پیشنهاد می‌شود.');
                    else set('rtc', 'bad', 'هیچ سرورِ اتصالی جواب نداد؛ این شبکه احتمالاً اتصالِ مستقیم را می‌بندد. TURN (ترجیحاً روی TCP/TLS) لازم است.');
                } catch (e) { set('rtc', 'bad', `این مرورگر WebRTC ندارد یا اجازه نداد (${e?.message || e}).`); }
            }

            // ۵) میکروفون (و در LiveKit: ارسالِ واقعیِ صدا)
            set('mic', 'run');
            try {
                const s = await navigator.mediaDevices.getUserMedia({ audio: true });
                mic = s.getAudioTracks()[0];
                if (room) {
                    const t0 = performance.now();
                    // منبع باید گفته شود: توکنِ آزمایش (مثلِ دانش‌آموز) فقط «میکروفون» و «دوربین» را اجازه دارد
                    await withTimeout(room.localParticipant.publishTrack(mic, { source: LK.Track.Source.Microphone }), 20000, 'زمانِ ارسال تمام شد');
                    set('mic', 'ok', `میکروفون اجازه داد و صدا به سرور فرستاده شد (${f1((performance.now() - t0) / 1000)} ثانیه).`);
                } else set('mic', 'ok', 'میکروفون اجازه داد.');
            } catch (e) {
                const n = e?.name || '';
                set('mic', n === 'NotAllowedError' ? 'warn' : 'bad', n === 'NotAllowedError'
                    ? 'اجازه‌ی میکروفون داده نشد (برای شنیدنِ کلاس لازم نیست؛ فقط برای صحبت). از تنظیماتِ مرورگر اجازه بدهید.'
                    : room ? `ارسالِ صدا به سرور انجام نشد (${e?.message || e}).` : `میکروفون در دسترس نیست (${e?.message || n}).`);
            }

            if (lk) {
                // ۶) کیفیتِ واقعیِ ۱۵ ثانیه: صدا + یک تصویرِ آزمایشیِ ۳۶۰p
                if (!room) set('quality', 'skip', 'چون اتصالِ صدا و تصویر برقرار نشد، آزمایش نشد.');
                else {
                    set('quality', 'run', 'در حالِ ارسالِ صدا و تصویرِ آزمایشی…');
                    try {
                        ({ cam, paint } = testCam());
                        if (cam) await withTimeout(room.localParticipant.publishTrack(cam, { source: LK.Track.Source.Camera, simulcast: false, videoEncoding: { maxBitrate: 600_000, maxFramerate: 15 } }), 15000, 'ارسالِ تصویر انجام نشد');
                        const q = await qualityTest(room, (t) => set('quality', 'run', t));
                        q.drops = m.current.drops || 0;
                        m.current.quality = q;
                        set('quality', q.level, q.text);
                    } catch (e) {
                        set('quality', 'bad', `ارسالِ صدا/تصویر برقرار نماند (${String(e?.message || e).slice(0, 120)}).`);
                        bump({ quality: { level: 'bad' } });
                    }
                }
                clearInterval(paint); cam?.stop(); cam = null;
                mic?.stop(); mic = null;
                try { await room?.disconnect(); } catch { /* */ }
                room = null;

                // ۷) فقط از راهِ TURN (مثلِ اینترنتی که UDP مستقیم را می‌بندد)
                if (!srv?.token) set('turn', 'skip', 'چون مرحله‌ی سرور کامل نشد، آزمایش نشد.');
                else {
                    set('turn', 'run');
                    const t = await turnTest(LK, srv, m.current.ice);
                    m.current.turn = t;
                    set('turn', t.level, t.text);
                }
            }
            const v = conclude(m.current, lk, steps);
            setVerdict(v);
            log.current.push('🧭 نتیجه:', ...v.lines.map((x) => `- ${x.text}`));
        } finally {
            clearInterval(paint); cam?.stop();
            mic?.stop();
            try { await room?.disconnect(); } catch { /* */ }
            setRunning(false); setDone(true);
        }
    };
    const bump = (o) => { Object.assign(m.current, o); };

    const report = () => [
        'آزمایشِ اتصالِ کلاسِ ستاره ماه',
        `حالت: ${lk ? 'LiveKit' : 'داخلی'}${url ? ` · ${url}` : ''}`,
        `دستگاه: ${navigator.userAgent.slice(0, 120)}`,
        navigator.connection?.effectiveType ? `شبکه: ${navigator.connection.effectiveType}` : '',
        ...log.current,
    ].filter(Boolean).join('\n');
    const bad = Object.values(res).some((r) => r.status === 'bad');

    return (
        <div className="oc-lobby" dir="rtl">
            <Head title="آزمایشِ اتصالِ کلاس" />
            <div className="oc-lobby-card oc-check">
                <Mascot mood={running ? 'think' : done ? (bad ? 'idle' : 'happy') : 'wave'} size={100} />
                <h1>🔍 آزمایشِ اتصالِ کلاس</h1>
                <p>روی همان گوشی یا رایانه‌ای که با آن سرِ کلاس می‌آیید و با همان اینترنت اجرا کنید.</p>
                <ol className="oc-steps">
                    {steps.map(([k, t]) => {
                        const r = res[k] || { status: 'wait' };
                        return (
                            <li key={k} className={`st-${r.status}`}>
                                <span>{ICON[r.status]}</span>
                                <div><b>{t}</b>{r.msg && <small>{r.msg}</small>}</div>
                            </li>
                        );
                    })}
                </ol>
                {done && verdict && (
                    <div className={`oc-check-sum oc-check-v ${verdict.level}`}>
                        <b>🧭 نتیجه: {verdict.title}</b>
                        <ul>{verdict.lines.map((x, i) => <li key={i} className={x.level}>{x.level === 'bad' ? '🔴' : x.level === 'warn' ? '🟡' : '🟢'} {x.text}</li>)}</ul>
                    </div>
                )}
                {done && !verdict && (
                    <div className={`oc-check-sum ${bad ? 'bad' : 'ok'}`}>
                        {bad ? 'یک یا چند مرحله ایراد دارد؛ پیامِ همان مرحله راهِ درست کردنش را می‌گوید.' : '🎉 همه‌چیز درست است؛ صدا و تصویرِ کلاس روی این دستگاه کار می‌کند.'}
                    </div>
                )}
                <button type="button" className="oc-go" onClick={run} disabled={running}>{running ? 'در حالِ آزمایش…' : done ? '↻ آزمایشِ دوباره' : '▶️ شروعِ آزمایش'}</button>
                {done && (
                    <button type="button" className="oc-back" onClick={() => navigator.clipboard?.writeText(report()).then(() => alert('گزارش کپی شد.')).catch(() => alert(report()))}>
                        📋 کپیِ گزارش
                    </button>
                )}
                {isAdmin && <a className="oc-back" href={route('admin.online')}>⚙️ تنظیماتِ کلاسِ آنلاین</a>}
                <a href={back} className="oc-back">بازگشت</a>
            </div>
        </div>
    );
}

/** مسیرِ برقرارشده (مستقیم / TCP / TURN) از آمارِ WebRTC. */
async function pathOf(room) {
    try {
        const pm = room.engine?.pcManager;
        for (const t of [pm?.subscriber, pm?.publisher]) {
            const pc = t?.pc || t?._pc;
            const st = pc?.getStats ? await pc.getStats() : await t?.getStats?.();
            if (!st) continue;
            let pair = null; const cands = {};
            st.forEach((v) => {
                if (v.type === 'candidate-pair' && (v.nominated || v.selected) && v.state === 'succeeded') pair = v;
                if (v.type === 'local-candidate') cands[v.id] = v;
            });
            const c = pair && cands[pair.localCandidateId];
            if (c) return `${KIND[c.candidateType] || c.candidateType} · ${String(c.relayProtocol || c.protocol || '').toUpperCase()}`;
        }
    } catch { /* */ }
    return '';
}

/** جمع کردنِ مسیرهای ممکن با سرورهای STUN/TURN تنظیم‌شده (حالتِ داخلی). */
function gather(iceServers) {
    return new Promise((resolve, reject) => {
        if (typeof RTCPeerConnection !== 'function') { reject(new Error('WebRTC')); return; }
        const pc = new RTCPeerConnection({ iceServers: iceServers || [] });
        const kinds = {};
        pc.createDataChannel('check');
        pc.onicecandidate = (e) => {
            const m = e.candidate && / typ (\w+)/.exec(e.candidate.candidate);
            if (m) kinds[m[1]] = (kinds[m[1]] || 0) + 1;
        };
        const end = () => { try { pc.close(); } catch { /* */ } resolve(kinds); };
        pc.onicegatheringstatechange = () => { if (pc.iceGatheringState === 'complete') end(); };
        pc.createOffer().then((o) => pc.setLocalDescription(o)).catch(reject);
        setTimeout(end, 9000);
    });
}

const median = (a) => { const x = [...a].sort((p, q) => p - q); return x.length ? x[Math.floor(x.length / 2)] : null; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const mbps = (bytes, ms) => (ms > 0 ? (bytes * 8) / (ms / 1000) / 1e6 : 0);
const f1 = (x) => fa((Math.round(x * 10) / 10).toFixed(1)).replace('.', '٫');

/**
 * این دستگاه ← سرورِ سایت: ۱۰ درخواستِ کوچک (تأخیر و پایداری)، زمانِ پردازشِ خودِ سرور،
 * و آپلودِ ۵۰۰ کیلوبایت و دانلودِ ۱ مگابایت (سرعت).
 */
async function siteTest(progress) {
    const rt = []; const srv = []; const codes = {};
    for (let i = 0; i < 10; i += 1) {
        progress?.(`تأخیر: درخواستِ ${fa(i + 1)} از ۱۰…`);
        const t0 = performance.now();
        try {
            const { data } = await axios.get(route('online.check.ping'), { params: { _: Date.now() }, timeout: 10000 });
            rt.push(Math.round(performance.now() - t0));
            if (Number.isFinite(data?.srv)) srv.push(data.srv);
        } catch (e) {
            const k = e?.response?.status ? String(e.response.status) : e?.code === 'ECONNABORTED' ? 'timeout' : 'net';
            codes[k] = (codes[k] || 0) + 1;
        }
        await sleep(250);
    }
    let up = null; let down = null; let stat = null;
    progress?.('سرعتِ آپلود…');
    try {
        const buf = new Uint8Array(500 * 1024);
        for (let o = 0; o < buf.length; o += 65536) crypto.getRandomValues(buf.subarray(o, Math.min(buf.length, o + 65536)));
        const fd = new FormData(); fd.append('blob', new Blob([buf], { type: 'application/octet-stream' }), 'x.bin');
        const t0 = performance.now();
        await axios.post(route('online.check.upload'), fd, { timeout: 60000 });
        up = mbps(buf.length, performance.now() - t0);
    } catch (e) { codes[`up-${e?.response?.status || (e?.code === 'ECONNABORTED' ? 'timeout' : 'net')}`] = 1; }
    progress?.('سرعتِ دانلود…');
    try {
        const t0 = performance.now();
        const r = await axios.get(route('online.check.down'), { params: { _: Date.now() }, responseType: 'arraybuffer', timeout: 60000 });
        down = mbps(r.data?.byteLength || 0, performance.now() - t0);
    } catch (e) { codes[`down-${e?.response?.status || (e?.code === 'ECONNABORTED' ? 'timeout' : 'net')}`] = 1; }
    // همان حجم از فایلِ ساده (وب‌سرور مستقیم، بدونِ PHP): اگر این تند و آن کند است، سقفِ منابعِ هاست است نه اینترنت
    progress?.('سرعتِ دانلودِ فایلِ ساده…');
    try {
        const t0 = performance.now();
        const r = await axios.get('/speedtest.bin', { params: { _: Date.now() }, responseType: 'arraybuffer', timeout: 60000, headers: { 'Cache-Control': 'no-cache' } });
        if ((r.data?.byteLength || 0) > 100000) stat = mbps(r.data.byteLength, performance.now() - t0);
    } catch { /* فایل هنوز روی هاست نیست */ }

    const med = median(rt); const worst = rt.length ? Math.max(...rt) : null; const sMed = median(srv);
    const fails = 10 - rt.length;
    const limit = ['508', '503', '429'].filter((c) => codes[c]).map((c) => `${fa(c)}×${fa(codes[c])}`);
    const slowDown = down != null && down < 1.5;
    const hostCap = slowDown && stat != null && stat >= down * 3;   // فایلِ ساده خیلی تندتر: گلوگاه PHP/سقفِ هاست
    const level = fails >= 3 || limit.length || med == null || med > 2000 ? 'bad'
        : fails || med > 700 || worst > 2000 || (sMed ?? 0) > 800 || (up != null && up < 0.5) || up == null || slowDown ? 'warn' : 'ok';
    const parts = [
        med != null ? `تأخیرِ میانه ${fa(med)} و بدترین ${fa(worst)} میلی‌ثانیه` : 'هیچ درخواستی نرسید',
        sMed != null ? `پردازشِ خودِ سرور ${fa(sMed)} میلی‌ثانیه` : null,
        fails ? `${fa(fails)} از ۱۰ نرسید (${Object.entries(codes).filter(([k]) => !k.includes('-')).map(([k, n]) => `${k === 'timeout' ? 'زمان تمام شد' : k === 'net' ? 'شبکه' : fa(k)}×${fa(n)}`).join('، ')})` : '۱۰ از ۱۰ رسید',
        up != null ? `آپلود ${f1(up)} مگابیت` : 'آپلود انجام نشد',
        down != null ? `دانلود از راهِ برنامه ${f1(down)} مگابیت` : 'دانلود انجام نشد',
        stat != null ? `دانلودِ فایلِ ساده ${f1(stat)} مگابیت` : null,
    ].filter(Boolean);
    let why = '';
    if (limit.length) why = ` ← خطای ${limit.join('، ')} یعنی سهمیه‌ی منابعِ هاستِ سایت (cPanel) پر شده؛ مشکل از اینترنتِ شما نیست.`;
    else if ((sMed ?? 0) > 800) why = ' ← خودِ سرورِ سایت کند جواب می‌دهد (هاست)، نه اینترنتِ شما.';
    else if (med != null && med > 700 && (sMed ?? 0) < 300) why = ' ← سرور سریع است ولی رفت‌وبرگشت کند است: اینترنتِ همین دستگاه.';
    else if (hostCap) why = ' ← فایلِ ساده تند می‌رسد ولی آنچه از راهِ برنامه داده می‌شود (مثلِ عکس‌های تخته) کند است: سقفِ منابعِ هاستِ سایت (cPanel)، نه اینترنتِ شما.';
    else if (slowDown) why = ` ← دانلودِ این اینترنت از سایت کم است: عکس‌های تخته کند می‌رسند (عکسِ ۳۰۰ کیلوبایتی حدودِ ${fa(Math.max(1, Math.round((300 * 8) / 1024 / down)))} ثانیه).`;
    else if (up != null && up < 0.5) why = ' ← سرعتِ آپلودِ این اینترنت کم است (برای دوربین و ارسالِ عکس کافی نیست).';
    else if (worst > 2000) why = ' ← نوسانِ شدید: بعضی درخواست‌ها چند ثانیه طول کشید (اینترنتِ ناپایدار).';
    return { level, text: parts.join(' · ') + why, med, worst, srv: sMed, fails, codes, up, down, stat, slowDown, hostCap };
}

/** تصویرِ آزمایشیِ ۳۶۰p از canvas (چیزی که حرکت کند تا رمزگذار واقعاً داده بفرستد). */
function testCam() {
    try {
        const c = document.createElement('canvas'); c.width = 640; c.height = 360;
        const g = c.getContext('2d');
        if (!c.captureStream || !g) return { cam: null, paint: null };
        let i = 0;
        const paint = setInterval(() => {
            i += 1;
            g.fillStyle = `hsl(${(i * 7) % 360} 70% 55%)`; g.fillRect(0, 0, 640, 360);
            g.fillStyle = '#fff'; g.font = 'bold 48px sans-serif'; g.fillText(`test ${i}`, 40 + ((i * 9) % 400), 200);
            for (let k = 0; k < 40; k += 1) { g.fillStyle = `hsl(${(k * 37 + i) % 360} 80% 50%)`; g.fillRect((k * 53 + i * 3) % 640, (k * 31) % 360, 24, 24); }
        }, 66);
        return { cam: c.captureStream(15).getVideoTracks()[0] || null, paint };
    } catch { return { cam: null, paint: null }; }
}

/** ۱۵ ثانیه آمارِ ارسال: تأخیر، درصدِ گم‌شدنِ بسته (از دیدِ سرور)، پهنای ارسالِ موجود، کیفیت از دیدِ LiveKit. */
async function qualityTest(room, progress) {
    const rtt = []; const loss = []; const up = []; const qs = [];
    const onQ = (q, p) => { if (p?.isLocal) qs.push(String(q)); };
    room.on('connectionQualityChanged', onQ);
    try {
        for (let i = 0; i < 5; i += 1) {
            await sleep(3000);
            progress?.(`در حالِ سنجش… ${fa(15 - (i + 1) * 3)} ثانیه مانده`);
            const acc = { lost: 0, recv: 0, seen: new Set() };
            for (const pub of room.localParticipant.trackPublications.values()) {
                if (pub.track) { try { readReport(await pub.track.getRTCStatsReport(), acc); } catch { /* */ } }
            }
            if (acc.rtt != null) rtt.push(acc.rtt);
            if (acc.fl != null) loss.push(acc.fl);
            if (acc.up != null) up.push(acc.up);
        }
    } finally { room.off('connectionQualityChanged', onQ); }
    const r = median(rtt); const l = loss.length ? Math.max(...loss) : null; const u = median(up);
    const q = qs.at(-1) || String(room.localParticipant.connectionQuality || '');
    const level = (l ?? 0) >= 10 || (u != null && u < 300) || (r ?? 0) > 600 || q === 'lost' ? 'bad'
        : (l ?? 0) >= 3 || (u != null && u < 800) || (r ?? 0) > 300 || q === 'poor' ? 'warn' : 'ok';
    const QF = { excellent: 'عالی', good: 'خوب', poor: 'ضعیف', lost: 'قطع' };
    const parts = [
        r != null ? `تأخیر ${fa(Math.round(r))} میلی‌ثانیه` : null,
        l != null ? `گم‌شدنِ بسته ${f1(l)}٪` : null,
        u != null ? `پهنای ارسال ${fa(Math.round(u))} کیلوبیت` : null,
        QF[q] ? `کیفیت از دیدِ سرور: ${QF[q]}` : null,
    ].filter(Boolean);
    let why = '';
    if ((l ?? 0) >= 3) why = ' ← این اینترنت بسته گم می‌کند (ناپایدار): صدا تکه‌تکه و تصویر قفل می‌شود و اتصال قطع‌ووصل می‌شود.';
    else if (u != null && u < 800) why = ' ← پهنای ارسال کم است: سرِ کلاس دوربین را خاموش کنید یا اینترنتِ دیگری امتحان کنید.';
    else if ((r ?? 0) > 300) why = ' ← تأخیر زیاد است: صدا با فاصله می‌رسد.';
    return { level, text: (parts.length ? parts.join(' · ') : 'آماری خوانده نشد') + why, rtt: r, loss: l, up: u, q };
}

/**
 * «🛟 مسیرِ پشتیبان»: فقط از راهِ TURN روی TLS (همان چیزی که روی اینترنتی که UDP را می‌بندد پیش می‌آید).
 * با iceTransportPolicy=relay به‌تنهایی، مرورگر همیشه TURNِ UDP را برمی‌داشت و TLS هرگز آزموده نمی‌شد؛
 * پس فقط نشانی‌های «turns:» (با همان نام/رمزِ اتصالِ اول — رمزِ TURN در LiveKit به اتصال وابسته نیست) داده می‌شود.
 */
async function turnTest(LK, srv, ice) {
    const tls = (ice || []).map((s) => ({ ...s, urls: [].concat(s.urls || []).filter((u) => /^turns:/i.test(u)) })).filter((s) => s.urls.length);
    const where = tls[0]?.urls[0]?.replace(/^turns:/i, '').replace(/\?.*$/, '');
    if (ice && !tls.length) {
        return { ok: false, level: 'warn', tlsTested: true,
            text: 'سرورِ رسانه هیچ مسیرِ TURN روی TLS معرفی نمی‌کند (tls_port در تنظیماتِ LiveKit خاموش است) ← روی اینترنت‌هایی که UDP را می‌بندند کلاس وصل نمی‌شود. اسکریپتِ enable-turn-443.sh را روی VPS اجرا کنید.' };
    }
    const room = new LK.Room({ adaptiveStream: false, dynacast: false });
    try {
        const t0 = performance.now();
        const rtcConfig = tls.length ? { iceTransportPolicy: 'relay', iceServers: tls } : { iceTransportPolicy: 'relay' };
        await withTimeout(room.connect(srv.url, srv.token, { autoSubscribe: false, rtcConfig }), 20000, 'زمان تمام شد');
        const how = await pathOf(room);
        const sec = f1((performance.now() - t0) / 1000);
        if (tls.length) {
            return { ok: true, tls: true, level: 'ok', how,
                text: `از راهِ TURN روی TLS (${where}) وصل شد در ${sec} ثانیه${how ? ` · ${how}` : ''} ← روی اینترنت‌هایی که UDP را می‌بندند هم کلاس وصل می‌شود.` };
        }
        const isTls = /TLS|TCP/i.test(how);
        return { ok: true, tls: isTls, level: isTls ? 'ok' : 'warn', how,
            text: `از راهِ TURN وصل شد در ${sec} ثانیه${how ? ` · ${how}` : ''}${isTls ? '' : ' ← فقط UDP آزمایش شد (نشانی‌های TURN خوانده نشد).'}` };
    } catch (e) {
        return { ok: false, level: tls.length ? 'bad' : 'warn', tlsTested: !!tls.length,
            text: tls.length
                ? `از راهِ TURN روی TLS (${where}) وصل نشد (${String(e?.message || e).slice(0, 80)}) ← روی اینترنت‌هایی که UDP را می‌بندند کلاس وصل نمی‌شود. روی VPS اسکریپتِ enable-turn-443.sh را دوباره اجرا کنید، رکوردِ A دامنه‌ی ${String(where || '').split(':')[0]} را بررسی کنید و پورتِ 443/TCP در فایروالِ پنلِ فروشنده باز باشد.`
                : `فقط از راهِ TURN وصل نشد (${String(e?.message || e).slice(0, 80)}) ← روی اینترنت‌هایی که UDP را محدود می‌کنند کلاس قطع‌ووصل می‌شود. اسکریپتِ enable-turn-443.sh را روی VPS اجرا کنید.` };
    } finally { try { await room.disconnect(); } catch { /* */ } }
}

/** نشانی‌های STUN/TURN (با نام و رمز) که سرورِ رسانه برای همین اتصال داده است. */
function iceOf(room) {
    try {
        const pm = room.engine?.pcManager;
        for (const t of [pm?.publisher, pm?.subscriber]) {
            const pc = t?._pc || t?.pc;
            const list = pc?.getConfiguration?.().iceServers;
            if (list?.length) return list.map((x) => ({ urls: x.urls, username: x.username, credential: x.credential }));
        }
    } catch { /* */ }
    return null;
}

/** «🧭 نتیجه»: با عدد می‌گوید کدام حلقه ضعیف است. */
function conclude(x, lk, steps = []) {
    const lines = [];
    // قدم‌هایی که خودشان قرمز شدند (تنظیم، کلیدها، دسترسی به سرورِ رسانه، STUN/TURN)
    for (const [k, t] of steps) {
        if (['mode', 'server', 'reach'].includes(k) || (k === 'rtc' && !lk)) {
            if (x.status?.[k] === 'bad') lines.push({ level: 'bad', text: `${t}: ایراد دارد؛ پیامِ همان قدم (بالا) علت و راهِ درست کردنش را می‌گوید.` });
        }
    }
    const s = x.site;
    if (s) {
        const limit = ['508', '503', '429'].some((c) => s.codes?.[c]);
        if (limit) lines.push({ level: 'bad', text: 'هاستِ سایت (cPanel) خطای سقفِ منابع داد. در cPanel ← Resource Usage بخشِ Faults را ببینید یا منابعِ هاست را بیشتر کنید. این را با عوض کردنِ اینترنت نمی‌شود حل کرد.' });
        else if ((s.srv ?? 0) > 800) lines.push({ level: 'bad', text: `سرورِ سایت خودش کند است (${fa(s.srv)} میلی‌ثانیه پردازش برای یک درخواستِ ساده) ← هاست، نه اینترنت.` });
        else if (s.level === 'bad') lines.push({ level: 'bad', text: 'اینترنتِ همین دستگاه تا سرورِ سایت ضعیف یا قطع‌ووصل است (سرور خودش سریع جواب می‌دهد).' });
        else if (s.hostCap) lines.push({ level: 'warn', text: `هاستِ سایت فایل‌هایی را که از راهِ برنامه می‌دهد (عکس‌های تخته) کند می‌فرستد (${f1(s.down)} در برابرِ ${f1(s.stat)} مگابیتِ فایلِ ساده) ← سقفِ منابعِ cPanel؛ در Resource Usage بخشِ IO را ببینید.` });
        else if (s.slowDown) lines.push({ level: 'warn', text: `دانلود از سایت روی این اینترنت کم است (${f1(s.down)} مگابیت${s.stat != null ? `، فایلِ ساده هم ${f1(s.stat)}` : ''}) ← عکس‌های تخته برای این دستگاه دیر کامل می‌شوند. اینترنتِ دیگری (وای‌فای) را امتحان کنید.` });
        else if (s.level === 'warn') lines.push({ level: 'warn', text: s.up != null && s.up < 0.5 ? `سرعتِ آپلودِ این اینترنت کم است (${f1(s.up)} مگابیت): ارسالِ عکس و دوربین کند می‌شود.` : s.worst > 2000 ? `اتصال به سایت نوسان دارد (بدترین ${fa(s.worst)} میلی‌ثانیه).` : 'اتصال به سرورِ سایت کمی کند است.' });
        else lines.push({ level: 'ok', text: `سرورِ سایت و اینترنت تا آن خوب است (تأخیر ${fa(s.med)} · پردازش ${fa(s.srv ?? 0)} میلی‌ثانیه · آپلود ${f1(s.up || 0)} مگابیت).` });
    }
    if (lk) {
        if (x.rtc && !x.rtc.ok) lines.push({ level: 'bad', text: 'این دستگاه به سرورِ رسانه (صدا و تصویر) وصل نشد؛ قدمِ «مسیرِ صدا و تصویر» علتش را می‌گوید.' });
        const q = x.quality;
        if (q?.loss != null || q?.up != null) {
            if (q.level === 'bad') lines.push({ level: 'bad', text: `مسیرِ این دستگاه تا سرورِ رسانه ضعیف است${q.loss != null ? ` (${f1(q.loss)}٪ بسته گم شد)` : ''} ← علتِ «مشکل ارتباط با رسانه» و قطع‌ووصل همین است. اینترنتِ دیگری (مثلاً وای‌فای به‌جای همراه) را امتحان کنید؛ اگر روی همه‌ی اینترنت‌ها همین بود، مسیر تا VPS مشکل دارد.` });
            else if (q.level === 'warn') lines.push({ level: 'warn', text: 'کیفیتِ صدا و تصویر متوسط است؛ با دوربینِ خاموش بهتر می‌شود.' });
            else lines.push({ level: 'ok', text: 'کیفیتِ صدا و تصویر روی این اینترنت خوب است.' });
        }
        if ((x.drops || 0) > 0) lines.push({ level: 'bad', text: `در همین چند ثانیه‌ی آزمایش ${fa(x.drops)} بار اتصالِ رسانه افتاد ← اینترنتِ این دستگاه ناپایدار است.` });
        if (x.turn && !x.turn.ok) lines.push({ level: x.turn.level === 'bad' ? 'bad' : 'warn', text: 'مسیرِ پشتیبانِ TURN/TLS کار نمی‌کند؛ روی اینترنت‌هایی که UDP را می‌بندند (بیشترِ اینترنت‌های همراه) قطعی پیش می‌آید. راه‌حل در پیامِ قدمِ «مسیرِ پشتیبان» است.' });
        else if (x.turn?.tls) lines.push({ level: 'ok', text: 'مسیرِ پشتیبان (TURN روی TLS، پورتِ ۴۴۳) آماده است: اگر اینترنتی UDP را ببندد هم کلاس وصل می‌شود.' });
    }
    const level = lines.some((l) => l.level === 'bad') ? 'bad' : lines.some((l) => l.level === 'warn') ? 'warn' : 'ok';
    const title = level === 'ok' ? 'این دستگاه و این اینترنت برای کلاس خوب است' : level === 'warn' ? 'کار می‌کند ولی یک حلقه ضعیف است' : 'حلقه‌ی ضعیف پیدا شد';
    return { level, title, lines };
}
