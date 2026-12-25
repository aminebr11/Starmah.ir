import { useEffect, useRef, useState } from 'react';
import useCanvas from './useCanvas';
import { fa } from './util';

/* o: فاصله روی صفحه، r: اندازه روی صفحه، y: سالِ سیاره به روزِ زمین — برای جا شدن در صفحه، فاصله و اندازه واقعی نیست */
const P = [
    { k: 'mercury', n: 'عطارد', c: '#b7a99a', o: 0.25, r: 0.013, y: 88, t: 'نزدیک‌ترین و کوچک‌ترین سیاره. سالش فقط ۸۸ روز است.' },
    { k: 'venus', n: 'زهره', c: '#f0c26b', o: 0.35, r: 0.02, y: 225, t: 'داغ‌ترین سیاره. هوای غلیظش گرما را نگه می‌دارد.' },
    { k: 'earth', n: 'زمین', c: '#3f8cff', o: 0.46, r: 0.021, y: 365, t: 'خانه‌ی ما! یک ماه دارد و سالش ۳۶۵ روز است.' },
    { k: 'mars', n: 'مریخ', c: '#e0593a', o: 0.56, r: 0.017, y: 687, t: 'سیاره‌ی سرخ. خاکش زنگِ آهن دارد.' },
    { k: 'jupiter', n: 'مشتری', c: '#d9a36f', o: 0.67, r: 0.042, y: 4333, t: 'بزرگ‌ترین سیاره. حدودِ ۱۱ زمین کنارِ هم در پهنایش جا می‌شود.' },
    { k: 'saturn', n: 'زحل', c: '#ecd08f', o: 0.79, r: 0.034, y: 10759, ring: true, t: 'حلقه‌های روشنش از تکه‌های یخ و سنگ است.' },
    { k: 'uranus', n: 'اورانوس', c: '#8fe0e6', o: 0.89, r: 0.026, y: 30687, t: 'خیلی سرد است و به پهلو می‌چرخد.' },
    { k: 'neptune', n: 'نپتون', c: '#4a63e8', o: 0.98, r: 0.026, y: 60190, t: 'دورترین سیاره. یک دورش حدودِ ۱۶۵ سالِ ماست.' },
];
const MIXED = ['saturn', 'earth', 'neptune', 'mercury', 'jupiter', 'uranus', 'venus', 'mars'];

