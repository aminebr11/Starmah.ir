import { useEffect, useState } from 'react';
import { fa, clamp } from './util';

const COL = ['#ff8a3d', '#3f8cff'];
const slice = (i, d, r = 92) => {
    if (d === 1) return `M0 ${-r}A${r} ${r} 0 1 1 -.01 ${-r}Z`;
    const a = (k) => { const t = (k / d) * 2 * Math.PI; return `${(r * Math.sin(t)).toFixed(2)} ${(-r * Math.cos(t)).toFixed(2)}`; };
    return `M0 0L${a(i)}A${r} ${r} 0 ${d === 1 ? 1 : 0} 1 ${a(i + 1)}Z`;
};
const gcd = (a, b) => (b ? gcd(b, a % b) : a);
export const Frac = ({ n, d }) => <span className="lb-frac" role="text" aria-label={`${fa(n)} از ${fa(d)}`}><b>{fa(n)}</b><b>{fa(d)}</b></span>;

/** کسر: تعدادِ تکه را بگذار و تکه‌ها را رنگ کن. در بازیِ آزاد، دو کسر با هم مقایسه می‌شوند. */
export default function Fraction({ goal, onChange }) {
    const [f, setF] = useState([{ d: 4, on: [0] }, { d: 8, on: [0, 1] }]);
    const [shape, setShape] = useState('pizza');
    useEffect(() => { if (goal) { setF((x) => [{ d: 2, on: [] }, x[1]]); } }, [goal]);
    useEffect(() => { onChange?.({ n: f[0].on.length, d: f[0].d }); }, [f]); // eslint-disable-line react-hooks/exhaustive-deps

    const set = (k, v) => setF((x) => x.map((q, i) => (i === k ? v(q) : q)));
    const den = (k, by) => set(k, (q) => { const d = clamp(q.d + by, 1, 12); return { d, on: q.on.filter((i) => i < d) }; });
    const tap = (k, i) => set(k, (q) => ({ ...q, on: q.on.includes(i) ? q.on.filter((x) => x !== i) : [...q.on, i] }));
    const rows = goal ? [0] : [0, 1];
    const [a, b] = f.map((q) => q.on.length / q.d);

    const Draw = ({ k }) => {
        const q = f[k]; const list = Array.from({ length: q.d }, (_, i) => i); const c = COL[k];
        const p = (i) => ({ key: i, role: 'button', tabIndex: 0, 'aria-pressed': q.on.includes(i), 'aria-label': `تکه‌ی ${fa(i + 1)}`, className: 'lb-pc',
            onClick: () => tap(k, i), onKeyDown: (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); tap(k, i); } },
            fill: q.on.includes(i) ? c : '#fff6e2', stroke: '#8a5a2b', strokeWidth: 2.5 });
        return shape === 'pizza'
            ? <svg viewBox="-102 -102 204 212" className="lb-pizza"><ellipse cy="98" rx="86" ry="9" fill="rgba(30,40,90,.14)" /><circle r="98" cy="5" fill="#c98a3d" /><circle r="98" fill="#e9b765" />{list.map((i) => <path {...p(i)} d={slice(i, q.d)} />)}</svg>
            : <svg viewBox="0 0 300 74" className="lb-bar"><rect x="2" y="8" width="296" height="62" rx="10" fill="#c98a3d" />{list.map((i) => <rect {...p(i)} x={6 + (288 / q.d) * i} y="6" width={288 / q.d} height="54" />)}</svg>;
    };

    return (
        <div className="lb-tool">
            <div className="lb-tabs">
                {[['pizza', '🍕 پیتزا'], ['bar', '🍫 نوار']].map(([k, t]) => <button key={k} type="button" className={shape === k ? 'on' : ''} aria-pressed={shape === k} onClick={() => setShape(k)}>{t}</button>)}
            </div>
            {goal?.show && <p className="lb-note">مساوی با <Frac n={goal.show[0]} d={goal.show[1]} /></p>}
            <div className={`lb-stage lb-fr ${goal ? 'one' : ''} ${shape}`}>
                {rows.map((k) => (
                    <div key={k} className="lb-fbox">
                        {Draw({ k })}
                        <div className="lb-fctl">
                            <Frac n={f[k].on.length} d={f[k].d} />
                            <span className="lb-step"><button type="button" onClick={() => den(k, -1)} aria-label="تکه‌ی کمتر">−</button><small>{fa(f[k].d)} تکه</small><button type="button" onClick={() => den(k, 1)} aria-label="تکه‌ی بیشتر">+</button></span>
                        </div>
                    </div>
                ))}
            </div>
            {!goal && (
                <p className="lb-note">
                    <Frac n={f[0].on.length} d={f[0].d} /> {Math.abs(a - b) < 1e-9 ? 'مساوی است با' : a > b ? 'بزرگ‌تر است از' : 'کوچک‌تر است از'} <Frac n={f[1].on.length} d={f[1].d} />
                    {f[0].on.length > 0 && gcd(f[0].on.length, f[0].d) > 1 && <> · ساده‌ترِ اولی: <Frac n={f[0].on.length / gcd(f[0].on.length, f[0].d)} d={f[0].d / gcd(f[0].on.length, f[0].d)} /></>}
                </p>
            )}
            <p className="lb-tip">روی تکه‌ها بزن تا رنگ شوند. با + و − تعدادِ تکه‌ها را عوض کن.</p>
        </div>
    );
}
