import { useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import DashLayout, { teacherMenu } from '@/Layouts/DashLayout';
import { QuestionCard } from '@/Components/Questions/AiQuestionPanel';
import { fa } from '@/Components/Questions/shared';

const LIFE = 'مهارتِ زندگی';
const GRADES = ['اول', 'دوم', 'سوم', 'چهارم', 'پنجم', 'ششم'];

/**
 * بسته‌ی آغازین — معلم هر سؤال را با جواب، راهنما و توضیحش می‌خواند، اگر لازم
 * بود اصلاح می‌کند و فقط همان‌هایی را که پسندیده به بانکِ خودش می‌برد.
 */
export default function Starter() {
    const { grades = [], questions = [], fresh = [], flash, errors = {} } = usePage().props;
    const life = typeof window !== 'undefined' && window.location.hash === '#life';
    const [grade, setGrade] = useState(GRADES.find((g) => grades.includes(g)) || 'چهارم');
    const [subject, setSubject] = useState(life ? LIFE : 'ریاضی');
    const [sel, setSel] = useState({});
    const [edits, setEdits] = useState({});
    const [edit, setEdit] = useState(null);
    const [busy, setBusy] = useState(false);

    const list = questions.filter((q) => q.subject === subject && (!q.grade || q.grade === grade)).map((q) => ({ ...q, ...edits[q.key] }));
    const open = list.filter((q) => !q.done);
    const picked = questions.filter((q) => sel[q.key] && !q.done).map((q) => ({ ...q, ...edits[q.key] }));
    const all = open.length > 0 && open.every((q) => sel[q.key]);
    const msg = flash?.flash;

    const approve = () => router.post(route('teacher.starter.approve'), {
        items: picked.map(({ key, prompt, choices, hint, explanation }) => ({ key, prompt, choices, hint, explanation })),
    }, { onStart: () => setBusy(true), onFinish: () => setBusy(false), onSuccess: () => setSel({}) });
    const save = () => { setEdits({ ...edits, [edit.key]: { prompt: edit.prompt, choices: edit.choices, hint: edit.hint, explanation: edit.explanation } }); setEdit(null); };
    const field = (k, label, rows = 1) => (
        <label className="qk-field qk-wide"><span>{label}</span><textarea className="qk-input" rows={rows} value={edit[k] || ''} onChange={(e) => setEdit({ ...edit, [k]: e.target.value })} /></label>
    );

    return (
        <DashLayout title="بسته‌ی آغازین" roleLabel="معلم" menu={teacherMenu} active="mybank" actions={<Link href={route('teacher.mybank')} className="btn btn-ghost btn-sm">بانکِ سؤالاتِ من</Link>}>
            {msg && (
                <div className="panel" role="status" style={{ borderColor: 'var(--gold)', background: '#fff8e8', display: 'flex', gap: 12, flexWrap: 'wrap', alignItems: 'center' }}>
                    <b style={{ flex: '1 1 220px' }}>{typeof msg === 'string' ? msg : msg.message}</b>
                    {fresh.length > 0 && <Link href={`${route('teacher.missions')}?pick=${fresh.slice(0, 30).join(',')}`} className="btn btn-sm">🎯 ساختِ مأموریت با همین‌ها</Link>}
                </div>
            )}
            {Object.keys(errors).length > 0 && <div className="panel" role="alert" style={{ background: '#fff1f1' }}>{Object.values(errors)[0]}</div>}

            <div className="panel">
                <p style={{ marginTop: 0, fontSize: 14, lineHeight: 2.1 }}>
                    این سؤال‌ها <b>پیشنهادی</b>‌اند و تا شما تأیید نکنید هیچ بچه‌ای آن‌ها را نمی‌بیند. هر سؤال را با جواب و توضیحش بخوانید،
                    اگر با کتاب یا کلاستان جور نبود ✏️ اصلاحش کنید، و خوب‌ها را علامت بزنید.
                </p>
                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                    {['ریاضی', 'فارسی', LIFE].map((s) => <button key={s} type="button" aria-pressed={subject === s} className={`btn btn-sm ${subject === s ? '' : 'btn-ghost'}`} onClick={() => setSubject(s)}>{{ ریاضی: '🧮', فارسی: '📖' }[s] || '🌱'} {s}</button>)}
                </div>
                {subject !== LIFE && (
                    <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginTop: 10 }}>
                        {GRADES.map((g) => <button key={g} type="button" aria-pressed={grade === g} className={`btn btn-sm ${grade === g ? '' : 'btn-ghost'}`} onClick={() => setGrade(g)}>{g}{grades.includes(g) ? ' ★' : ''}</button>)}
                    </div>
                )}
            </div>

            <div className="panel qk-panel" style={{ padding: 14 }}>
                <div className="qk-actions" style={{ marginTop: 0, marginBottom: 10 }}>
                    <span className="qk-muted">{fa(open.length)} سؤالِ تأییدنشده{list.length > open.length ? ` · ${fa(list.length - open.length)} تا در بانک` : ''}</span>
                    {open.length > 0 && <button type="button" className="qk-btn ghost sm" onClick={() => setSel({ ...sel, ...Object.fromEntries(open.map((q) => [q.key, !all])) })}>{all ? 'برداشتنِ علامت‌ها' : 'همه را خواندم، علامت بزن'}</button>}
                </div>
                {list.map((q) => edit?.key === q.key ? (
                    <div key={q.key} className="qk-panel" style={{ background: '#fff', borderColor: '#0ea5e9' }}>
                        <div className="qk-grid">
                            {field('prompt', 'متنِ سؤال', 2)}
                            <div className="qk-field qk-wide"><span>گزینه‌ها (✓ = پاسخِ درست)</span>
                                {edit.choices.map((c, i) => (
                                    <div key={i} className="qk-inline" style={{ marginBottom: 4 }}>
                                        <button type="button" aria-label="این گزینه درست است" aria-pressed={c.correct} className={`qk-btn sm ${c.correct ? '' : 'ghost'}`} onClick={() => setEdit({ ...edit, choices: edit.choices.map((x, j) => ({ ...x, correct: i === j })) })}>{c.correct ? '✓' : '○'}</button>
                                        <input className="qk-input" value={c.value} onChange={(e) => setEdit({ ...edit, choices: edit.choices.map((x, j) => (i === j ? { ...x, value: e.target.value } : x)) })} />
                                    </div>
                                ))}
                            </div>
                            {field('hint', 'راهنما')}
                            {field('explanation', 'توضیحِ آموزشی', 2)}
                        </div>
                        <div className="qk-actions"><button type="button" className="qk-btn" onClick={save}>ذخیره‌ی اصلاح</button><button type="button" className="qk-btn ghost" onClick={() => setEdit(null)}>انصراف</button></div>
                    </div>
                ) : (
                    <div key={q.key} style={{ position: 'relative' }}>
                        <QuestionCard q={q} picked={!!sel[q.key] && !q.done} disabled={!!q.done} onToggle={() => setSel({ ...sel, [q.key]: !sel[q.key] })} meta={edits[q.key] ? '✏️ اصلاح‌شده' : ''} />
                        {!q.done && <button type="button" className="qk-btn ghost sm" aria-label="اصلاحِ سؤال" style={{ position: 'absolute', top: 8, insetInlineEnd: 10 }} onClick={() => setEdit(q)}>✏️</button>}
                    </div>
                ))}
            </div>

            {picked.length > 0 && (
                <div style={{ position: 'sticky', bottom: 'max(14px, var(--bn, 0px))', zIndex: 31, display: 'grid', placeItems: 'center' }}>
                    <button type="button" className="btn" disabled={busy} onClick={approve} style={{ boxShadow: '0 10px 26px -8px rgba(0,0,0,.45)' }}>✅ تأیید و افزودنِ {fa(picked.length)} سؤال به بانکِ من</button>
                </div>
            )}
        </DashLayout>
    );
}
