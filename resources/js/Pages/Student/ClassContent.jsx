import { useState, useRef, useEffect, useMemo } from 'react';
import { usePage, Link } from '@inertiajs/react';
import axios from 'axios';
import ThemedDash from '@/Layouts/ThemedDash';
import ListSearch, { normalizeFa } from '@/Components/ListSearch';
import AlbumGallery from '@/Components/AlbumGallery';
import FileViewer, { viewable } from '@/Components/FileViewer';
import { normalizeImage } from '@/lib/imageUpload';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

const TYPE = {
    material: { icon: '📄', label: 'جزوه و فایل', c1: '#3d7bf0', c2: '#2555c0' },
    podcast:  { icon: '🎧', label: 'پادکست', c1: '#a24cf0', c2: '#6f2fb0' },
    video:    { icon: '🎬', label: 'ویدیوی درسی', c1: '#e8505b', c2: '#b3303c' },
    gallery:  { icon: '🖼️', label: 'گالری', c1: '#f0952e', c2: '#c06712' },
};

const TABS = [
    { v: 'material', ic: '📄', t: 'جزوه و فایل' },
    { v: 'podcast', ic: '🎧', t: 'پادکست' },
    { v: 'video', ic: '🎬', t: 'ویدیو' },
    { v: 'gallery', ic: '🖼️', t: 'گالری' },
    // تکالیف و کاربرگ‌ها هم بخشی از محتوای درسی‌اند، نه منویی جدا
    { v: 'homework', ic: '📝', t: 'تکالیف' },
    { v: 'worksheet', ic: '🎨', t: 'کاربرگ‌ها' },
];

const THEME_EMOJI = { stars: '🌙', pitch: '⚽', blocks: '🟩', speed: '🏎️', classic: '📘' };

const isImageUrl = (u) => /\.(png|jpe?g|gif|webp|svg|bmp)$/i.test(u || '');
const isAudioUrl = (u) => /\.(mp3|m4a|aac|ogg|wav|opus)$/i.test(u || '');
const isVideoUrl = (u) => /\.(mp4|webm|ogv|mov|m4v)$/i.test(u || '');

const secFmt = (s) => {
    const n = Math.max(0, Math.round(s || 0));
    const m = Math.floor(n / 60);
    return `${fa(m)}:${fa(String(n % 60).padStart(2, '0'))}`;
};

