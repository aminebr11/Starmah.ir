import { Head } from '@inertiajs/react';
import '@/../css/space.css';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]).replace(/\./g, '٫');
const STATE = { active: 'فعال', soon: 'هنوز شروع نشده', expired: 'منقضی شده', disabled: 'غیرفعال', pending: 'در انتظار', rejected: 'رد شده' };

/** «📊 گزارشِ کلاس»: همه‌ی جلسه‌های یک کلاسِ مستقل + جمع‌بندیِ هر دانش‌آموز. قابلِ چاپ و ذخیره به PDF. */
export default function SpaceReport({ r, back }) {
    const t = r.totals;
    return (
        <div className="rp" dir="rtl">
            <Head title={`گزارشِ کلاس — ${r.title}`} />
            <div className="rp-bar rp-noprint">
                <a href={back} className="rp-btn ghost">→ بازگشت</a>
                <button type="button" className="rp-btn" onClick={() => window.print()}>🖨️ چاپ / ذخیره‌ی PDF</button>
            </div>

            <header className="rp-head">
                <div>
                    <small>ستاره ماه · گزارشِ کلاسِ آنلاین</small>
                    <h1>{r.title}</h1>
                    <p>👩‍🏫 {r.host}{r.org ? ` · ${r.org}` : ''} · وضعیت: {STATE[r.state] || r.state}{r.starts ? ` · از ${r.starts}` : ''}{r.expires ? ` تا ${r.expires}` : ''}</p>
                </div>
                <img src="/brand/logo-mark-120.webp" alt="" />
            </header>

            <div className="rp-cards">
                <div><b>{fa(t.sessions)}</b><span>جلسه</span></div>
                <div><b>{fa(t.minutes)}</b><span>دقیقه کلاس</span></div>
                <div><b>{fa(t.students)}</b><span>دانش‌آموز</span></div>
                <div><b>{fa(t.avg)}</b><span>میانگینِ حاضران</span></div>
                <div><b>{fa(t.joins)}</b><span>بار ورود</span></div>
                <div><b>{fa(t.msgs)}</b><span>پیام</span></div>
            </div>

            <section className="rp-sec">
                <h2>👥 دانش‌آموزان (همه‌ی جلسه‌ها)</h2>
                {r.students.length ? (
                    <div className="rp-scroll">
                        <table className="rp-t">
                            <thead><tr><th>#</th><th>نام و نام خانوادگی</th><th>جلسه‌های حاضر</th><th>بار ورود</th><th>دقیقه</th><th>🎤 صحبت</th><th>📷 دوربین</th><th>✋</th><th>💬</th><th>⭐</th><th>اولین / آخرین حضور</th></tr></thead>
                            <tbody>
                                {r.students.map((s, i) => (
                                    <tr key={s.name + i}>
                                        <td>{fa(i + 1)}</td><td className="nm">{s.name}</td>
                                        <td>{fa(s.sessions)} از {fa(s.of)}</td><td>{fa(s.joins)}</td><td>{fa(s.minutes)}</td>
                                        <td>{s.talk ? fa(s.talk) : '—'}</td><td>{s.cam ? fa(s.cam) : '—'}</td><td>{s.hands ? fa(s.hands) : '—'}</td>
                                        <td>{s.msgs ? fa(s.msgs) : '—'}</td><td>{s.stars ? fa(s.stars) : '—'}</td>
                                        <td className="sm">{s.first || '—'}{s.last && s.last !== s.first ? ` ← ${s.last}` : ''}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : <p className="rp-empty">هنوز دانش‌آموزی واردِ این کلاس نشده است.</p>}
            </section>

            <section className="rp-sec">
                <h2>🗂️ جلسه‌ها</h2>
                {r.sessions.length ? (
                    <div className="rp-scroll">
                        <table className="rp-t">
                            <thead><tr><th>تاریخ</th><th>ساعت</th><th>مدت (دقیقه)</th><th>حاضران</th><th>پیام</th><th className="rp-noprint">جزئیات</th></tr></thead>
                            <tbody>
                                {r.sessions.map((s) => (
                                    <tr key={s.id}>
                                        <td>{s.live ? '🟢 ' : ''}{s.date}</td><td>{s.time}</td><td>{fa(s.minutes)}</td><td>{fa(s.present)}</td><td>{fa(s.msgs)}</td>
                                        <td className="rp-noprint"><a href={s.print}>📋 حضور، فعالیت و گفت‌وگو</a></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : <p className="rp-empty">هنوز جلسه‌ای برگزار نشده است.</p>}
            </section>
            <footer className="rp-foot">تهیه‌شده در {r.now} · ستاره ماه</footer>
        </div>
    );
}
