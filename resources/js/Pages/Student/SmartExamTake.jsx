import { Link, usePage, router } from '@inertiajs/react';
import { useState, useEffect, useRef } from 'react';
import useLeaveGuard from '@/lib/useLeaveGuard';
import axios from 'axios';
import ThemedDash from '@/Layouts/ThemedDash';
import ReadAloud from '@/Components/ReadAloud';
import mt from '@/lib/mathText';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/** نسخه‌ی پشتیبانِ جواب‌ها روی همین گوشی (تا وقتی نتیجه ثبت شود). */
const readBox = (k) => { try { return (k && JSON.parse(localStorage.getItem(k))) || {}; } catch { return {}; } };
const writeBox = (k, v) => { try { if (!k) return; if (v) localStorage.setItem(k, JSON.stringify(v)); else localStorage.removeItem(k); } catch { /* حافظه‌ی پر یا بسته */ } };

/** درخواستی که با بسته‌شدنِ صفحه نیمه‌کاره نمی‌ماند. */
const beacon = (url, data) => {
    const x = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    try { fetch(url, { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': x }, body: JSON.stringify(data) }).catch(() => {}); } catch { /* مرورگرِ قدیمی */ }
};

export default function SmartExamTake() {
    const { exam = {}, token, attemptId, leftSec = null, questions = [], saved = {}, preview = null, a11y = null } = usePage().props;
    const rules = exam.rules || {};
    const onePer = exam.onePerPage;
    const total = questions.length;

    // پاسخ‌ها با شماره‌ی خودِ سؤال (question.i) نگه داشته می‌شوند، نه جای آن روی صفحه؛
    // وگرنه در آزمونِ «ترتیبِ تصادفی» و «تطبیقی» جواب به پای سؤالِ دیگری نوشته می‌شود.
    const boxKey = preview ? null : `smart-exam-${attemptId}`;
    const [answers, setAnswers] = useState(() => ({ ...(saved.answers || {}), ...readBox(boxKey) }));
    const [idx, setIdx] = useState(0);
    const [submitting, setSubmitting] = useState(false);
    // نتیجه‌ی محلیِ پیش‌نمایش — هیچ‌چیز به سرور نمی‌رود
    const [pv, setPv] = useState(null);
    // زمانِ باقی‌مانده را سرور می‌گوید؛ تازه‌کردنِ صفحه تایمر را از نو شروع نمی‌کند
    const totalSec = leftSec ?? (Number(rules.duration) || 60) * 60;
    const endsAt = useRef(Date.now() + totalSec * 1000);
    const [left, setLeft] = useState(totalSec);
    const [net, setNet] = useState('saved');   // saved | saving | offline
    useLeaveGuard(!submitting && !pv && !preview, 'آزمون هنوز تمام نشده. جواب‌هایت ذخیره می‌شود و می‌توانی برگردی، ولی زمان همین‌طور می‌گذرد.\n\nبیرون می‌روی؟');

    // تایمر و ارسالِ خودکار همیشه آخرین جواب‌ها را می‌خوانند (نه جواب‌های لحظه‌ی بازشدنِ صفحه)
    const live = useRef({});
    live.current = { answers, submit: (auto) => doSubmit(auto) };
    const sending = useRef(false);
    const alive = useRef(true);
    useEffect(() => { alive.current = true; return () => { alive.current = false; }; }, []);

    useEffect(() => {
        const t = setInterval(() => {
            const rem = Math.round((endsAt.current - Date.now()) / 1000);
            setLeft(rem);
            if (rem <= 0) { clearInterval(t); live.current.submit(true); }
        }, 1000);
        return () => clearInterval(t);
    }, []);

    // ذخیره‌ی خودکار: همان لحظه روی گوشی، و حدودِ ۲ ثانیه بعد روی سرور (قطع شد → هر ۸ ثانیه دوباره)
    const saver = useRef({ busy: false, dirty: false, timer: null });
    const push = () => {
        const s = saver.current;
        clearTimeout(s.timer);
        if (preview || s.busy || sending.current || !alive.current) return;
        s.busy = true; s.dirty = false;
        axios.post(route('student.smart.save', exam.id), { token, progress: { answers: live.current.answers } }, { timeout: 15000 })
            .then(() => { if (!s.dirty) setNet('saved'); })
            .catch(() => { s.dirty = true; setNet('offline'); })
            .finally(() => { s.busy = false; if (s.dirty && alive.current) s.timer = setTimeout(push, 8000); });
    };
    const first = useRef(true);
    useEffect(() => {
        if (preview) return;
        if (first.current) { first.current = false; if (!Object.keys(readBox(boxKey)).length) return; }
        writeBox(boxKey, answers);
        saver.current.dirty = true;
        setNet((n) => (n === 'offline' ? n : 'saving'));
        clearTimeout(saver.current.timer);
        saver.current.timer = setTimeout(push, 2000);
    }, [answers]);
    useEffect(() => {
        // بستنِ برنامه یا رفتن به برنامه‌ی دیگر: آخرین جواب همان لحظه فرستاده می‌شود
        const flush = () => { if (document.visibilityState === 'hidden' && saver.current.dirty && !sending.current) beacon(route('student.smart.save', exam.id), { token, progress: { answers: live.current.answers } }); };
        const online = () => { if (saver.current.dirty) push(); };
        document.addEventListener('visibilitychange', flush);
        window.addEventListener('online', online);
        return () => { clearTimeout(saver.current.timer); document.removeEventListener('visibilitychange', flush); window.removeEventListener('online', online); };
    }, []);

    const setAns = (i, value) => { if (!sending.current) setAnswers((a) => ({ ...a, [i]: { i, value } })); };
    const isAnswered = (qq) => { const v = answers[qq.i]?.value; return v != null && v !== ''; };
    const answeredCount = questions.filter(isAnswered).length;

    const doSubmit = (auto = false) => {
        if (sending.current) return;
        if (!auto && answeredCount < total && !confirm(`${fa(total - answeredCount)} سؤال بی‌پاسخ مانده. ارسال نهایی؟`)) return;

        // پیش‌نمایشِ معلم: تصحیح همین‌جا انجام می‌شود، نه روی سرور
        if (preview) {
            const rows = questions.map((qq, i) => {
                const given = answers[qq.i ?? i]?.value ?? null;
                const right = (qq.choices || []).find((c) => c.correct)?.value
                    ?? (Array.isArray(qq.answer) ? qq.answer[0] : qq.answer) ?? null;
                const auto2 = qq.type === 'mc' || qq.type === 'tf';
                return {
                    i, prompt: qq.prompt, type: qq.type, points: qq.points,
                    given, right, auto: auto2,
                    ok: auto2 ? (given != null && String(given) === String(right)) : null,
                    explanation: qq.explanation,
                };
            });
            const autoRows = rows.filter((r) => r.auto);
            setPv({
                rows,
                correct: autoRows.filter((r) => r.ok).length,
                autoTotal: autoRows.length,
                manual: rows.length - autoRows.length,
                score: autoRows.filter((r) => r.ok).reduce((n, r) => n + (r.points || 0), 0),
                maxScore: rows.reduce((n, r) => n + (r.points || 0), 0),
            });
            window.scrollTo({ top: 0 });
            return;
        }

        sending.current = true;
        clearTimeout(saver.current.timer);
        setSubmitting(true);
        const send = () => {
            if (!alive.current) return;
            axios.post(route('student.smart.submit', exam.id), { token, answers: Object.values(live.current.answers) }, { timeout: 25000 })
                .then((res) => { writeBox(boxKey, null); setNet('saved'); router.visit(res.data.url, { replace: true }); })
                .catch((e) => {
                    const st = e.response?.status;
                    if (st === 419 || st === 401) { window.location.reload(); return; }   // نشست تمام شده؛ جواب‌ها روی گوشی مانده‌اند
                    if (st === 403 || st === 404) { setNet('gone'); return; }
                    setNet('offline');
                    setTimeout(send, 5000);
                });
        };
        send();
    };

    const mm = String(Math.max(0, Math.floor(left / 60))).padStart(2, '0');
    const ss = String(Math.max(0, left % 60)).padStart(2, '0');
    const q = questions[idx];

    const Question = (question, pos) => { const i = question.i ?? pos; return (
        <div key={i} className="k3-card" style={{ marginBottom: onePer ? 0 : 12 }}>
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8, flexWrap: 'wrap', marginBottom: 6 }}>
                <span style={{ fontSize: 12.5, opacity: .75 }}>سؤال {fa(pos + 1)} از {fa(total)} · بارم {fa(question.points)}</span>
                {a11y?.readAloud !== false && <ReadAloud text={question.prompt} />}
            </div>
            {question.media && <img src={question.media} alt="" style={{ maxWidth: '100%', borderRadius: 12, marginBottom: 10 }} />}
            <div style={{ fontWeight: 800, fontSize: a11y?.largeText ? 22 : 17, lineHeight: 2 }}>{mt(question.prompt)}</div>
            {question.type === 'desc' || question.type === 'blank' ? (
                <textarea style={{ marginTop: 12, minHeight: question.type === 'desc' ? 90 : 44, width: '100%', borderRadius: 14, padding: 14, fontFamily: 'inherit', fontSize: 15.5, background: 'rgba(255,255,255,.08)', color: '#fff', border: '1.5px solid rgba(255,255,255,.22)', resize: 'vertical' }}
                    value={answers[i]?.value || ''} onChange={(e) => setAns(i, e.target.value)} placeholder={question.type === 'blank' ? 'پاسخ کوتاه' : 'پاسخ تشریحی خود را بنویس…'} />
            ) : (
                <div style={{ display: 'grid', gap: 10, marginTop: 14, gridTemplateColumns: question.choices.length > 2 ? '1fr 1fr' : '1fr' }}>
                    {question.choices.map((c, ci) => {
                        const sel = answers[i]?.value === c.value;
                        return (
                            <button key={ci} onClick={() => setAns(i, c.value)}
                                style={{ padding: 14, borderRadius: 14, fontWeight: 800, cursor: 'pointer', fontFamily: 'inherit', fontSize: 15.5, color: '#fff',
                                    background: sel ? 'linear-gradient(180deg,#7c3aed,#5b21b6)' : 'rgba(255,255,255,.08)', border: sel ? '2px solid #c4b5fd' : '1px solid rgba(255,255,255,.16)' }}>
                                {mt(c.value)}
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    ); };

    if (preview && pv) return <PreviewResult pv={pv} exam={exam} preview={preview} onRetry={() => { setPv(null); setAnswers({}); setIdx(0); }} />;

    if (total === 0) {
        return (
            <ThemedDash title={exam.title || 'آزمون'} active="smart">
                <div className="k3-card" style={{ textAlign: 'center' }}>
                    <div style={{ fontSize: 44 }}>📭</div>
                    <b>این آزمون هنوز هیچ سؤالی ندارد</b>
                    <div style={{ fontSize: 12.5, opacity: .85, marginTop: 6 }}>دانش‌آموز هم دقیقاً همین صفحه‌ی خالی را می‌دید.</div>
                    {preview && <a href={preview.back} className="k3-btn" style={{ marginTop: 14, display: 'inline-block' }}>✏️ افزودنِ سؤال</a>}
                </div>
            </ThemedDash>
        );
    }

    return (
        <ThemedDash title={exam.title || 'آزمون'} active="smart">
            {/* هدر: تایمر + پیشرفت */}
            <div className="k3-card" style={{ background: 'linear-gradient(135deg,#6d28d9,#4c1d95)', position: 'sticky', top: 8, zIndex: 5 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
                    <span style={{ fontSize: 22 }}>🧠</span>
                    <b style={{ flex: 1, fontSize: 15 }}>{exam.title}</b>
                    <span dir="ltr" className="smart-timer" style={{ fontSize: 18, background: 'rgba(0,0,0,.28)', borderRadius: 10, padding: '4px 12px', color: left < 60 ? '#ffd9dc' : '#fff' }}>⏱ {fa(mm)}:{fa(ss)}</span>
                </div>
                <div style={{ height: 10, borderRadius: 6, background: 'rgba(255,255,255,.18)', overflow: 'hidden', marginTop: 10 }}>
                    <div style={{ width: `${(answeredCount / total) * 100}%`, height: '100%', background: 'linear-gradient(90deg,#a78bfa,#7c3aed)', transition: 'width .3s' }} />
                </div>
                <div style={{ fontSize: 11.5, opacity: .85, marginTop: 5 }}>پاسخ‌داده: {fa(answeredCount)} از {fa(total)} · {preview ? 'پیش‌نمایش — چیزی ذخیره نمی‌شود' : net === 'saved' ? 'ذخیره شد 💾' : net === 'offline' ? '📶 اینترنت ضعیف است؛ جواب‌هایت روی همین گوشی مانده' : 'در حالِ ذخیره…'}</div>
            </div>

            {submitting && (
                <div className="k3-card" role="status" style={{ marginTop: 14, textAlign: 'center', fontWeight: 800, lineHeight: 2 }}>
                    {net === 'gone' ? <>معلم این آزمون را از نو باز کرده یا بسته است. <Link href={route('student.smart.index')} style={{ color: '#ffd27a' }}>بازگشت به آزمون‌ها</Link></>
                        : net === 'offline' ? '📶 اینترنت قطع است. نگران نباش؛ جواب‌هایت مانده و تا وصل شود خودمان دوباره می‌فرستیم. این صفحه را نبند.'
                            : left <= 0 ? '⏱ وقت تمام شد. داریم جواب‌هایت را می‌فرستیم…' : 'داریم جواب‌هایت را می‌فرستیم…'}
                </div>
            )}

            <div style={{ marginTop: 14 }}>
                {onePer ? Question(q, idx) : questions.map((qq, i) => Question(qq, i))}
            </div>

            {/* ناوبری سؤال‌ها */}
            {onePer && (
                <div style={{ display: 'flex', gap: 8, marginTop: 12, flexWrap: 'wrap', alignItems: 'center' }}>
                    <button onClick={() => setIdx(Math.max(0, idx - 1))} disabled={idx === 0} className="k3-btn ghost" style={{ fontSize: 13 }}>→ قبلی</button>
                    {idx < total - 1
                        ? <button onClick={() => setIdx(idx + 1)} className="k3-btn" style={{ fontSize: 13 }}>بعدی ←</button>
                        : <button onClick={() => doSubmit(false)} disabled={submitting} className="k3-btn" style={{ fontSize: 14 }}>🏁 ارسال نهایی</button>}
                    <div style={{ display: 'flex', gap: 4, flexWrap: 'wrap', marginInlineStart: 'auto' }}>
                        {questions.map((_, i) => (
                            <button key={i} onClick={() => setIdx(i)} style={{ width: 30, height: 30, borderRadius: 8, border: 0, cursor: 'pointer', fontFamily: 'inherit', fontWeight: 800, fontSize: 12,
                                background: i === idx ? '#7c3aed' : isAnswered(questions[i]) ? '#2bb673' : 'rgba(255,255,255,.12)', color: '#fff' }}>{fa(i + 1)}</button>
                        ))}
                    </div>
                </div>
            )}
            {!onePer && <button onClick={() => doSubmit(false)} disabled={submitting} className="k3-btn" style={{ width: '100%', marginTop: 14, fontSize: 15 }}>🏁 ارسال نهایی آزمون</button>}
        </ThemedDash>
    );
}

/* ═══════════════ نتیجه‌ی پیش‌نمایشِ معلم ═══════════════ */
/**
 * تصحیح فقط در مرورگرِ معلم انجام می‌شود؛ نه تلاشی ثبت می‌شود و نه نمره‌ای.
 * هدف این است که معلم پیش از انتشار ببیند سؤال‌ها، گزینه‌ها و پاسخِ درست
 * سالم‌اند — و اگر جایی ایراد داشت، برگردد و اصلاح کند.
 */
function PreviewResult({ pv, exam, preview, onRetry }) {
    const pct = pv.autoTotal ? Math.round((pv.correct / pv.autoTotal) * 100) : 0;
    const problems = pv.rows.filter((r) => r.auto && r.right == null);

    return (
        <ThemedDash title={`پیش‌نمایشِ ${exam.title || 'آزمون'}`} active="smart">
            <div className="k3-card" style={{ textAlign: 'center' }}>
                <div style={{ fontSize: 52 }}>👁️</div>
                <div style={{ fontWeight: 900, fontSize: 20, marginTop: 4 }}>پایانِ پیش‌نمایش</div>
                <div style={{ fontSize: 12.5, opacity: .85, marginTop: 6 }}>
                    این فقط یک بازبینی بود — نه تلاشی ثبت شد، نه نمره‌ای، نه امتیازی.
                </div>
                <div style={{ display: 'flex', gap: 12, justifyContent: 'center', marginTop: 16, flexWrap: 'wrap' }}>
                    <M v={`${fa(pv.correct)}/${fa(pv.autoTotal)}`} l="درست (تصحیحِ خودکار)" />
                    <M v={`${fa(pct)}٪`} l="دقت" />
                    <M v={`${fa(pv.score)}/${fa(pv.maxScore)}`} l="بارم" />
                    {pv.manual > 0 && <M v={fa(pv.manual)} l="تشریحی (تصحیحِ دستی)" />}
                </div>
                <div style={{ display: 'flex', gap: 10, justifyContent: 'center', marginTop: 18, flexWrap: 'wrap' }}>
                    <a href={preview.back} className="k3-btn">✏️ بازگشت و اصلاح</a>
                    <button onClick={onRetry} className="k3-btn ghost">🔁 اجرای دوباره</button>
                </div>
            </div>

            {problems.length > 0 && (
                <div className="k3-card" style={{ marginTop: 14, background: 'rgba(232,80,91,.18)', border: '1px solid rgba(232,80,91,.5)' }}>
                    <b>⚠️ {fa(problems.length)} سؤالِ چهارگزینه‌ای «پاسخِ درست» ندارد</b>
                    <div style={{ fontSize: 12.5, opacity: .9, marginTop: 4, lineHeight: 1.9 }}>
                        این سؤال‌ها برای دانش‌آموز همیشه غلط حساب می‌شوند. پیش از انتشار حتماً پاسخِ درستشان را مشخص کن.
                    </div>
                </div>
            )}

            <div className="k3-card" style={{ marginTop: 14 }}>
                <div style={{ fontWeight: 900, fontSize: 15, marginBottom: 10 }}>📖 بازبینیِ سؤال‌به‌سؤال</div>
                <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
                    {pv.rows.map((r) => (
                        <div key={r.i} style={{
                            borderRadius: 12, padding: '10px 12px', lineHeight: 1.9,
                            background: r.auto ? (r.ok ? 'rgba(43,182,115,.14)' : 'rgba(232,80,91,.14)') : 'rgba(255,255,255,.07)',
                            border: `1px solid ${r.auto ? (r.ok ? 'rgba(43,182,115,.45)' : 'rgba(232,80,91,.45)') : 'rgba(255,255,255,.18)'}`,
                        }}>
                            <div style={{ fontWeight: 800, fontSize: 13.5 }}>
                                {r.auto ? (r.ok ? '✅' : '❌') : '✍️'} {fa(r.i + 1)}. {mt(r.prompt)}
                            </div>
                            <div style={{ fontSize: 12.5, marginTop: 4, opacity: .92 }}>
                                پاسخِ تو: <b>{r.given ?? '—'}</b>
                                {r.auto && <> · پاسخِ درست: <b>{r.right ?? '⚠️ مشخص نشده'}</b></>}
                                {!r.auto && ' · تشریحی — معلم دستی تصحیح می‌کند'}
                            </div>
                            {r.explanation && <div style={{ fontSize: 12.5, opacity: .8, marginTop: 4 }}>💡 {mt(r.explanation)}</div>}
                        </div>
                    ))}
                </div>
            </div>
        </ThemedDash>
    );
}

const M = ({ v, l }) => (
    <div style={{ background: 'rgba(255,255,255,.1)', borderRadius: 14, padding: '12px 16px' }}>
        <b style={{ fontSize: 20, color: 'var(--gacc,#f5b53f)' }}>{v}</b>
        <div style={{ fontSize: 11.5, opacity: .8 }}>{l}</div>
    </div>
);
