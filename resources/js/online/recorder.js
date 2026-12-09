import axios from 'axios';
import { W, H } from './Board';

/**
 * ضبطِ کلاس روی مرورگرِ معلم: تصویرِ صحنه (تخته یا صفحه‌ی اشتراکی + دوربینِ معلم)
 * با صدای معلم و بچه‌ها. هر ۱۰ ثانیه یک تکه بارگذاری می‌شود تا در پایان فایلِ
 * بزرگی منتظرِ بارگذاری نماند و اگر صفحه بسته شد، ضبط تا همان‌جا محفوظ بماند.
 */
export default class ClassRecorder {
    constructor({ uploadUrl, finishUrl, getStage, getAudioTracks, onState }) {
        this.uploadUrl = uploadUrl;
        this.finishUrl = finishUrl;
        this.getStage = getStage;            // () => { mode: board|screen|cam, canvases:[], screen:HTMLVideoElement|null, cam:HTMLVideoElement|null }
        this.getAudioTracks = getAudioTracks; // () => MediaStreamTrack[]
        this.onState = onState;
        this.seq = 0;
        this.saved = 0;      // تکه‌هایی که به سرور رسید
        this.failed = 0;
        this.queue = Promise.resolve();
        // شناسه‌ی این ضبط از سمتِ مرورگر: اگر پاسخِ تکه‌ی اول گم شد، تکه‌ی تکراری ضبطِ دوم نسازد
        this.key = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 10)}`;
    }

    static supported() {
        return typeof MediaRecorder !== 'undefined' && !!HTMLCanvasElement.prototype.captureStream;
    }

    /**
     * آیفون/آیپد: کشیدنِ پیوسته‌ی تصویر و AudioContextِ دوم، صدای کلاس (WebRTC) و صفحه را قفل می‌کند
     * و فایلِ Safari هم MP4 است. ضبط فقط روی رایانه.
     */
    static mobile() {
        if (typeof navigator === 'undefined') return false;
        return /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }

    start() {
        // ۹۶۰×۵۴۰ و ۸ فریم: برای تخته و صفحه کاملاً خوانا، و نصفِ بارِ قبلی روی پردازنده و آپلودِ معلم
        const CW = 960; const CH = 540;
        const c = document.createElement('canvas');
        c.width = CW; c.height = CH;
        this.canvas = c;
        const g = c.getContext('2d');
        const draw = () => {
            const s = this.getStage();
            g.fillStyle = '#fff'; g.fillRect(0, 0, CW, CH);
            if (s.mode === 'cam' && s.cam?.videoWidth) {
                const v = s.cam; const k = Math.min(CW / v.videoWidth, CH / v.videoHeight);
                g.fillStyle = '#120d2b'; g.fillRect(0, 0, CW, CH);
                g.drawImage(v, (CW - v.videoWidth * k) / 2, (CH - v.videoHeight * k) / 2, v.videoWidth * k, v.videoHeight * k);
                return;
            }
            if (s.mode === 'screen' && s.screen?.videoWidth) {
                const v = s.screen; const k = Math.min(CW / v.videoWidth, CH / v.videoHeight);
                g.fillStyle = '#111'; g.fillRect(0, 0, CW, CH);
                g.drawImage(v, (CW - v.videoWidth * k) / 2, (CH - v.videoHeight * k) / 2, v.videoWidth * k, v.videoHeight * k);
            } else {
                for (const cv of s.canvases || []) if (cv?.width) g.drawImage(cv, 0, 0, CW, (CW * H) / W);
            }
            if (s.cam?.videoWidth) {
                const r = 69; const x = CW - r - 16; const y = CH - r - 16;
                g.save(); g.beginPath(); g.arc(x, y, r, 0, Math.PI * 2); g.clip();
                const v = s.cam; const k = Math.max((2 * r) / v.videoWidth, (2 * r) / v.videoHeight);
                g.drawImage(v, x - (v.videoWidth * k) / 2, y - (v.videoHeight * k) / 2, v.videoWidth * k, v.videoHeight * k);
                g.restore();
                g.lineWidth = 4; g.strokeStyle = '#fff'; g.beginPath(); g.arc(x, y, r, 0, Math.PI * 2); g.stroke();
            }
        };
        // صفحه‌ی پیدا: هم‌گام با نقاشیِ مرورگر (requestAnimationFrame) تا با تخته و ویدئو رقابت نکند؛
        // زبانه‌ی پنهان: rAF نمی‌آید، پس با تایمر (مرورگر آن را کُند می‌کند ولی ضبط متوقف نمی‌شود)
        this.on = true;
        let last = 0;
        const loop = () => {
            if (!this.on) return;
            const t = performance.now();
            if (t - last >= 120) { last = t; try { draw(); } catch { /* */ } }
            if (document.hidden) this.timer = setTimeout(loop, 125);
            else this.raf = requestAnimationFrame(loop);
        };
        this.vis = () => { cancelAnimationFrame(this.raf); clearTimeout(this.timer); loop(); };
        document.addEventListener('visibilitychange', this.vis);
        draw();
        loop();

        const AC = window.AudioContext || window.webkitAudioContext;
        this.ac = new AC();
        this.dest = this.ac.createMediaStreamDestination();
        // صدای «سکوت» همیشه جریان دارد: بدونِ آن، وقتی میکِ هیچ‌کس روشن نیست، کروم هیچ تکه‌ای
        // از فیلم نمی‌سازد و چیزی ذخیره نمی‌شد.
        try { this.silence = this.ac.createConstantSource(); this.silence.offset.value = 0; this.silence.connect(this.dest); this.silence.start(); } catch { /* */ }
        this.ac.resume?.().catch(() => {});
        this.sources = new Map();
        this.mixAudio();
        this.mixTimer = setInterval(() => this.mixAudio(), 3000);

        const stream = new MediaStream([...c.captureStream(8).getVideoTracks(), ...this.dest.stream.getAudioTracks()]);
        const types = ['video/webm;codecs=vp8,opus', 'video/webm;codecs=vp9,opus', 'video/webm'];
        const mimeType = types.find((t) => MediaRecorder.isTypeSupported?.(t)) || '';
        // ۴۵۰ کیلوبیت: هر تکه‌ی ۱۰ ثانیه‌ای حدودِ ۶۰۰ کیلوبایت (قبلاً ~۹۵۰) — آپلودِ ضبط با صدا و تصویرِ معلم رقابتِ کمتری دارد
        this.rec = new MediaRecorder(stream, { mimeType, videoBitsPerSecond: 450_000, audioBitsPerSecond: 48_000 });
        this.isMp4 = /mp4/i.test(this.rec.mimeType || mimeType);
        this.rec.ondataavailable = (e) => { if (e.data?.size) this.push(e.data); };
        this.rec.onstop = () => this.onState?.('stopped');
        this.started = Date.now();
        this.rec.start(10_000);
        this.onState?.('recording');
    }

    /** صداهای تازه (کسی که تازه اجازه‌ی صحبت گرفته) به ضبط اضافه شوند. */
    mixAudio() {
        const tracks = this.getAudioTracks().filter((t) => t && t.readyState === 'live');
        const ids = new Set(tracks.map((t) => t.id));
        for (const [id, src] of this.sources) if (!ids.has(id)) { try { src.disconnect(); } catch { /* */ } this.sources.delete(id); }
        for (const t of tracks) {
            if (this.sources.has(t.id)) continue;
            const src = this.ac.createMediaStreamSource(new MediaStream([t]));
            src.connect(this.dest);
            this.sources.set(t.id, src);
        }
    }

    push(blob) {
        const seq = this.seq++;
        // تکه‌ها یکی‌یکی می‌روند (هیچ‌وقت هم‌زمان)؛ اگر بیش از ۲ تکه در صف ماند، آپلودِ این اینترنت از ضبط عقب است:
        // هشدار داده می‌شود ولی هیچ تکه‌ای دور ریخته نمی‌شود
        this.pending = (this.pending || 0) + 1;
        if (this.pending > 2 && !this.lagging) { this.lagging = true; this.onState?.('lag', `${this.pending}`); }
        this.queue = this.queue.then(async () => {
            const fd = new FormData();
            fd.append('seq', String(seq));
            fd.append('key', this.key);
            fd.append('chunk', new File([blob], `part-${seq}.${this.isMp4 ? 'mp4' : 'webm'}`, { type: this.isMp4 ? 'video/mp4' : 'video/webm' }));
            for (let i = 0; i < 3; i += 1) {
                // شناسه‌ی همین ضبط (از پاسخِ تکه‌ی اول) تا تکه‌ها به همان فایل اضافه شوند
                if (this.recId) fd.set('rec', String(this.recId));
                try {
                    const { data } = await axios.post(this.uploadUrl, fd, { timeout: 120000 });
                    if (data?.rec) this.recId = data.rec;
                    this.saved += 1;
                    return;
                } catch (e) { this.lastErr = e?.response?.status || (e?.code === 'ECONNABORTED' ? 'timeout' : 'net'); await new Promise((r) => setTimeout(r, 2000 * (i + 1))); }
            }
            this.failed += 1;
            this.onState?.('error', `${this.lastErr || ''}`);
        }).finally(() => {
            this.pending -= 1;
            if (this.lagging && this.pending <= 1) { this.lagging = false; this.onState?.('ok'); }
        });
    }

    async stop() {
        if (!this.rec) return;
        await new Promise((res) => { this.rec.addEventListener('stop', res, { once: true }); try { this.rec.stop(); } catch { res(); } });
        this.on = false;
        cancelAnimationFrame(this.raf); clearTimeout(this.timer); clearInterval(this.mixTimer);
        document.removeEventListener('visibilitychange', this.vis);
        try { await this.ac.close(); } catch { /* */ }
        await this.queue;
        this.rec = null;
        if (this.finishUrl && this.saved) await axios.post(this.finishUrl, { duration_ms: Date.now() - this.started, rec: this.recId || null }).catch(() => {});
        return { saved: this.saved, failed: this.failed };
    }
}
