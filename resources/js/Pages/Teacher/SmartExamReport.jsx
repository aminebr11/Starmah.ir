import { useState } from 'react';
import { usePage, router, Link } from '@inertiajs/react';
import DashLayout, { teacherMenu } from '@/Layouts/DashLayout';
import { useSort, SortTh, SortBar, firstName, lastName } from '@/lib/useSort';
import { useRestart, RestartBar } from '@/Components/RestartTools';
import { enDigits } from '@/lib/digits';
import mt from '@/lib/mathText';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const mins = (s) => s >= 60 ? `${fa(Math.floor(s / 60))}د` : `${fa(s)}ث`;

/** «👻 ثبت نشود»: باطل‌کردنِ نتیجه‌ی یک دانش‌آموز (مثلاً وقتی والد به‌جایش جواب داده). */
const voidOne = (routeName, r) => {
    if (!r.attempt_id || r.shadow) return;
    if (!window.confirm(`نتیجه‌ی «${r.name}» باطل شود؟\nامتیازش پس گرفته می‌شود و در میانگین و رتبه حساب نمی‌شود. خودِ دانش‌آموز و والد نمره را نمی‌بینند؛ در گزارشِ هفتگیِ والد «در انتظارِ آزمونِ جبرانی» می‌آید.`)) return;
    router.post(route(routeName, r.attempt_id), {}, { preserveScroll: true });
};

/** «↩️ برگردان»: نتیجه‌ی باطل‌شده با امتیازش دوباره ثبت می‌شود. */
const restoreOne = (routeName, r) => {
    if (!window.confirm(`نتیجه‌ی «${r.name}» دوباره ثبت شود؟\nنمره، رتبه و امتیازش برمی‌گردد.`)) return;
    router.post(route(routeName, r.attempt_id), {}, { preserveScroll: true });
};

