import { useState } from 'react';
import { Head } from '@inertiajs/react';
import '@/../css/space.css';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]).replace(/\./g, '٫');
const LEVEL = { high: ['فعال', 'hi'], mid: ['متوسط', 'mid'], low: ['کم‌فعالیت', 'lo'], absent: ['غایب', 'ab'] };

/** «🖨️ نسخه‌ی چاپیِ گزارشِ جلسه»: حضور، چند بار ورود، فعالیت و گفت‌وگو. */
export default function ReportPrint({ r, back }) {
    const [chat, setChat] = useState(true);
    const msgs = (r.chat || []).filter((m) => m.kind !== 'system');
    return (
        <div className="rp" dir="rtl">
            <Head title={`گزارشِ جلسه — ${r.title}`} />
            <div className="rp-bar rp-noprint">
                {back && <a href={back} className="rp-btn ghost">→ بازگشت</a>}
                <label className="rp-chk"><input type="checkbox" checked={chat} onChange={(e) => setChat(e.target.checked)} /> گفت‌وگو هم چاپ شود</label>
                <button type="button" className="rp-btn" onClick={() => window.print()}>🖨️ چاپ / ذخیره‌ی PDF</button>
            </div>

            <header className="rp-head">
                <div>
                    <small>ستاره ماه · گزارشِ جلسه‌ی کلاسِ آنلاین</small>
                    <h1>{r.space?.title || r.title}</h1>
                    <p>{r.teacher ? `👩‍🏫 ${r.teacher}` : ''}{r.space?.org ? ` · ${r.space.org}` : ''}{r.date ? ` · 🗓️ ${r.date}` : ''}{r.time ? ` · ساعت ${r.time}` : ''}</p>
                </div>
                <img src="/brand/logo-mark-120.webp" alt="" />
            </header>

            <div className="rp-cards">
                <div><b>{fa(r.present)}</b><span>حاضر{r.total > r.present ? ` از ${fa(r.total)}` : ''}</span></div>
                <div><b>{fa(r.length)}</b><span>دقیقه</span></div>
                <div><b>{fa(r.rows.reduce((n, x) => n + (x.joins || 0), 0))}</b><span>بار ورود</span></div>
                <div><b>{fa(r.messages)}</b><span>پیام</span></div>
            </div>

            <section className="rp-sec">
                <h2>📋 حضور و فعالیت</h2>
                {r.rows.length ? (
                    <div className="rp-scroll">
                        <table className="rp-t">
                            <thead><tr><th>#</th><th>نام</th><th>حضور</th><th>ورود</th><th>آخرین حضور</th><th>چند بار آمد</th><th>دقیقه</th><th>🎤</th><th>📷</th><th>✋</th><th>💬</th><th>📊 سؤال</th><th>⭐</th><th>فعالیت</th></tr></thead>
                            <tbody>
                                {r.rows.map((x, i) => {
                                    const [lv, cls] = LEVEL[x.level] || ['—', ''];
                                    return (
                                        <tr key={x.id} className={x.present ? '' : 'abs'}>
                                            <td>{fa(i + 1)}</td><td className="nm">{x.name}</td><td>{x.present ? '✅' : '❌'}</td>
                                            <td>{x.first || '—'}</td><td>{x.last || '—'}</td><td>{x.joins ? fa(x.joins) : '—'}</td><td>{fa(x.minutes)}</td>
                                            <td>{x.talk ? fa(x.talk) : '—'}</td><td>{x.cam ? fa(x.cam) : '—'}</td><td>{x.hands ? fa(x.hands) : '—'}</td>
                                            <td>{x.msgs ? fa(x.msgs) : '—'}</td><td>{x.polls ? fa(x.polls) : '—'}</td><td>{x.stars ? fa(x.stars) : '—'}</td>
                                            <td><span className={`rp-lv ${cls}`}>{lv}{x.present ? ` ${fa(x.score)}٪` : ''}</span></td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                ) : <p className="rp-empty">کسی در این جلسه حاضر نبود.</p>}
                <p className="rp-note">🎤 و 📷: دقیقه‌ی صحبت و دوربین · ✋: بارِ دستِ بالا · 💬: پیام · 📊: پاسخ به سؤالِ سریع</p>
            </section>

            {(r.exams || []).length > 0 && (
                <section className="rp-sec">
                    <h2>📝 آزمون</h2>
                    {r.exams.map((x) => (
                        <div key={x.id} className="rp-scroll">
                            <b>{x.title}</b>
                            <table className="rp-t"><thead><tr><th>#</th><th>نام</th><th>نمره</th></tr></thead>
                                <tbody>{x.rows.map((y, i) => <tr key={i}><td>{fa(i + 1)}</td><td className="nm">{y.name}</td><td>{fa(y.score)} از {fa(y.max)}</td></tr>)}</tbody></table>
                        </div>
                    ))}
                </section>
            )}

            <section className={`rp-sec ${chat ? '' : 'rp-noprint'}`}>
                <h2>💬 گفت‌وگو ({fa(msgs.length)})</h2>
                {msgs.length ? (
                    <ol className="rp-chat">
                        {msgs.map((m) => (
                            <li key={m.id} className={m.teacher ? 't' : ''}><time>{m.at}</time><b>{m.teacher ? '👩‍🏫 ' : ''}{m.name}:</b> <span>{m.body}</span>{m.hidden && <em> (پنهان‌شده)</em>}</li>
                        ))}
                    </ol>
                ) : <p className="rp-empty">در این جلسه پیامی نوشته نشد.</p>}
            </section>
        </div>
    );
}
