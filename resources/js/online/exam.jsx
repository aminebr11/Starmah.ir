import { useEffect, useRef, useState } from 'react';
import mt from '@/lib/mathText';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const mmss = (ms) => { const s = Math.max(0, Math.ceil(ms / 1000)); return s >= 60 ? `${fa(Math.floor(s / 60))}:${fa(String(s % 60).padStart(2, '0'))}` : fa(s); };

/** زمانِ باقی‌مانده تا `ends` (با اختلافِ ساعتِ سرور)، هر ۲۰۰ میلی‌ثانیه. */
export function useLeft(ends, skew) {
    const [now, setNow] = useState(() => Date.now() + skew);
    useEffect(() => {
        if (!ends) return undefined;
        const t = setInterval(() => setNow(Date.now() + skew), 200);
        return () => clearInterval(t);
    }, [ends, skew]);
    return ends ? Math.max(0, ends - now) : 0;
}

/** حلقه‌ی شمارشِ معکوس (سبز → زرد → قرمز). */
function Ring({ left, dur }) {
    const f = dur > 0 ? Math.min(1, left / dur) : 0;
    const r = 26; const c = 2 * Math.PI * r;
    const tone = f > 0.5 ? '#22c55e' : f > 0.2 ? '#f59e0b' : '#ef4444';
    return (
        <div className={`oc-ex-ring ${f <= 0.2 && left > 0 ? 'hurry' : ''}`} aria-label={`${mmss(left)} ثانیه`}>
            <svg viewBox="0 0 64 64" aria-hidden="true">
                <circle cx="32" cy="32" r={r} fill="none" stroke="#ede9fe" strokeWidth="7" />
                <circle cx="32" cy="32" r={r} fill="none" stroke={tone} strokeWidth="7" strokeLinecap="round"
                    strokeDasharray={c} strokeDashoffset={c * (1 - f)} transform="rotate(-90 32 32)" style={{ transition: 'stroke-dashoffset .2s linear' }} />
            </svg>
            <b>{mmss(left)}</b>
        </div>
    );
}

function Dots({ n, pos }) {
    if (n > 24) return <div className="oc-ex-count">سؤالِ {fa(pos + 1)} از {fa(n)}</div>;
    return (
        <div className="oc-ex-dots" aria-label={`سؤالِ ${fa(pos + 1)} از ${fa(n)}`}>
            {Array.from({ length: n }, (_, i) => <i key={i} className={i < pos ? 'done' : i === pos ? 'cur' : ''} />)}
        </div>
    );
}

const stars = (pct) => (pct >= 90 ? 3 : pct >= 60 ? 2 : pct >= 30 ? 1 : 0);

/**
 * کارتِ آزمونِ کلاسی برای دانش‌آموز (روی صحنه‌ی کلاس؛ صدای معلم ادامه دارد).
 * ex: داده‌ی سرور (phase, q, mine, reveal, result, …)
 */
