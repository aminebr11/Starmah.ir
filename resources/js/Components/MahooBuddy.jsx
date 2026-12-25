import { useEffect, useRef, useState } from 'react';
import Mascot from '@/Components/Mascot';
import '@/../css/world.css';

const MOODS = ['giggle', 'happy', 'wink', 'love', 'wave', 'cheer'];

/** ماهوی برجسته: همان ماهو با سایه و سکو؛ با لمس می‌خندد و با celebrate جشن می‌گیرد. */
export default function MahooBuddy({ size = 84, celebrate = 0, mood = 'idle' }) {
    const [m, setM] = useState(null);
    const [tap, setTap] = useState(0);
    const n = useRef(0);
    const t = useRef(null);
    const react = (next, ms) => { setM(next); setTap((x) => x + 1); clearTimeout(t.current); t.current = setTimeout(() => setM(null), ms); };
    useEffect(() => { if (celebrate) react('cheer', 3200); }, [celebrate]);
    useEffect(() => () => clearTimeout(t.current), []);

    return (
        <button type="button" className="mb" onClick={() => react(MOODS[n.current++ % MOODS.length], 1700)} aria-label="ماهو؛ لمسش کن">
            <span key={tap} className={tap ? 'mb-in pop' : 'mb-in'}><Mascot mood={m ?? mood} size={size} title="" /></span>
        </button>
    );
}
