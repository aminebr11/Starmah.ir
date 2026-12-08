import { useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { toast } from '@/lib/toast';
import { fa, Avatar, Modal } from '@/online/parts';

/**
 * «📊 گزارشِ فعالیت» برای معلم/ناظر، وسطِ کلاس: هر دانش‌آموز چند بار آمد و رفت، چند پیام داد،
 * چقدر صحبت کرد و دوربینش روشن بود، با جمع‌بندی و امتیازِ فعالیت. هر ۱۰ ثانیه تازه می‌شود (فقط تا وقتی باز است).
 * کنارِ هر نفر «📣 پیام»: پیامی به همان دانش‌آموز، اگر معلم بخواهد همراه با نمره‌ی منفی.
 */
const LEVEL = { high: ['🟢', 'فعال'], mid: ['🟡', 'متوسط'], low: ['🔴', 'کم‌فعالیت'], absent: ['⚪', 'نیامده'] };
const SORTS = [
    ['low', '🔻 کم‌فعال‌ترین', (a, b) => a.score - b.score],
    ['high', '🔺 فعال‌ترین', (a, b) => b.score - a.score],
    ['talk', '🎤 صحبت', (a, b) => b.talk - a.talk || b.mic - a.mic],
    ['msgs', '💬 پیام', (a, b) => b.msgs - a.msgs],
    ['cam', '📷 دوربین', (a, b) => b.cam - a.cam],
    ['minutes', '⏱ حضور', (a, b) => b.minutes - a.minutes],
    ['exits', '🚪 رفت‌وآمد', (a, b) => b.exits - a.exits],
    ['name', 'الفبا', (a, b) => a.name.localeCompare(b.name, 'fa')],
];
const PENALTIES = [0, 2, 5, 10];

export default function ActivityModal({ url, nudgeUrl, onClose }) {
    const [data, setData] = useState(null);
    const [sort, setSort] = useState('low');
    const [only, setOnly] = useState('');   // '' | 'low' | 'online'
    const [q, setQ] = useState('');
    const [to, setTo] = useState(null);     // دانش‌آموزی که برایش پیام نوشته می‌شود
    const alive = useRef(true);

    const load = () => axios.get(url).then(({ data: d }) => { if (alive.current) setData(d); }).catch(() => { if (alive.current) setData((x) => x || { error: true }); });
    useEffect(() => {
        alive.current = true;
        load();
        const t = setInterval(() => { if (!document.hidden) load(); }, 10000);
        return () => { alive.current = false; clearInterval(t); };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [url]);

    const rows = useMemo(() => {
        const all = data?.rows || [];
        const cmp = SORTS.find((s) => s[0] === sort)?.[2] || SORTS[0][2];
        const nq = q.trim();
        // نیامده‌ها همیشه آخرِ فهرست (مگر مرتب‌سازیِ الفبا)
        return all
            .filter((r) => (!only || (only === 'low' ? r.level === 'low' || r.level === 'absent' : r.online)) && (!nq || r.name.includes(nq)))
            .sort((a, b) => (sort !== 'name' && a.present !== b.present ? (a.present ? -1 : 1) : cmp(a, b) || a.name.localeCompare(b.name, 'fa')));
    }, [data, sort, only, q]);
    const count = (lv) => (data?.rows || []).filter((r) => r.level === lv).length;

    return (
        <Modal label="گزارشِ فعالیت" onClose={onClose} boxClass="oc-act">
            <div className="oc-modal-h"><b>📊 گزارشِ فعالیتِ بچه‌ها</b><button type="button" onClick={onClose} aria-label="بستن">×</button></div>
            {!data && <div className="oc-empty">در حالِ بارگذاری…</div>}
            {data?.error && <div className="oc-empty">گزارش بارگذاری نشد.</div>}
            {data?.rows && (
                <>
                    <div className="oc-act-sum">
                        {['high', 'mid', 'low', 'absent'].map((lv) => (
                            <button key={lv} type="button" className={`lv-${lv} ${only === 'low' && lv === 'low' ? 'on' : ''}`}
                                onClick={() => { if (lv === 'low') setOnly(only === 'low' ? '' : 'low'); }} disabled={lv !== 'low'}>
                                {LEVEL[lv][0]} {LEVEL[lv][1]}: <b>{fa(count(lv))}</b>
                            </button>
                        ))}
                    </div>
                    <div className="oc-act-tools">
                        <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="🔎 نام…" aria-label="جستجوی نام" />
                        <select value={sort} onChange={(e) => setSort(e.target.value)} aria-label="مرتب‌سازی">
                            {SORTS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                        </select>
                        <button type="button" className={only === 'online' ? 'on' : ''} onClick={() => setOnly(only === 'online' ? '' : 'online')}>🟢 فقط آنلاین‌ها</button>
                        <button type="button" className={only === 'low' ? 'on' : ''} onClick={() => setOnly(only === 'low' ? '' : 'low')}>🔴 فقط کم‌فعال‌ها</button>
                    </div>
                    <div className="oc-act-list">
                        {rows.map((r) => (
                            <div key={r.id} className={`oc-act-row lv-${r.level}`}>
                                <div className="oc-act-who">
                                    <Avatar id={r.id} name={r.name} size={34} />
                                    <div>
                                        <b>{r.name} {r.online && <i className="dot" title="الان در کلاس" />}</b>
                                        <span className="oc-act-score" title="امتیازِ فعالیت (نسبت به بقیه‌ی همین کلاس)">
                                            <i className="trk"><em style={{ width: `${r.score}%` }} /></i><small>{LEVEL[r.level][0]} {fa(r.score)}</small>
                                        </span>
                                    </div>
                                    {r.present && (
                                        <button type="button" className="oc-act-msg" onClick={() => setTo(r)} title="پیام به همین دانش‌آموز (با نمره‌ی منفیِ اختیاری)">
                                            📣 پیام{r.nudges ? <sup>{fa(r.nudges)}</sup> : null}
                                        </button>
                                    )}
                                </div>
                                {r.present && (
                                    <div className="oc-act-nums">
                                        <span title="دقیقه‌ی حضور">⏱ {fa(r.minutes)}′</span>
                                        <span title="ورود / خروج">🚪 {fa(r.joins)}↓ {fa(r.exits)}↑</span>
                                        <span title="پیامِ گفت‌وگو">💬 {fa(r.msgs)}</span>
                                        <span title="دقیقه‌ی صحبت (میکروفونِ روشن)">🎤 {fa(r.talk)}′{r.mic ? <small> ({fa(r.mic)}′)</small> : null}</span>
                                        <span title="دقیقه‌ی دوربینِ روشن">📷 {fa(r.cam)}′</span>
                                        <span title="دست بالا">✋ {fa(r.hands)}</span>
                                        <span title="جوابِ سؤالِ سریع">📊 {fa(r.polls)}</span>
                                        <span title="ستاره">⭐ {fa(r.stars)}</span>
                                    </div>
                                )}
                                <p className="oc-act-note">{r.summary}</p>
                            </div>
                        ))}
                        {!rows.length && <div className="oc-empty">کسی با این فیلتر نیست.</div>}
                    </div>
                    <small className="oc-note">امتیازِ فعالیت از حضور، صحبت، پیام، جوابِ سؤال، دوربین، دست بالا و ستاره ساخته می‌شود و نسبت به بقیه‌ی همین کلاس است. هر ۱۰ ثانیه تازه می‌شود.</small>
                </>
            )}
            {to && <NudgeBox who={to} url={nudgeUrl} penalty={data?.penalty ?? 5} noxp={!!data?.noxp} onClose={() => setTo(null)} onSent={() => { setTo(null); load(); }} />}
        </Modal>
    );
}

function NudgeBox({ who, url, penalty, noxp = false, onClose, onSent }) {
    const first = who.name.split(' ')[0];
    const [body, setBody] = useState(`${first} جان، فعالیتت در کلاس کم بوده. لطفاً بیشتر شرکت کن 🙂`);
    const [xp, setXp] = useState(PENALTIES.includes(penalty) ? penalty : 5);
    const [busy, setBusy] = useState(false);
    const send = async () => {
        if (!body.trim() || busy) return;
        setBusy(true);
        try {
            const { data } = await axios.post(url, { user: who.id, body: body.trim(), xp });
            toast(`📣 پیام برای ${who.name} رفت${data.xp ? ` و ${fa(data.xp)} امتیاز کم شد` : ''}.${data.online ? '' : ' (الان در کلاس نیست؛ وقتی برگردد می‌بیند)'}`, 'success');
            onSent();
        } catch (e) {
            toast(e?.response?.data?.message || 'پیام فرستاده نشد.', 'error');
            setBusy(false);
        }
    };
    return (
        <div className="oc-nudge-box" role="dialog" aria-label={`پیام به ${who.name}`}>
            <b>📣 پیام به {who.name}</b>
            <textarea value={body} onChange={(e) => setBody(e.target.value.slice(0, 300))} rows={3} />
            {!noxp && <div className="oc-nudge-xp" role="radiogroup" aria-label="نمره‌ی منفی">
                <span>نمره‌ی منفی:</span>
                {PENALTIES.map((n) => (
                    <button key={n} type="button" role="radio" aria-checked={xp === n} className={xp === n ? 'on' : ''} onClick={() => setXp(n)}>
                        {n ? `${fa(n)}−` : 'بدونِ کسر'}
                    </button>
                ))}
            </div>}
            {penalty === 0 && !noxp && <small className="oc-note">کسرِ امتیاز برای «فعالیتِ کم» در تنظیماتِ امتیازِ مدرسه خاموش است؛ فقط پیام می‌رود.</small>}
            <div className="oc-row">
                <button type="button" className="oc-go" onClick={send} disabled={busy || !body.trim()}>{busy ? '…' : 'بفرست'}</button>
                <button type="button" className="oc-back" onClick={onClose}>انصراف</button>
            </div>
        </div>
    );
}