export function ExamStage({ ex, skew, onAnswer, onTick, onClose }) {
    const left = useLeft(ex.phase === 'end' ? 0 : ex.ends, skew);
    const [pick, setPick] = useState(null);          // پاسخی که همین الان زده شد (پیش از تأییدِ سرور)
    const [text, setText] = useState('');
    const [sending, setSending] = useState(false);
    const [min, setMin] = useState(false);            // کوچک‌شده (برای دیدنِ تخته)؛ با سؤالِ تازه خودش باز می‌شود
    const qKey = `${ex.id}:${ex.k}:${ex.q?.i ?? ''}`;
    const fired = useRef('');

    // سؤالِ تازه → پاک‌کردنِ پاسخِ محلی
    useEffect(() => { setPick(null); setText(''); setSending(false); setMin(false); }, [qKey]);
    // پایانِ زمانِ مرحله → فوراً وضعیتِ تازه بگیر
    useEffect(() => {
        if (ex.paused || ex.phase === 'end' || !ex.ends) return;
        const key = `${qKey}:${ex.phase}:${ex.ends}`;
        if (left <= 0 && fired.current !== key) { fired.current = key; onTick?.(); }
    }, [left, ex.phase, ex.ends, ex.paused, qKey, onTick]);

    const mine = ex.mine ?? pick;
    if (min && ex.phase !== 'end') {
        return <button type="button" className="oc-ex-pill" onClick={() => setMin(false)}>📝 برگرد به آزمون{ex.ends && ex.phase === 'question' ? ` · ${mmss(left)}` : ''}</button>;
    }
    const locked = mine !== null && mine !== undefined && mine !== '';
    const send = async (value) => {
        if (locked || sending || ex.paused) return;
        setPick(value); setSending(true);
        const ok = await onAnswer(ex.k, value);
        setSending(false);
        if (!ok) setPick(null);
    };

    // ── پایان: کارنامه ──
    if (ex.phase === 'end') {
        const r = ex.result;
        const pct = r && r.max ? Math.round((100 * r.score) / r.max) : 0;
        return (
            <div className="oc-ex oc-ex-end" role="dialog" aria-label="نتیجه‌ی آزمون">
                <button type="button" className="oc-ex-x" onClick={onClose} aria-label="بستن">×</button>
                <div className="oc-ex-title">🏁 {ex.title}</div>
                {r?.grading ? (
                    <><div className="oc-ex-big">⏳</div><div className="oc-ex-msg">در حالِ تصحیح… چند لحظه صبر کن.</div></>
                ) : r ? (
                    <>
                        <div className="oc-ex-stars" aria-label={`${fa(stars(pct))} ستاره`}>{[0, 1, 2].map((i) => <span key={i} className={i < stars(pct) ? 'on' : ''}>⭐</span>)}</div>
                        <div className="oc-ex-score"><b>{fa(r.score)}</b> از {fa(r.max)}</div>
                        <div className="oc-ex-msg">{pct >= 90 ? '🎉 عالی بود! آفرین!' : pct >= 60 ? '👏 خیلی خوب!' : pct >= 30 ? '💪 خوب بود؛ دفعه‌ی بعد بهتر!' : '🌱 تمرین کن، دفعه‌ی بعد بهتر می‌شود!'}</div>
                        {r.pending && <div className="oc-ex-note">✍️ سؤالِ تشریحی را معلم تصحیح می‌کند.</div>}
                        {r.ranking === 'pending' && <div className="oc-ex-note">⏳ رتبه‌ها چند لحظه دیگر…</div>}
                        {r.of > 1 && <div className="oc-ex-place">رتبه‌ی تو: <b>{fa(r.place)}</b> از {fa(r.of)}</div>}
                        {r.top?.length > 0 && (
                            <ol className="oc-ex-top">
                                {r.top.map((t, i) => <li key={i}><span>{['🥇', '🥈', '🥉'][i]}</span>{t.name}<b>{fa(t.score)}</b></li>)}
                            </ol>
                        )}
                    </>
                ) : <div className="oc-ex-msg">این آزمون برای تو ثبت نشد (دیر رسیدی 🙂).</div>}
            </div>
        );
    }

    if (ex.paused) {
        return <div className="oc-ex oc-ex-wait" role="status"><div className="oc-ex-big">⏸️</div><div className="oc-ex-msg">معلم آزمون را چند لحظه نگه داشته…</div></div>;
    }
    if (ex.phase === 'ready' || (!ex.q && ex.phase !== 'done')) {
        return (
            <div className="oc-ex oc-ex-wait" role="status">
                <div className="oc-ex-title">📝 {ex.title}</div>
                <div className="oc-ex-big">{left > 0 ? fa(Math.ceil(left / 1000)) : '🚀'}</div>
                <div className="oc-ex-msg">آماده باش! {fa(ex.n)} سؤال {ex.mode === 'free' ? '— هر کس با سرعتِ خودش' : '— همه با هم'}</div>
            </div>
        );
    }
    if (ex.phase === 'done') {
        return (
            <div className="oc-ex oc-ex-wait" role="status">
                <div className="oc-ex-big">✅</div>
                <div className="oc-ex-msg">همه‌ی سؤال‌ها را جواب دادی! منتظرِ بقیه بمان…</div>
                {ex.end_all && <div className="oc-ex-note">پایانِ آزمون تا {mmss(Math.max(0, ex.end_all - (Date.now() + skew)))}</div>}
            </div>
        );
    }

    const q = ex.q;
    const rv = ex.phase === 'reveal' ? ex.reveal : null;
    const total = rv ? Object.values(rv.counts || {}).reduce((a, b) => a + b, 0) : 0;
    const choiceList = q.type === 'tf' && !q.choices?.length ? ['درست', 'نادرست'] : q.choices || [];
    return (
        <div className={`oc-ex ${rv ? (rv.ok ? 'right' : rv.ok === false ? 'wrong' : '') : ''}`} role="dialog" aria-label="سؤالِ آزمون">
            <div className="oc-ex-head">
                <button type="button" className="oc-ex-min" onClick={() => setMin(true)} aria-label="کوچک کردن" title="کوچک کن تا تخته را ببینی">▾</button>
                <Dots n={ex.n} pos={ex.pos ?? ex.k} />
                {ex.phase === 'question' ? <Ring left={left} dur={ex.dur} /> : <div className="oc-ex-ring done">{rv ? (rv.ok ? '🎉' : rv.ok === false ? '💪' : '👀') : '⏭️'}</div>}
            </div>
            <div className="oc-ex-q">{mt(q.prompt)}</div>
            {q.media && <img className="oc-ex-img" src={q.media} alt="" loading="eager" />}

            {(q.type === 'mc' || q.type === 'tf') && (
                <div className={`oc-ex-opts ${choiceList.length > 4 ? 'many' : ''}`}>
                    {choiceList.map((c, i) => {
                        const isMine = mine === c;
                        const isOk = rv && rv.correct === c;
                        const n = rv?.counts?.[c] || 0;
                        return (
                            <button key={`${i}:${c}`} type="button" disabled={locked || !!rv || ex.phase !== 'question'}
                                className={`c${i % 6} ${isMine ? 'mine' : ''} ${isOk ? 'ok' : ''} ${rv && isMine && !isOk ? 'bad' : ''}`}
                                onClick={() => send(c)}>
                                <span>{c}</span>
                                {rv && total > 0 && <small>{fa(Math.round((100 * n) / total))}٪</small>}
                            </button>
                        );
                    })}
                </div>
            )}
            {(q.type === 'blank' || q.type === 'desc') && (
                <form className="oc-ex-write" onSubmit={(e) => { e.preventDefault(); if (text.trim()) send(text.trim()); }}>
                    {q.type === 'desc'
                        ? <textarea value={locked ? String(mine) : text} onChange={(e) => setText(e.target.value)} disabled={locked || !!rv} rows={3} maxLength={300} placeholder="جوابت را بنویس…" />
                        : <input value={locked ? String(mine) : text} onChange={(e) => setText(e.target.value)} disabled={locked || !!rv} maxLength={120} placeholder="جای خالی را پر کن…" autoComplete="off" />}
                    {!locked && !rv && <button type="submit" disabled={!text.trim() || sending}>ثبت ✓</button>}
                </form>
            )}

            <div className="oc-ex-foot" aria-live="polite">
                {rv ? (
                    <>
                        {rv.ok === true ? '🎉 آفرین! درست بود.' : rv.ok === false ? '💪 این بار نشد.' : locked ? '✍️ ثبت شد.' : '⏰ وقت تمام شد.'}
                        {rv.ok !== true && rv.correct && q.type !== 'desc' && <span className="oc-ex-ans"> جوابِ درست: <b>{rv.correct}</b></span>}
                        {rv.explanation && <div className="oc-ex-why">💡 {mt(rv.explanation)}</div>}
                    </>
                ) : ex.phase === 'reveal' ? '⏭️ سؤالِ بعدی…'
                    : sending ? '📤 در حالِ فرستادن…'
                        : locked ? (ex.mode === 'free' ? '✓ ثبت شد' : '✓ جوابت ثبت شد؛ منتظرِ بقیه…')
                            : q.type === 'mc' || q.type === 'tf' ? 'گزینه‌ی درست را بزن' : 'بنویس و «ثبت» را بزن'}
                {ex.mode === 'free' && !locked && !rv && <button type="button" className="oc-ex-skip" disabled={sending} onClick={async () => { setSending(true); await onAnswer(ex.k, null, true); setSending(false); }}>رد شو ⏭️</button>}
            </div>
        </div>
    );
}

