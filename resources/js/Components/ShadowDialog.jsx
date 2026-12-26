import { useState } from 'react';
import { router } from '@inertiajs/react';

/**
 * «👻 ثبت نشود» — وقتی والد به‌جای دانش‌آموز جواب می‌دهد.
 * از همین حالا آزمون‌ها/بازی‌ها/مسابقه‌های این معلم برای این دانش‌آموز ثبت نمی‌شود؛
 * خودش و والدش چیزی نمی‌بینند (صفحه عادی کار می‌کند)، ولی نمره، رتبه، امتیاز و سابقه‌ی یادگیری ثبت نمی‌شود.
 */
const KINDS = [
    ['all', '🧩 همه', 'آزمون‌ها، بازی‌ها و مسابقه‌های زنده'],
    ['exams', '📝 فقط آزمون‌ها', 'آزمونِ کلاسِ آنلاین و آزمون‌های هوشمند'],
    ['games', '🎮 فقط بازی‌ها', 'بازی‌ها و مسابقه‌های زنده'],
];
const DAYS = [[7, '۱ هفته'], [14, '۲ هفته'], [30, '۱ ماه'], [null, 'تا وقتی خاموشش کنم']];
const KIND_FA = { all: 'همه‌ی فعالیت‌ها', exams: 'آزمون‌ها', games: 'بازی‌ها و مسابقه‌ها' };

export function ShadowBadge({ s }) {
    if (!s.shadow) return null;
    return (
        <span title={`👻 ${KIND_FA[s.shadow.kinds]} ثبت نمی‌شود${s.shadow.until ? ' تا ' + s.shadow.until : ''}`}
            style={{ fontSize: 11.5, fontWeight: 800, background: '#efe9ff', color: '#5b34c9', borderRadius: 99, padding: '2px 8px', whiteSpace: 'nowrap' }}>
            👻 ثبت نمی‌شود
        </span>
    );
}

export default function ShadowDialog({ s, onClose }) {
    const [kinds, setKinds] = useState('all');
    const [days, setDays] = useState(14);
    const [busy, setBusy] = useState(false);
    const done = { preserveScroll: true, onFinish: () => setBusy(false), onSuccess: onClose };
    const save = () => { setBusy(true); router.post(route('teacher.shadow.store'), { student_id: s.id, kinds, days }, done); };
    const stop = () => { setBusy(true); router.delete(route('teacher.shadow.end', s.shadow.id), done); };

    return (
        <div onClick={onClose} className="no-print"
            style={{ position: 'fixed', inset: 0, background: 'rgba(10,16,36,.55)', zIndex: 1500, display: 'grid', placeItems: 'center', padding: 16, overflowY: 'auto' }}>
            <div onClick={(e) => e.stopPropagation()} className="panel" style={{ maxWidth: 460, width: '100%' }}>
                <h3 style={{ margin: '0 0 6px', fontSize: 17 }}>👻 ثبت نشود — {s.name}</h3>
                <p style={{ margin: '0 0 12px', fontSize: 13, lineHeight: 2, color: 'var(--muted, #667)' }}>
                    برای وقتی که والد به‌جای دانش‌آموز جواب می‌دهد. صفحه‌ی خودِ دانش‌آموز <b>عادی</b> کار می‌کند،
                    ولی نمره، رتبه، امتیاز و ستاره‌اش <b>ثبت نمی‌شود</b> و در جدولِ رتبه‌ی بقیه نمی‌آید؛
                    والدین فقط «⏳ در انتظارِ آزمونِ جبرانی» می‌بینند.
                </p>

                {s.shadow ? (
                    <>
                        <div style={{ background: '#f4f0ff', borderRadius: 12, padding: '10px 12px', fontSize: 13.5, lineHeight: 2 }}>
                            الان روشن است: <b>{KIND_FA[s.shadow.kinds]}</b>
                            {s.shadow.until ? <> تا <b>{s.shadow.until}</b></> : ' تا وقتی خاموشش کنید'}.
                        </div>
                        <div style={{ display: 'flex', gap: 8, marginTop: 14 }}>
                            <button type="button" className="btn" disabled={busy} onClick={stop}>✅ خاموش کن (دوباره ثبت شود)</button>
                            <button type="button" className="btn btn-ghost" onClick={onClose} style={{ marginInlineStart: 'auto' }}>بستن</button>
                        </div>
                    </>
                ) : (
                    <>
                        <div style={{ fontSize: 13, fontWeight: 800, margin: '4px 0 6px' }}>چه چیزهایی ثبت نشود؟</div>
                        <div style={{ display: 'grid', gap: 6 }}>
                            {KINDS.map(([k, t, d]) => (
                                <label key={k} style={{ display: 'flex', gap: 8, alignItems: 'center', border: '1.5px solid ' + (kinds === k ? '#7c5cff' : 'var(--line, #e5e7eb)'),
                                    borderRadius: 12, padding: '8px 10px', cursor: 'pointer', fontSize: 13.5 }}>
                                    <input type="radio" name="sh-kinds" checked={kinds === k} onChange={() => setKinds(k)} />
                                    <b>{t}</b><span style={{ color: 'var(--muted, #667)', fontSize: 12 }}>{d}</span>
                                </label>
                            ))}
                        </div>
                        <div style={{ fontSize: 13, fontWeight: 800, margin: '12px 0 6px' }}>تا کی؟</div>
                        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                            {DAYS.map(([d, t]) => (
                                <button key={String(d)} type="button" className={`filter-chip ${days === d ? 'on' : ''}`} onClick={() => setDays(d)}>{t}</button>
                            ))}
                        </div>
                        <p style={{ fontSize: 12, color: 'var(--muted, #667)', margin: '10px 0 0', lineHeight: 1.9 }}>
                            فقط فعالیت‌های خودِ شما را در بر می‌گیرد. برای یک آزمون یا مسابقه‌ی خاص، دکمه‌ی 👻 کنارِ نامِ دانش‌آموز
                            در صفحه‌ی اجرای همان آزمون یا مسابقه هم هست.
                        </p>
                        <div style={{ display: 'flex', gap: 8, marginTop: 14 }}>
                            <button type="button" className="btn" disabled={busy} onClick={save}>👻 روشن کن</button>
                            <button type="button" className="btn btn-ghost" onClick={onClose} style={{ marginInlineStart: 'auto' }}>انصراف</button>
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}
