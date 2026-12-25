import '../../css/kid.css';
import { Link } from '@inertiajs/react';
import ReadAloud from '@/Components/ReadAloud';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const N = ['', 'یک', 'دو', 'سه'];

/** «امروز چه کنم؟» — حداکثر سه کار. برای والد همان فهرست است، بدونِ دکمه. */
export default function TodayCard({ today, parent = false, readAloud = true, side = null }) {
    if (!today) return null;
    const { items = [], more = 0, done = 0 } = today;
    const title = parent ? 'کارهای امروزش' : 'امروز چه کنم؟';
    const sub = items.length
        ? (parent ? 'از او بپرسید کدام را اول انجام می‌دهد؛ جواب را شما نگویید.' : `${N[items.length]} کارِ کوچک داری. از اولی شروع کن.`)
        : null;
    const speech = `${title} ${items.map((i, k) => `${N[k + 1]}: ${i.title}، ${i.hint}`).join('. ')}`;

    return (
        <section className="td-card" aria-label={title}>
            <div className="td-h">
                <div><h2>{title}</h2>{sub && <p>{sub}</p>}</div>
                {readAloud && items.length > 0 && <ReadAloud text={speech} style={{ boxShadow: '0 3px 0 #cdd7ee', background: '#eef2fb' }} />}
                {side}
            </div>
            {items.length > 0 ? (
                <ul className="td-list">
                    {items.map((i, k) => (
                        <li key={`${i.kind}${k}`} className={`td-item ${i.kind}`}>
                            <span className="td-ic" aria-hidden="true">{i.icon}</span>
                            <span className="td-tx"><b>{i.title}</b><span>{i.hint}</span></span>
                            {!parent && <Link href={i.href} className="td-go">{i.cta}</Link>}
                        </li>
                    ))}
                </ul>
            ) : (
                <div className="td-free">
                    <span className="em" aria-hidden="true">{done ? '🎉' : '🌤️'}</span>
                    {parent
                        ? (done ? 'کارهای امروزش را انجام داده است.' : 'برای امروز کاری ثبت نشده است.')
                        : done
                            ? <><b>کارهای امروزت تمام شد؛ آفرین!</b><br />حالا وقتِ بازی و استراحت است.</>
                            : <><b>امروز کارِ تازه‌ای نداری.</b><br />اگر دوست داری، سری به <Link href="/game-world" style={{ color: '#2f5fc4', fontWeight: 800 }}>دنیای بازی‌ها</Link> بزن.</>}
                </div>
            )}
            {more > 0 && (parent
                ? <span className="td-more">و {fa(more)} کارِ دیگر برای روزهای بعد</span>
                : <Link href="/missions" className="td-more">{fa(more)} کارِ دیگر هم هست؛ بعداً می‌توانی ببینی ←</Link>)}
        </section>
    );
}