export default function ClassContent() {
    const { items = [], homework = [], tests = [], worksheets = [], albums = [], openAlbum = null, tab: initialTab } = usePage().props;
    // شمارشِ هر تب — تکالیف و کاربرگ‌ها از فهرستِ خودشان می‌آیند
    const countOf = (v) => (v === 'homework' ? homework.length + tests.length : v === 'worksheet' ? worksheets.length : items.filter((i) => i.type === v).length);
    const firstWith = TABS.find((t) => countOf(t.v) > 0)?.v || 'material';
    const [tab, setTab] = useState(TABS.some((t) => t.v === initialTab) ? initialTab : firstWith);
    const [q, setQ] = useState('');
    // از اعلان یا دکمه‌ی «تکلیف» آمده: مستقیم سرِ فهرست (در گوشی فهرست زیرِ دکمه‌ها پنهان می‌ماند)
    const listTop = useRef(null);
    useEffect(() => { if (initialTab && initialTab === tab && countOf(tab) > 0) listTop.current?.scrollIntoView({ block: 'start' }); }, []);

    // دیدنِ هر عکس در نمایشگر = یک‌بار «دیده شد» (و امتیازِ دیدن، اگر دارد)
    const seen = useRef(new Set());
    const [toast, setToast] = useState(null);
    const onViewed = async (p) => {
        if (p.viewed || seen.current.has(p.id)) return;
        seen.current.add(p.id);
        try {
            const { data } = await axios.post(route('my.content.progress', p.id), { position: 0, ended: true });
            if (data?.gained > 0) { setToast(`+${fa(data.gained)} امتیاز 🎉`); setTimeout(() => setToast(null), 2400); }
        } catch { /* بی‌صدا */ }
    };

    const list = useMemo(() => {
        const nq = normalizeFa(q);
        const src = tab === 'homework' ? homework : items.filter((i) => i.type === tab);
        return src.filter((i) => !nq || normalizeFa(i.title).includes(nq) || normalizeFa(i.description).includes(nq));
    }, [items, homework, tab, q]);

    const active = TABS.find((t) => t.v === tab) || TABS[0];

    // خلاصه‌ی پیشرفت — انگیزه‌بخش و شفاف
    const playable = items.filter((i) => i.type === 'podcast' || i.type === 'video');
    const doneCount = playable.filter((i) => i.completed).length;
    const earned = items.reduce((a, i) => a + (i.my_xp || 0), 0);
    const available = items.reduce((a, i) => a + (i.completed ? 0 : (i.xp_value || 0)), 0);

    return (
        <ThemedDash title="محتوای کلاس" active={tab === 'homework' || tab === 'worksheet' ? 'homework' : 'content'}>
            <div className="k3-card">
                <div style={{ fontWeight: 900, fontSize: 18, marginBottom: 4 }}>📚 محتوای کلاس تو</div>
                <div style={{ opacity: .82, fontSize: 13, lineHeight: 1.9 }}>
                    پادکست و ویدیو را که <b>کامل و بدون جلو زدن</b> ببینی، امتیازش
                    <b> یک‌بار </b> به تو داده می‌شود. جزوه‌ها و عکس‌ها هم با دیدن، امتیاز دارند.
                </div>
            </div>

            {/* نوارِ پیشرفتِ کلی */}
            <div className="cc-summary">
                <div><b>{fa(doneCount)}/{fa(playable.length)}</b><span>کامل دیده‌شده</span></div>
                <div><b>⭐ {fa(earned)}</b><span>امتیازِ گرفته</span></div>
                <div><b>🎯 {fa(available)}</b><span>امتیازِ باقی‌مانده</span></div>
            </div>

            <div className="cc-tabs">
                {TABS.map((t) => {
                    const count = countOf(t.v);
                    const on = tab === t.v;
                    return (
                        <button key={t.v} onClick={() => setTab(t.v)} className={`cc-tab ${on ? 'on' : ''}`}>
                            <div className="ic">{t.ic}</div>
                            <div className="t">{t.t}</div>
                            <div className="n">{fa(count)} مورد</div>
                        </button>
                    );
                })}
            </div>

            <div ref={listTop} style={{ scrollMarginTop: 76 }} />
            {tab !== 'worksheet' && tab !== 'gallery' && countOf(tab) > 3 && (
                <div style={{ marginTop: 12 }}>
                    <ListSearch value={q} onChange={setQ} placeholder={`جست‌وجو در ${active.t}…`} />
                </div>
            )}

            {tab === 'worksheet' ? (
                <>
                    {worksheets.length === 0 && (
                        <div className="k3-card" style={{ marginTop: 14, textAlign: 'center', opacity: .85 }}>هنوز کاربرگی منتشر نشده 📭</div>
                    )}
                    <div style={{ display: 'grid', gap: 10, gridTemplateColumns: 'repeat(auto-fill,minmax(220px,1fr))', marginTop: 12 }}>
                        {worksheets.map((w) => (
                            <Link key={w.id} href={route('my.worksheet', w.id)} className="k3-card" style={{ display: 'block', color: '#fff', textDecoration: 'none', borderInlineStart: '5px solid #a24cf0' }}>
                                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                    <span style={{ fontSize: 24 }}>{THEME_EMOJI[w.theme] || '🎨'}</span>
                                    <div style={{ flex: 1, minWidth: 0 }}>
                                        <div style={{ fontWeight: 800 }}>{w.title}</div>
                                        <div style={{ fontSize: 11.5, opacity: .75 }}>{[w.subject].filter(Boolean).join(' · ')} · {w.date}</div>
                                    </div>
                                </div>
                                <div style={{ marginTop: 8, fontSize: 12.5, fontWeight: 800, color: w.submitted ? '#7be0b0' : '#ffd27a' }}>
                                    {w.submitted ? '✅ فرستادی' : '🖨️ چاپ و ارسال به معلم ←'}
                                </div>
                            </Link>
                        ))}
                    </div>
                </>
            ) : (
                <>
                    {list.length === 0 && tab !== 'gallery' && !(tab === 'homework' && tests.length > 0) && (
                        <div className="k3-card" style={{ marginTop: 14, textAlign: 'center', opacity: .85 }}>
                            {q ? 'با این جست‌وجو چیزی پیدا نشد 🔍' : `هنوز ${active.t} اضافه نشده 📭`}
                        </div>
                    )}
                    {tab === 'homework' ? (
                        <>
                            {tests.map((t) => (
                                <Link key={`t${t.id}`} href={route('exams.take', t.id)} className="k3-card" style={{ display: 'flex', alignItems: 'center', gap: 10, marginTop: 12, color: 'inherit', textDecoration: 'none', borderInlineStart: '5px solid #3d7bf0' }}>
                                    <span style={{ fontSize: 26 }}>💻</span>
                                    <span style={{ flex: 1, minWidth: 0 }}>
                                        <b style={{ display: 'block', fontSize: 15.5 }}>{t.title}</b>
                                        <span style={{ fontSize: 13, opacity: .85 }}>{t.count > 0 ? `${fa(t.count)} سؤال` : 'تمرین'}{t.due_at ? ` · ⏰ مهلت: ${fa(t.due_at)}` : ''}</span>
                                    </span>
                                    <b style={{ flex: 'none' }}>شروع ←</b>
                                </Link>
                            ))}
                            {list.map((it) => <HwCard key={it.id} it={it} dim={it.overdue || it.done} />)}
                        </>
                    ) : tab === 'gallery' ? (
                        <>
                            <AlbumGallery albums={albums} mode="student" openAlbum={openAlbum} onViewed={onViewed} />
                            {toast && <div className="cc-toast" style={{ position: 'fixed', top: 16, zIndex: 2147483300 }}>{toast}</div>}
                        </>
                    ) : (
                        <div className="cc-grid">
                            {list.map((it) => <ContentCard key={it.id} it={it} />)}
                        </div>
                    )}
                </>
            )}
        </ThemedDash>
    );
}

