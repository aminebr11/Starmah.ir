import { useState } from 'react';
import { usePage, useForm, Link, router } from '@inertiajs/react';
import axios from 'axios';
import DashLayout, { teacherMenu } from '@/Layouts/DashLayout';
import JalaliDatePicker from '@/Components/JalaliDatePicker';
import AudioFilePicker from '@/Components/Audio/AudioFilePicker';
import '@/../css/live-contest.css';
import mt from '@/lib/mathText';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const SHAPES = ['▲', '◆', '●', '■'];
const PHASE = { draft: 'پیش‌نویس', lobby: '⏳ منتظرِ شروع', question: '🔴 در حالِ اجرا', reveal: '🔴 در حالِ اجرا', end: '🏁 تمام‌شده' };
const blank = () => ({ prompt: '', choices: ['', '', '', ''], answer: 0, why: '' });

/** معلم: «🏆 مسابقه‌ی زنده» — ساختن و رفتن به تخته. */
export default function LiveContests() {
    const { contests = [], classrooms = [], exams = [], games = [], subjects = [], ready = true, calmReady = false, errors = {}, tracks = [], musicReady = false } = usePage().props;
    const [open, setOpen] = useState(contests.length === 0);
    const [editing, setEditing] = useState(null); // {id, title, locked}
    const [imp, setImp] = useState({ source: 'bank', id: '', subject: subjects[0] || '', topic: '', n: 10 });
    const [busy, setBusy] = useState(false);
    const [note, setNote] = useState(null);
    const form = useForm({ title: '', classroom_id: classrooms[0]?.id ?? '', mode: 'manual', style: 'speed', starts_at: '', seconds: 20, questions: [blank()], music_track_id: tracks[0]?.id ?? '', end_type: 'none', duration_min: 5, ends_at: '' });
    const d = form.data;
    const qs = d.questions;
    const setQ = (i, patch) => form.setData('questions', qs.map((q, k) => (k === i ? { ...q, ...patch } : q)));
    const setChoice = (i, c, v) => setQ(i, { choices: qs[i].choices.map((x, k) => (k === c ? v : x)) });
    const drop = (i) => form.setData('questions', qs.filter((_, k) => k !== i));
    const move = (i, dir) => { const a = [...qs]; const j = i + dir; if (j < 0 || j >= a.length) return; [a[i], a[j]] = [a[j], a[i]]; form.setData('questions', a); };

    const doImport = async () => {
        setBusy(true); setNote(null);
        try {
            const { data } = await axios.get(route('teacher.live.import'), { params: imp });
            const got = (data.questions || []).map((q) => ({ prompt: q.prompt, choices: [...q.choices, '', '', '', ''].slice(0, 4), answer: q.answer, why: q.why || '' }));
            if (!got.length) { setNote('سؤالِ چندگزینه‌ای یا درست/غلطی پیدا نشد.'); return; }
            const keep = qs.filter((q) => q.prompt.trim());
            form.setData('questions', [...keep, ...got].slice(0, 40));
            setNote(`✅ ${fa(got.length)} سؤال اضافه شد.`);
        } catch { setNote('آوردنِ سؤال‌ها نشد؛ دوباره امتحان کنید.'); } finally { setBusy(false); }
    };
    const submit = (e) => {
        e.preventDefault();
        form.transform((x) => ({ ...x, questions: x.questions.map((q) => {
            const filled = q.choices.map((c, k) => [c.trim(), k]).filter(([c]) => c);
            return { prompt: q.prompt, choices: filled.map(([c]) => c), answer: Math.max(0, filled.findIndex(([, k]) => k === q.answer)), why: q.why || '' };
        }) }));
        const done = { preserveScroll: true, onSuccess: () => { form.reset(); setOpen(false); setEditing(null); } };
        if (editing) form.put(route('teacher.live.update', editing.id), done);
        else form.post(route('teacher.live.store'), done);
    };
    // «✏️ ویرایش»: همان فرم با داده‌ی مسابقه
    const startEdit = (c) => {
        const e = c.edit;
        form.clearErrors();
        form.setData({
            title: e.title, classroom_id: e.classroom_id ?? '', mode: e.mode, style: e.style || 'speed', starts_at: e.starts_at || '', seconds: e.seconds,
            music_track_id: e.music_track_id ?? '', end_type: e.end_type, duration_min: e.duration_min || 5, ends_at: e.ends_at || '', notify: false,
            questions: e.questions.map((q) => ({ prompt: q.prompt, choices: [...q.choices, '', '', '', ''].slice(0, 4), answer: q.answer, why: q.why || '' })),
        });
        setEditing({ id: c.id, title: c.title, locked: e.locked || 0, phase: c.phase });
        setOpen(true);
        setTimeout(() => document.querySelector('.at-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' }), 50);
    };
    const cancelEdit = () => { setEditing(null); form.reset(); setOpen(false); };
    const locked = editing?.locked || 0;
    const firstErr = Object.entries(errors).find(([k]) => k.startsWith('questions'))?.[1];

    return (
        <DashLayout title="مسابقه‌ی زنده" roleLabel="معلم" menu={teacherMenu} active="live">
            <div className="at-hero lv-hero">
                <div className="at-hero-ic">🏆</div>
                <div>
                    <h2>مسابقه‌ی زنده‌ی کلاس</h2>
                    <p>سؤال روی تخته‌ی هوشمند یا ویدئوپروژکتور می‌آید و بچه‌ها با گوشی یا تبلت جواب می‌دهند. نمودارِ زنده‌ی پاسخ‌ها، جدولِ امتیاز و سکوی قهرمانی؛ برای شروع یا پایانِ درس، یا یک مسابقه‌ی همگانی سرِ یک ساعتِ مشخص.</p>
                </div>
                <button type="button" className="btn" onClick={() => { if (open) cancelEdit(); else { setEditing(null); form.reset(); setOpen(true); } }}>{open ? '✕ بستنِ فرم' : '➕ مسابقه‌ی تازه'}</button>
            </div>
            {!ready && <div className="panel" style={{ background: '#fff4f4' }}>جدول‌های این بخش هنوز روی سرور ساخته نشده‌اند؛ مدیرِ کل از «🩺 سلامتِ سیستم» مایگریشن‌ها را اجرا کند.</div>}

            {open && (
                <form className={`panel at-form ${editing ? 'lv-editing' : ''}`} onSubmit={submit}>
                    {editing && (
                        <div className="lv-edit-head">
                            <b>✏️ ویرایشِ «{editing.title}»</b>
                            <button type="button" className="btn btn-sm btn-ghost" onClick={cancelEdit}>انصراف</button>
                            {(editing.phase === 'question' || editing.phase === 'reveal') && <small>🔴 مسابقه در حالِ اجراست: {fa(locked)} سؤالِ اول پرسیده شده و قفل است؛ بقیه‌ی تغییرها از سؤالِ بعد اعمال می‌شود.</small>}
                            {editing.phase === 'end' && <small>🏁 این مسابقه تمام شده؛ تغییرها در «اجرای دوباره» به کار می‌رود و سوابقِ قبلی دست نمی‌خورد.</small>}
                        </div>
                    )}
                    <div className="at-grid">
                        <label>عنوان
                            <input className="input" value={d.title} onChange={(e) => form.setData('title', e.target.value)} placeholder="مثلاً مسابقه‌ی ضربِ دو رقمی" />
                        </label>
                        <label>شرکت‌کننده‌ها
                            <select className="input" value={d.classroom_id} onChange={(e) => form.setData('classroom_id', e.target.value)}>
                                {classrooms.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                <option value="">همه‌ی کلاس‌هایم (مسابقه‌ی همگانی)</option>
                            </select>
                        </label>
                        <label>زمانِ هر سؤال
                            <select className="input" value={d.seconds} onChange={(e) => form.setData('seconds', Number(e.target.value))}>
                                {[10, 15, 20, 30, 45, 60, 90, 120].map((s) => <option key={s} value={s}>{fa(s)} ثانیه</option>)}
                            </select>
                        </label>
                    </div>
                    {errors.title && <div className="rm-err">{errors.title}</div>}

                    <div className="at-kinds">
                        {[['manual', '🧑‍🏫', 'خودم روی تخته اجرا می‌کنم', 'رفتن به سؤالِ بعد با شما؛ اگر ساعت بگذارید، سرِ همان ساعت خودش شروع می‌شود'], ['auto', '⏰', 'کاملاً خودکار', 'سرِ ساعت شروع می‌شود و بدونِ تخته هم تا آخر جلو می‌رود']].map(([k, ic, t, sub]) => (
                            <button key={k} type="button" className={`at-kind ${d.mode === k ? 'on' : ''}`} onClick={() => form.setData('mode', k)}>
                                <span>{ic}</span><b>{t}</b><small>{sub}</small>
                            </button>
                        ))}
                    </div>
                    {calmReady && (
                        <div className="at-kinds">
                            {[['speed', '⚡', 'پرهیجان', 'امتیازِ سرعت، زنجیره و سکوی سه نفرِ اول'], ['calm', '🌿', 'آرام و تیمی', 'بدونِ امتیازِ سرعت و رتبه‌ی فردی؛ بعد از هر سؤال «چرا؟» را با هم می‌خوانید']].map(([k, ic, t, sub]) => (
                                <button key={k} type="button" aria-pressed={d.style === k} disabled={locked > 0} className={`at-kind ${d.style === k ? 'on' : ''}`}
                                    onClick={() => form.setData({ ...d, style: k, ...(k === 'calm' ? { music_track_id: '', seconds: Math.max(45, d.seconds) } : {}) })}>
                                    <span>{ic}</span><b>{t}</b><small>{sub}</small>
                                </button>
                            ))}
                        </div>
                    )}
                    <label className="at-text">{d.mode === 'auto' ? 'زمانِ شروع' : 'زمانِ شروع (اختیاری؛ سرِ این ساعت مسابقه خودش برای بچه‌ها باز می‌شود)'}
                        <JalaliDatePicker value={d.starts_at} onChange={(v) => form.setData('starts_at', v)} withTime placeholder="انتخابِ تاریخ و ساعت" />
                    </label>
                    {errors.starts_at && <div className="rm-err">{errors.starts_at}</div>}
                    <div className="lve-pick">
                        <b>🏁 زمانِ پایانِ مسابقه</b>
                        <div className="lvm-opts">
                            {[['none', '♾️ بدونِ زمانِ پایان'], ['duration', '⏱ چند دقیقه بعد از شروع'], ['at', '📅 تاریخ و ساعتِ دقیق']].map(([k, t]) => (
                                <button key={k} type="button" className={`lvm-opt ${d.end_type === k ? 'on' : ''}`} onClick={() => form.setData('end_type', k)}>{t}</button>
                            ))}
                        </div>
                        {d.end_type === 'duration' && (
                            <select className="input" value={d.duration_min} onChange={(e) => form.setData('duration_min', Number(e.target.value))}>
                                {[2, 3, 5, 7, 10, 15, 20, 30, 45, 60].map((m) => <option key={m} value={m}>{fa(m)} دقیقه بعد از شروع</option>)}
                            </select>
                        )}
                        {d.end_type === 'at' && <JalaliDatePicker value={d.ends_at} onChange={(v) => form.setData('ends_at', v)} withTime placeholder="تاریخ و ساعتِ پایان" />}
                        {(errors.duration_min || errors.ends_at) && <div className="rm-err">{errors.duration_min || errors.ends_at}</div>}
                        <small>{d.end_type === 'none' ? 'مسابقه وقتی تمام می‌شود که همه‌ی سؤال‌ها پرسیده شوند.' : 'سرِ این زمان مسابقه برای همه تمام می‌شود، رتبه‌ها نهایی و امتیازها ثبت می‌شود؛ بچه‌ها شمارشِ معکوسِ پایان را می‌بینند.'}</small>
                    </div>
                    {musicReady && <MusicPicker tracks={tracks} value={d.music_track_id} onChange={(v) => form.setData('music_track_id', v)} />}

                    <div className="lv-import">
                        <b>📥 آوردنِ سؤال</b>
                        <select className="input" value={imp.source} onChange={(e) => setImp({ ...imp, source: e.target.value, id: '' })}>
                            <option value="bank">از بانکِ سؤال</option>
                            <option value="exam" disabled={!exams.length}>از آزمون‌هایم</option>
                            <option value="game" disabled={!games.length}>از بازی‌هایم</option>
                        </select>
                        {imp.source === 'bank' ? (
                            <>
                                <select className="input" value={imp.subject} onChange={(e) => setImp({ ...imp, subject: e.target.value })}>
                                    <option value="">همه‌ی درس‌ها</option>
                                    {subjects.map((s) => <option key={s} value={s}>{s}</option>)}
                                </select>
                                <input className="input" placeholder="موضوع (اختیاری)" value={imp.topic} onChange={(e) => setImp({ ...imp, topic: e.target.value })} />
                                <select className="input" value={imp.n} onChange={(e) => setImp({ ...imp, n: e.target.value })}>
                                    {[5, 10, 15, 20].map((n) => <option key={n} value={n}>{fa(n)} سؤال</option>)}
                                </select>
                            </>
                        ) : (
                            <select className="input" value={imp.id} onChange={(e) => setImp({ ...imp, id: e.target.value })}>
                                <option value="">انتخاب…</option>
                                {(imp.source === 'exam' ? exams : games).map((x) => <option key={x.id} value={x.id}>{x.title}</option>)}
                            </select>
                        )}
                        <button type="button" className="btn btn-sm" disabled={busy || (imp.source !== 'bank' && !imp.id)} onClick={doImport}>{busy ? '…' : 'بیاور'}</button>
                        {note && <span className="lv-note">{note}</span>}
                    </div>

                    <div className="lv-qs">
                        {qs.map((q, i) => (
                            <fieldset key={i} className={`lv-q ${i < locked ? 'locked' : ''}`} disabled={i < locked}>
                                <div className="lv-q-head">
                                    <b>سؤالِ {fa(i + 1)}{i < locked ? ' · 🔒 پرسیده شده' : ''}</b>
                                    <span>
                                        <button type="button" onClick={() => move(i, -1)} disabled={i <= locked} aria-label="بالا">↑</button>
                                        <button type="button" onClick={() => move(i, 1)} disabled={i === qs.length - 1 || i < locked} aria-label="پایین">↓</button>
                                        <button type="button" onClick={() => drop(i)} disabled={qs.length === 1 || i < locked} aria-label="حذف">🗑️</button>
                                    </span>
                                </div>
                                <textarea className="input" rows={2} value={q.prompt} onChange={(e) => setQ(i, { prompt: e.target.value })} placeholder="متنِ سؤال…" />
                                <div className="lv-choices">
                                    {q.choices.map((c, k) => (
                                        <label key={k} className={`lv-choice c${k} ${q.answer === k ? 'ok' : ''}`}>
                                            <input type="radio" name={`ans${i}`} checked={q.answer === k} onChange={() => setQ(i, { answer: k })} title="جوابِ درست" />
                                            <i>{SHAPES[k]}</i>
                                            <input className="input" value={c} onChange={(e) => setChoice(i, k, e.target.value)} placeholder={k < 2 ? `گزینه‌ی ${fa(k + 1)}` : 'اختیاری'} />
                                        </label>
                                    ))}
                                </div>
                                <input className="input" style={{ marginTop: 8 }} maxLength={600} value={q.why || ''} onChange={(e) => setQ(i, { why: e.target.value })} placeholder="💡 چرا؟ توضیحِ کوتاهِ جواب، بعد از سؤال نشان داده می‌شود (اختیاری)" />
                            </fieldset>
                        ))}
                    </div>
                    <button type="button" className="btn btn-ghost" onClick={() => form.setData('questions', [...qs, blank()])} disabled={qs.length >= 40}>➕ سؤالِ دیگر</button>
                    {(firstErr || errors.questions) && <div className="rm-err">{errors.questions || firstErr}</div>}
                    {editing && editing.phase !== 'end' && (
                        <label className="at-check"><input type="checkbox" checked={!!d.notify} onChange={(e) => form.setData('notify', e.target.checked)} /> اعلانِ تغییر برای بچه‌ها (مثلاً وقتی زمان را عوض کرده‌اید)</label>
                    )}
                    <button type="submit" className="btn at-go" disabled={form.processing}>{form.processing ? 'در حالِ ذخیره…' : editing ? `💾 ذخیره‌ی تغییرها (${fa(qs.length)} سؤال)` : `🏆 ساختنِ مسابقه (${fa(qs.length)} سؤال)`}</button>
                </form>
            )}

            {musicReady && <MusicLibrary tracks={tracks} />}

            <div className="lvc-list">
                {contests.length === 0 ? <div className="panel" style={{ color: 'var(--muted)' }}>هنوز مسابقه‌ای نساخته‌اید.</div> : contests.map((c) => <ContestCard key={c.id} c={c} tracks={tracks} musicReady={musicReady} onEdit={startEdit} />)}
            </div>
        </DashLayout>
    );
}

