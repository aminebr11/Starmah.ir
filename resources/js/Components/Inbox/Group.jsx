import { useEffect, useMemo, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { KIND, usePeople } from './NewMessage';
import { GrowText, ReadyTexts, Topic, TopicPick, fa, plain } from './shared';

/** یک متن برای چند نفر: هر کس جدا می‌گیرد، جدا پاسخ می‌دهد و معلوم است چه کسی خوانده. */
export default function Group() {
    const { topics = {}, classes = [], groups, sms, errors = {}, canGroup } = usePage().props;
    const people = usePeople();
    const [kind, setKind] = useState('family');
    const [cls, setCls] = useState('');
    const [q, setQ] = useState('');
    const [sel, setSel] = useState(() => new Set());
    const [text, setText] = useState('');
    const [topic, setTopic] = useState('');
    const [busy, setBusy] = useState(false);
    useEffect(() => { router.reload({ only: ['groups'] }); }, []);

    const list = useMemo(() => (people || []).filter((p) => p.kind === kind && (!cls || (p.classes || []).includes(Number(cls))) && (!q || plain(p.name).includes(plain(q)))), [people, kind, cls, q]);
    const all = list.length > 0 && list.every((p) => sel.has(p.key));
    const noWay = (people || []).filter((p) => p.reach === false && sel.has(p.key)).length;
    const toggle = (k) => setSel((s) => { const n = new Set(s); n.has(k) ? n.delete(k) : n.add(k); return n; });
    const toggleAll = () => setSel((s) => { const n = new Set(s); list.forEach((p) => (all ? n.delete(p.key) : n.add(p.key))); return n; });
    const send = () => {
        if (!window.confirm(`این پیام برای ${fa(sel.size)} گیرنده فرستاده شود؟`)) return;
        setBusy(true);
        router.post('/messages/group', { keys: [...sel], body: text, topic: topic || null }, {
            preserveScroll: true, preserveState: true, onFinish: () => setBusy(false),
            onSuccess: () => { setText(''); setSel(new Set()); setTopic(''); router.reload({ only: ['groups'] }); },
        });
    };
    if (!canGroup) return <div className="ibx"><div className="ib-empty">برای پیامِ گروهی باید به‌روزرسانیِ پایگاه‌داده انجام شود.</div></div>;

    return (
        <div className="ibx ib-two">
            <section className="ib-card">
                <h3>۱. گیرنده‌ها</h3>
                <div className="ib-kinds">
                    {Object.entries(KIND).map(([k, t]) => <button type="button" key={k} className={kind === k ? 'on' : ''} onClick={() => { setKind(k); setSel(new Set()); }}>{t}</button>)}
                    {classes.length > 1 && <select value={cls} onChange={(e) => setCls(e.target.value)} aria-label="کلاس"><option value="">همه‌ی کلاس‌ها</option>{classes.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>}
                </div>
                <input type="search" className="ib-in" value={q} onChange={(e) => setQ(e.target.value)} placeholder="🔎 نام…" aria-label="جست‌وجوی گیرنده" />
                <label className="ib-check all"><input type="checkbox" checked={all} onChange={toggleAll} disabled={!list.length} /> انتخابِ همه ({fa(list.length)} نفر)</label>
                <div className="ib-checks">
                    {people === null && <div className="ib-empty">در حالِ آوردنِ نام‌ها…</div>}
                    {people === false && <div className="ib-empty">فهرست نیامد. صفحه را تازه کنید.</div>}
                    {list.map((p) => <label key={p.key} className="ib-check"><input type="checkbox" checked={sel.has(p.key)} onChange={() => toggle(p.key)} /><span>{p.name} <small>{p.sub}</small>{p.reach === false && <em> راهِ دیدن ندارد</em>}</span></label>)}
                </div>
                {noWay > 0 && <div className="ib-warn">⚠️ {fa(noWay)} خانواده‌ی انتخاب‌شده هنوز نه «رمزِ والدین» دارد و نه حسابِ والد؛ تا یکی را نداشته باشد پیام را نمی‌بیند.</div>}
                <h3>۲. متن</h3>
                <TopicPick topics={topics} value={topic} onChange={setTopic} />
                {kind === 'family' && <ReadyTexts topic={topic} onPick={(b, k) => { setText(b); setTopic(k); }} />}
                <GrowText className="ib-in" value={text} onChange={setText} max={300} placeholder="متنِ پیام…" aria-label="متنِ پیامِ گروهی" style={{ minHeight: 110 }} />
                {(errors.body || errors.keys) && <div className="ib-err">{errors.body || errors.keys}</div>}
                <button type="button" className="ib-go wide" disabled={busy || !sel.size || !text.trim()} onClick={send}>{busy ? 'در حالِ فرستادن…' : sel.size ? `ارسال برای ${fa(sel.size)} نفر` : 'اول گیرنده را انتخاب کنید'}</button>
            </section>

            <section className="ib-card">
                <h3>پیام‌های گروهیِ من</h3>
                {!groups && <div className="ib-empty">…</div>}
                {groups?.length === 0 && <div className="ib-empty">هنوز پیامِ گروهی نفرستاده‌اید.</div>}
                {groups?.map((g) => <Sent key={g.id} g={g} topics={topics} sms={sms} />)}
            </section>
        </div>
    );
}

function Sent({ g, topics, sms }) {
    const { errors = {} } = usePage().props;
    const [rows, setRows] = useState(null);
    const [asked, setAsked] = useState(false);
    const load = () => { if (rows) setRows(null); else axios.get(`/messages/group/${g.id}`).then((r) => setRows(r.data.rows)).catch(() => setRows([])); };
    const unread = (rows || []).filter((r) => !r.read);
    const pct = Math.round((g.seen / Math.max(1, g.n)) * 100);
    const remind = () => {
        if (!window.confirm(`پیامکِ یادآوری برای ${fa(Math.min(300, unread.length))} نفری که نخوانده‌اند فرستاده شود؟ از سهمیه‌ی پیامک کم می‌شود.`)) return;
        setAsked(true);
        router.post('/messages/remind', { keys: unread.slice(0, 300).map((r) => r.key) }, { preserveScroll: true, preserveState: true, only: ['flash', 'errors', 'sms'] });
    };
    return (
        <article className="ib-sent">
            <div className="ib-tags"><Topic k={g.topic} topics={topics} /><time>{g.when}</time></div>
            <p>{g.body}</p>
            <div className="ib-bar" role="img" aria-label={`${fa(g.seen)} از ${fa(g.n)} خوانده‌اند`}><i style={{ width: `${pct}%` }} /></div>
            <div className="ib-sent-f"><b>{fa(g.seen)} از {fa(g.n)} نفر خوانده‌اند</b><button type="button" aria-expanded={!!rows} onClick={load}>{rows ? 'بستن' : 'چه کسانی؟'}</button></div>
            {rows && (
                <>
                    {unread.length > 0 && sms?.ok && <button type="button" className="ib-morebtn" onClick={remind}>📩 یادآوری با پیامک به {fa(unread.length)} نفر</button>}
                    {asked && errors.sms && <div className="ib-err">{errors.sms}</div>}
                    <ul className="ib-readers">{rows.map((r) => <li key={r.key}><Link href={`/messages?t=${r.key}`}>{r.name}</Link>{r.read ? <span className="ok">✓✓ {r.read}</span> : <span className="no">نخوانده</span>}</li>)}</ul>
                </>
            )}
        </article>
    );
}