/* ═══════════════════════ کارتِ تکلیف ═══════════════════════ */
function HwCard({ it, dim }) {
    const [showFile, setShowFile] = useState(false);
    return (
        <div className="k3-card" style={{ marginTop: 12, opacity: dim ? .72 : 1, borderInlineStart: `5px solid ${it.overdue ? '#e8505b' : '#2bb673'}` }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                <span style={{ fontSize: 26 }}>📚</span>
                <div style={{ flex: 1, minWidth: 0 }}>
                    <div style={{ fontWeight: 800, fontSize: 15.5 }}>{it.title}</div>
                    <div style={{ fontSize: 12, opacity: .75, marginTop: 2 }}>
                        ثبت: {it.date}
                        {it.due_at && <span style={{ marginInlineStart: 8, color: it.overdue ? '#ffb3b3' : '#7be0b0', fontWeight: 700 }}>⏰ مهلت: {it.due_at}</span>}
                    </div>
                </div>
                {it.overdue && <span className="tag" style={{ background: 'rgba(232,80,91,.25)', color: '#ffb3b3', flex: 'none' }}>گذشته</span>}
            </div>
            {it.description && <div style={{ fontSize: 13.5, opacity: .9, marginTop: 10, lineHeight: 2 }}>{it.description}</div>}
            {it.url && (it.is_file && viewable(it.url)
                ? <button type="button" onClick={() => setShowFile(true)} className="k3-btn ghost" style={{ marginTop: 12, fontSize: 13 }}>📂 دیدن / دریافت فایل تکلیف</button>
                : <a href={it.url} target="_blank" rel="noreferrer" className="k3-btn ghost" style={{ marginTop: 12, fontSize: 13 }}>{it.is_file ? '⬇️ دریافت فایل تکلیف' : '🔗 مشاهده'}</a>)}
            <HwDone it={it} />
            {showFile && <FileViewer url={it.url} title={it.title} onClose={() => setShowFile(false)} />}
        </div>
    );
}

/** ✅ «انجام دادم» با عکسِ اختیاری از دفتر. «فرستاده شد» فقط بعد از جوابِ سرور. */
function HwDone({ it }) {
    const [done, setDone] = useState(!!it.done);
    const [photo, setPhoto] = useState(it.photo || null);
    const [file, setFile] = useState(null);
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState(null);
    const input = useRef(null);
    const preview = useMemo(() => (file ? URL.createObjectURL(file) : null), [file]);
    useEffect(() => () => { if (preview) URL.revokeObjectURL(preview); }, [preview]);

    const send = async () => {
        if (busy) return;
        setBusy(true); setErr(null);
        try {
            const fd = new FormData();
            if (file) fd.append('photo', file);
            const { data } = await axios.post(route('my.homework.done', it.id), fd, { timeout: 60000 });
            setDone(true); setPhoto(data.photo); setFile(null); setOpen(false);
        } catch (e) {
            const d = e.response?.data;
            setErr(d?.errors ? Object.values(d.errors).flat()[0] : (e.response ? 'ثبت نشد؛ دوباره بزن.' : 'اینترنت قطع است؛ وصل که شد دوباره بزن.'));
        } finally { setBusy(false); }
    };

    return (
        <div style={{ marginTop: 12 }}>
            {done && (
                <div style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap', fontSize: 15, fontWeight: 800 }}>
                    {photo && <a href={photo} target="_blank" rel="noreferrer"><img src={photo} alt="عکسِ تکلیفم" width="56" height="56" style={{ objectFit: 'cover', borderRadius: 12, display: 'block' }} /></a>}
                    <span style={{ flex: 1 }}>✅ آفرین! معلمت می‌بیند که انجام دادی.</span>
                    {!open && <button type="button" className="k3-btn ghost" style={{ fontSize: 13 }} onClick={() => setOpen(true)}>{photo ? '📷 عکسِ دیگر' : '📷 افزودنِ عکس'}</button>}
                </div>
            )}
            {!done && !open && <button type="button" className="k3-btn" style={{ fontSize: 15 }} onClick={() => setOpen(true)}>✅ انجام دادم</button>}
            {open && (
                <div style={{ display: 'grid', gap: 10 }}>
                    <input ref={input} type="file" accept="image/*" hidden onChange={async (e) => { const f = e.target.files?.[0]; e.target.value = ''; if (f) setFile(await normalizeImage(f, { maxSize: 1600, quality: .8 })); }} />
                    {preview && <img src={preview} alt="پیش‌نمایشِ عکس" style={{ maxWidth: 220, maxHeight: 220, borderRadius: 14 }} />}
                    <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
                        <button type="button" className="k3-btn ghost" style={{ fontSize: 14 }} onClick={() => input.current?.click()}>📷 {file ? 'عکسِ دیگر' : 'عکس از دفترم (اگر خواستی)'}</button>
                        <button type="button" className="k3-btn" style={{ fontSize: 15 }} disabled={busy || (done && !file)} onClick={send}>{busy ? 'در حالِ فرستادن…' : '✅ بفرست'}</button>
                    </div>
                </div>
            )}
            {err && <div role="alert" style={{ marginTop: 8, fontSize: 14, fontWeight: 700, color: '#ffb3b3' }}>⚠️ {err}</div>}
        </div>
    );
}

/* ═══════════════════════ کارتِ یک محتوا ═══════════════════════ */
function ContentCard({ it }) {
    const [showFile, setShowFile] = useState(false);
    const t = TYPE[it.type] ?? TYPE.material;

    const [percent, setPercent] = useState(it.percent || 0);
    const [completed, setCompleted] = useState(!!it.completed);
    const [xp, setXp] = useState(it.my_xp || 0);
    const [toast, setToast] = useState(null);
    const [seeking, setSeeking] = useState(false);

    const mediaRef = useRef(null);
    const durationRef = useRef(it.duration || 0);
    const lastPosRef = useRef(0);

    const isVideo = it.type === 'video' || (it.is_file && isVideoUrl(it.url));
    const isAudio = it.type === 'podcast' && !isVideo && (it.is_file ? isAudioUrl(it.url) : true);
    const isImage = it.type === 'gallery' || (it.is_file && isImageUrl(it.url));
    const isPlayable = isVideo || isAudio;

    /** گزارشِ نقطه‌ی جاری به سرور. سرور خودش تصمیم می‌گیرد چه چیزی معتبر است. */
    const report = async (position, ended = false) => {
        try {
            const { data } = await axios.post(route('my.content.progress', it.id), {
                position: Math.round(position || 0),
                duration: durationRef.current ? Math.round(durationRef.current) : undefined,
                ended,
            });
            if (!data.ok) return;
            setPercent(data.percent);
            if (data.gained > 0) setToast(`+${fa(data.gained)} امتیاز 🎉`);
            if (data.xp !== xp) setXp(data.xp);
            if (data.completed) setCompleted(true);
        } catch { /* بی‌صدا؛ پخش نباید متوقف شود */ }
    };

    // جزوه/عکس: با اولین دیدن، یک‌بار امتیاز
    const markViewed = () => { if (!completed) report(0, true); };

    useEffect(() => {
        const el = mediaRef.current;
        if (!el || !isPlayable) return;

        let iv = null;

        const onMeta = () => {
            if (Number.isFinite(el.duration)) durationRef.current = el.duration;
            // ادامه از جایی که رها کرده بود
            if (it.my_position > 0 && it.my_position < el.duration - 2) {
                try { el.currentTime = it.my_position; } catch { /* نادیده */ }
            }
        };
        const ping = () => report(el.currentTime, false);
        const onPlay = () => { iv = setInterval(ping, 5000); };
        const onStop = () => { if (iv) { clearInterval(iv); iv = null; } ping(); };
        const onEnd = () => { if (iv) { clearInterval(iv); iv = null; } report(el.currentTime, true); };

        // هشدارِ دوستانه هنگامِ جلو زدن — کاربر باید بداند چرا امتیاز نگرفت
        const onSeeked = () => {
            const jump = Math.abs((el.currentTime || 0) - lastPosRef.current);
            if (jump > 25 && !completed) {
                setSeeking(true);
                setTimeout(() => setSeeking(false), 3200);
            }
            lastPosRef.current = el.currentTime || 0;
        };
        const onTime = () => { lastPosRef.current = el.currentTime || 0; };

        el.addEventListener('loadedmetadata', onMeta);
        el.addEventListener('play', onPlay);
        el.addEventListener('pause', onStop);
        el.addEventListener('ended', onEnd);
        el.addEventListener('seeked', onSeeked);
        el.addEventListener('timeupdate', onTime);

        return () => {
            if (iv) clearInterval(iv);
            el.removeEventListener('loadedmetadata', onMeta);
            el.removeEventListener('play', onPlay);
            el.removeEventListener('pause', onStop);
            el.removeEventListener('ended', onEnd);
            el.removeEventListener('seeked', onSeeked);
            el.removeEventListener('timeupdate', onTime);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isPlayable]);

    useEffect(() => {
        if (!toast) return;
        const h = setTimeout(() => setToast(null), 2600);
        return () => clearTimeout(h);
    }, [toast]);

    return (
        <article className="k3-card cc-card" style={{ borderTop: `4px solid ${t.c1}` }}>
            {toast && <div className="cc-toast">{toast}</div>}

            <header className="cc-head">
                <span className="cc-ic" style={{ background: `linear-gradient(135deg,${t.c1},${t.c2})` }}>{t.icon}</span>
                <div className="cc-title">
                    <b>{it.title}</b>
                    <small>
                        {fa(it.date)}
                        {it.duration ? ` · ⏱️ ${secFmt(it.duration)}` : ''}
                    </small>
                </div>
                {completed
                    ? <span className="cc-badge done">✅ کامل</span>
                    : <span className="cc-badge">⭐ {fa(it.xp_value)}</span>}
            </header>

            {it.description && <p className="cc-desc">{it.description}</p>}

            {/* ── پخش‌کننده ── */}
            {isVideo && it.url && (
                <video ref={mediaRef} src={it.url} controls playsInline preload="metadata" className="cc-video" />
            )}
            {isAudio && it.url && (
                <audio ref={mediaRef} src={it.url} controls preload="metadata" className="cc-audio" />
            )}
            {isImage && it.url && (
                <img src={it.url} alt={it.title} className="cc-image" loading="lazy" onLoad={markViewed} />
            )}

            {/* ── پیشرفت ── */}
            {isPlayable && (
                <div className="cc-progress">
                    <div className="cc-bar" title={`${fa(percent)} درصد دیده‌شده`}>
                        <span style={{ width: `${Math.min(100, percent)}%`, background: completed ? '#2bb673' : t.c1 }} />
                    </div>
                    <div className="cc-progress-txt">
                        {completed
                            ? <span className="ok">✅ کامل دیدی — {fa(xp)} امتیاز گرفتی</span>
                            : <span>{fa(percent)}٪ دیده‌شده · با دیدنِ کامل {fa(it.xp_value)} امتیاز می‌گیری</span>}
                    </div>
                </div>
            )}

            {seeking && (
                <div className="cc-warn">
                    ⏭️ جلو زدی! بخشی که رد شد حساب نمی‌شود. برای گرفتنِ امتیاز باید همه‌اش را ببینی.
                </div>
            )}

            {/* ── دانلود / لینک ── */}
            {it.url && !isImage && (
                <div className="cc-actions">
                    {!isPlayable && viewable(it.url) ? (
                        <button type="button" className="cc-link" onClick={() => { markViewed(); setShowFile(true); }} style={{ border: 0, cursor: 'pointer', font: 'inherit' }}>📂 بازکردن</button>
                    ) : (
                        <a href={it.url} target="_blank" rel="noreferrer" className="cc-link" onClick={markViewed}>
                            {isPlayable ? '⬇️ دریافتِ فایل' : '📂 بازکردن'}
                        </a>
                    )}
                </div>
            )}
            {showFile && <FileViewer url={it.url} title={it.title} onClose={() => setShowFile(false)} />}
        </article>
    );
}
