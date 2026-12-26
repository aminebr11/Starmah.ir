import { useEffect } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import Avatar from '@/Components/Avatar';
import { fa } from './shared';

/** پاسخ‌گوییِ معلم‌ها برای مدیر: فقط عدد. متنِ گفت‌وگوها بینِ معلم و خانواده می‌ماند. */
export default function Stats() {
    const { stats } = usePage().props;
    useEffect(() => { router.reload({ only: ['stats'] }); }, []);
    if (!stats) return <div className="ibx"><div className="ib-empty">در حالِ شمردن…</div></div>;
    const rows = [...stats.rows].sort((a, b) => b.waiting - a.waiting || b.received - a.received);
    const sum = (k) => rows.reduce((s, r) => s + (r[k] || 0), 0);
    const cell = (l, v, c = '') => <div className={c}><b>{v}</b><small>{l}</small></div>;

    return (
        <div className="ibx">
            <p className="ib-note">🔒 این‌جا فقط تعداد دیده می‌شود. متنِ پیام‌ها بینِ معلم و خانواده می‌ماند. پیام‌های خودِ شما با معلم‌ها حساب نشده است.</p>
            <div className="ib-kpis">
                <div className="ib-kpi flat"><b>{fa(sum('sent'))}</b><span>فرستاده‌ی معلم‌ها در {fa(stats.days)} روز</span></div>
                <div className="ib-kpi flat"><b>{fa(sum('received'))}</b><span>دریافتیِ معلم‌ها در {fa(stats.days)} روز</span></div>
                <div className="ib-kpi flat"><b>{fa(sum('waiting'))}</b><span>گفت‌وگوی بی‌پاسخ</span></div>
            </div>
            {rows.length === 0 && <div className="ib-empty">هنوز معلمی ثبت نشده است.</div>}
            <div className="ib-stats">
                {rows.map((r) => (
                    <article key={r.id} className="ib-card">
                        <header><Avatar src={r.photo} name={r.name} size={38} /><div><b>{r.name}</b><small>{fa(r.families)} گفت‌وگو با خانواده{r.last ? ` · آخرین پیام: ${r.last}` : ''}</small></div><Link href={`/messages?t=u${r.id}`} className="ib-link">پیام</Link></header>
                        <div className="ib-nums">
                            {cell('فرستاده', fa(r.sent))}
                            {cell('از آن‌ها خوانده شده', r.sent ? `${fa(Math.round((r.seen / r.sent) * 100))}٪` : '—')}
                            {cell('دریافتی', fa(r.received))}
                            {cell('نخوانده‌ی معلم', fa(r.unread), r.unread ? 'warn' : '')}
                            {cell('بی‌پاسخ', fa(r.waiting), r.waiting ? 'warn' : '')}
                            {cell('قدیمی‌ترین انتظار', r.oldest === null ? '—' : r.oldest === 0 ? 'امروز' : `${fa(r.oldest)} روز`, r.oldest >= 3 ? 'bad' : '')}
                        </div>
                    </article>
                ))}
            </div>
        </div>
    );
}