/** کارتِ یک مسابقه در فهرستِ معلم (موبایل‌پسند) با «نتایج» بازشونده. */
function ContestCard({ c, tracks = [], musicReady = false, onEdit }) {
    const [open, setOpen] = useState(false);
    const [res, setRes] = useState(null);
    const [err, setErr] = useState(null);
    const toggle = async () => {
        const next = !open;
        setOpen(next);
        if (next && !res) {
            try { setRes((await axios.get(route('teacher.live.results', c.id))).data); } catch { setErr('نتایج بارگذاری نشد.'); }
        }
    };
    const live = c.phase === 'question' || c.phase === 'reveal';
    return (
        <div className={`lvc ${c.phase}`}>
            <div className="lvc-head">
                <div className="lvc-ic">{c.phase === 'end' ? '🏁' : live ? '🔴' : '🏆'}</div>
                <div className="lvc-title">
                    <b>{c.title}</b>
                    <span className={`lvc-status ${c.phase}`}>{PHASE[c.phase]}</span>
                </div>
            </div>
            <div className="lvc-chips">
                <span>👥 {c.classroom}</span>
                <span>❓ {fa(c.questions)} سؤال</span>
                <span>⏱ {fa(c.seconds)} ثانیه</span>
                {c.calm && <span>🌿 آرام</span>}
                <span>{c.mode === 'auto' ? '⏰ خودکار' : '🧑‍🏫 دستی'}</span>
                {c.ends && <span>🏁 پایان: {c.ends}</span>}
                {c.round > 1 && <span>🔁 دورِ {fa(c.round)}</span>}
            </div>
            <div className="lvc-meta">
                <span>🗓️ {c.when || c.date}</span>
                {c.players > 0 && <span>🙋 {fa(c.players)} شرکت‌کننده</span>}
                {c.winner && <span>🥇 {c.winner}</span>}
            </div>
            {musicReady && c.phase !== 'end' && (
                <label className="lvc-music">🎵
                    <select value={c.music ?? ''} onChange={(e) => router.post(route('teacher.live.music', c.id), { track_id: e.target.value || null }, { preserveScroll: true })}>
                        <option value="">بدونِ آهنگ</option>
                        {tracks.map((t) => <option key={t.id} value={t.id}>{t.title}</option>)}
                    </select>
                </label>
            )}
            <div className="lvc-act">
                <a href={route('teacher.live.host', c.id)} className="btn btn-sm">📺 {c.phase === 'end' ? 'نتیجه روی تخته' : 'اجرا روی تخته'}</a>
                {c.edit && <button type="button" className="btn btn-sm btn-ghost" onClick={() => onEdit?.(c)}>✏️ ویرایش</button>}
                {c.started && <button type="button" className="btn btn-sm btn-ghost" onClick={toggle}>📊 {open ? 'بستنِ نتایج' : 'سوابق و نتایج'}</button>}
                <button type="button" className="btn btn-sm btn-ghost lvc-del" aria-label="حذف" onClick={() => confirm('این مسابقه و اعلان‌هایش حذف شود؟') && router.delete(route('teacher.live.destroy', c.id))}>🗑️</button>
            </div>
            {open && (
                <div className="lvc-res">
                    {err ? <div className="rm-err">{err}</div> : !res ? <div className="lvc-loading">در حالِ بارگذاری…</div> : (
                        <>
                            <div className="lvc-sum">
                                <div><b>{fa(res.ranking.length)}</b><span>از {fa(res.audience)} نفر شرکت کردند</span></div>
                                <div><b>{fa(res.ranking.length ? Math.round(res.ranking.reduce((x, r) => x + r.accuracy, 0) / res.ranking.length) : 0)}٪</b><span>میانگینِ درستی</span></div>
                                <div><b>{res.ranking[0] ? fa(res.ranking[0].score) : '—'}</b><span>بالاترین امتیاز</span></div>
                            </div>
                            <h4>{c.calm ? '🙋 شرکت‌کننده‌ها (فقط برای شما)' : '🏅 رتبه‌بندی'}</h4>
                            {res.ranking.length === 0 ? <p className="lvc-empty">کسی شرکت نکرد.</p> : (
                                <ol className="lvc-rank">
                                    {res.ranking.map((r) => (
                                        <li key={r.id}>
                                            <span className="r">{c.calm ? '🌿' : ['🥇', '🥈', '🥉'][r.rank - 1] || fa(r.rank)}</span>
                                            <span className="n">{r.name}</span>
                                            <span className="c">{fa(r.correct)}/{fa(c.questions)} درست</span>
                                            <b>{fa(r.score)}</b>
                                        </li>
                                    ))}
                                </ol>
                            )}
                            {res.rounds?.length > 0 && (
                                <>
                                    <h4>📜 سوابقِ همه‌ی دورها</h4>
                                    {res.rounds.map((r) => (
                                        <details key={r.round} className="lvc-round" open={res.rounds.length === 1}>
                                            <summary>دورِ {fa(r.round)} · {r.date} · {fa(r.players)} نفر · میانگینِ درستی {fa(r.avg_accuracy)}٪</summary>
                                            <ol className="lvc-rank">
                                                {r.rows.map((x) => (
                                                    <li key={x.rank + x.name}><span className="r">{x.rank ? ['🥇', '🥈', '🥉'][x.rank - 1] || fa(x.rank) : '🌿'}</span><span className="n">{x.name}</span><span className="c">{fa(x.accuracy)}٪</span><b>{fa(x.score)}</b></li>
                                                ))}
                                            </ol>
                                        </details>
                                    ))}
                                </>
                            )}
                            <h4>❓ سؤال‌ها</h4>
                            <ol className="lvc-qs">
                                {res.questions.map((q, i) => {
                                    const pct = q.answered ? Math.round((100 * q.correct) / q.answered) : 0;
                                    return (
                                        <li key={i}>
                                            <div className="p"><span>{fa(i + 1)}. </span><span dir="auto">{mt(q.prompt)}</span></div>
                                            <div className="bar"><i style={{ width: `${pct}%`, background: pct >= 70 ? '#2bb673' : pct >= 40 ? '#f5a524' : '#e8505b' }} /></div>
                                            <small>✅ {q.answer} · {fa(q.correct)} از {fa(q.answered)} درست ({fa(pct)}٪){q.avg_s != null ? ` · میانگینِ ${fa(q.avg_s)} ثانیه` : ''}</small>
                                        </li>
                                    );
                                })}
                            </ol>
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

/** آپلودِ آهنگِ تازه (JSON) — برای فرم و کتابخانه. */
async function uploadTrack(file, title = '') {
    const fd = new FormData();
    fd.append('track', file);
    if (title) fd.append('title', title);
    const { data } = await axios.post(route('teacher.live.tracks.store'), fd, { headers: { Accept: 'application/json' } });
    return data.track;
}
const uploadError = (e) => e?.response?.data?.errors?.track?.[0] || e?.response?.data?.message || 'آپلود نشد؛ دوباره امتحان کنید.';

/** انتخابِ آهنگِ مسابقه در فرم: بدونِ آهنگ، یکی از آهنگ‌های قبلی، یا آهنگِ تازه. */
function MusicPicker({ tracks, value, onChange }) {
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState(null);
    const pick = async (f) => {
        if (!f) return;
        setBusy(true); setErr(null);
        try {
            const t = await uploadTrack(f);
            router.reload({ only: ['tracks'], preserveScroll: true, onSuccess: () => onChange(t.id) });
        } catch (x) { setErr(uploadError(x)); } finally { setBusy(false); }
    };
    return (
        <div className="lvm-pick">
            <b>🎵 آهنگِ پخش روی تخته</b>
            <div className="lvm-opts">
                <button type="button" className={`lvm-opt ${!value ? 'on' : ''}`} onClick={() => onChange('')}>🔇 بدونِ آهنگ</button>
                {tracks.map((t) => (
                    <button key={t.id} type="button" className={`lvm-opt ${String(value) === String(t.id) ? 'on' : ''}`} onClick={() => onChange(t.id)}>🎶 {t.title}</button>
                ))}
                <AudioFilePicker className={`lvm-opt add ${busy ? 'busy' : ''}`} busy={busy} onPick={pick} label={busy ? '⏳ در حالِ آپلود…' : '➕ آهنگِ تازه'} />
            </div>
            {err && <div className="rm-err">{err}</div>}
            <small>آهنگ‌ها در سیستم می‌مانند و برای مسابقه‌های بعدی هم انتخاب‌شدنی‌اند. روی تخته خودکار پخش می‌شود و دکمه‌ی قطعِ صدا دارد.</small>
        </div>
    );
}

/** «آهنگ‌های من»: پیش‌شنیدن، آپلود و حذف. */
function MusicLibrary({ tracks }) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState(null);
    const pick = async (f) => {
        if (!f) return;
        setBusy(true); setErr(null);
        try { await uploadTrack(f); router.reload({ only: ['tracks'], preserveScroll: true }); } catch (x) { setErr(uploadError(x)); } finally { setBusy(false); }
    };
    return (
        <div className="panel lvm-lib">
            <button type="button" className="lvm-head" onClick={() => setOpen(!open)}>
                <span>🎵 آهنگ‌های مسابقه‌ی من ({fa(tracks.length)})</span><span>{open ? '▲' : '▼'}</span>
            </button>
            {open && (
                <>
                    {tracks.length === 0 && <p className="lvc-empty">هنوز آهنگی نگذاشته‌اید. یک آهنگِ شاد بگذارید تا هنگامِ مسابقه روی تخته پخش شود.</p>}
                    <div className="lvm-list">
                        {tracks.map((t) => (
                            <div key={t.id} className="lvm-row">
                                <b>🎶 {t.title}</b>
                                <audio controls preload="none" src={t.url} />
                                <button type="button" className="btn btn-sm btn-ghost" onClick={() => confirm(`«${t.title}» حذف شود؟`) && router.delete(route('teacher.live.tracks.destroy', t.id), { preserveScroll: true })}>🗑️</button>
                            </div>
                        ))}
                    </div>
                    <AudioFilePicker style={{ marginTop: 10 }} busy={busy} onPick={pick} label={busy ? '⏳ در حالِ آپلود…' : '➕ آپلودِ آهنگِ تازه (mp3، حداکثر ۱۵ مگ)'} />
                    {err && <div className="rm-err">{err}</div>}
                </>
            )}
        </div>
    );
}
