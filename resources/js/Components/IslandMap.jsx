import { useState } from 'react';
import { Link } from '@inertiajs/react';
import MahooBuddy from '@/Components/MahooBuddy';
import useOnScreen from '@/lib/useOnScreen';
import '@/../css/world.css';

/* درخت و خانه با چند شکلِ ساده؛ نه عکس، نه کتابخانه‌ی سه‌بعدی */
const Tree = ({ x, y, s = 1, d = 0 }) => (
    <g transform={`translate(${x} ${y}) scale(${s})`}><g className="iw-grow" style={{ '--d': `${d}ms` }}>
        <ellipse cx="3" cy="1" rx="13" ry="4" fill="#0b3b2e" opacity=".25" />
        <rect x="-3" y="-15" width="6" height="16" rx="3" fill="#8a5a34" />
        <circle cx="0" cy="-26" r="14" fill="#2c9a55" /><circle cx="-3" cy="-29" r="11" fill="#45bd6c" /><circle cx="-6" cy="-33" r="5" fill="#8fe39f" />
    </g></g>
);
const Sprout = ({ x, y, d = 0 }) => (
    <g transform={`translate(${x} ${y})`}><g className="iw-grow" style={{ '--d': `${d}ms` }}>
        <path d="M0 0 q-1 -9 0 -14" stroke="#2c9a55" strokeWidth="3" fill="none" strokeLinecap="round" />
        <path d="M0 -12 q-12 -1 -12 -11 q12 0 12 11z" fill="#45bd6c" /><path d="M0 -12 q12 -2 11 -13 q-12 2 -11 13z" fill="#7ad98d" />
    </g></g>
);
const House = ({ x, y, c }) => (
    <g transform={`translate(${x} ${y})`}><g className="iw-grow" style={{ '--d': '420ms' }}>
        <ellipse cx="6" cy="2" rx="24" ry="6" fill="#0b3b2e" opacity=".25" />
        <path d="M-15 -20 L7 -20 L7 2 L-15 2z" fill="#fff4dc" /><path d="M7 -20 L20 -24 L20 -3 L7 2z" fill="#e3cfa5" />
        <path d="M-19 -19 L-4 -37 L11 -19z" fill={c} /><path d="M11 -19 L-4 -37 L10 -41 L24 -23z" fill={c} /><path d="M11 -19 L-4 -37 L10 -41 L24 -23z" fill="#000" opacity=".18" />
        <rect x="-8" y="-12" width="8" height="14" rx="3" fill="#8a5a34" /><rect x="11" y="-17" width="5" height="6" rx="1.5" fill="#ffd75e" />
    </g></g>
);

function Island({ stage, color }) {
    const bare = stage === 0;
    return (
        <svg viewBox="0 0 200 150" className="iw-svg" aria-hidden="true">
            <ellipse cx="100" cy="119" rx="92" ry="24" fill="#083a6b" opacity=".28" />
            <ellipse className="iw-foam" cx="100" cy="110" rx="90" ry="25" fill="none" stroke="#fff" strokeWidth="3" opacity=".55" />
            {/* بدنه (ضخامت)، ماسه، چمن */}
            <path d="M16 96 q2 36 84 36 q82 0 84 -36z" fill={bare ? '#8d8a86' : '#a9743f'} />
            <path d="M30 112 q26 16 70 16 q44 0 70 -16 q-10 20 -70 20 q-60 0 -70 -20z" fill="#000" opacity=".14" />
            <ellipse cx="100" cy="96" rx="84" ry="27" fill={bare ? '#d9d4c8' : '#ffe0a0'} />
            {!bare && <ellipse cx="100" cy="91" rx={stage === 1 ? 46 : 72} ry={stage === 1 ? 14 : 22} fill="#3fae63" />}
            {!bare && <ellipse cx="96" cy="88" rx={stage === 1 ? 42 : 66} ry={stage === 1 ? 11 : 18} fill="#6fd183" />}
            {stage >= 3 && <Tree x={46} y={88} s={0.95} d={60} />}
            {stage >= 4 && <House x={70} y={86} c={color} />}
            {stage >= 2 && <Tree x={150} y={92} s={1.05} d={140} />}
            {stage >= 3 && <Tree x={130} y={84} s={0.8} d={220} />}
            {stage >= 4 && <Tree x={36} y={99} s={0.8} d={300} />}
            {stage === 1 && <><Sprout x={72} y={96} d={80} /><Sprout x={134} y={95} d={200} /></>}
            {stage === 2 && <><Sprout x={54} y={95} d={80} /><Sprout x={72} y={101} d={200} /></>}
            {bare && <g className="iw-fog" fill="#fff"><ellipse cx="56" cy="86" rx="34" ry="12" opacity=".8" /><ellipse cx="140" cy="94" rx="38" ry="12" opacity=".75" /></g>}
        </svg>
    );
}

/**
 * نقشه‌ی جزیره‌ها: هر درس یک جزیره که با یادگیری سبز می‌شود. عدد و مقایسه ندارد.
 * list: [{ name, icon, color, stage(۰..۴), stage_label, hint }]
 */
export default function IslandMap({ list = [], games = true, celebrate = 0 }) {
    const [ref, on] = useOnScreen();
    const [pick, setPick] = useState(null);
    if (!list.length) return null;
    const sel = pick != null ? list[pick] : null;

    return (
        <section ref={ref} className={`iw ${on ? '' : 'iw-off'}`} aria-label="نقشه‌ی جزیره‌ها">
            <div className="iw-h">
                <MahooBuddy size={76} celebrate={celebrate} mood="wave" />
                <div>
                    <h2>جزیره‌های من</h2>
                    <p aria-live="polite">{sel ? <><b>{sel.name}:</b> {sel.hint}</> : 'هر درس یک جزیره است. با تمرین، سبز و آباد می‌شود. یکی را لمس کن!'}</p>
                </div>
            </div>
            {sel && (
                <div className="iw-go">
                    <Link href="/missions">🎯 مأموریت‌ها</Link>
                    {games && <Link href="/game-world">🎮 بازی‌ها</Link>}
                    <Link href="/review">🔁 مرور</Link>
                </div>
            )}
            <div className="iw-sea">
                {list.map((s, i) => (
                    <button type="button" key={s.name} className={`iw-i ${pick === i ? 'on' : ''}`} style={{ '--c': s.color, '--i': i }}
                        aria-pressed={pick === i} onClick={() => setPick(pick === i ? null : i)}>
                        <span className="iw-bob"><Island stage={s.stage} color={s.color} /><span className="iw-ic" aria-hidden="true">{s.icon}</span></span>
                        <span className="iw-n">{s.name}</span>
                        <span className="iw-st">{s.stage_label}</span>
                        <span className="iw-pips" aria-hidden="true">{[1, 2, 3, 4].map((k) => <i key={k} className={s.stage >= k ? 'f' : ''} />)}</span>
                    </button>
                ))}
            </div>
        </section>
    );
}
