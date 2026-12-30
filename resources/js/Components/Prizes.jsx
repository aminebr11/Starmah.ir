import { useState } from 'react';
import '@/../css/world.css';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/** صندوقِ گنج: locked (بسته)، ready (تکان می‌خورد)، open (درش باز و سکه‌ها بیرون). */
export function Chest({ state = 'locked', size = 92 }) {
    return (
        <svg className={`pz-chest is-${state}`} viewBox="0 0 120 110" width={size} height={size * 0.92} aria-hidden="true">
            <ellipse cx="60" cy="101" rx="46" ry="7" fill="#000" opacity=".28" />
            <g className="pz-body">
                {state === 'open' && <g className="pz-rays" fill="#ffe27a"><path d="M60 56 L30 2 L46 0z" opacity=".5" /><path d="M60 56 L56 -4 L72 -3z" opacity=".6" /><path d="M60 56 L84 2 L98 12z" opacity=".45" /></g>}
                <path d="M18 54 H102 V88 q0 10 -10 10 H28 q-10 0 -10 -10z" fill="#a85f25" />
                <path d="M18 54 H102 V64 H18z" fill="#000" opacity=".18" />
                <path d="M30 54 v44 M90 54 v44" stroke="#f3b431" strokeWidth="8" />
                {state === 'open' && <g className="pz-coins">{[[40, 52, 9], [58, 47, 11], [77, 52, 9]].map(([x, y, r]) => <g key={x}><circle cx={x} cy={y + 2} r={r} fill="#c97d09" /><circle cx={x} cy={y} r={r} fill="#ffcf3f" /><circle cx={x - 2} cy={y - 2} r={r * 0.45} fill="#fff0ae" /></g>)}</g>}
                <g className="pz-lid">
                    <path d="M14 54 V40 q0 -24 24 -24 H82 q24 0 24 24 V54z" fill="#c9772f" />
                    <path d="M22 38 q2 -15 18 -15 H76" stroke="#f0ac6c" strokeWidth="5" fill="none" strokeLinecap="round" />
                    <path d="M30 17 V54 M90 17 V54" stroke="#ffcf3f" strokeWidth="8" />
                    <rect x="12" y="49" width="96" height="8" rx="4" fill="#ffcf3f" />
                    <rect x="50" y="44" width="20" height="22" rx="6" fill="#ffe27a" stroke="#c97d09" strokeWidth="2" /><circle cx="60" cy="53" r="3.4" fill="#7a4a08" /><rect x="58.4" y="54" width="3.2" height="7" rx="1.6" fill="#7a4a08" />
                </g>
            </g>
        </svg>
    );
}

/** نشانِ برجسته که با آمدن و با لمس یک دور می‌چرخد. */
export function SpinBadge({ emoji, name, delay = 0 }) {
    const [n, setN] = useState(0);
    return (
        <button type="button" className="pz-badge" onClick={() => setN(n + 1)}>
            <span className="pz-coin"><span key={n} className="pz-coin-in" style={{ '--d': `${n ? 0 : delay}ms` }}><i>{emoji}</i><i className="bk">⭐</i></span></span>
            <b>{name}</b>
        </button>
    );
}

/** سکوی سه نفرِ اول. items به ترتیبِ رتبه: { name, xp, me } */
export function Podium({ items = [], unit = 'امتیاز' }) {
    const order = [items[1] && 1, items[0] && 0, items[2] && 2].filter((x) => x === 0 || x);
    return (
        <ol className="pz-podium" aria-label="سه نفرِ اول">
            {order.map((k) => (
                <li key={k} className={`p${k + 1} ${items[k].me ? 'me' : ''}`} style={{ order: [1, 0, 2][k] }}>
                    <span className="pz-face" aria-hidden="true">{['🥇', '🥈', '🥉'][(items[k].rank ?? k + 1) - 1]}</span>
                    <span className="pz-name">{items[k].me ? 'تو' : items[k].name}</span>
                    <span className="pz-xp">{fa(items[k].xp)} {unit}</span>
                    <span className="pz-block"><i>{fa(items[k].rank ?? k + 1)}</i></span>
                </li>
            ))}
        </ol>
    );
}
