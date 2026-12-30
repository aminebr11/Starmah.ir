import '@/../css/rank.css';
import { useEffect, useRef, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import ThemedDash from '@/Layouts/ThemedDash';
import { Podium } from '@/Components/Prizes';
import MahooBuddy from '@/Components/MahooBuddy';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const MEDAL = { 1: '🥇', 2: '🥈', 3: '🥉' };
const VIEWS = [
    { key: 'weeks', label: 'هفته‌ها', unit: 'هفته', prev: 'هفته‌ی پیش' },
    { key: 'months', label: 'ماه‌ها', unit: 'ماه', prev: 'ماهِ پیش' },
    { key: 'total', label: 'کل', unit: 'کل' },
];

/** بهترین رتبه‌ی یک فهرست (اگر تکرار شده، تازه‌ترینش). */
const bestOf = (list) => list.reduce((b, p) => (p.rank && (!b || p.rank <= b.rank) ? p : b), null);

/** جمله‌ی مهربان: حرفش همیشه «قدمِ بعدیِ خودت» است. */
function words(p, view) {
    if (!p.rank) {
        if (view.key === 'total') return 'هنوز امتیازی نداری؛ با اولین مأموریت، رتبه‌ات این‌جا می‌آید 🌱';
        return p.current ? `این ${view.unit} هنوز امتیازی نگرفته‌ای. با یک مأموریت، رتبه‌ات این‌جا می‌آید 🌱` : `در این ${view.unit} امتیازی ثبت نشده است. اشکالی ندارد؛ امروز روزِ تازه‌ای است 🌱`;
    }
    if (p.rank === 1) return p.current === false ? `در این ${view.unit} نفرِ اولِ کلاس بودی! 👑` : 'تو نفرِ اولِ کلاسی! 👑 همین‌طور ادامه بده.';
    if (p.delta > 0) return `${fa(p.delta)} پله بالاتر از ${view.prev} رفتی! 👏`;
    if (p.current === false) return `در این ${view.unit} ${fa(p.xp)} امتیاز جمع کردی. آفرین به تلاشت! 💪`;
    return `فقط ${fa(p.gap)} امتیاز تا نفرِ بالاتر مانده؛ می‌توانی! 💪`;
}

/** کارتِ بزرگِ بالای صفحه: این هفته، این ماه، کل. */
function Tile({ title, icon, p, on, onClick }) {
    return (
        <button type="button" className={`rk-tile ${on ? 'on' : ''}`} onClick={onClick} aria-pressed={on}>
            <span className="rk-tile-t">{icon} {title}</span>
            {p?.rank
                ? <><span className="rk-num">{MEDAL[p.rank] ?? ''}{fa(p.rank)}</span><span className="rk-of">از {fa(p.size)} نفر</span></>
                : <><span className="rk-num none">—</span><span className="rk-of">هنوز بدونِ رتبه</span></>}
        </button>
    );
}

/** مسیرِ رتبه: ستونِ بلندتر یعنی رتبه‌ی بهتر؛ لمسِ هر ستون همان بازه را باز می‌کند. */
function Path({ list, sel, best, onPick, unit }) {
    const ref = useRef(null);
    useEffect(() => {
        const box = ref.current; const el = box?.querySelector('.on');
        if (el) box.scrollLeft += el.getBoundingClientRect().left - box.getBoundingClientRect().left - (box.clientWidth - el.clientWidth) / 2;
    }, [sel, list]);
    return (
        <div className="rk-path" ref={ref} role="group" aria-label={`رتبه‌ی من در هر ${unit}`}>
            {list.map((p) => (
                <button type="button" key={p.key} className={`${p.key === sel ? 'on' : ''} ${p.rank ? '' : 'none'}`} onClick={() => onPick(p.key)}
                    aria-label={`${p.label}: ${p.rank ? `نفرِ ${fa(p.rank)} از ${fa(p.size)}` : 'بدونِ رتبه'}`} aria-current={p.key === sel || undefined}>
                    <b>{p.key === best?.key ? '🏅' : ''}{p.rank ? fa(p.rank) : '—'}</b>
                    <i style={{ height: p.rank ? 14 + ((p.size - p.rank + 1) / p.size) * 78 : 8 }} />
                    <span>{unit === 'هفته' ? p.label.replace('هفته‌ی ', 'هفته ') : p.tick}</span>
                </button>
            ))}
        </div>
    );
}

/** «رتبه‌ی من»: جای من در کلاس، برای هر هفته، هر ماه و کلِ فعلی. */
export default function Rank() {
    const { ranks } = usePage().props;
    const { classroom, weeks = [], months = [], total, year } = ranks;
    const [tab, setTab] = useState('weeks');
    const [pick, setPick] = useState({ weeks: weeks.at(-1)?.key, months: months.at(-1)?.key });

    if (!classroom) {
        return (
            <ThemedDash title="رتبه‌ی من" active="rank">
                <div className="rk-card rk-empty"><MahooBuddy size={92} mood="wave" />
                    <h2>هنوز در کلاسی نیستی</h2><p>وقتی معلم تو را به کلاس اضافه کند، رتبه‌ات این‌جا دیده می‌شود.</p></div>
            </ThemedDash>
        );
    }

    const view = VIEWS.find((v) => v.key === tab);
    const list = { weeks, months }[tab] ?? null;
    const at = list ? Math.max(0, list.findIndex((p) => p.key === pick[tab])) : 0;
    const p = list ? list[at] : total;
    const best = list ? bestOf(list) : null;
    const go = (key) => setPick({ ...pick, [tab]: key });
    const open = (key) => { setTab(key); if (key !== 'total') setPick({ ...pick, [key]: { weeks, months }[key].at(-1).key }); };

    return (
        <ThemedDash title="رتبه‌ی من" active="rank">
            <div className="rk-tiles">
                <Tile title="این هفته" icon="📅" p={weeks.at(-1)} on={tab === 'weeks' && at === weeks.length - 1} onClick={() => open('weeks')} />
                <Tile title="این ماه" icon="🌙" p={months.at(-1)} on={tab === 'months' && at === months.length - 1} onClick={() => open('months')} />
                <Tile title="کلِ فعلی" icon="⭐" p={total} on={tab === 'total'} onClick={() => open('total')} />
            </div>

            <section className="rk-card">
                <div className="rk-tabs" role="tablist" aria-label="بازه‌ی رتبه">
                    {VIEWS.map((v) => <button type="button" role="tab" aria-selected={tab === v.key} key={v.key} className={tab === v.key ? 'on' : ''} onClick={() => setTab(v.key)}>{v.label}</button>)}
                </div>

                {list ? (
                    <div className="rk-nav">
                        <button type="button" onClick={() => go(list[at - 1].key)} disabled={at === 0} aria-label={`${view.unit}ِ قبل`}>→</button>
                        <label>
                            <select value={p.key} onChange={(e) => go(e.target.value)} aria-label={`انتخابِ ${view.unit}`}>
                                {[...list].reverse().map((x) => <option key={x.key} value={x.key}>{x.label}{x.current ? ` (این ${view.unit})` : x.range ? ` · از ${x.tick}` : ''}</option>)}
                            </select>
                            <small>{p.range ?? `از اول تا آخرِ ${p.label}`}</small>
                        </label>
                        <button type="button" onClick={() => go(list[at + 1].key)} disabled={at === list.length - 1} aria-label={`${view.unit}ِ بعد`}>←</button>
                    </div>
                ) : <p className="rk-sub">همه‌ی امتیازهایی که از روزِ اول تا امروز گرفته‌ای</p>}

                <div className="rk-me">
                    <MahooBuddy size={84} mood={p.rank && (p.rank <= 3 || p.delta > 0) ? 'happy' : 'wave'} />
                    <div>
                        <div className="rk-big">{p.rank ? <>نفرِ <b>{fa(p.rank)}</b> از {fa(p.size)}</> : 'بدونِ رتبه'}</div>
                        <p>{words(p, view)}</p>
                    </div>
                </div>

                <ul className="rk-facts">
                    <li><b>{fa(p.xp)}</b><span>{list ? `امتیازِ این ${view.unit}` : 'امتیازِ کل'}</span></li>
                    {p.rank > 1 && <li><b>{fa(p.gap)}</b><span>امتیاز تا نفرِ بالاتر</span></li>}
                    {!!p.delta && <li className={p.delta > 0 ? 'up' : ''}><b>{p.delta > 0 ? '▲' : '▼'} {fa(Math.abs(p.delta))}</b><span>پله نسبت به {view.prev}</span></li>}
                    {best && <li><b>🏅 {fa(best.rank)}</b><span>بهترین رتبه‌ات ({best.label})</span></li>}
                </ul>

                {(!p.rank || p.current !== false) && <Link href="/missions" className="rk-go">🎯 مأموریتِ امروز</Link>}
            </section>

            {list && list.length > 1 && (
                <section className="rk-card">
                    <h2>📈 مسیرِ رتبه‌ی من</h2>
                    <p className="rk-sub">سالِ تحصیلیِ {year} · ستونِ بلندتر یعنی رتبه‌ی بهتر. روی هر {view.unit} بزن.</p>
                    <Path list={list} sel={p.key} best={best} onPick={go} unit={view.unit} />
                </section>
            )}

            <section className="rk-card">
                <h2>🏆 سه نفرِ اولِ کلاسِ {classroom}</h2>
                <p className="rk-sub">{list ? p.label : 'از روزِ اول تا امروز'}</p>
                {p.top.length > 0 ? <Podium items={p.top} /> : <p className="rk-sub">سکو در این بازه خالی است.</p>}
                <p className="rk-note">🔒 رتبه‌ی تو به هم‌کلاسی‌هایت نشان داده نمی‌شود، مگر این‌که جزوِ سه نفرِ اول باشی.</p>
            </section>
        </ThemedDash>
    );
}
