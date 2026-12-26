import { useEffect, useMemo, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import axios from 'axios';
import Avatar from '@/Components/Avatar';
import JalaliDatePicker from '@/Components/JalaliDatePicker';
import Thread from './Thread';
import NewMessage from './NewMessage';
import { DATA, Topic, TopicPick, fa } from './shared';
import '@/../css/inbox.css';

const KINDS = [['all', 'همه'], ['family', '👪 خانواده‌ها'], ['student', '🎒 دانش‌آموزان'], ['staff', '🏫 همکاران'], ['pinned', '📌 سنجاق‌شده'], ['archived', '🗄️ بایگانی']];

/**
 * گفت‌وگوها: شمارنده‌ها (که فیلتر هم هستند)، فهرست، جست‌وجو در سابقه و گفت‌وگوی باز.
 * family = داخلِ «بخشِ والدین» (پشتِ رمز)؛ همان مؤلفه با نشانیِ خودش.
 */
export default function InboxBox({ family = false }) {
    const { inbox, thread = null, topics = {}, classes = [], canStart = false, sms = null } = usePage().props;
    const { threads = [], counts = {} } = inbox || {};
    const page = family ? '/family' : '/messages';
    const api = family ? '/family/messages' : '/messages';
    const [filter, setFilter] = useState('');
    const [kind, setKind] = useState('all');
    const [cls, setCls] = useState('');
    const [show, setShow] = useState(50);
    const [picker, setPicker] = useState(false);
    const [opening, setOpening] = useState(null);
    const [find, setFind] = useState({ q: '', topic: '', from: '', to: '', side: '' });
    const [more, setMore] = useState(false);
    const [found, setFound] = useState(null);
    const searching = !!(find.q.trim() || find.topic || find.from || find.to || find.side);

    // تازه‌شدنِ خودکار (پیام و رسیدِ خواندن) فقط وقتی صفحه جلوی چشم است
    useEffect(() => {
        const t = setInterval(() => { if (!document.hidden && document.hasFocus()) router.reload({ only: DATA.slice(0, 5), async: true, preserveScroll: true, preserveState: true }); }, 25000);
        return () => clearInterval(t);
    }, []);

    useEffect(() => {
        if (!searching) { setFound(null); return undefined; }
        let live = true;
        const t = setTimeout(() => {
            axios.get(`${api}/search`, { params: Object.fromEntries(Object.entries(find).filter(([, v]) => v)) })
                .then((r) => live && setFound(r.data)).catch(() => live && setFound({ people: [], items: [], error: true }));
        }, 350);
        return () => { live = false; clearTimeout(t); };
    }, [find.q, find.topic, find.from, find.to, find.side]);

    const open = (key, m = null) => {
        setPicker(false);
        setOpening(key);
        router.get(page, { t: key, ...(m ? { m } : {}) }, { only: DATA, preserveState: true, preserveScroll: true, onFinish: () => setOpening(null) });
    };
    const close = () => router.get(page, {}, { only: DATA, preserveState: true, preserveScroll: true });

    const list = useMemo(() => threads.filter((t) => {
        if (kind === 'archived' ? !t.archived : (t.archived && !t.unread)) return false;
        if (kind === 'pinned' && !t.pinned) return false;
        if (['family', 'student', 'staff'].includes(kind) && t.kind !== kind) return false;
        if (cls && !(t.classes || []).includes(Number(cls))) return false;
        return filter === 'unread' ? t.unread > 0 : filter === 'waiting' ? t.waiting : filter === 'unseen' ? t.unseen > 0 : true;
    }), [threads, kind, cls, filter]);
    const rich = canStart || threads.length > 8;
    const has = (k) => k === 'all' || threads.some((t) => (k === 'pinned' ? t.pinned : k === 'archived' ? t.archived : t.kind === k));

    const Kpi = ({ k, n, t, tone }) => (
        <button type="button" className={`ib-kpi ${tone} ${filter === k ? 'on' : ''}`} aria-pressed={filter === k} onClick={() => { setFilter(filter === k ? '' : k); setKind('all'); }}>
            <b>{fa(n || 0)}</b><span>{t}</span>
        </button>
    );

    return (
        <div className={`ibx ${thread ? 'has-thread' : ''}`}>
            {(counts.sent > 0 || counts.received > 0) && <div className="ib-kpis">
                <Kpi k="unread" n={counts.unread} t="پیامِ نخوانده" tone="red" />
                <Kpi k="waiting" n={counts.waiting} t="منتظرِ پاسخِ من" tone="amber" />
                <Kpi k="unseen" n={counts.unseen} t="فرستاده‌ام، هنوز نخوانده‌اند" tone="blue" />
                <div className="ib-kpi flat"><b><span>{fa(counts.sent30 || 0)} <small>فرستاده</small></span> <span>{fa(counts.received30 || 0)} <small>دریافتی</small></span></b><span>در ۳۰ روزِ گذشته</span></div>
            </div>}

            <div className="ib-grid">
                <section className="ib-list" aria-label="گفت‌وگوها">
                    <div className="ib-find">
                        <input type="search" value={find.q} onChange={(e) => setFind({ ...find, q: e.target.value })} placeholder="🔎 جست‌وجوی نام یا متنِ پیام…" aria-label="جست‌وجو در پیام‌ها" />
                        <button type="button" className={more ? 'on' : ''} aria-expanded={more} onClick={() => setMore(!more)}>فیلتر</button>
                        {canStart && <button type="button" className="ib-new" onClick={() => setPicker(true)}>＋ پیامِ تازه</button>}
                    </div>
                    {more && (
                        <div className="ib-more">
                            <TopicPick all topics={topics} value={find.topic} onChange={(topic) => setFind({ ...find, topic })} />
                            <div className="ib-dates">
                                <label>از <JalaliDatePicker value={find.from} onChange={(from) => setFind({ ...find, from })} placeholder="تاریخ" /></label>
                                <label>تا <JalaliDatePicker value={find.to} onChange={(to) => setFind({ ...find, to })} placeholder="تاریخ" /></label>
                                <select value={find.side} onChange={(e) => setFind({ ...find, side: e.target.value })} aria-label="فرستاده یا دریافتی">
                                    <option value="">فرستاده و دریافتی</option><option value="sent">فقط فرستاده‌ی من</option><option value="received">فقط دریافتی</option>
                                </select>
                                {searching && <button type="button" onClick={() => setFind({ q: '', topic: '', from: '', to: '', side: '' })}>پاک کردن</button>}
                            </div>
                        </div>
                    )}

                    {searching ? <Found found={found} topics={topics} open={open} /> : (
                        <>
                            {rich && (
                                <div className="ib-kinds">
                                    {KINDS.filter(([k]) => has(k)).map(([k, t]) => <button type="button" key={k} className={kind === k ? 'on' : ''} aria-pressed={kind === k} onClick={() => setKind(k)}>{t}</button>)}
                                    {classes.length > 1 && (
                                        <select value={cls} onChange={(e) => setCls(e.target.value)} aria-label="کلاس">
                                            <option value="">همه‌ی کلاس‌ها</option>{classes.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                        </select>
                                    )}
                                </div>
                            )}
                            {list.length === 0 && (
                                <div className="ib-empty">
                                    {threads.length ? 'با این فیلتر گفت‌وگویی نیست.' : canStart ? 'هنوز گفت‌وگویی نیست. با «پیامِ تازه» شروع کنید.' : 'هنوز کسی برای گفت‌وگو نیست.'}
                                    {(filter || kind !== 'all' || cls) && <button type="button" onClick={() => { setFilter(''); setKind('all'); setCls(''); }}>نمایشِ همه</button>}
                                </div>
                            )}
                            <ul>
                                {list.slice(0, show).map((t) => (
                                    <li key={t.key}>
                                        <button type="button" className={`ib-row k-${t.kind} ${thread?.key === t.key || opening === t.key ? 'on' : ''} ${t.unread ? 'new' : ''}`} onClick={() => open(t.key)}>
                                            <Avatar src={t.photo} name={t.name.replace('خانواده‌ی ', '')} size={42} />
                                            <span className="ib-row-m">
                                                <span className="ib-row-1"><b>{t.name}</b>{t.pinned && <em title="سنجاق‌شده">📌</em>}<time>{t.last?.when}</time></span>
                                                <span className="ib-row-2"><i className="ib-role">{t.role}</i>{t.sub && <small>{t.sub}</small>}</span>
                                                <span className="ib-row-3">
                                                    {t.last ? <span className="ib-last">{t.last.mine && <Tick read={t.last.read} />}{t.last.text}</span> : <span className="ib-last">برای نوشتن لمس کنید</span>}
                                                    {t.unread > 0 && <strong aria-label={`${fa(t.unread)} پیامِ نخوانده`}>{fa(t.unread)}</strong>}
                                                </span>
                                                {t.last && <span className="ib-row-4">{fa(t.sent)} فرستاده · {fa(t.received)} دریافتی{t.unseen > 0 && ` · ${fa(t.unseen)} هنوز نخوانده`}{' '}{t.waiting && !t.unread && <u>منتظرِ پاسخ</u>}</span>}
                                            </span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                            {list.length > show && <button type="button" className="ib-morebtn" onClick={() => setShow(show + 100)}>نمایشِ {fa(list.length - show)} گفت‌وگوی دیگر</button>}
                        </>
                    )}
                </section>

                {thread ? <Thread key={thread.key} thread={thread} info={threads.find((t) => t.key === thread.key)} topics={topics} api={api} page={page} close={close} staff={canStart} sms={sms} />
                    : <section className="ib-thread ib-blank"><div><span>💬</span>یک گفت‌وگو را باز کنید.<small>✓ یعنی فرستاده شد، ✓✓ یعنی خوانده شد.</small></div></section>}
            </div>

            {picker && <NewMessage close={() => setPicker(false)} open={open} classes={classes} />}
        </div>
    );
}

export function Tick({ read }) {
    return <span className={`ib-tick ${read ? 'read' : ''}`} title={read ? 'خوانده شد' : 'فرستاده شد'} aria-label={read ? 'خوانده شد' : 'فرستاده شد'}>{read ? '✓✓' : '✓'}</span>;
}

function Found({ found, topics, open }) {
    if (!found) return <div className="ib-empty">در حالِ جست‌وجو…</div>;
    if (found.error) return <div className="ib-empty">جست‌وجو انجام نشد. اینترنت را بررسی کنید و دوباره بزنید.</div>;
    if (!found.items.length && !found.people.length) return <div className="ib-empty">چیزی پیدا نشد.</div>;
    return (
        <>
            {found.people.length > 0 && <div className="ib-people">{found.people.map((p) => <button type="button" key={p.key} onClick={() => open(p.key)}><b>{p.name}</b> <small>{p.role}</small></button>)}</div>}
            <ul>
                {found.items.map((r) => (
                    <li key={r.id}>
                        <button type="button" className="ib-row hit" onClick={() => open(r.key, r.id)}>
                            <span className="ib-row-m">
                                <span className="ib-row-1"><b>{r.name}</b><time>{r.when}</time></span>
                                <span className="ib-row-3"><span className="ib-hit">{r.mine ? <><Tick read={r.read} />شما: </> : null}{r.text}</span></span>
                                <Topic k={r.topic} topics={topics} />
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
            {found.full && <div className="ib-empty">تازه‌ترین نتیجه‌ها نشان داده شد؛ برای دقیق‌تر شدن، تاریخ یا موضوع بگذارید.</div>}
        </>
    );
}