/** منظومه‌ی شمسی: روی سیاره بزن، سرعت را کم و زیاد کن. */
export default function Solar({ goal, simple, onChange }) {
    const [pick, setPick] = useState(goal ? null : 'earth');
    const [speed, setSpeed] = useState(2);
    const [days, setDays] = useState(0);
    const st = useRef({ d: 0, at: [], ms: 0 });
    useEffect(() => { if (goal) setPick(null); }, [goal]);
    const choose = (k) => { setPick(k); onChange?.(k); };

    const { cv, box } = useCanvas((x, w, h, dt) => {
        const s = st.current; const run = !simple && speed > 0;
        if (run) { s.d += dt * 0.012 * speed * speed; s.ms += dt; }
        if (s.ms > 400) { s.ms = 0; setDays(Math.floor(s.d)); }
        const cx = w / 2; const cy = h / 2; const R = w / 2 - 8; const flat = 0.56;
        x.fillStyle = 'rgba(255,255,255,.75)';
        for (let i = 0; i < 46; i++) x.fillRect((i * 97.3) % w, (i * 61.7) % h, i % 5 ? 1 : 2, i % 5 ? 1 : 2);
        P.forEach((p) => { x.beginPath(); x.ellipse(cx, cy, p.o * R, p.o * R * flat, 0, 0, 7); x.strokeStyle = p.k === pick ? 'rgba(255,214,60,.95)' : 'rgba(255,255,255,.24)'; x.lineWidth = p.k === pick ? 2 : 1; x.stroke(); });
        const ball = (bx, by, r, c, glow) => {
            const g = x.createRadialGradient(bx - r * 0.35, by - r * 0.4, r * 0.1, bx, by, r); g.addColorStop(0, '#fff'); g.addColorStop(0.35, c); g.addColorStop(1, glow || 'rgba(8,6,40,.9)');
            x.fillStyle = c; x.beginPath(); x.arc(bx, by, r, 0, 7); x.fill(); x.fillStyle = g; x.globalAlpha = glow ? 1 : 0.75; x.fill(); x.globalAlpha = 1;
        };
        const list = P.map((p, i) => { const a = i * 2.4 + (s.d / p.y) * 2 * Math.PI; return { ...p, x: cx + p.o * R * Math.cos(a), py: cy - p.o * R * flat * Math.sin(a), z: -Math.sin(a) }; });
        const items = [...list, { sun: true, z: 0 }].sort((a, b) => a.z - b.z);
        s.at = list;
        items.forEach((p) => {
            if (p.sun) { const g = x.createRadialGradient(cx, cy, 2, cx, cy, w * 0.15); g.addColorStop(0, 'rgba(255,210,80,.9)'); g.addColorStop(1, 'rgba(255,160,20,0)'); x.fillStyle = g; x.beginPath(); x.arc(cx, cy, w * 0.15, 0, 7); x.fill(); ball(cx, cy, w * 0.066, '#ffc93c', '#ff9d1c'); return; }
            const r = p.r * w * (0.92 + 0.12 * p.z);
            if (p.ring) { x.strokeStyle = 'rgba(255,232,180,.9)'; x.lineWidth = r * 0.34; x.beginPath(); x.ellipse(p.x, p.py, r * 1.85, r * 0.62, -0.25, Math.PI, 2 * Math.PI); x.stroke(); }
            ball(p.x, p.py, r, p.c);
            if (p.ring) { x.beginPath(); x.ellipse(p.x, p.py, r * 1.85, r * 0.62, -0.25, 0, Math.PI); x.stroke(); }
            if (p.k === 'earth' && w > 320) { const m = s.d / 4.3; x.fillStyle = '#e9edf7'; x.beginPath(); x.arc(p.x + r * 2 * Math.cos(m), p.py + r * 1.1 * Math.sin(m), r * 0.28, 0, 7); x.fill(); }
            if (p.k === pick) { x.strokeStyle = '#ffd63c'; x.lineWidth = 2.5; x.beginPath(); x.arc(p.x, p.py, r + 6, 0, 7); x.stroke(); x.font = '800 14px Vazirmatn, sans-serif'; x.textAlign = 'center'; x.fillStyle = '#fff'; x.fillText(p.n, p.x, p.py > h - 34 ? p.py - r - 12 : p.py + r + 21); }
        });
        return run;
    }, 0.72);

    const tap = (e) => {
        const r = cv.current.getBoundingClientRect(); const x = e.clientX - r.left; const y = e.clientY - r.top;
        const near = [...st.current.at].map((p) => [Math.hypot(p.x - x, p.py - y), p.k]).sort((a, b) => a[0] - b[0])[0];
        if (near && near[0] < 30) choose(near[1]);
    };
    const cur = P.find((p) => p.k === pick);
    const list = goal ? MIXED.map((k) => P.find((p) => p.k === k)) : P;

    return (
        <div className="lb-tool" ref={box}>
            <div className="lb-stage lb-space"><canvas ref={cv} role="img" aria-label="منظومه‌ی شمسی" onClick={tap} /></div>
            <div className="lb-planets">
                {list.map((p) => <button key={p.k} type="button" className={pick === p.k ? 'on' : ''} aria-pressed={pick === p.k} onClick={() => choose(p.k)}><i style={{ background: p.c }} />{p.n}</button>)}
            </div>
            {cur && <p className="lb-note"><b>{cur.n}:</b> {goal ? 'انتخاب شد. اگر مطمئنی «بررسی» را بزن.' : cur.t}</p>}
            {!simple && (
                <label className="lb-range"><span>⏸</span>
                    <input type="range" min="0" max="8" value={speed} onChange={(e) => setSpeed(+e.target.value)} aria-label="سرعتِ گردش" /><span>⏩</span></label>
            )}
            <p className="lb-tip">{!simple && <>{fa(days)} روزِ زمینی گذشت. </>}اندازه‌ها و فاصله‌ها واقعی نیست تا همه در صفحه جا شوند.</p>
        </div>
    );
}
