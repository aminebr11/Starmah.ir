import { useState } from 'react';
import { Head } from '@inertiajs/react';
import '@/../css/space.css';
import { failFa } from '@/online/net';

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

            {r.net && (
                <section className="rp-sec">
                    <h2>🔌 اتصال و قطعی‌ها</h2>
                    <ul className="rp-netv">
                        {r.net.verdict.map((x, i) => <li key={i} className={x.level}>{x.level === 'bad' ? '🔴' : x.level === 'warn' ? '🟡' : '🟢'} {x.text}</li>)}
                    </ul>
                    {r.net.people.some((x) => x.media_drops || x.sync_fails || x.offline) && (
                        <div className="rp-scroll">
                            <table className="rp-t">
                                <thead><tr><th>نام</th><th>قطعِ رسانه</th><th>مدتِ قطعی</th><th>نرسیدنِ سایت</th><th>قطعِ اینترنت</th><th>تأخیر سایت/رسانه</th><th>گم‌شدنِ بسته</th></tr></thead>
                                <tbody>
                                    {r.net.people.filter((x) => x.media_drops || x.sync_fails || x.offline).map((x) => (
                                        <tr key={x.id}>
                                            <td className="nm">{x.role === 'host' ? '👩‍🏫 ' : ''}{x.name}</td><td>{x.media_drops ? fa(x.media_drops) : '—'}</td><td>{x.media_down ? `${fa(x.media_down)} ث` : '—'}</td>
                                            <td>{x.sync_fails ? `${fa(x.sync_fails)}${Object.keys(x.codes || {}).length ? ` (${Object.entries(x.codes).map(([k, n]) => `${failFa(k)}×${fa(n)}`).join('، ')})` : ''}` : '—'}</td>
                                            <td>{x.offline ? fa(x.offline) : '—'}</td><td>{x.srt != null ? fa(x.srt) : '—'} / {x.mrt != null ? fa(x.mrt) : '—'}</td><td>{x.loss != null ? `${fa(x.loss)}٪` : '—'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <p className="rp-note">تأخیر به میلی‌ثانیه. اگر چند نفر در یک دقیقه با هم قطع شده‌اند مشکل از سرور است؛ اگر تک‌تک، از اینترنتِ همان افراد.</p>
                </section>
            )}

            {(r.exams || []).length > 0 && (
                <section className="rp-sec">
                    <h2>📝 آزمون</h2>
                    {r.exams.map((x) => (
                        <div key={x.id} className="rp-scroll">
                            <b>{x.title}</b>
                            <table className="rp-t"><thead><tr><th>#</th><th>نام</th><th>نمره</th></tr></thead>
                                <tbody>{x.rows.map((y, i) => <tr key={i}><td>{fa(i + 1)}</td><td className="nm">{y.name}</td><td>{fa(y.score)} از {fa(y.max)}{y.shadow ? ' 👻 ثبت نشد' : ''}</td></tr>)}</tbody></table>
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
