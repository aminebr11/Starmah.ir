import { useEffect, useState } from 'react';
import * as netstat from '@/online/netstat';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]).replace(/\./g, '٫');
const dot = (lv) => (lv === 'ok' ? '🟢' : lv === 'warn' ? '🟡' : lv === 'bad' ? '🔴' : '⚪');
const QF = { excellent: 'عالی', good: 'خوب', poor: 'ضعیف', lost: 'قطع', unknown: 'نامعلوم' };

/**
 * «📶 وضعیتِ اتصالِ من»: دو حلقه جدا — سرورِ سایت و سرورِ رسانه — با عدد و یک توصیه‌ی کوتاه،
 * تا معلم/دانش‌آموز همان لحظه بفهمد مشکل از اینترنتِ خودش است یا از سرور.
 */
export function NetPanel({ onClose, checkUrl, hasMedia }) {
    const [v, setV] = useState(() => netstat.verdict());
    useEffect(() => {
        const up = () => setV(netstat.verdict());
        const off = netstat.subscribe(up);
        const t = setInterval(up, 2000);
        return () => { off(); clearInterval(t); };
    }, []);
    const ms = (x) => (x == null ? '—' : `${fa(x)} میلی‌ثانیه`);
    return (
        <div className="oc-net" role="dialog" aria-label="وضعیتِ اتصالِ من">
            <div className="oc-net-h"><b>📶 وضعیتِ اتصالِ من</b><button type="button" onClick={onClose} aria-label="بستن">×</button></div>
            <div className="oc-net-row">
                <span className="oc-net-k">{dot(v.offline ? 'bad' : v.site)} سرورِ سایت <small>(تخته، گفت‌وگو، آزمون)</small></span>
                <span className="oc-net-v">
                    {v.offline ? 'اینترنتِ دستگاه قطع است' : <>رفت‌وبرگشت {ms(v.srt)} · پردازشِ سرور {ms(v.srv)}</>}
                    {v.fl > 0 && <em> · {fa(v.fl)} بار نرسید{v.lastFail ? ` (آخری: ${failFa(v.lastFail)})` : ''}</em>}
                </span>
            </div>
            {hasMedia && (
                <div className="oc-net-row">
                    <span className="oc-net-k">{dot(v.media)} سرورِ رسانه <small>(صدا و تصویر)</small></span>
                    <span className="oc-net-v">
                        {v.media === 'reconnecting' ? 'در حالِ اتصالِ دوباره…' : v.media === 'lost' ? 'قطع است' : v.media == null ? 'وصل نشده' : <>کیفیت {QF[v.q] || '—'} · تأخیر {ms(v.mrt)}</>}
                        {v.loss != null && <> · گم‌شدنِ بسته {fa(v.loss)}٪</>}
                        {v.up != null && <> · ارسال {fa(v.up)} کیلوبیت</>}
                        {v.rc > 0 && <em> · {fa(v.rc)} بار قطع ({fa(v.downSec)} ثانیه)</em>}
                    </span>
                </div>
            )}
            {v.tip && <p className="oc-net-tip">💡 {v.tip}</p>}
            {!v.tip && v.site === 'ok' && (v.media === 'ok' || !hasMedia) && <p className="oc-net-tip ok">✅ اتصالِ این دستگاه خوب است.</p>}
            <p className="oc-net-help">
                «رفت‌وبرگشت» زیاد ولی «پردازشِ سرور» کم ← اینترنتِ شما. «پردازشِ سرور» زیاد یا خطای ۵۰۸/۵۰۳ ← هاستِ سایت.
                سایت خوب ولی رسانه بد ← مسیر تا سرورِ رسانه.
            </p>
            {checkUrl && <a className="oc-net-check" href={checkUrl} target="_blank" rel="noreferrer">🔍 آزمایشِ کاملِ اتصال (در صفحه‌ی جدا)</a>}
        </div>
    );
}

export const failFa = (k) => ({ timeout: 'زمان تمام شد', net: 'شبکه', offline: 'اینترنت قطع', 508: '۵۰۸ سقفِ منابعِ هاست', 503: '۵۰۳ سرور مشغول', 429: '۴۲۹ درخواستِ زیاد', 500: '۵۰۰ خطای سرور', 502: '۵۰۲', 504: '۵۰۴' }[k] || fa(k));

/** بخشِ «🔌 اتصال و قطعی‌ها» در گزارشِ جلسه (پنجره و نسخه‌ی چاپی). */
export function NetReport({ net }) {
    if (!net) return <div className="oc-empty">این بخش پس از به‌روزرسانیِ سایت ثبت می‌شود.</div>;
    const rows = (net.people || []).filter((r) => r.media_drops || r.sync_fails || r.offline || r.slow || r.poor || r.rec || r.uploads || r.srt != null || r.mrt != null);
    return (
        <div className="oc-netrep">
            <ul className="oc-netrep-v">
                {net.verdict.map((x, i) => <li key={i} className={x.level}>{x.level === 'bad' ? '🔴' : x.level === 'warn' ? '🟡' : '🟢'} {x.text}</li>)}
            </ul>
            {rows.length > 0 && (
                <table className="oc-rep">
                    <thead><tr>
                        <th>نام</th><th title="چند بار صدا و تصویر قطع شد">قطعِ رسانه</th><th title="مجموعِ ثانیه‌های قطعی">مدت</th>
                        <th title="همگام‌سازی با سرورِ سایت که نرسید">نرسیدنِ سایت</th><th title="اینترنتِ خودِ دستگاه قطع شد">قطعِ اینترنت</th>
                        <th title="رفت‌وبرگشتِ سایت / رسانه (میلی‌ثانیه)">تأخیر سایت/رسانه</th><th title="درصدِ بسته‌های گم‌شده">گم‌شدن</th><th>دیگر</th>
                    </tr></thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={r.id}>
                                <td>{r.role === 'host' ? '👩‍🏫 ' : r.role === 'observer' ? '🛡️ ' : ''}{r.name}</td>
                                <td>{r.media_drops ? fa(r.media_drops) : '—'}</td>
                                <td>{r.media_down ? `${fa(r.media_down)} ث` : '—'}</td>
                                <td>{r.sync_fails ? <>{fa(r.sync_fails)}{Object.keys(r.codes || {}).length > 0 && <small> ({Object.entries(r.codes).map(([k, n]) => `${failFa(k)}×${fa(n)}`).join('، ')})</small>}</> : '—'}</td>
                                <td>{r.offline ? fa(r.offline) : '—'}</td>
                                <td>{r.srt != null ? fa(r.srt) : '—'} / {r.mrt != null ? fa(r.mrt) : '—'}</td>
                                <td>{r.loss != null ? `${fa(r.loss)}٪` : '—'}</td>
                                <td>{[r.slow && `کندیِ سرور×${fa(r.slow)}`, r.poor && `کیفیتِ ضعیف×${fa(r.poor)}`, r.rec && `ضبط×${fa(r.rec)}`, r.uploads && `بارگذاری×${fa(r.uploads)}`].filter(Boolean).join('، ') || '—'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
            {(net.shared || []).length > 0 && (
                <p className="oc-netrep-s">⏱️ دقیقه‌هایی که چند نفر با هم قطع شدند: {net.shared.map((x) => `${x.at} (${fa(x.users)} نفر)`).join('، ')}</p>
            )}
        </div>
    );
}
