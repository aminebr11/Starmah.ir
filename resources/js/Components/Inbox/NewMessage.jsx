import { useEffect, useState } from 'react';
import axios from 'axios';
import Avatar from '@/Components/Avatar';
import { plain } from './shared';

export function usePeople() {
    const [people, setPeople] = useState(null);
    useEffect(() => { axios.get('/messages/people').then((r) => setPeople(r.data.people)).catch(() => setPeople(false)); }, []);
    return people;
}

export const KIND = { family: '👪 خانواده‌ها', student: '🎒 دانش‌آموزان', staff: '🏫 همکاران' };

/** انتخابِ گیرنده برای یک گفت‌وگوی تازه. */
export default function NewMessage({ close, open, classes }) {
    const people = usePeople();
    const [q, setQ] = useState('');
    const [pick, setKind] = useState('family');
    const [cls, setCls] = useState('');
    useEffect(() => {
        const esc = (e) => e.key === 'Escape' && close();
        window.addEventListener('keydown', esc);
        return () => window.removeEventListener('keydown', esc);
    }, []);
    const kinds = Object.entries(KIND).filter(([k]) => (people || []).some((p) => p.kind === k));
    const kind = kinds.some(([k]) => k === pick) ? pick : kinds[0]?.[0];
    const list = (people || []).filter((p) => (q ? plain(p.name).includes(plain(q)) : p.kind === kind) && (!cls || (p.classes || []).includes(Number(cls))));

    return (
        <div className="ib-modal" onClick={close}>
            <div role="dialog" aria-modal="true" aria-label="پیامِ تازه" onClick={(e) => e.stopPropagation()}>
                <header><b>به چه کسی پیام می‌دهید؟</b><button type="button" onClick={close} aria-label="بستن">✕</button></header>
                <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="نام را بنویسید…" aria-label="نامِ گیرنده" />
                <div className="ib-kinds">
                    {kinds.length > 1 && kinds.map(([k, t]) => <button type="button" key={k} className={!q && kind === k ? 'on' : ''} onClick={() => { setKind(k); setQ(''); }}>{t}</button>)}
                    {classes.length > 1 && <select value={cls} onChange={(e) => setCls(e.target.value)} aria-label="کلاس"><option value="">همه‌ی کلاس‌ها</option>{classes.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select>}
                </div>
                <div className="ib-pick">
                    {people === null && <div className="ib-empty">در حالِ آوردنِ نام‌ها…</div>}
                    {people === false && <div className="ib-empty">فهرست نیامد. اینترنت را بررسی کنید.</div>}
                    {people && list.length === 0 && <div className="ib-empty">کسی پیدا نشد.</div>}
                    {list.slice(0, 300).map((p) => (
                        <button type="button" key={p.key} onClick={() => open(p.key)}><Avatar src={p.photo} name={p.name.replace('خانواده‌ی ', '')} size={34} /><span><b>{p.name}</b><small>{p.role}{p.sub ? ` · ${p.sub}` : ''}</small></span></button>
                    ))}
                </div>
            </div>
        </div>
    );
}
