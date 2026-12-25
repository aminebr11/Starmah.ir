import { useEffect, useRef, useState } from 'react';
import { fa, clamp } from './util';

/** محورِ اعداد: قورباغه را بکش، با دکمه یکی‌یکی ببر یا بپران. */
export default function NumberLine({ goal, line, onChange }) {
    const L = goal || line; const { min, max, minor, major, div } = L;
    const [v, setV] = useState(goal?.start ?? (min < 0 ? 0 : min));
    const [arcs, setArcs] = useState([]);
    const [by, setBy] = useState(goal?.jump || minor * 2);
    const tr = useRef(null); const held = useRef(false);
    useEffect(() => { setV(goal?.start ?? (min < 0 ? 0 : min)); setArcs([]); setBy(goal?.jump || minor * 2); }, [goal, min, minor]);
    useEffect(() => { onChange?.(v); }, [v]); // eslint-disable-line react-hooks/exhaustive-deps

    const txt = (x) => (x < 0 ? '\u2212' : '') + fa(String(Math.abs(x) / div).replace('.', '٫'));
    const pos = (x) => ((x - min) / (max - min)) * 100;
    const at = (e) => { const r = tr.current.getBoundingClientRect(); return clamp(min + Math.round((((e.clientX - r.left) / r.width) * (max - min)) / minor) * minor, min, max); };
    const go = (x) => { setArcs([]); setV(clamp(x, min, max)); };
    const jump = (d) => { const n = v + d * by; if (n < min || n > max) return; setArcs((a) => [...a.slice(-11), [v, n]]); setV(n); };
    const ticks = []; for (let x = min; x <= max; x += minor) ticks.push(x);
    const key = (e) => { const d = { ArrowRight: 1, ArrowUp: 1, ArrowLeft: -1, ArrowDown: -1 }[e.key]; if (d) { e.preventDefault(); go(v + d * minor); } };

    return (
        <div className="lb-tool">
            <div className="lb-stage lb-line" dir="ltr">
                <div ref={tr} className="lb-track" role="slider" tabIndex={0} aria-label="جای قورباغه روی محور" aria-valuemin={min / div} aria-valuemax={max / div} aria-valuenow={v / div} onKeyDown={key}
                    onPointerDown={(e) => { held.current = true; e.currentTarget.setPointerCapture?.(e.pointerId); go(at(e)); }} onPointerMove={(e) => held.current && go(at(e))} onPointerUp={() => { held.current = false; }} onPointerCancel={() => { held.current = false; }}>
                    <svg viewBox="0 0 100 30" preserveAspectRatio="none" className="lb-arcs" aria-hidden="true">
                        {arcs.map(([a, b], i) => <path key={i} d={`M${pos(a)} 30Q${(pos(a) + pos(b)) / 2} ${b === a ? 30 : -14} ${pos(b)} 30`} vectorEffect="non-scaling-stroke" />)}
                    </svg>
                    <i className="lb-rope" />
                    {ticks.map((x) => <i key={x} className={`lb-tick ${x % major === 0 ? 'big' : ''}`} style={{ left: `${pos(x)}%` }}>{x % major === 0 && <b>{txt(x)}</b>}</i>)}
                    <span className="lb-frog" style={{ left: `${pos(v)}%` }}>{!goal && <em dir="ltr">{txt(v)}</em>}🐸</span>
                </div>
            </div>
            <div className="lb-row" dir="ltr">
                <button type="button" className="lb-b" onClick={() => go(v - minor)} aria-label="یک خط عقب">◀</button>
                <button type="button" className="lb-b jump" onClick={() => jump(-1)}>↶ <span>{txt(by)}</span></button>
                <button type="button" className="lb-b jump" onClick={() => jump(1)}><span>{txt(by)}</span> ↷</button>
                <button type="button" className="lb-b" onClick={() => go(v + minor)} aria-label="یک خط جلو">▶</button>
            </div>
            {!goal?.jump && (
                <div className="lb-row"><span className="lb-lab">اندازه‌ی پرش:</span>
                    <span className="lb-step"><button type="button" onClick={() => setBy(clamp(by - minor, minor, minor * 10))} aria-label="پرشِ کوتاه‌تر">−</button><small>{txt(by)}</small><button type="button" onClick={() => setBy(clamp(by + minor, minor, minor * 10))} aria-label="پرشِ بلندتر">+</button></span>
                    <button type="button" className="lb-b" onClick={() => go(min < 0 ? 0 : min)}>از اول</button></div>
            )}
            {arcs.length > 0 && <p className="lb-note">{fa(arcs.length)} پرش{!goal && <> · از {txt(arcs[0][0])} به {txt(v)}</>}</p>}
            <p className="lb-tip">{goal ? <>هر خطِ کوچک {txt(minor)} تاست.</> : 'قورباغه را بکش یا با دکمه‌ها بپران.'}</p>
        </div>
    );
}
