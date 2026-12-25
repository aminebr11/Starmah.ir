import '../../css/kid.css';
import { useState } from 'react';
import { router } from '@inertiajs/react';
import ReadAloud from '@/Components/ReadAloud';
import TodayCard from '@/Components/TodayCard';

const KEY = 'family-big';
const readBig = () => { try { return localStorage.getItem(KEY) === '1'; } catch { return false; } };

/** بالای بخشِ والدین: سه جمله‌ی ساده، کارهای امروز و «آفرینِ خانواده». بقیه با «جزئیات» باز می‌شود. */
export default function FamilyTop({ name = '', summary, today, cheers, cheerUrl, children, below = null, tools = null }) {
    const [big, setBig] = useState(readBig);
    const [more, setMore] = useState(false);
    const toggle = () => setBig((v) => { try { localStorage.setItem(KEY, v ? '0' : '1'); } catch { /* */ } return !v; });

    return (
        <div className={`fm ${big ? 'big' : ''}`}>
            <div className="fm-tools">
                <button type="button" className={`fm-tg ${big ? 'on' : ''}`} aria-pressed={big} onClick={toggle}>🔎 متنِ درشت</button>
                {summary && <ReadAloud text={summary.lines.map((l) => l.text).join(' ')} style={{ minHeight: 40 }} />}
                {tools}
            </div>
            {summary && (
                <section className="fm-card">
                    <h2 className="fm-h">این هفته‌ی {name}</h2>
                    {summary.lines.map((l) => <div key={l.icon} className="fm-line"><span aria-hidden="true">{l.icon}</span><span>{l.text}</span></div>)}
                    {summary.activity && (
                        <details className="fm-steps">
                            <summary>{summary.activity.emoji} بازیِ «{summary.activity.title}» چطور است؟</summary>
                            <ol>{summary.activity.steps.map((s) => <li key={s}>{s}</li>)}</ol>
                            {summary.activity.tip && <div>💡 {summary.activity.tip}</div>}
                        </details>
                    )}
                </section>
            )}
            {cheers && <CheerBox cheers={cheers} url={cheerUrl} />}
            <TodayCard today={today} parent readAloud={false} />
            {below}
            <button type="button" className="fm-more" aria-expanded={more} onClick={() => setMore(!more)}>{more ? '▲ بستنِ جزئیات' : '📊 جزئیات و نمودارها'}</button>
            {more && children}
        </div>
    );
}

function CheerBox({ cheers, url }) {
    const [pick, setPick] = useState(null);
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState(null);
    const [ok, setOk] = useState(false);
    const body = text.trim() || pick?.text || '';
    const send = () => {
        setBusy(true); setErr(null); setOk(false);
        router.post(url, { emoji: pick?.emoji || cheers.ready[0].emoji, text: body }, {
            preserveScroll: true,
            onSuccess: () => { setPick(null); setText(''); setOk(true); },
            onError: (e) => setErr(Object.values(e)[0]),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <section className="fm-card">
            <h2 className="fm-h">💛 آفرینِ خانواده</h2>
            <p className="fm-sub">یک جمله انتخاب کنید یا خودتان بنویسید. فرزندتان آن را بالای صفحه‌ی خودش می‌بیند.</p>
            <div className="fm-cheers">
                {cheers.ready.map((c) => (
                    <button key={c.text} type="button" aria-pressed={pick === c} className={pick === c ? 'on' : ''} onClick={() => { setPick(c); setText(''); }}><em>{c.emoji}</em>{c.text}</button>
                ))}
            </div>
            <div className="fm-send">
                <input className="input" maxLength={120} value={text} onChange={(e) => setText(e.target.value)} placeholder="یا جمله‌ی خودتان…" aria-label="جمله‌ی خودتان" />
                <button type="button" className="btn" disabled={busy || !body} onClick={send}>{busy ? 'در حالِ ارسال…' : 'فرستادن'}</button>
            </div>
            {ok && <div role="status" style={{ color: '#14744a', fontSize: 14, fontWeight: 800, marginTop: 8 }}>💛 فرستاده شد؛ بالای صفحه‌ی خودش می‌بیند.</div>}
            {err && <div style={{ color: '#c0353f', fontSize: 13.5, marginTop: 6 }}>{err}</div>}
            {cheers.sent.length > 0 && (
                <ul className="fm-sent">{cheers.sent.map((c) => <li key={c.id}>{c.emoji} {c.text} · {c.date}{c.seen ? ' · دیده شد ✓' : ''}</li>)}</ul>
            )}
        </section>
    );
}
