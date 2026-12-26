import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import Avatar from '@/Components/Avatar';
import { Tick } from './Box';
import { DATA, GrowText, ReadyTexts, Topic, TopicPick, fa } from './shared';

/** گفت‌وگوی باز. روی گوشی تمام‌صفحه می‌شود تا جعبه‌ی نوشتن زیرِ منو یا کیبورد نرود. */
export default function Thread({ thread, info, topics, api, page, close, staff, sms }) {
    const { errors = {}, auth } = usePage().props;
    const [text, setText] = useState('');
    const [topic, setTopic] = useState('');
    const [tools, setTools] = useState(false);
    const [busy, setBusy] = useState(false);
    const [edit, setEdit] = useState(null);
    const [line, setLine] = useState(thread.firstUnread);
    const wrap = useRef(null);
    const scroll = useRef(null);
    const older = useRef(null);
    const items = thread.items;
    const last = items[items.length - 1]?.id;
    const target = new URLSearchParams(window.location.search).get('m');
    const [hit, setHit] = useState(target);

    useEffect(() => { if (thread.firstUnread) setLine(thread.firstUnread); }, [thread.firstUnread]);

    // جای اسکرول: پیامِ پیداشده ← خطِ «پیام‌های تازه» ← آخرین پیام
    useLayoutEffect(() => {
        const s = scroll.current;
        if (!s) return;
        if (older.current !== null) { s.scrollTop = s.scrollHeight - older.current; older.current = null; return; }
        const el = (hit && s.querySelector(`[data-id="${hit}"]`)) || s.querySelector('.ib-line');
        s.scrollTop = el ? el.offsetTop - s.clientHeight / 3 : s.scrollHeight;
        if (hit) setTimeout(() => setHit(null), 2600);
    }, [last, items.length]);

    useEffect(() => {
        const root = document.documentElement;
        root.classList.add('ib-open');
        const vv = window.visualViewport;
        const fit = () => {
            wrap.current?.style.setProperty('--vh', `${Math.round(vv?.height || window.innerHeight)}px`);
            wrap.current?.style.setProperty('--vt', `${Math.round(vv?.offsetTop || 0)}px`);
        };
        fit();
        vv?.addEventListener('resize', fit);
        vv?.addEventListener('scroll', fit);
        return () => { root.classList.remove('ib-open'); vv?.removeEventListener('resize', fit); vv?.removeEventListener('scroll', fit); };
    }, []);

    const opt = { only: DATA, preserveScroll: true, preserveState: true };
    const send = () => {
        if (!text.trim() || busy) return;
        setBusy(true);
        router.post(api, { to: thread.key, body: text, topic: topic || null }, { ...opt, onSuccess: () => { setText(''); setTopic(''); setTools(false); setLine(null); setHit(null); }, onFinish: () => setBusy(false) });
    };
    const save = () => router.put(`${api}/${edit.id}`, { body: edit.body }, { ...opt, onSuccess: () => setEdit(null) });
    const del = (id) => { if (window.confirm('این پیام برای هر دو طرف حذف شود؟')) router.delete(`${api}/${id}`, opt); };
    const state = (d) => router.post(`${api}/state`, { key: thread.key, ...d }, opt);
    const moreOld = () => {
        older.current = scroll.current.scrollHeight - scroll.current.scrollTop;
        router.get(page, { t: thread.key, n: items.length + 100 }, { ...opt, replace: true });
    };
    const remind = () => {
        if (window.confirm(`به ${thread.name} پیامکِ یادآوری فرستاده شود؟ از سهمیه‌ی پیامک کم می‌شود و متنِ پیام در آن نمی‌آید.`)) router.post('/messages/remind', { keys: [thread.key] }, opt);
    };
    const err = errors.body || errors.sms;

    let day = null;
    return (
        <section className={`ib-thread k-${thread.kind}`} ref={wrap} aria-label={`گفت‌وگو با ${thread.name}`}>
            <header>
                <button type="button" className="ib-back" onClick={close} aria-label="برگشت به فهرست">→</button>
                <Avatar src={thread.photo} name={thread.name.replace('خانواده‌ی ', '')} size={40} />
                <div className="ib-who"><b>{thread.name}</b><small>{thread.role}{thread.sub ? ` · ${thread.sub}` : ''}</small></div>
                {staff && info?.last && (
                    <div className="ib-acts">
                        {info.unseen > 0 && sms?.ok && thread.reach !== false && <button type="button" onClick={remind} title="یادآوری با پیامک">📩<span>یادآوری</span></button>}
                        <button type="button" className={info.pinned ? 'on' : ''} onClick={() => state({ pinned: !info.pinned })} title={info.pinned ? 'برداشتنِ سنجاق' : 'سنجاق بالای فهرست'}>📌<span>{info.pinned ? 'برداشتن' : 'سنجاق'}</span></button>
                        <button type="button" className={info.archived ? 'on' : ''} onClick={() => state({ archived: !info.archived })} title="بایگانی: پاسخ لازم ندارد">🗄️<span>{info.archived ? 'برگرداندن' : 'بایگانی'}</span></button>
                    </div>
                )}
            </header>

            {thread.reach === false && (
                <div className="ib-warn">⚠️ این خانواده هنوز نه «رمزِ والدین» دارد و نه حسابِ والد؛ تا یکی را نداشته باشد پیام را نمی‌بیند. <Link href={(auth?.roles ?? []).includes('teacher') ? '/teacher/students' : '/school/students'}>تنظیمِ رمز</Link></div>
            )}

            <div className="ib-scroll" ref={scroll}>
                {thread.more && <button type="button" className="ib-morebtn" onClick={moreOld}>پیام‌های قدیمی‌تر</button>}
                {items.length === 0 && <div className="ib-empty">هنوز پیامی نیست. اولین پیام را بنویسید 👋</div>}
                {items.map((m) => {
                    const newDay = m.day !== day;
                    day = m.day;
                    return (
                        <div key={m.id} className="ib-cell">
                            {newDay && <div className="ib-day"><span>{m.day}</span></div>}
                            {line === m.id && <div className="ib-line"><span>پیام‌های تازه</span></div>}
                            <div data-id={m.id} className={`ib-msg ${m.mine ? 'me' : ''} ${hit === m.id ? 'hit' : ''}`}>
                                {(m.title || m.topic || m.group) && <div className="ib-tags"><Topic k={m.topic} topics={topics} />{m.group && m.mine && <span className="ib-topic">📨 گروهی</span>}{m.title && <b>{m.title}</b>}</div>}
                                {edit?.id === m.id ? (
                                    <div className="ib-edit">
                                        <GrowText value={edit.body} onChange={(body) => setEdit({ ...edit, body })} max={260} autoFocus aria-label="ویرایشِ پیام" />
                                        <div><button type="button" onClick={save} disabled={!edit.body.trim()}>ذخیره</button><button type="button" onClick={() => setEdit(null)}>انصراف</button></div>
                                    </div>
                                ) : <p>{m.body}</p>}
                                <footer>
                                    {m.own && edit?.id !== m.id && <><button type="button" onClick={() => setEdit({ id: m.id, body: m.body })}>ویرایش</button><button type="button" onClick={() => del(m.id)}>حذف</button></>}
                                    <time>{m.edited ? 'ویرایش‌شده · ' : ''}{m.time}</time>
                                    {m.mine && <span className="ib-seen"><Tick read={!!m.read} />{m.read ? ` خوانده شد ${m.read}` : ' هنوز نخوانده'}</span>}
                                </footer>
                            </div>
                        </div>
                    );
                })}
            </div>

            {thread.canWrite ? (
                <div className="ib-compose">
                    {err && <div className="ib-err" role="alert">{err}</div>}
                    {tools && <><TopicPick topics={topics} value={topic} onChange={setTopic} />{staff && thread.kind === 'family' && <ReadyTexts topic={topic} onPick={(b, k) => { setText(b); setTopic(k); }} />}</>}
                    <div className="ib-send">
                        {(staff || thread.key[0] === 'f') && <button type="button" className={`ib-plus ${tools ? 'on' : ''}`} aria-expanded={tools} onClick={() => setTools(!tools)} title="موضوع و متنِ آماده">{topic ? <Topic k={topic} topics={topics} /> : '🏷️ موضوع'}</button>}
                        <GrowText value={text} onChange={setText} placeholder="پیام را بنویسید…" aria-label="متنِ پیام"
                            onKeyDown={(e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); send(); } }} />
                        <button type="button" className="ib-go" onClick={send} disabled={busy || !text.trim()}>{busy ? '…' : 'ارسال'}</button>
                    </div>
                    {text.length > 2700 && <small className="ib-left">{fa(3000 - text.length)} نویسه‌ی دیگر</small>}
                </div>
            ) : <div className="ib-compose ib-closed">این سابقه فقط خواندنی است؛ این فرد اکنون در کلاس یا مدرسه‌ی شما نیست.</div>}
        </section>
    );
}
