import { useEffect, useState } from 'react';
import { fa } from './util';

const NAME = ['یکی', 'ده‌تایی', 'صدتایی', 'هزارتایی'];
const C = [['#ffd23f', '#eab308', '#c98a04'], ['#4ade80', '#22a55a', '#157a41'], ['#60a5fa', '#2f74e0', '#1d54b4'], ['#f472b6', '#d6458f', '#a82c6b']];
/* بلوکِ برجسته: پهنا، بلندی و عمق به تعدادِ خانه؛ u اندازه‌ی یک خانه */
const DIM = [[1, 1, 1, 13], [1, 10, 1, 5.6], [10, 10, 1, 5], [10, 10, 10, 4]];
const LINES = (w, h, d, u) => {
    const o = []; const k = 0.5 * u; let i;
    for (i = 1; i < w; i++) o.push(`M${i * u} ${d * k}v${h * u}M${i * u} ${d * k}l${d * k} ${-d * k}`);
    for (i = 1; i < h; i++) o.push(`M0 ${d * k + i * u}h${w * u}l${d * k} ${-d * k}`);
    for (i = 1; i < d; i++) o.push(`M${i * k} ${(d - i) * k}h${w * u}v${h * u}`);
    return o.join('');
};
function Block({ p }) {
    const [w, h, d, u] = DIM[p]; const k = 0.5 * u * d; const W = w * u; const H = h * u; const [a, b, c] = C[p];
    return (
        <svg width={W + k + 1} height={H + k + 1} viewBox={`-.5 -.5 ${W + k + 1} ${H + k + 1}`} aria-hidden="true">
            <path d={`M0 ${k}h${W}v${H}h${-W}z`} fill={b} /><path d={`M0 ${k}l${k} ${-k}h${W}l${-k} ${k}z`} fill={a} /><path d={`M${W} ${k}l${k} ${-k}v${H}l${-k} ${k}z`} fill={c} />
            <path d={LINES(w, h, d, u)} stroke="rgba(255,255,255,.55)" strokeWidth=".7" fill="none" />
        </svg>
    );
}

/** ارزشِ مکانی: بلوک بگذار، ده تا را بسته کن، یکی را باز کن. */
export default function PlaceValue({ goal, onChange }) {
    const places = goal?.places || 4;
    const [n, setN] = useState(goal?.start || [3, 2, 1, 0]);
    useEffect(() => { if (goal) setN(goal.start); }, [goal]);
    useEffect(() => { onChange?.(n); }, [n]); // eslint-disable-line react-hooks/exhaustive-deps
    const add = (p, by) => setN((x) => x.map((q, i) => (i === p ? Math.max(0, Math.min(19, q + by)) : q)));
    const pack = (p) => setN((x) => x.map((q, i) => (i === p ? q - 10 : i === p + 1 ? q + 1 : q)));
    const open = (p) => setN((x) => x.map((q, i) => (i === p ? q - 1 : i === p - 1 ? q + 10 : q)));
    const sum = n[0] + n[1] * 10 + n[2] * 100 + n[3] * 1000;
    const cols = Array.from({ length: places }, (_, i) => places - 1 - i);

    return (
        <div className="lb-tool">
            <div className="lb-stage lb-pv" dir="ltr" style={{ gridTemplateColumns: `repeat(${places},minmax(0,1fr))` }}>
                {cols.map((p) => (
                    <div key={p} className={`lb-col p${p} ${n[p] > 9 ? 'over' : ''}`}>
                        <b className="lb-cn">{NAME[p]}</b>
                        <div className="lb-pile">{Array.from({ length: n[p] }, (_, i) => <span key={i}><Block p={p} /></span>)}</div>
                        <span className="lb-num">{fa(n[p])}</span>
                        <div className="lb-pm"><button type="button" onClick={() => add(p, -1)} aria-label={`یک ${NAME[p]} کمتر`}>−</button><button type="button" onClick={() => add(p, 1)} aria-label={`یک ${NAME[p]} بیشتر`}>+</button></div>
                        <button type="button" className="lb-x" disabled={n[p] < 10 || p + 1 >= places || n[p + 1] >= 19} onClick={() => pack(p)}>بسته کن</button>
                        <button type="button" className="lb-x" disabled={p === 0 || n[p] < 1 || n[p - 1] > 9} onClick={() => open(p)}>باز کن</button>
                    </div>
                ))}
            </div>
            {!goal && <p className="lb-note">عددِ تو: <b style={{ fontSize: 22 }}>{fa(sum.toLocaleString('en-US').replace(/,/g, '٬'))}</b></p>}
            <p className="lb-tip">«بسته کن» ده تا را یک بزرگ‌تر می‌کند؛ «باز کن» یکی را ده تای کوچک‌تر.</p>
        </div>
    );
}
