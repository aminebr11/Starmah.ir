import { lazy, Suspense, useCallback, useEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import ThemedDash from '@/Layouts/ThemedDash';
import DashLayout, { teacherMenu } from '@/Layouts/DashLayout';
import Confetti from '@/Components/Confetti';
import ReadAloud from '@/Components/ReadAloud';
import useGameSound from '@/hooks/useGameSound';
import { fa } from '@/Lab/util';
import '@/../css/lab.css';
import mt from '@/lib/mathText';

/* هر ابزار جداست و فقط وقتی بچه همان را باز کند دانلود می‌شود */
const TOOL = {
    solids: lazy(() => import('@/Lab/Solids')), solar: lazy(() => import('@/Lab/Solar')), fraction: lazy(() => import('@/Lab/Fraction')),
    numberline: lazy(() => import('@/Lab/NumberLine')), placevalue: lazy(() => import('@/Lab/PlaceValue')),
};
const CHEER = ['آفرین! 🎉', 'خودت کشفش کردی! 🌟', 'عالی بود! 🚀', 'دقیقاً همین! ✅'];
const weak = () => {
    try {
        const s = localStorage.getItem('lab-simple');
        if (s !== null) return s === '1';
        return window.matchMedia('(prefers-reduced-motion: reduce)').matches || !!navigator.connection?.saveData || (navigator.deviceMemory || 8) <= 2;
    } catch { return false; }
};

/** 🔬 آزمایشگاه: اول آزاد بازی کن، هر وقت خواستی چالش بگیر. */
export default function Lab() {
    const { tools = [], tool, line, isStudent, solved: solved0 = 0, mission } = usePage().props;
    const t = tools.find((x) => x.key === tool);
    const body = t ? <Room key={tool} t={t} line={line} solved0={solved0} mission={mission} isStudent={isStudent} /> : <Shelf tools={tools} />;
    return isStudent
        ? <ThemedDash title={t ? t.name : 'آزمایشگاه'} active="lab">{body}</ThemedDash>
        : <DashLayout title={t ? t.name : 'آزمایشگاه'} roleLabel="معلم" menu={teacherMenu} active="lab">{body}</DashLayout>;
}

const Shelf = ({ tools }) => (
    <div className="lb">
        <p className="lb-hi">یک ابزار را بردار، با دست امتحانش کن و خودت کشف کن. این‌جا اشتباه کردن هیچ امتیازی کم نمی‌کند.</p>
        <div className="lb-shelf">
            {tools.map((x) => (
                <Link key={x.key} href={route('lab', x.key)} className="lb-card" style={{ '--c': x.c }}>
                    <span className="lb-ic">{x.icon}</span>
                    <span><b>{x.name}</b><small>{x.desc}</small></span>
                </Link>
            ))}
        </div>
    </div>
);

function Room({ t, line, solved0, mission, isStudent }) {
    const Tool = TOOL[t.key];
    const sound = useGameSound();
    const [simple, setSimple] = useState(weak);
    const [c, setC] = useState(null);          // چالشِ فعلی
    const [r, setR] = useState(null);          // آخرین نتیجه
    const [solved, setSolved] = useState(solved0);
    const [streak, setStreak] = useState(0);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const [boom, setBoom] = useState(null);
    const [picked, setPicked] = useState(null);
    const ans = useRef(null);
    const top = useRef(null);
    const need = mission && !mission.done ? mission.need : 0;
    const ready = need > 0 && solved >= need;

    const change = useCallback((v) => { ans.current = v; setPicked(v); }, []);
    const call = async (url, data, then) => {
        if (busy) return;
        setBusy(true); setErr('');
        try { then((await axios.post(url, data, { timeout: 12000 })).data); } catch (e) {
            setErr(e.response?.status === 409 ? 'این چالش قدیمی شد؛ یک چالشِ تازه بگیر.' : e.response?.status === 429 ? 'کمی آهسته‌تر! چند ثانیه‌ی دیگر بزن.' : '📶 اینترنت قطع است؛ دوباره بزن.');
        } finally { setBusy(false); }
    };
    const start = () => call(route('lab.challenge', t.key), {}, (d) => {
        ans.current = null; setPicked(null); setR(null); setC(d);
        const y = top.current?.getBoundingClientRect().top;
        if (y < 0) top.current.scrollIntoView({ behavior: simple ? 'auto' : 'smooth', block: 'start' });
    });
    const check = (v) => call(route('lab.check', t.key), { id: c.id, answer: v ?? ans.current }, (d) => {
        setR(d); if (d.solved != null) setSolved(d.solved);
        if (d.ok) { sound.play('correct'); setBoom(Date.now()); setStreak((s) => s + 1); } else { sound.play('wrong'); if (d.done) setStreak(0); }
    });
    const toggle = () => setSimple((s) => { try { localStorage.setItem('lab-simple', s ? '0' : '1'); } catch { /* */ } return !s; });
    // با مأموریت، مستقیم سراغِ چالش می‌رویم
    useEffect(() => { if (need) start(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

    return (
        <div className={`lb ${simple ? 'simple' : ''}`} style={{ '--c': t.c }}>
            <div className="lb-top">
                <Link href={route('lab')} className="lb-b">→ همه‌ی ابزارها</Link>
                {['solids', 'solar'].includes(t.key) && <button type="button" className={`lb-b ${simple ? 'on' : ''}`} aria-pressed={simple} onClick={toggle}>🪶 نسخه‌ی ساده</button>}
                <button type="button" className="lb-b" onClick={sound.toggleMute} aria-label={sound.muted ? 'روشن‌کردنِ صدا' : 'بی‌صدا'}>{sound.muted ? '🔇' : '🔊'}</button>
            </div>

            {mission && (
                <div className="lb-mission">
                    <b>🎯 {mission.title}</b>
                    {mission.done ? <span>جایزه‌ی امروز را گرفته‌ای. باز هم می‌توانی تمرین کنی.</span> : (
                        <>
                            <span className="lb-dots" role="img" aria-label={`${fa(Math.min(solved, need))} از ${fa(need)} چالش`}>{Array.from({ length: need }, (_, i) => <i key={i} className={i < solved ? 'f' : ''} />)}</span>
                            {ready
                                ? <button type="button" className="lb-go gold" onClick={() => router.post(route('missions.claim', mission.id), {}, { onSuccess: () => router.visit(route('missions')) })}>🎁 جایزه را بگیر (+{fa(mission.xp)})</button>
                                : <span>{fa(need - solved)} چالشِ درستِ دیگر تا جایزه</span>}
                        </>
                    )}
                </div>
            )}

            <div className="lb-panel" ref={top}>
                <Confetti fire={boom} disabled={simple} />
                {c && (
                    <div className="lb-q" aria-live="polite">
                        <b>{mt(c.prompt)}</b>
                        <ReadAloud text={c.prompt} />
                    </div>
                )}
                <Suspense fallback={<div className="lb-wait">ابزار دارد می‌آید…</div>}>
                    <Tool goal={c?.goal || null} line={line} simple={simple} onChange={change} />
                </Suspense>

                {c && !r?.done && (c.goal.choices ? (
                    <div className="lb-choices">{c.goal.choices.map((o) => <button key={o.v} type="button" disabled={busy} className={r && String(ans.current) === String(o.v) ? 'no' : ''} onClick={() => { ans.current = o.v; check(o.v); }}>{o.t}</button>)}</div>
                ) : <button type="button" className="lb-go" disabled={busy || picked == null} onClick={() => check()}>✔ بررسی</button>)}

                {r && (
                    <div className={`lb-res ${r.ok ? 'ok' : 'no'}`} role="status">
                        {r.ok ? <b>{CHEER[solved % CHEER.length]}{streak > 2 ? ` ${fa(streak)} تا پشتِ سرِ هم!` : ''}</b>
                            : r.done ? <b>💛 اشکالی ندارد. جواب: {r.answer}</b> : <b>🤔 هنوز نه! یک بارِ دیگر امتحان کن.</b>}
                        {r.note && !r.done && <p>{r.note}</p>}
                        {r.hint && <p>💡 {mt(r.hint)}</p>}
                        {r.why && <p>📖 {mt(r.why)}</p>}
                    </div>
                )}
                {err && <div className="lb-res no" role="alert">{err}</div>}
                {(!c || r?.done || err) && <button type="button" className="lb-go" disabled={busy} onClick={start}>{c ? 'چالشِ بعدی ←' : '🎯 یک چالش بده'}</button>}
                {c && <button type="button" className="lb-free" onClick={() => { setC(null); setR(null); setErr(''); }}>بازیِ آزاد، بدونِ چالش</button>}
            </div>
            {isStudent && !mission && solved > 0 && <p className="lb-hi">امروز {fa(solved)} چالش را درست حل کردی 🌟</p>}
        </div>
    );
}
