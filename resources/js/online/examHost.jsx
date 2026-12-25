import { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { toast } from '@/lib/toast';
import BankPicker from '@/Components/Questions/BankPicker';
import AiQuestionPanel from '@/Components/Questions/AiQuestionPanel';
import { Modal } from '@/online/parts';
import { useLeft } from '@/online/exam';
import mt from '@/lib/mathText';

/**
 * «📝 آزمونِ کلاسی» — بخشِ معلم (جدا بارگذاری می‌شود تا صفحه‌ی بچه‌ها سنگین نشود):
 *  - ExamBuilder: جمع کردنِ سؤال از آزمون‌ها/بازی‌ها/مسابقه‌ها، اشتباه‌های پرتکرارِ کلاس، بانک و هوش مصنوعی + تنظیمات + شروع
 *  - ExamMonitor: نظارتِ زنده (هر دانش‌آموز، سؤالِ فعلی، دکمه‌های کنترل) و خلاصه‌ی پایان
 */

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const mmss = (ms) => { const s = Math.max(0, Math.ceil(ms / 1000)); return s >= 60 ? `${fa(Math.floor(s / 60))}:${fa(String(s % 60).padStart(2, '0'))}` : fa(s); };
const TYPE = { mc: 'چندگزینه‌ای', tf: 'درست/نادرست', blank: 'جای خالی', desc: 'تشریحی' };
const DEF_SEC = { tf: 15, mc: 20, blank: 30, desc: 90 };
const KIND = { exam: '🧪 آزمون', game: '🎮 بازی', contest: '🏆 مسابقه', poll: '📊 سؤالِ سریع' };
const PRESETS = [10, 15, 20, 30, 45, 60, 90, 120];
/** «۱۲» / «١٢» / «12» → 12 (خالی یا نامعتبر → 0) */
const toNum = (v) => Number(String(v ?? '').replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/[^\d]/g, '')) || 0;
const clampSec = (n) => (n ? Math.max(5, Math.min(600, n)) : 0);
let uidSeq = 0;
const keyOf = (q) => (q.bank_id ? `b${q.bank_id}` : `p${(q.prompt || '').replace(/\s+/g, ' ').trim()}`);

/** هر سؤال (از هر منبع) → شکلِ مشترکِ سبد. */
const norm = (q, from) => ({
    type: q.type === 'short' ? 'blank' : (q.type || 'mc'),
    prompt: q.prompt || '',
    choices: (q.type === 'mc' || q.type === 'tf') ? (q.choices || []).map((c) => ({ value: String(c.value ?? c), correct: !!c.correct })) : [],
    answer: q.answer || (q.type === 'blank' || q.type === 'short' ? (q.choices || []).find((c) => c.correct)?.value || '' : ''),
    explanation: q.explanation || '', difficulty: q.difficulty || 'medium', media_url: q.media_url || null,
    bank_id: from === 'bank' ? q.id : (q.bank_id || null), source: from === 'bank' ? 'bank' : from === 'ai' ? 'ai' : 'manual',
    time_limit: q.time_limit || null, points: q.points || 1, uid: ++uidSeq,
});
/** پیش از ذخیره/شروع: متنِ نیمه‌کاره‌ی خانه‌ی زمان → عدد؛ کلیدهای فقط-صفحه حذف. */
const clean = (b) => b.map(({ uid, time_txt, ...q }) => ({ ...q, time_limit: time_txt !== undefined ? (clampSec(toNum(time_txt)) || null) : q.time_limit }));

