import { router } from '@inertiajs/react';
import { useState } from 'react';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const KIND = {
    add: ['➕ اضافه می‌شود', '#ddf5e6', '#0b6b3d'],
    fix: ['🔧 درس‌ها یا شماره اصلاح می‌شود', '#dbeafe', '#1d4ed8'],
    rename: ['✏️ عنوان عوض می‌شود', '#fff1bf', '#8a5a00'],
    extra: ['👀 در فهرستِ کتاب نیست', '#f1f4f9', '#56607a'],
};
const line = (c) => `${fa(c.number)}. ${c.title}`;

/** «تطبیق با فهرستِ کتاب»: تفاوتِ فصل‌های ثبت‌شده با فهرستِ کتاب؛ فقط موردهای تیک‌خورده اعمال می‌شود. */
export default function ChapterCompare({ data }) {
    const [grades, setGrades] = useState(['چهارم', 'پنجم']);
    const [busy, setBusy] = useState(false);
    const load = () => router.reload({ only: ['compare'], data: { grades }, preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    const flip = (g) => setGrades((x) => (x.includes(g) ? x.filter((y) => y !== g) : [...x, g]));

    return (
        <div className="panel">
            <h3>📖 تطبیق با فهرستِ کتاب</h3>
            <p style={{ color: 'var(--muted)', fontSize: 13, lineHeight: 2, marginTop: 0 }}>
                فصل‌های ثبت‌شده‌ی سایت با فهرستِ کتاب مقایسه می‌شود. تا شما تیک نزنید و تأیید نکنید، چیزی عوض نمی‌شود و هیچ فصلی پاک نمی‌شود.
            </p>
            <div style={{ display: 'flex', gap: 14, flexWrap: 'wrap', alignItems: 'center' }}>
                {['چهارم', 'پنجم'].map((g) => (
                    <label key={g} style={{ display: 'flex', gap: 6, alignItems: 'center', fontWeight: 700, fontSize: 14 }}>
                        <input type="checkbox" checked={grades.includes(g)} onChange={() => flip(g)} /> پایه‌ی {g}
                    </label>
                ))}
                <button type="button" className="btn btn-sm" disabled={busy || !grades.length} onClick={load}>{busy ? '⏳ …' : '🔍 مقایسه کن'}</button>
            </div>
            {data && (
                <div style={{ display: 'grid', gap: 10, marginTop: 14 }}>
                    {data.map((b) => <Book key={b.grade + b.subject + b.changes.map((c) => c.key).join()} b={b} onDone={load} />)}
                </div>
            )}
        </div>
    );
}

function Book({ b, onDone }) {
    const [on, setOn] = useState(() => b.changes.filter((c) => c.safe).map((c) => c.key));
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const flip = (k) => setOn((x) => (x.includes(k) ? x.filter((y) => y !== k) : [...x, k]));
    const apply = () => {
        if (!confirm(`${fa(on.length)} تغییر در «${b.subject} ${b.grade}» اعمال شود؟`)) return;
        router.post(route('admin.curriculum.sync'), { grade: b.grade, subject: b.subject, keys: on }, { preserveScroll: true, preserveState: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: onDone });
    };
    const n = b.changes.length;

    return (
        <div style={{ border: '1px solid var(--line)', borderRadius: 14, padding: '10px 13px' }}>
            <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
                <b>{b.subject} {b.grade}</b>
                {b.total === 0
                    ? <span className="tag tag-info">فهرستِ معتبری نداریم</span>
                    : n === 0 ? <span className="tag tag-ok">✓ یکی است</span> : <span className="tag tag-warn">{fa(n)} تفاوت</span>}
                {b.source && <span style={{ fontSize: 12, color: 'var(--muted)' }}>منبع: {b.source}</span>}
                {n > 0 && <button type="button" className="btn btn-ghost btn-sm" style={{ marginInlineStart: 'auto' }} aria-expanded={open} onClick={() => setOpen(!open)}>{open ? 'بستن' : 'دیدنِ تفاوت‌ها'}</button>}
            </div>
            {open && n > 0 && (
                <>
                    <div style={{ display: 'grid', gap: 7, margin: '10px 0' }}>
                        {b.changes.map((c) => {
                            const [label, bg, fg] = KIND[c.kind];
                            const locked = c.kind === 'extra' && c.used > 0;
                            return (
                                <label key={c.key} style={{ display: 'flex', gap: 9, alignItems: 'flex-start', background: '#fafbfe', borderRadius: 12, padding: '9px 11px', fontSize: 13, lineHeight: 1.9, cursor: locked ? 'default' : 'pointer' }}>
                                    <input type="checkbox" style={{ marginTop: 6 }} disabled={locked} checked={on.includes(c.key)} onChange={() => flip(c.key)} />
                                    <span style={{ flex: 1, minWidth: 0 }}>
                                        <span style={{ background: bg, color: fg, borderRadius: 20, padding: '1px 9px', fontSize: 12, fontWeight: 700 }}>{label}</span>
                                        {c.used > 0 && <span style={{ fontSize: 12, color: '#8a5a00', marginInlineStart: 6 }}>{fa(c.used)} سؤال یا آزمون به آن وصل است</span>}
                                        {c.old && <span style={{ display: 'block', color: c.new ? '#7a8499' : 'inherit' }}>{c.new ? 'الان: ' : ''}{line(c.old)}{c.old.lessons.length > 0 && <small style={{ display: 'block', fontSize: 12 }}>{c.old.lessons.join('؛ ')}</small>}</span>}
                                        {c.new && <span style={{ display: 'block' }}><b>{c.old ? 'کتاب: ' : ''}{line(c.new)}</b>{c.new.lessons.length > 0 && <small style={{ display: 'block', fontSize: 12, color: '#56607a' }}>{c.new.lessons.join('؛ ')}</small>}</span>}
                                        {c.kind === 'extra' && <small style={{ display: 'block', fontSize: 12, color: 'var(--muted)' }}>{locked ? 'چون سؤال دارد، دست نمی‌خورد.' : 'با تیک‌زدن فقط پنهان می‌شود، پاک نمی‌شود.'}</small>}
                                    </span>
                                </label>
                            );
                        })}
                    </div>
                    <button type="button" className="btn btn-sm" disabled={busy || !on.length} onClick={apply}>✅ اعمالِ {fa(on.length)} تغییر</button>
                </>
            )}
        </div>
    );
}