export default function SmartExamReport() {
    const { exam = {}, summary = {}, rows = [], perQuestion = [], studentAnswers = [], hard = [], weakTopics = [], buckets = {}, printedAt, gamesEnabled, grading = [] } = usePage().props;
    const maxB = Math.max(1, ...Object.values(buckets));
    const qs = useSort(perQuestion, { num: 'i', pct: 'pct' }, { id: 'teacher-smart-report-q', firstDir: { pct: 'desc' } });
    const ans = useSort(studentAnswers, { name: (r) => firstName(r.name), family: (r) => lastName(r.name), ok: (r) => (r.perQuestion || []).filter((q) => q.ok).length },
        { id: 'teacher-smart-report-answers', firstDir: { ok: 'desc' } });

    return (
        <DashLayout title={`گزارش: ${exam.title}`} roleLabel="معلم" menu={teacherMenu} active="smart">
            <div className="smart-scope">
                <div className="smart-panel">
                    <div className="smart-h">📊 گزارش هوشمند «{exam.title}» <span className="smart-badge">{exam.subject || ''}</span>
                        <span style={{ marginInlineStart: 'auto', display: 'flex', gap: 6 }}>
                            {gamesEnabled && <button onClick={() => router.post(route('teacher.smart.buildgame', exam.id), {}, { preserveScroll: true })} className="smart-btn sm">🎮 ساخت بازی جبرانی</button>}
                            <a href={route('teacher.smart.report.print', exam.id)} className="smart-btn ghost sm">🖨️ چاپ/PDF</a>
                            <Link href={route('teacher.smart.lab')} className="smart-btn ghost sm">← بازگشت</Link>
                        </span>
                    </div>
                    <div className="smart-kpis" style={{ marginTop: 14 }}>
                        <div className="smart-kpi" style={{ background: 'linear-gradient(135deg,#3d7bf0,#2555c0)' }}><b>{fa(summary.started)}/{fa(summary.targeted || summary.started)}</b><span>شرکت‌کننده</span></div>
                        {summary.shadow > 0 && <div className="smart-kpi" style={{ background: 'linear-gradient(135deg,#8b6cf0,#5b34c9)' }}><b>{fa(summary.shadow)}</b><span>👻 ثبت‌نشده</span></div>}
                        <div className="smart-kpi" style={{ background: 'linear-gradient(135deg,#2bb673,#1a8a52)' }}><b>{fa(summary.completed)}</b><span>تکمیل‌شده</span></div>
                        <div className="smart-kpi" style={{ background: 'linear-gradient(135deg,#6d28d9,#4c1d95)' }}><b>{fa(summary.avg)}٪</b><span>میانگین</span></div>
                        <div className="smart-kpi" style={{ background: 'linear-gradient(135deg,#0ea5b7,#0a7d8a)' }}><b>{fa(summary.pass)}٪</b><span>قبولی</span></div>
                        <div className="smart-kpi" style={{ background: 'linear-gradient(135deg,#e8862e,#c06712)' }}><b>{mins(summary.avgDuration || 0)}</b><span>میانگین زمان</span></div>
                    </div>
                </div>

                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(300px,1fr))', gap: 16 }}>
                    <div className="smart-panel">
                        <div className="smart-h" style={{ fontSize: 15 }}>📈 توزیع نمرات</div>
                        <div style={{ display: 'flex', alignItems: 'flex-end', gap: 8, height: 130, marginTop: 12 }}>
                            {Object.entries(buckets).map(([k, v]) => (
                                <div key={k} style={{ flex: 1, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'flex-end', height: '100%', gap: 4 }}>
                                    <b style={{ fontSize: 12, color: 'var(--sm-p1)' }}>{fa(v)}</b>
                                    <div style={{ width: '100%', maxWidth: 40, height: `${(v / maxB) * 100}%`, minHeight: 3, borderRadius: '6px 6px 0 0', background: 'linear-gradient(180deg,#6d28d9,#4c1d95)' }} />
                                    <span style={{ fontSize: 10, color: '#7c7595' }}>{k}</span>
                                </div>
                            ))}
                        </div>
                    </div>
                    <div className="smart-panel">
                        <div className="smart-h" style={{ fontSize: 15 }}>🔧 سؤال‌های دشوار</div>
                        {hard.length === 0 && <p className="smart-muted">سؤال بسیار دشواری دیده نمی‌شود.</p>}
                        {hard.map((h, i) => (
                            <div key={i} style={{ display: 'flex', justifyContent: 'space-between', gap: 8, padding: '7px 0', borderBottom: '1px solid var(--sm-line)' }}>
                                <span style={{ fontSize: 13 }}>{mt(h.prompt)}</span><b style={{ color: '#e8505b', flex: 'none' }}>{fa(h.pct)}٪</b>
                            </div>
                        ))}
                        {weakTopics.length > 0 && <div style={{ marginTop: 10 }}><b style={{ fontSize: 13 }}>مباحث ضعیف: </b>{weakTopics.map((w, i) => <span key={i} className="smart-tag sample" style={{ marginInlineEnd: 4 }}>{w.topic} ({fa(w.pct)}٪)</span>)}</div>}
                    </div>
                </div>

                {grading.length > 0 && <Grading list={grading} />}

                <div className="smart-panel">
                    <div className="smart-h" style={{ fontSize: 15 }}>👥 عملکرد دانش‌آموزان</div>
                    {rows.length === 0 && <p className="smart-muted">هنوز کسی این آزمون را نداده.</p>}
                    <ReleaseTable rows={rows} exam={exam} />
                </div>

                <div className="smart-panel">
                    <div className="smart-h" style={{ fontSize: 15 }}>❓ گزارش سؤال‌به‌سؤال (نقاط ضعف کلاس)</div>
                    {perQuestion.length > 1 && <SortBar s={qs} options={[['num', 'شماره سؤال'], ['pct', 'درصد درست']]} />}
                    <div style={{ display: 'grid', gap: 8, marginTop: 8 }}>
                        {qs.sorted.map((p) => <SmartQStat key={p.i} p={p} />)}
                    </div>
                </div>

                {/* پاسخِ هر دانش‌آموز به هر سؤال */}
                {studentAnswers.length > 0 && (
                    <div className="smart-panel no-print">
                        <div className="smart-h" style={{ fontSize: 15 }}>🧑‍🎓 پاسخِ هر دانش‌آموز به هر سؤال</div>
                        {studentAnswers.length > 1 && <SortBar s={ans} options={[['name', 'نام'], ['family', 'نام خانوادگی'], ['ok', 'پاسخ درست']]} />}
                        <div style={{ display: 'grid', gap: 8, marginTop: 8 }}>
                            {ans.sorted.map((s, k) => (
                                <div key={k} style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                                    <b style={{ minWidth: 120, fontSize: 13.5 }}>{s.name}</b>
                                    <div style={{ display: 'flex', gap: 5, flexWrap: 'wrap' }}>
                                        {s.perQuestion.map((q) => {
                                            const bg = q.type === 'desc' ? '#fef3c7' : q.ok ? '#dcfce7' : q.blank ? '#f1f5f9' : '#fee2e2';
                                            const col = q.type === 'desc' ? '#b45309' : q.ok ? '#166534' : q.blank ? '#64748b' : '#b91c1c';
                                            const icon = q.type === 'desc' ? '✍️' : q.ok ? '✅' : q.blank ? '—' : '❌';
                                            return <span key={q.i} style={{ background: bg, color: col, borderRadius: 7, padding: '4px 8px', fontSize: 12, fontWeight: 700 }}>{fa(q.i + 1)} {icon}</span>;
                                        })}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                <div style={{ textAlign: 'center', color: '#7c7595', fontSize: 12 }}>تهیه‌شده در {printedAt}</div>
            </div>
        </DashLayout>
    );
}

/** جدولِ عملکرد + راه‌اندازیِ مجددِ آزمون (پاک‌شدنِ نتیجه و امتیازِ قبلی، اعلان به دانش‌آموز). */
function ReleaseTable({ rows, exam }) {
    const [sel, setSel] = useState([]);
    const restart = useRestart('teacher.smart.release', exam.id, 'exam');
    const busy = restart.busy;
    const toggle = (id) => setSel((s) => s.includes(id) ? s.filter((x) => x !== id) : [...s, id]);
    const allSel = sel.length === rows.length && rows.length > 0;
    const D = 'desc';
    const rs = useSort(rows, { name: (r) => firstName(r.name), family: (r) => lastName(r.name), score: 'score', percent: 'percent', attempts: 'attempts', duration: 'duration', status: 'status' },
        { id: 'teacher-smart-report', firstDir: { score: D, percent: D, attempts: D, duration: D } });
    return (
        <>
            <RestartBar r={restart} closed={exam.closed} selected={sel} onSelectedDone={() => setSel([])} smart />
            {rows.length > 0 && <>
            {rows.length > 1 && <SortBar s={rs} options={[['name', 'نام'], ['family', 'نام خانوادگی'], ['percent', 'درصد']]} />}
            <div style={{ overflowX: 'auto' }}>
                <table className="tbl" style={{ marginTop: 8 }}>
                    <thead><tr>
                        <th><input type="checkbox" checked={allSel} onChange={(e) => setSel(e.target.checked ? rows.map((r) => r.student_id) : [])} /></th>
                        <th>#</th><SortTh s={rs} k="family">نام</SortTh><SortTh s={rs} k="score">نمره</SortTh><SortTh s={rs} k="percent">درصد</SortTh><SortTh s={rs} k="attempts">تلاش</SortTh><SortTh s={rs} k="duration">زمان</SortTh><SortTh s={rs} k="status">وضعیت</SortTh><th>راه‌اندازیِ مجدد</th>
                    </tr></thead>
                    <tbody>
                        {rs.sorted.map((r, i) => (
                            <tr key={i}>
                                <td><input type="checkbox" checked={sel.includes(r.student_id)} onChange={() => toggle(r.student_id)} /></td>
                                <td>{fa(i + 1)}</td><td style={{ fontWeight: 700 }}>{r.name}{r.shadow && <span title="ثبت نشد: در میانگین، رتبه و امتیاز حساب نمی‌شود" style={{ marginInlineStart: 6, fontSize: 11.5, fontWeight: 800, background: '#efe9ff', color: '#5b34c9', borderRadius: 99, padding: '1px 7px' }}>👻 ثبت نشد</span>}</td>
                                <td>{fa(r.score)}/{fa(r.max)}</td>
                                <td>{r.status === 'completed' ? <span className={`tag ${r.percent >= 50 ? 'tag-ok' : 'tag-warn'}`}>{fa(r.percent)}٪</span> : '—'}</td>
                                <td>{fa(r.attempts)}</td><td>{mins(r.duration || 0)}</td>
                                <td>{r.status === 'completed' ? '✅' : r.status === 'needs_review' ? '✍️ منتظرِ تصحیح' : '⏳ نیمه‌کاره'}</td>
                                <td style={{ whiteSpace: 'nowrap' }}><button type="button" onClick={() => restart.restart([r.student_id], `«${r.name}»`)} disabled={busy} className="rs-one">🔁 دوباره</button>
                                    {!r.shadow && r.status !== 'in_progress' && <button type="button" onClick={() => voidOne('teacher.shadow.exam', r)} className="rs-one" title="👻 باطل: نمره ثبت نشود (مثلاً وقتی والد به‌جای دانش‌آموز جواب داده)" style={{ marginInlineStart: 4 }}>🚫 باطل</button>}
                                    {r.shadow && <button type="button" onClick={() => restoreOne('teacher.shadow.exam.restore', r)} className="rs-one" style={{ marginInlineStart: 4 }}>↩️ برگردان</button>}
                                    {(r.voided || []).map((v) => <button key={v.attempt_id} type="button" onClick={() => restoreOne('teacher.shadow.exam.restore', { ...r, attempt_id: v.attempt_id })} className="rs-one" title="این تلاش باطل شده است؛ برای ثبتِ دوباره بزنید" style={{ marginInlineStart: 4 }}>↩️ برگردانِ تلاشِ {fa(v.no)} ({fa(v.score)}/{fa(v.max)})</button>)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            </>}
        </>
    );
}

/** تصحیحِ سؤال‌های تشریحی: تا معلم نمره ندهد، نتیجه و امتیازِ دانش‌آموز نهایی نمی‌شود. */
function Grading({ list }) {
    const waiting = list.filter((a) => a.pending);
    const done = list.filter((a) => !a.pending);
    const [showDone, setShowDone] = useState(false);
    return (
        <div className="smart-panel" style={waiting.length ? { borderInlineStart: '5px solid #f0b32e' } : undefined}>
            <div className="smart-h" style={{ fontSize: 15 }}>✍️ تصحیحِ سؤال‌های تشریحی {waiting.length > 0 && <span className="smart-badge">{fa(waiting.length)} برگه منتظر</span>}</div>
            <p className="smart-muted">{waiting.length ? 'برای هر جواب نمره بدهید و «ثبتِ نمره» را بزنید. همان لحظه نتیجه نهایی می‌شود و به دانش‌آموز خبر می‌رسد.' : 'همه‌ی برگه‌ها تصحیح شده‌اند.'}</p>
            <div style={{ display: 'grid', gap: 12, marginTop: 8 }}>
                {waiting.map((a) => <Sheet key={a.id} a={a} />)}
                {showDone && done.map((a) => <Sheet key={a.id} a={a} />)}
            </div>
            {done.length > 0 && <button type="button" onClick={() => setShowDone(!showDone)} className="smart-btn ghost sm" style={{ marginTop: 10 }}>{showDone ? 'بستنِ تصحیح‌شده‌ها' : `اصلاحِ نمره‌ی ${fa(done.length)} برگه‌ی تصحیح‌شده`}</button>}
        </div>
    );
}

function Sheet({ a }) {
    const [marks, setMarks] = useState(() => Object.fromEntries(a.items.map((q) => [q.id, a.pending ? '' : String(q.mark)])));
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState('');
    const save = () => {
        const out = Object.fromEntries(Object.entries(marks).map(([k, v]) => [k, enDigits(v).replace(/[٫/]/g, '.').trim()]));
        const bad = a.items.find((q) => out[q.id] === '' || Number.isNaN(Number(out[q.id])) || Number(out[q.id]) < 0 || Number(out[q.id]) > q.points);
        if (bad) { setErr(`برای سؤال ${fa(bad.i + 1)} نمره‌ای بین ۰ و ${fa(bad.points)} بنویسید.`); return; }
        setErr(''); setBusy(true);
        router.post(route('teacher.smart.grade', a.id), { marks: out }, { preserveScroll: true, onError: (e) => setErr(Object.values(e)[0] || 'ثبت نشد.'), onFinish: () => setBusy(false) });
    };
    return (
        <div style={{ border: '1px solid var(--sm-line, #eee)', borderRadius: 12, padding: 12 }}>
            <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                <b>{a.name}</b>{a.no > 1 && <span className="smart-tag sample" style={{ fontSize: 12 }}>تلاشِ {fa(a.no)}</span>}
                <span className="smart-muted" style={{ marginInlineStart: 'auto' }}>بخشِ خودکار: {fa(a.auto)} · کلِ بارم: {fa(a.max)}</span>
            </div>
            {a.items.map((q) => (
                <div key={q.id} style={{ marginTop: 10, paddingTop: 10, borderTop: '1px dashed var(--sm-line, #eee)' }}>
                    <div style={{ fontWeight: 700, fontSize: 13.5, lineHeight: 1.9 }}>{fa(q.i + 1)}. {mt(q.prompt)}</div>
                    <div style={{ background: '#f6f4fd', color: '#2b2440', borderRadius: 10, padding: '8px 12px', marginTop: 6, fontSize: 14, lineHeight: 2, whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' }}>{q.text || <span style={{ opacity: .6 }}>جوابی ننوشته است.</span>}</div>
                    {q.model && <div className="smart-muted" style={{ marginTop: 4 }}>پاسخِ نمونه: {q.model}</div>}
                    <div style={{ display: 'flex', gap: 6, alignItems: 'center', flexWrap: 'wrap', marginTop: 8 }}>
                        <input inputMode="decimal" dir="ltr" aria-label={`نمره‌ی سؤال ${fa(q.i + 1)}`} value={marks[q.id]} onChange={(e) => setMarks({ ...marks, [q.id]: e.target.value })}
                            style={{ width: 72, fontSize: 16, textAlign: 'center', borderRadius: 10, border: '1.5px solid #cfc8ea', padding: '7px 6px', color: '#2b2440', background: '#fff' }} />
                        <span style={{ fontSize: 13 }}>از {fa(q.points)}</span>
                        {[[q.points, 'کامل'], [q.points / 2, 'نصف'], [0, 'صفر']].map(([v, l]) => <button key={l} type="button" onClick={() => setMarks({ ...marks, [q.id]: String(v) })} className="smart-btn ghost sm">{l}</button>)}
                    </div>
                </div>
            ))}
            {err && <div role="alert" style={{ color: '#c0303c', fontWeight: 700, fontSize: 13, marginTop: 8 }}>{err}</div>}
            <button type="button" onClick={save} disabled={busy} className="smart-btn sm" style={{ marginTop: 10 }}>{busy ? 'در حالِ ثبت…' : '✅ ثبتِ نمره'}</button>
        </div>
    );
}

/** آمارِ یک سؤال + فهرست اشتباه‌کنندگان. */
function SmartQStat({ p }) {
    const [open, setOpen] = useState(false);
    const barColor = p.pct == null ? '#94a3b8' : p.pct >= 70 ? '#16a34a' : p.pct >= 40 ? '#f0952e' : '#dc2626';
    return (
        <div style={{ border: '1px solid var(--sm-line, #eee)', borderRadius: 10, padding: 10 }}>
            <div style={{ display: 'flex', gap: 10, alignItems: 'center' }}>
                <span style={{ fontSize: 13, flex: 1 }}>{fa(p.i + 1)}. {mt(p.prompt)}</span>
                {p.type === 'desc'
                    ? <span className="smart-tag sample" style={{ fontSize: 11 }}>تشریحی</span>
                    : <>
                        <div style={{ width: 110, height: 10, borderRadius: 6, background: '#eee', overflow: 'hidden', flex: 'none' }}>
                            <div style={{ width: `${p.pct ?? 0}%`, height: '100%', background: barColor }} />
                        </div>
                        <b style={{ flex: 'none', fontSize: 12, minWidth: 36, color: barColor }}>{p.pct === null ? '—' : fa(p.pct) + '٪'}</b>
                    </>}
            </div>
            {p.type !== 'desc' && p.wrongNames?.length > 0 && (
                <div style={{ marginTop: 4 }}>
                    <button onClick={() => setOpen(!open)} className="smart-btn ghost sm" style={{ fontSize: 12 }}>{open ? 'بستن' : `👀 ${fa(p.wrongNames.length)} نفر اشتباه زدند`}</button>
                    {open && <div style={{ fontSize: 12.5, color: '#7c7595', marginTop: 4 }}>{p.wrongNames.join('، ')}</div>}
                </div>
            )}
        </div>
    );
}
