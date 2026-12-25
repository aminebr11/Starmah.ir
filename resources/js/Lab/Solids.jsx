import { useEffect, useRef, useState } from 'react';
import { fold, project, inside } from './solid3d';
import useCanvas from './useCanvas';
import { fa } from './util';

const LIST = [['cube', 'مکعب', 6, 12, 8], ['cuboid', 'مکعب مستطیل', 6, 12, 8], ['prism', 'منشورِ سه‌پهلو', 5, 9, 6], ['pyramid', 'هرمِ چهارپهلو', 5, 8, 5], ['cylinder', 'استوانه'], ['cone', 'مخروط']];
const HUE = [[76, 111, 255], [255, 159, 28], [23, 170, 120], [240, 82, 110], [150, 90, 240], [20, 170, 200]];
const NOTE = {
    cylinder: 'دو دایره و یک مستطیل که لوله شده است. استوانه گوشه ندارد.',
    cone: 'یک دایره و یک تکه از دایره‌ی بزرگ‌تر که دورِ هم پیچیده است.',
};

/** حجم را با انگشت بچرخان، با نوار باز و بسته کن، روی وجه‌ها بزن تا شمرده شوند. */
export default function Solids({ goal, simple }) {
    const [kind, setKind] = useState(goal?.solid || 'cube');
    const [shut, setShut] = useState(goal?.mode === 'net' ? 0 : 100);
    const [glass, setGlass] = useState(false);
    const [marks, setMarks] = useState([]);
    const [facts, setFacts] = useState(false);
    const v = useRef({ yaw: 0.6, pitch: -0.95, idle: true, polys: [] });
    const drag = useRef(null);

    useEffect(() => {
        if (goal) { setKind(goal.solid); setShut(goal.mode === 'net' ? 0 : 100); setMarks([]); setGlass(false); setFacts(false); v.current.idle = true; }
    }, [goal]);

    const { cv, box, redraw } = useCanvas((x, w, h, dt) => {
        const s = v.current;
        if (s.idle && !simple && !drag.current) s.yaw += dt * 0.0004;
        s.polys = project(fold(kind, shut / 100), s.yaw, s.pitch, w);
        x.lineJoin = 'round';
        x.save(); x.fillStyle = 'rgba(30,40,90,.13)'; x.beginPath(); x.ellipse(w / 2, h * 0.9, w * 0.3, h * 0.045, 0, 0, 7); x.fill(); x.restore();
        const numbered = {};
        s.polys.forEach((f) => {
            const on = marks.indexOf(f.g); const c = on >= 0 ? [255, 214, 60] : HUE[f.g % 6]; const l = 0.62 + 0.45 * f.light;
            x.beginPath(); f.p.forEach((p, i) => (i ? x.lineTo(p[0], p[1]) : x.moveTo(p[0], p[1]))); x.closePath();
            x.globalAlpha = glass ? 0.38 : 1;
            x.fillStyle = `rgb(${c.map((q) => Math.min(255, Math.round(q * l))).join()})`; x.fill();
            if (!glass) { x.strokeStyle = x.fillStyle; x.lineWidth = 1; x.stroke(); }
            x.globalAlpha = 1; x.strokeStyle = 'rgba(255,255,255,.95)'; x.lineWidth = 2.4;
            f.o.forEach((k) => { const a = f.p[k]; const b = f.p[(k + 1) % f.p.length]; x.beginPath(); x.moveTo(a[0], a[1]); x.lineTo(b[0], b[1]); x.stroke(); });
            if (on >= 0) numbered[f.g] = { n: on + 1, x: f.p.reduce((a, p) => a + p[0], 0) / f.p.length, y: f.p.reduce((a, p) => a + p[1], 0) / f.p.length };
        });
        x.font = '900 20px Vazirmatn, sans-serif'; x.textAlign = 'center'; x.textBaseline = 'middle'; x.fillStyle = '#3a2a00';
        // شماره‌ی وجه‌های پشتِ شکل فقط در حالتِ شیشه‌ای دیده می‌شود
        Object.entries(numbered).forEach(([g, m]) => { const top = [...s.polys].reverse().find((f) => inside(f.p, m.x, m.y)); if (glass || top?.g === +g) x.fillText(fa(m.n), m.x, m.y); });
        return s.idle && !simple && !drag.current;
    });

    const down = (e) => { drag.current = { x: e.clientX, y: e.clientY, moved: 0 }; v.current.idle = false; e.currentTarget.setPointerCapture?.(e.pointerId); };
    const move = (e) => {
        const d = drag.current; if (!d) return;
        const dx = e.clientX - d.x; const dy = e.clientY - d.y; d.x = e.clientX; d.y = e.clientY; d.moved += Math.abs(dx) + Math.abs(dy);
        turn(dx * 0.011, dy * 0.011);
    };
    const turn = (a, b) => { const s = v.current; s.idle = false; s.yaw += a; s.pitch = Math.max(-2.9, Math.min(0.2, s.pitch + b)); redraw(); };
    const up = (e) => {
        const d = drag.current; drag.current = null;
        if (!d || d.moved > 8) return;
        const r = cv.current.getBoundingClientRect(); const hit = [...v.current.polys].reverse().find((f) => inside(f.p, e.clientX - r.left, e.clientY - r.top));
        if (hit) setMarks((m) => (m.includes(hit.g) ? m.filter((g) => g !== hit.g) : [...m, hit.g]));
    };
    const row = LIST.find((l) => l[0] === kind); const hide = goal?.mode === 'net';

    return (
        <div className="lb-tool" ref={box}>
            {!goal && (
                <div className="lb-tabs" role="tablist">
                    {LIST.map(([k, t]) => <button key={k} type="button" role="tab" aria-selected={kind === k} className={kind === k ? 'on' : ''} onClick={() => { setKind(k); setMarks([]); setFacts(false); }}>{t}</button>)}
                </div>
            )}
            <div className="lb-stage lb-solid">
                <canvas ref={cv} role="img" aria-label={hide ? 'گسترده‌ی یک حجم' : row[1]} style={{ touchAction: 'none' }}
                    onPointerDown={down} onPointerMove={move} onPointerUp={up} onPointerCancel={() => { drag.current = null; }} />
                <div className="lb-arrows">
                    <button type="button" onClick={() => turn(-0.35, 0)} aria-label="چرخش به چپ">↺</button>
                    <button type="button" onClick={() => turn(0, -0.3)} aria-label="از پایین ببین">⤒</button>
                    <button type="button" onClick={() => turn(0, 0.3)} aria-label="از بالا ببین">⤓</button>
                    <button type="button" onClick={() => turn(0.35, 0)} aria-label="چرخش به راست">↻</button>
                </div>
            </div>
            <label className="lb-range"><span>گسترده</span>
                <input type="range" min="0" max="100" value={shut} onChange={(e) => { setShut(+e.target.value); v.current.idle = false; }} aria-label="باز و بسته کردنِ حجم" /><span>بسته</span></label>
            <div className="lb-row">
                <button type="button" className={`lb-b ${glass ? 'on' : ''}`} aria-pressed={glass} onClick={() => setGlass(!glass)}>👓 شیشه‌ای</button>
                {marks.length > 0 && <button type="button" className="lb-b" onClick={() => setMarks([])}>شمرده‌ها: {fa(marks.length)} ✕</button>}
                {!goal && <button type="button" className="lb-b" onClick={() => setFacts(!facts)}>{facts ? 'پنهان کن' : 'چند وجه و گوشه دارد؟'}</button>}
            </div>
            {facts && !goal && (
                <p className="lb-note">{row[2] ? <>«{row[1]}» <b>{fa(row[2])}</b> وجه، <b>{fa(row[3])}</b> یال و <b>{fa(row[4])}</b> رأس (گوشه) دارد.</> : NOTE[kind]}</p>
            )}
            {!marks.length && <p className="lb-tip">با انگشت بچرخان. روی هر وجه بزن تا شمرده شود.</p>}
        </div>
    );
}