/** نشانِ کوچکِ آزمون روی صحنه‌ی معلم: سؤالِ چندم، زمان، چند نفر جواب داده‌اند. */
export function ExamChip({ ex, skew, onOpen, onClose }) {
    const left = useLeft(ex.phase === 'end' ? 0 : ex.ends, skew);
    const students = ex.rows?.length || 0;
    const label = ex.phase === 'end' ? '🏁 آزمون تمام شد — نتیجه'
        : ex.paused ? '⏸️ آزمون نگه داشته شده'
            : ex.phase === 'ready' ? `📝 آزمون تا ${fa(Math.ceil(left / 1000))} ثانیه‌ی دیگر`
                : ex.mode === 'free' ? `📝 آزمونِ آزاد · ${mmss(left)} · ${fa(ex.rows?.filter((r) => r.done).length || 0)}/${fa(students)} تمام`
                    : `📝 سؤالِ ${fa(ex.k + 1)} از ${fa(ex.n)} · ${ex.phase === 'question' ? mmss(left) : 'نمایشِ جواب'} · ${fa(ex.q?.answered ?? 0)}/${fa(students)} جواب`;
    const [closing, setClosing] = useState(false);
    if (ex.phase === 'end' && onClose) {
        // معلم روی گوشی: بستنِ کارتِ نتیجه از همین‌جا، بی‌آنکه پنل را باز کند
        return (
            <div className="oc-ex-chip has-x">
                <button type="button" onClick={onOpen}>{label}</button>
                <button type="button" className="x" disabled={closing} aria-label="بستنِ کارتِ نتیجه برای همه" title="بستنِ کارتِ نتیجه برای همه"
                    onClick={async () => { setClosing(true); try { await onClose(); } finally { setClosing(false); } }}>{closing ? '…' : '×'}</button>
            </div>
        );
    }
    return <button type="button" className="oc-ex-chip" onClick={onOpen}>{label}</button>;
}