export function ExamBuilder({ R, onClose, onStarted }) {
    const [tab, setTab] = useState('mine');
    const [step, setStep] = useState('pick');          // pick | ready
    const [basket, setBasket] = useState([]);
    // آزمونی که سبد از آن آمده: {id, cls} — اگر سبد دست نخورده (dirty=false) همان آزمون اجرا می‌شود؛
    // اگر «کلاسی» است و تغییر کرده، همان قالب به‌روز و بعد اجرا می‌شود (آزمونِ تکراری ساخته نمی‌شود)
    const [base, setBase] = useState(null);
    const [dirty, setDirty] = useState(false);
    const [lists, setLists] = useState(null);
    const [open, setOpen] = useState(null);             // {kind, id, title, questions}
    const [mist, setMist] = useState({ days: 30, rows: null, busy: false });
    const [ctx, setCtx] = useState({});
    const [cfg, setCfg] = useState({ title: '', mode: 'sync', seconds: 0, total_min: 0, reveal: true, chat_off: true, shuffle: false });
    const [busy, setBusy] = useState(false);
    const [manualSec, setManualSec] = useState(false);   // «✍️ دستی (برای همه)»
    const [secTxt, setSecTxt] = useState('');
    const [fillTxt, setFillTxt] = useState('');
    // هر تغییرِ تنظیمات قالبِ ذخیره‌شده را «تغییریافته» می‌کند تا ذخیره/شروع تنظیمِ تازه را بفرستد
    const set = (k, v) => { setCfg((c) => ({ ...c, [k]: v })); if (base?.cls) setDirty(true); };
    const pickSec = (v) => {
        if (v === 'manual') { const n = clampSec(toNum(secTxt)) || cfg.seconds || 30; setManualSec(true); setSecTxt(fa(n)); set('seconds', n); return; }
        setManualSec(false); set('seconds', Number(v));
    };
    const fillAll = () => {
        const n = clampSec(toNum(fillTxt));
        if (!n) { toast('یک عدد بین ۵ تا ۶۰۰ بنویسید.', 'info'); return; }
        setDirty(true);
        setBasket((b) => b.map((q) => ({ ...q, time_limit: n, time_txt: undefined })));
        toast(`⏱ زمانِ همه‌ی سؤال‌ها ${fa(n)} ثانیه شد؛ حالا هر کدام را خواستید جدا عوض کنید.`, 'success');
    };

    const loadLists = () => axios.get(R('exam.sources'), { params: { kind: 'lists' } })
        .then(({ data }) => {
            setLists(data);
            setCtx((c) => (Object.keys(c).length ? c : { ...(data.ctx || {}) }));
        })
        .catch(() => setLists((l) => l || { class: [], exams: [], games: [], contests: [], error: true }));
    useEffect(() => { loadLists(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

    const loadMist = (days) => {
        setMist((m) => ({ ...m, days, busy: true }));
        axios.get(R('exam.sources'), { params: { kind: 'mistakes', days } })
            .then(({ data }) => setMist({ days, rows: data.questions || [], busy: false }))
            .catch(() => setMist({ days, rows: [], busy: false, error: true }));
    };
    useEffect(() => { if (tab === 'mist' && !mist.rows && !mist.busy) loadMist(mist.days); }, [tab]); // eslint-disable-line react-hooks/exhaustive-deps

    const have = useMemo(() => new Set(basket.map(keyOf)), [basket]);
    const add = (qs, from, src = null) => {
        const fresh = qs.map((q) => norm(q, from)).filter((q) => q.prompt.trim() && !have.has(keyOf(q)));
        if (!fresh.length) { toast('این سؤال‌ها از قبل در فهرست هستند.', 'info'); return; }
        const room = 60 - basket.length;
        if (room <= 0) { toast('حداکثر ۶۰ سؤال.', 'error'); return; }
        if (src && basket.length === 0 && fresh.length === qs.length) { setBase(src); setDirty(false); } else setDirty(true);
        setBasket((b) => [...b, ...fresh.slice(0, room)]);
        toast(`✅ ${fa(Math.min(room, fresh.length))} سؤال اضافه شد.`, 'success');
        if (!cfg.title && open?.title) set('title', open.title);
    };
    const edit = (i, patch) => { setDirty(true); setBasket((b) => b.map((q, j) => (j === i ? { ...q, ...patch } : q))); };
    const remove = (i) => { setDirty(true); setBasket((b) => b.filter((_, j) => j !== i)); };
    const move = (i, d) => { setDirty(true); setBasket((b) => { const n = [...b]; const j = i + d; if (j < 0 || j >= n.length) return b; [n[i], n[j]] = [n[j], n[i]]; return n; }); };

    const openItem = async (kind, it) => {
        if (open?.kind === kind && open.id === it.id) { setOpen(null); return; }
        setOpen({ kind, id: it.id, title: it.title, questions: null });
        try {
            const { data } = await axios.get(R('exam.sources'), { params: { kind, id: it.id } });
            setOpen({ kind, id: it.id, title: it.title, questions: data.questions || [] });
        } catch { setOpen(null); toast('سؤال‌ها بارگذاری نشد.', 'error'); }
    };

    const secOf = (q) => Number(cfg.seconds) || (q.time_txt !== undefined ? clampSec(toNum(q.time_txt)) : Number(q.time_limit)) || DEF_SEC[q.type] || 20;
    const total = basket.reduce((s, q) => s + secOf(q), 0);
    const settings = () => ({ mode: cfg.mode, seconds: Number(cfg.seconds) || 0, total_min: cfg.mode === 'free' ? Number(cfg.total_min) || 0 : 0,
        reveal: cfg.reveal, chat_off: cfg.chat_off, shuffle: cfg.shuffle });
    const saveReq = () => axios.post(R('exam.save'), { exam_id: base?.cls ? base.id : null, title: cfg.title.trim() || 'آزمونِ کلاسی',
        questions: clean(basket), settings: settings(), ctx });
    const savedNow = !!base?.cls && !dirty;
    const save = async () => {
        if (!basket.length || busy) return;
        setBusy(true);
        try {
            const { data } = await saveReq();
            setBase({ id: data.id, cls: true }); setDirty(false);
            toast('💾 در «آزمون‌های کلاسی» ذخیره شد؛ هر وقت خواستید از «ساخته‌های من» شروعش کنید.', 'success');
            loadLists();
        } catch (e) {
            toast(e?.response?.data?.message || 'ذخیره نشد.', 'error');
        } finally { setBusy(false); }
    };
    const start = async () => {
        if (!basket.length || busy) return;
        setBusy(true);
        try {
            const body = { ...settings(), title: cfg.title.trim() || 'آزمونِ کلاسی', ctx };
            let examId = base && !dirty ? base.id : null;
            if (!examId && base?.cls) { const { data } = await saveReq(); examId = data.id; }
            if (examId) body.exam_id = examId; else body.questions = clean(basket);
            await axios.post(R('exam.start'), body, { timeout: 45000 });
            toast('🚀 آزمون برای همه شروع شد!', 'success');
            onStarted?.();
            onClose();
        } catch (e) {
            toast(e?.response?.data?.message || 'آزمون شروع نشد.', 'error');
        } finally { setBusy(false); }
    };

    /** قالبِ ذخیره‌شده را برای ویرایش باز کن (سؤال‌ها + نام + تنظیمات). */
    const openTemplate = async (it) => {
        try {
            const { data } = await axios.get(R('exam.sources'), { params: { kind: 'exam', id: it.id } });
            setBasket((data.questions || []).map((q) => norm(q, 'exam')));
            setBase({ id: it.id, cls: true }); setDirty(false);
            setCfg((c) => ({ ...c, ...(it.settings || {}), title: it.title }));
            const sec = Number(it.settings?.seconds) || 0;
            setManualSec(!!sec && !PRESETS.includes(sec)); setSecTxt(sec ? fa(sec) : '');
            setStep('ready');
        } catch { toast('آزمون باز نشد.', 'error'); }
    };
    const quickStart = async (it) => {
        if (busy || !window.confirm(`«${it.title}» برای همه شروع شود؟`)) return;
        setBusy(true);
        try {
            await axios.post(R('exam.start'), { ...(it.settings || {}), exam_id: it.id, title: it.title }, { timeout: 45000 });
            toast('🚀 آزمون برای همه شروع شد!', 'success');
            onStarted?.();
            onClose();
        } catch (e) { toast(e?.response?.data?.message || 'آزمون شروع نشد.', 'error'); } finally { setBusy(false); }
    };
    const archive = async (it) => {
        if (!window.confirm(`«${it.title}» از فهرست برداشته شود؟ (نتیجه‌های قبلی می‌مانند)`)) return;
        try { await axios.post(R('exam.archive'), { exam_id: it.id }); if (base?.id === it.id) setBase(null); loadLists(); } catch { toast('برداشته نشد.', 'error'); }
    };
    const classList = (items) => (
        <div className="oc-exb-list">
            {!items?.length && <div className="oc-empty oc-exb-hint">هنوز آزمونِ کلاسی ندارید. سؤال‌ها را انتخاب کنید و در مرحله‌ی «ترتیب و زمان» دکمه‌ی «💾 ذخیره» را بزنید تا این‌جا آماده بماند.</div>}
            {items?.map((it) => (
                <div key={`c${it.id}`} className="oc-exb-item tpl">
                    <div className="oc-exb-row">
                        <button type="button" className="oc-exb-name" onClick={() => openTemplate(it)} title="باز کردن برای ویرایش">
                            <b>{it.saved && !it.runs ? '⭐ ' : ''}{it.title}</b>
                            <small>{fa(it.n)} سؤال · {it.settings?.mode === 'free' ? '🏃 آزاد' : '👥 هم‌گام'}{it.runs ? ` · اجرا شده ${fa(it.runs)} بار` : ' · آماده'}{it.at ? ` · ${it.at}` : ''}</small>
                        </button>
                        <button type="button" className="oc-exb-go" disabled={busy} onClick={() => quickStart(it)}>🚀 شروع</button>
                        <button type="button" className="oc-exb-add" onClick={() => openTemplate(it)}>✏️</button>
                        <button type="button" className="oc-exb-del" onClick={() => archive(it)} aria-label="برداشتن از فهرست">🗑️</button>
                    </div>
                </div>
            ))}
        </div>
    );

    const srcList = (kind, items, empty) => (
        <div className="oc-exb-list">
            {!items?.length && <div className="oc-empty">{empty}</div>}
            {items?.map((it) => (
                <div key={`${kind}${it.id}`} className={`oc-exb-item ${open?.kind === kind && open.id === it.id ? 'open' : ''}`}>
                    <div className="oc-exb-row">
                        <button type="button" className="oc-exb-name" onClick={() => openItem(kind, it)}>
                            <b>{it.title}</b><small>{fa(it.n)} سؤال{it.at ? ` · ${it.at}` : ''}{it.status === 'draft' ? ' · پیش‌نویس' : ''}</small>
                        </button>
                        <button type="button" className="oc-exb-add" onClick={async () => {
                            try {
                                const { data } = await axios.get(R('exam.sources'), { params: { kind, id: it.id } });
                                if (!cfg.title) set('title', it.title);
                                add(data.questions || [], kind, kind === 'exam' ? { id: it.id, cls: false } : null);
                            } catch { toast('سؤال‌ها بارگذاری نشد.', 'error'); }
                        }}>➕ همه</button>
                    </div>
                    {open?.kind === kind && open.id === it.id && (
                        <ol className="oc-exb-qs">
                            {!open.questions && <li className="oc-empty">در حالِ بارگذاری…</li>}
                            {open.questions?.map((q, i) => (
                                <li key={i}>
                                    <span><em>{TYPE[q.type] || q.type}</em>{mt(q.prompt)}</span>
                                    <button type="button" disabled={have.has(keyOf(q))} onClick={() => add([q], kind)}>{have.has(keyOf(q)) ? '✓' : '➕'}</button>
                                </li>
                            ))}
                        </ol>
                    )}
                </div>
            ))}
        </div>
    );

    return (
        <Modal label="آزمونِ کلاسی" onClose={onClose} boxClass="oc-exb">
            <div className="oc-modal-h"><b>📝 آزمونِ کلاسی</b><button type="button" onClick={onClose} aria-label="بستن">×</button></div>
            {step === 'pick' ? (
                <>
                    <div className="oc-rep-tabs oc-exb-tabs" role="tablist">
                        {[['mine', '📚 ساخته‌های من'], ['mist', '⚠️ اشتباه‌های کلاس'], ['bank', '🏦 بانک'], ['ai', '✨ هوش مصنوعی']].map(([k, l]) => (
                            <button key={k} type="button" role="tab" aria-selected={tab === k} className={tab === k ? 'on' : ''} onClick={() => setTab(k)}>{l}</button>
                        ))}
                    </div>
                    <div className="oc-exb-body">
                        {tab === 'mine' && (!lists ? <div className="oc-empty">در حالِ بارگذاری…</div> : (
                            <>
                                <h4>📝 آزمون‌های کلاسیِ من</h4>{classList(lists.class)}
                                <h4>🧪 آزمون‌های هوشمند</h4>{srcList('exam', lists.exams, 'هنوز آزمونی نساخته‌اید.')}
                                <h4>🎮 بازی‌ها</h4>{srcList('game', lists.games, 'بازیِ سؤال‌دار ندارید.')}
                                <h4>🏆 مسابقه‌های زنده</h4>{srcList('contest', lists.contests, 'مسابقه‌ای ندارید.')}
                            </>
                        ))}
                        {tab === 'mist' && (
                            <div className="oc-exb-mist">
                                <p className="oc-small">سؤال‌هایی که بچه‌های همین کلاس در آزمون‌ها، بازی‌ها، مسابقه‌ها و سؤال‌های سریعِ شما اشتباه جواب داده‌اند — پرتکرارترین بالا.</p>
                                <div className="oc-exb-f">
                                    {[7, 30, 90].map((d) => <button key={d} type="button" className={mist.days === d ? 'on' : ''} onClick={() => loadMist(d)}>{fa(d)} روزِ اخیر</button>)}
                                    {mist.rows?.length > 0 && <button type="button" className="oc-exb-all" onClick={() => add(mist.rows.slice(0, 10), 'manual')}>➕ ۱۰ تای اول (مرورِ اشتباه‌ها)</button>}
                                </div>
                                {mist.busy && <div className="oc-empty">در حالِ جستجو…</div>}
                                {!mist.busy && mist.rows?.length === 0 && <div className="oc-empty">🎉 در این مدت اشتباهی ثبت نشده است.</div>}
                                <ol className="oc-exb-qs mist">
                                    {mist.rows?.map((q) => (
                                        <li key={q.key}>
                                            <span>
                                                <em className="bad">❌ {fa(q.wrong)} نفر</em><em>{TYPE[q.type] || q.type}</em>{mt(q.prompt)}
                                                <small>{q.who?.slice(0, 6).join('، ')}{q.who?.length > 6 ? ` و ${fa(q.who.length - 6)} نفرِ دیگر` : ''} · {q.from?.map((f) => `${KIND[f.kind] || ''} ${f.title}`).slice(0, 2).join('، ')}{q.last ? ` · ${q.last}` : ''}</small>
                                            </span>
                                            <button type="button" disabled={have.has(keyOf(q))} onClick={() => add([q], 'manual')}>{have.has(keyOf(q)) ? '✓' : '➕'}</button>
                                        </li>
                                    ))}
                                </ol>
                            </div>
                        )}
                        {tab === 'bank' && (
                            <BankPicker endpoint={R('exam.bank')} context={ctx} types={['mc', 'tf', 'blank', 'desc']}
                                existingIds={basket.map((q) => q.bank_id).filter(Boolean)} onAdd={(rows) => add(rows, 'bank')} />
                        )}
                        {tab === 'ai' && (
                            <AiQuestionPanel endpoint={R('exam.ai')} context={ctx} classes={lists?.classes || []} onContext={(p) => setCtx((c) => ({ ...c, ...p }))}
                                types={['mc', 'tf', 'blank']} maxCount={20} kind="class" defaults={{ count: 5, types: ['mc'] }}
                                existing={basket.map((q) => q.prompt)} onAdd={(list) => add(list, 'ai')} />
                        )}
                    </div>
                    <div className="oc-exb-foot">
                        <span>🧺 <b>{fa(basket.length)}</b> سؤال انتخاب شده</span>
                        <button type="button" className="oc-go" disabled={!basket.length} onClick={() => setStep('ready')}>ادامه: ترتیب و زمان ←</button>
                    </div>
                </>
            ) : (
                <>
                    <div className="oc-exb-body">
                        <label className="oc-exb-l">نامِ آزمون
                            <input value={cfg.title} maxLength={150} onChange={(e) => set('title', e.target.value)} placeholder="مثلاً: مرورِ کسرها" />
                        </label>
                        <div className="oc-exb-modes" role="radiogroup" aria-label="شیوه‌ی اجرا">
                            <button type="button" role="radio" aria-checked={cfg.mode === 'sync'} className={cfg.mode === 'sync' ? 'on' : ''} onClick={() => set('mode', 'sync')}>
                                <b>👥 هم‌گام</b><small>همه با هم یک سؤال را می‌بینند؛ با پایانِ زمان، جواب نشان داده می‌شود و سؤالِ بعدی می‌آید.</small>
                            </button>
                            <button type="button" role="radio" aria-checked={cfg.mode === 'free'} className={cfg.mode === 'free' ? 'on' : ''} onClick={() => set('mode', 'free')}>
                                <b>🏃 آزاد</b><small>هر کس با سرعتِ خودش؛ هر سؤال زمانِ خودش را دارد و آزمون سرِ زمانِ کل بسته می‌شود.</small>
                            </button>
                        </div>
                        <div className="oc-exb-opts">
                            <label>⏱️ زمانِ هر سؤال
                                <select value={manualSec ? 'manual' : cfg.seconds} onChange={(e) => pickSec(e.target.value)}>
                                    <option value={0}>🎯 جدا برای هر سؤال (خانه‌ی کنارِ هر سؤال)</option>
                                    {PRESETS.map((s) => <option key={s} value={s}>{fa(s)} ثانیه برای همه</option>)}
                                    <option value="manual">✍️ دستی (برای همه)…</option>
                                </select>
                            </label>
                            {manualSec && (
                                <label className="oc-exb-man">
                                    <input type="text" inputMode="numeric" autoFocus value={secTxt} aria-label="ثانیه برای همه‌ی سؤال‌ها" placeholder="مثلاً ۲۵"
                                        onChange={(e) => { setSecTxt(e.target.value); const n = clampSec(toNum(e.target.value)); if (n) set('seconds', n); }}
                                        onBlur={() => { const n = clampSec(toNum(secTxt)) || 30; setSecTxt(fa(n)); set('seconds', n); }} />
                                    ثانیه برای همه‌ی سؤال‌ها
                                </label>
                            )}
                            {cfg.mode === 'free' && (
                                <label>⌛ زمانِ کل
                                    <select value={cfg.total_min} onChange={(e) => set('total_min', Number(e.target.value))}>
                                        <option value={0}>خودکار (حدودِ {fa(Math.ceil((total * 1.25) / 60 + 1))} دقیقه)</option>
                                        {[3, 5, 8, 10, 15, 20, 30, 45].map((m) => <option key={m} value={m}>{fa(m)} دقیقه</option>)}
                                    </select>
                                </label>
                            )}
                            {cfg.mode === 'sync' && <label className="chk"><input type="checkbox" checked={cfg.reveal} onChange={(e) => set('reveal', e.target.checked)} /> بعد از هر سؤال جوابِ درست را نشان بده</label>}
                            <label className="chk"><input type="checkbox" checked={cfg.chat_off} onChange={(e) => set('chat_off', e.target.checked)} /> گفت‌وگو در طولِ آزمون بسته باشد</label>
                            <label className="chk"><input type="checkbox" checked={cfg.shuffle} onChange={(e) => set('shuffle', e.target.checked)} /> {cfg.mode === 'free'
                                ? '🔀 هر نفر ترتیبِ جدا (سؤال‌ها و گزینه‌ها به‌هم‌ریخته)'
                                : '🔀 ترتیبِ سؤال‌ها تصادفی (برای همه یکسان) و گزینه‌ها برای هر نفر جدا'}</label>
                        </div>
                        <p className="oc-small">نمره فقط با درستیِ جواب است؛ سرعت فقط در ردیفِ «برترین‌ها» برای نمره‌های برابر اثر دارد. حدودِ زمان: {mmss(total * 1000)} {total < 60 ? 'ثانیه' : 'دقیقه'}</p>
                        {cfg.seconds ? (
                            <div className="oc-exb-fill">⏱ همه‌ی سؤال‌ها {fa(cfg.seconds)} ثانیه‌اند.
                                <button type="button" onClick={() => pickSec(0)}>✏️ جدا برای هر سؤال تعیین کنم</button>
                            </div>
                        ) : (
                            <div className="oc-exb-fill">⏱ همه را
                                <input type="text" inputMode="numeric" value={fillTxt} onChange={(e) => setFillTxt(e.target.value)} placeholder="۳۰" aria-label="ثانیه برای همه" />
                                ثانیه کن <button type="button" onClick={fillAll}>اعمال</button>
                                <small>بعد هر کدام را خواستید جدا عوض کنید.</small>
                            </div>
                        )}
                        <ol className="oc-exb-basket">
                            {basket.map((q, i) => (
                                <li key={q.uid ?? keyOf(q) + i}>
                                    <span className="n">{fa(i + 1)}</span>
                                    <span className="t"><em>{TYPE[q.type]}</em>{mt(q.prompt)}
                                        {(q.type === 'mc' || q.type === 'tf') && <small>✅ {q.choices.find((c) => c.correct)?.value || '—'}</small>}
                                        {q.type === 'blank' && <small>✅ {q.answer || '—'}</small>}
                                    </span>
                                    <label className="sec" title="ثانیه برای این سؤال">⏱
                                        <input type="text" inputMode="numeric" aria-label={`ثانیه برای سؤالِ ${fa(i + 1)}`}
                                            value={cfg.seconds ? fa(cfg.seconds) : (q.time_txt ?? (q.time_limit ? fa(q.time_limit) : ''))} placeholder={fa(DEF_SEC[q.type] || 20)}
                                            disabled={!!cfg.seconds} onChange={(e) => edit(i, { time_txt: e.target.value })}
                                            onBlur={() => { if (q.time_txt === undefined) return; const n = clampSec(toNum(q.time_txt)); edit(i, { time_limit: n || null, time_txt: undefined }); }} />
                                    </label>
                                    <span className="a">
                                        <button type="button" onClick={() => move(i, -1)} disabled={i === 0} aria-label="بالاتر">▲</button>
                                        <button type="button" onClick={() => move(i, 1)} disabled={i === basket.length - 1} aria-label="پایین‌تر">▼</button>
                                        <button type="button" onClick={() => remove(i)} aria-label="حذف">✕</button>
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </div>
                    <div className="oc-exb-foot">
                        <button type="button" className="oc-back" onClick={() => setStep('pick')}>→ افزودنِ سؤال</button>
                        <span className="oc-exb-acts">
                            <button type="button" className="oc-exb-save" disabled={!basket.length || busy || savedNow} onClick={save}>{savedNow ? '✓ ذخیره شد' : '💾 ذخیره در آزمون‌های کلاسی'}</button>
                            <button type="button" className="oc-go" disabled={!basket.length || busy} onClick={start}>{busy ? 'صبر کنید…' : `🚀 شروع برای همه (${fa(basket.length)} سؤال)`}</button>
                        </span>
                    </div>
                </>
            )}
        </Modal>
    );
}

export function ExamMonitor({ ex, skew, canControl, smartlab, onControl, onNew, busy = null }) {
    const left = useLeft(ex.phase === 'end' ? 0 : ex.ends, skew);
    const allLeft = useLeft(ex.mode === 'free' && ex.phase !== 'end' ? ex.end_all : 0, skew);
    const rows = ex.rows || [];
    const done = rows.filter((r) => r.done).length;
    const q = ex.q;
    const totalAns = q ? Object.values(q.counts || {}).reduce((a, b) => a + b, 0) : 0;
    const confirmEnd = () => { if (window.confirm('آزمون برای همه تمام شود؟ جواب‌های ثبت‌شده تصحیح می‌شوند.')) onControl('end'); };
    // «👻 ثبت نشود»: صفحه‌ی دانش‌آموز عادی می‌ماند، ولی نمره/رتبه/امتیازش ثبت نمی‌شود (مثلاً وقتی والد جواب می‌دهد)
    const shadowBtn = (r) => {
        if (!canControl) return null;
        const ended = ex.phase === 'end';
        const toggle = () => {
            const msg = r.shadow ? `نمره‌ی «${r.name}» دوباره ثبت شود؟`
                : ended ? `نمره‌ی «${r.name}» در این آزمون باطل شود؟\nامتیازی که گرفته پس گرفته می‌شود و از رتبه‌بندی بیرون می‌رود. بعداً می‌توانید برگردانید.`
                    : `👻 «${r.name}» ادامه می‌دهد ولی نمره، رتبه و امتیازش ثبت نشود؟\n(خودش چیزی نمی‌بیند؛ بقیه او را در رتبه‌بندی نمی‌بینند.)`;
            if (window.confirm(msg)) onControl('shadow', { user_id: r.id, on: !r.shadow });
        };
        return (
            <button type="button" className={`oc-exm-sh ${r.shadow ? 'on' : ''}`} disabled={busy === 'shadow'} onClick={toggle}
                title={r.shadow ? (ended ? 'ثبت نشد — برای برگرداندن بزنید' : 'ثبت نمی‌شود — برای ثبتِ دوباره بزنید') : ended ? 'باطل‌کردنِ نمره' : '👻 ثبت نشود'}>
                {r.shadow ? (ended ? '↩️' : '👻') : ended ? '🚫' : '👻'}
            </button>
        );
    };

    if (ex.phase === 'end') {
        const s = ex.summary;
        return (
            <div className="oc-exm">
                <div className="oc-exm-h"><b>🏁 {ex.title}</b><span>تمام شد</span></div>
                {/* کنترل‌ها بالای کارت: با کلاسِ بزرگ، جدول آن‌ها را از دید بیرون نمی‌برد */}
                {canControl && (
                    <div className="oc-exm-ctl">
                        <button type="button" className="oc-btn" disabled={busy === 'close'} onClick={() => onControl('close')}>{busy === 'close' ? '⏳ در حالِ بستن…' : '✖ بستنِ کارتِ نتیجه برای همه'}</button>
                        <button type="button" className="oc-btn" onClick={onNew}>📝 آزمونِ تازه</button>
                    </div>
                )}
                {s ? (
                    <div className="oc-exm-sum">
                        <div className="oc-exm-kpi"><span>👥 شرکت‌کننده<b>{fa(s.count)}</b></span><span>📈 میانگین<b>{fa(s.avg)}٪</b></span></div>
                        {s.wait > 0 && <div className="oc-empty">⏳ تصحیحِ {fa(s.wait)} نفر در جریان است…</div>}
                        {s.top?.length > 0 && <ol className="oc-ex-top">{s.top.map((t, i) => <li key={i}><span>{['🥇', '🥈', '🥉'][i]}</span>{t.name}<b>{fa(t.score)}/{fa(t.max)}</b></li>)}</ol>}
                        {s.hardest && <div className="oc-exm-hard">😓 سخت‌ترین سؤال ({fa(s.hardest.pct)}٪ درست): {mt(s.hardest.prompt)}</div>}
                        {s.shadow?.length > 0 && <div className="oc-exm-hard">👻 ثبت نشد (در رتبه‌بندی و میانگین نیست): {s.shadow.map((t) => `${t.name} (${fa(t.score)}/${fa(t.max)})`).join('، ')}</div>}
                        {smartlab && s.report && <a className="oc-btn" href={s.report} target="_blank" rel="noreferrer">📊 گزارشِ کاملِ آزمون</a>}
                    </div>
                ) : <div className="oc-empty">در حالِ تصحیح…</div>}
                <div className="oc-exm-tw">
                    <table className="oc-exm-t">
                        <thead><tr><th>نام</th><th>نمره</th><th>✅</th><th title="بیرون رفتن از صفحه">👀</th>{canControl && <th title="ثبت نشود / باطل">👻</th>}</tr></thead>
                        <tbody>{[...rows].sort((a, b) => (b.score ?? -1) - (a.score ?? -1)).map((r) => (
                            <tr key={r.id} className={r.shadow ? 'sh' : ''}><td>{r.name}</td><td>{r.score === null ? '—' : `${fa(r.score)}/${fa(r.max)}`}</td><td>{fa(r.correct)}</td><td>{r.away ? fa(r.away) : ''}</td>{canControl && <td>{shadowBtn(r)}</td>}</tr>
                        ))}</tbody>
                    </table>
                </div>
            </div>
        );
    }

    return (
        <div className="oc-exm">
            <div className="oc-exm-h">
                <b>📝 {ex.title}</b>
                <span>{ex.mode === 'free' ? '🏃 آزاد' : '👥 هم‌گام'}{ex.paused ? ' · ⏸️ مکث' : ''}</span>
            </div>
            <div className="oc-exm-state">
                {ex.paused ? '⏸️ آزمون نگه داشته شده'
                    : ex.phase === 'ready' ? `🚀 شروع تا ${fa(Math.ceil(left / 1000))} ثانیه`
                        : ex.mode === 'free' ? <>⌛ پایانِ آزمون تا <b>{mmss(allLeft)}</b> · ✅ {fa(done)}/{fa(rows.length)} تمام کرده‌اند</>
                            : <>سؤالِ <b>{fa(ex.k + 1)}</b> از {fa(ex.n)} · {ex.phase === 'question' ? <>⏱ <b>{mmss(left)}</b></> : '👀 نمایشِ جواب'} · {fa(q?.answered ?? 0)}/{fa(rows.length)} جواب</>}
            </div>
            {canControl && (
                <div className="oc-exm-ctl">
                    {ex.paused ? <button type="button" className="oc-btn" disabled={!!busy} onClick={() => onControl('resume')}>▶️ ادامه</button>
                        : <button type="button" className="oc-btn" disabled={!!busy} onClick={() => onControl('pause')}>⏸️ مکث</button>}
                    {ex.mode === 'sync' && <button type="button" className="oc-btn" disabled={ex.paused || !!busy} onClick={() => onControl('next')}>⏭️ سؤالِ بعد</button>}
                    <button type="button" className="oc-btn" disabled={ex.paused || !!busy} onClick={() => onControl('extend')}>➕ ۳۰ ثانیه</button>
                    <button type="button" className="oc-btn danger" disabled={busy === 'end'} onClick={confirmEnd}>{busy === 'end' ? '⏳ در حالِ تصحیح…' : '🏁 پایان'}</button>
                </div>
            )}
            {q && (
                <div className="oc-exm-q">
                    <div className="oc-poll-q">{mt(q.prompt)}</div>
                    {q.media && <img src={q.media} alt="" />}
                    {q.choices?.length > 0 ? q.choices.map((c, i) => {
                        const n = q.counts?.[c] || 0; const pct = totalAns ? Math.round((100 * n) / totalAns) : 0;
                        return (
                            <div key={i} className={`oc-bar ${q.correct === c ? 'ok' : ''}`}>
                                <span className="oc-bar-f" style={{ width: `${pct}%` }} />
                                <span className="oc-bar-t">{q.correct === c ? '✅ ' : ''}{c}</span><b>{fa(n)}</b>
                            </div>
                        );
                    }) : q.correct && <div className="oc-exm-ans">✅ جواب: <b>{q.correct}</b></div>}
                </div>
            )}
            <div className="oc-exm-tw">
            <table className="oc-exm-t">
                <thead><tr><th>نام</th><th>{ex.mode === 'free' ? 'سؤال' : 'جواب'}</th><th>✅</th><th title="بیرون رفتن از صفحه">👀</th>{canControl && <th title="ثبت نشود">👻</th>}</tr></thead>
                <tbody>
                    {rows.map((r) => (
                        <tr key={r.id} className={`${r.online ? '' : 'off'} ${r.shadow ? 'sh' : ''}`}>
                            <td><i className={`dot ${r.online ? 'on' : ''}`} />{r.name}</td>
                            <td>{r.done ? '🏁' : ex.mode === 'free' ? `${fa(Math.min(ex.n, (r.pos ?? 0) + 1))}/${fa(ex.n)}` : fa(r.answered)}</td>
                            <td>{fa(r.correct)}</td>
                            <td>{r.away ? <span className="away">{fa(r.away)}</span> : ''}</td>
                            {canControl && <td>{shadowBtn(r)}</td>}
                        </tr>
                    ))}
                    {!rows.length && <tr><td colSpan={5} className="oc-empty">هنوز دانش‌آموزی در آزمون نیست.</td></tr>}
                </tbody>
            </table>
            </div>
        </div>
    );
}

/** پیش‌فرض: آنچه در زبانه‌ی «📝 سؤال و آزمون» معلم/ناظر دیده می‌شود. */
export default function ExamHost({ ex, skew, R, isHost, smartlab, ready, onChanged }) {
    const [build, setBuild] = useState(false);
    const [busy, setBusy] = useState(null);
    // کارتی که معلم بسته، بی‌درنگ کنار می‌رود (منتظرِ همگام‌سازیِ بعدی نمی‌ماند)
    const [closedId, setClosedId] = useState(null);
    const control = async (action, extra = {}) => {
        if (busy) return;
        setBusy(action);
        try {
            // اینترنتِ کند/سرورِ شلوغ: دکمه هرگز برای همیشه قفل نمی‌ماند
            const { data } = await axios.post(R('exam.control'), { action, ...extra }, { timeout: 20000 });
            if (action === 'close') setClosedId(ex?.id ?? null);
            if (action === 'shadow') toast(data?.voided !== undefined ? `👻 نمره باطل شد${data.voided ? ` و ${fa(data.voided)} امتیاز پس گرفته شد` : ''}.`
                : extra.on ? '👻 از این به بعد نمره‌ی او ثبت نمی‌شود؛ خودش چیزی نمی‌بیند.' : '✅ نمره‌اش دوباره ثبت می‌شود.', 'info');
        } catch (e) {
            if (action === 'close' && e?.response?.status === 404) setClosedId(ex?.id ?? null);
            // سرور کلاس را پیش از تصحیحِ باقی‌مانده آزاد می‌کند؛ پاسخِ دیررس یعنی «بسته شد، تصحیح ادامه دارد»
            else if (action === 'close' && e?.code === 'ECONNABORTED') { setClosedId(ex?.id ?? null); toast('کارتِ نتیجه بسته شد؛ تصحیحِ باقی‌مانده در پس‌زمینه انجام می‌شود.', 'info'); }
            else toast(e?.response?.data?.message || (e?.code === 'ECONNABORTED' ? 'پاسخی از سرور نرسید؛ دوباره بزنید.' : 'انجام نشد.'), 'error');
        } finally {
            setBusy(null);
            onChanged?.();
        }
    };
    const shown = ex && ex.id !== closedId ? ex : null;
    return (
        <div className="oc-exh">
            {shown ? <ExamMonitor key={shown.id} ex={shown} skew={skew} canControl={isHost} smartlab={smartlab} busy={busy} onControl={control} onNew={() => setBuild(true)} />
                : isHost && (
                    <button type="button" className="oc-exh-new" disabled={!ready} onClick={() => setBuild(true)}>
                        <b>📝 آزمونِ کلاسی</b>
                        <small>{ready ? 'سؤال‌های زمان‌دار از آزمون‌ها، بازی‌ها، اشتباه‌های کلاس، بانک یا هوش مصنوعی' : 'ابتدا «php artisan migrate» اجرا شود.'}</small>
                    </button>
                )}
            {build && <ExamBuilder R={R} onClose={() => setBuild(false)} onStarted={onChanged} />}
        </div>
    );
}
