import axios from 'axios';
import * as netstat from './netstat';

// ±۳۰۰ میلی‌ثانیه: پس از یک قطعی، ۳۰ نفر هم‌زمان به هاست هجوم نیاورند
const jitter = (ms) => Math.max(300, ms + Math.round((Math.random() - 0.5) * 600));

/**
 * حلقه‌ی همگام‌سازیِ کلاس با سرور (بدونِ وب‌سوکت؛ روی هاستِ اشتراکی کار می‌کند).
 * - عادی هر ۲ ثانیه؛ هنگامِ اتصال/تبادلِ پیام هر ۰٫۹ ثانیه؛ زبانه‌ی پنهان هر ۵ ثانیه.
 * - سرور فقط وقتی چیزی عوض شده (version) داده‌ی کامل می‌فرستد.
 */
export default class RoomSync {
    constructor(url, onData, onError) {
        this.url = url;
        this.onData = onData;
        this.onError = onError;
        this.v = 0;
        this.msg = 0;
        this.ms = null;
        this.tk = {};   // معلم: ثانیه‌های صحبتِ هر نفر از آخرین همگام‌سازی ({uid: ثانیه})
        this.fastUntil = 0;
        this.timer = null;
        this.running = false;
        this.busy = false;
        this.fails = 0;
    }

    start() {
        if (this.running) return;
        this.running = true;
        this.tick();
    }

    stop() {
        this.running = false;
        clearTimeout(this.timer);
    }

    /** چند ثانیه سریع‌تر همگام شو (پس از فرستادنِ پیامِ اتصال یا کارِ کاربر). */
    fast(ms = 6000) {
        this.fastUntil = Math.max(this.fastUntil, Date.now() + ms);
        if (this.running && !this.busy) { clearTimeout(this.timer); this.timer = setTimeout(() => this.tick(), 120); }
    }

    /** همین حالا همگام شو (بعد از کارِ خودِ کاربر: آخرین وضعیت را بخواه، نه نسخه‌ی کمی قدیمی‌ترِ مشترک). */
    now() {
        this.fresh = true;
        if (this.running && !this.busy) { clearTimeout(this.timer); this.tick(); }
    }

    async tick() {
        if (!this.running) return;
        this.busy = true;
        try {
            const f = this.fresh; this.fresh = false;
            const tkKeys = Object.keys(this.tk).slice(0, 60);
            const tk = tkKeys.length ? Object.fromEntries(tkKeys.map((k) => [k, this.tk[k]])) : null;
            tkKeys.forEach((k) => { delete this.tk[k]; });
            let data;
            const np = netstat.takePayload();
            const t0 = performance.now();
            try {
                ({ data } = await axios.post(this.url, { v: this.v, msg: this.msg, ms: this.ms, ...(f ? { f: 1 } : {}), ...(tk ? { tk } : {}), ...np }, { timeout: 15000 }));
            } catch (e) {
                // نرسید: ثانیه‌های صحبت برای دورِ بعد بماند (هر نفر حداکثر ۳۰)
                if (tk) for (const [k, n] of Object.entries(tk)) this.tk[k] = Math.min(30, (this.tk[k] || 0) + n);
                netstat.putBack(np);
                // ۴۲۲ یعنی خودِ گزارشِ اتصال ایراد داشت: بی‌آن دوباره بفرست، نه این‌که «قطع» حساب شود
                if (e?.response?.status !== 422) netstat.siteFail(e);
                throw e;
            }
            netstat.siteOk(performance.now() - t0, Number(data?.srv));
            this.fails = 0;
            if (data.v) this.v = data.v;
            const msgs = data.state?.messages;
            if (msgs?.length) this.msg = Math.max(this.msg, ...msgs.map((m) => m.id));
            if (data.signals?.length) this.fast();
            this.onData?.(data);
        } catch (e) {
            this.fails += 1;
            this.onError?.(e, this.fails);
        } finally {
            this.busy = false;
        }
        if (!this.running) return;
        const hidden = typeof document !== 'undefined' && document.hidden;
        const wait = this.fails ? Math.min(8000, 1500 * this.fails) : hidden ? 5000 : Date.now() < this.fastUntil ? 900 : 2000;
        this.timer = setTimeout(() => this.tick(), this.fails || wait >= 2000 ? jitter(wait) : wait);
    }
}
