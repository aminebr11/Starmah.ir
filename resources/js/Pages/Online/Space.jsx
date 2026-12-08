import { useEffect, useState } from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import axios from 'axios';
import Mascot from '@/Components/Mascot';
import { toast } from '@/lib/toast';
import '@/../css/space.css';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const STATE = {
    active: ['', '⏳ معلم هنوز کلاس را شروع نکرده است'],
    soon: ['bad', '🗓️ این کلاس هنوز شروع نشده است'],
    expired: ['bad', '⛔ مهلتِ این کلاس تمام شده است'],
    disabled: ['bad', '🔒 این کلاس فعلاً غیرفعال است'],
};

/**
 * لینکِ ثابتِ «کلاسِ آنلاینِ مستقل» (/c/{code}): «🎒 دانش‌آموزم» (فقط نام و نام خانوادگی) یا
 * «👩‍🏫 معلمِ کلاسم» (نام کاربری و رمز). برگزارکننده پس از ورود داشبوردِ کوچکِ کلاسش را می‌بیند.
 */
export default function Space({ space, me, sessions = [], username }) {
    const { errors = {} } = usePage().props;
    const isHost = me?.kind === 'host';
    const isGuest = me?.kind === 'guest';
    const [tab, setTab] = useState(errors.password || errors.username ? 'host' : 'guest');
    const [live, setLive] = useState(space.live);
    const usable = space.state === 'active';

    // «منتظرِ معلم»: هر ۸ ثانیه می‌پرسد کلاس شروع شده یا نه؛ مهمانِ واردشده خودکار به کلاس می‌رود
    useEffect(() => {
        if (!usable || isHost) return undefined;
        const t = setInterval(() => {
            if (document.hidden) return;
            axios.get(route('space.status', space.code)).then(({ data }) => {
                setLive(data.live);
                if (data.url && isGuest) window.location.href = data.url;
            }).catch(() => {});
        }, 8000);
        return () => clearInterval(t);
    }, [usable, isHost, isGuest, space.code]);

    const [st, label] = live ? ['live', 'کلاس در حالِ برگزاری است'] : STATE[space.state] || STATE.active;

    return (
        <div className="sp-link" dir="rtl">
            <Head title={space.title} />
            <div className="sp-brand"><img src="/brand/logo-mark-120.webp" alt="" />ستاره ماه · کلاسِ آنلاین</div>

            <div className="sp-card">
                <div className="sp-title">
                    <Mascot mood={live ? 'happy' : usable ? 'wave' : 'sleep'} size={88} />
                    <h1>{space.title}</h1>
                    <p>👩‍🏫 {space.host}{space.org ? ` · ${space.org}` : ''}</p>
                    <div className={`sp-state ${st}`}>{live && <i />}{label}</div>
                    <div className="sp-meta">
                        {space.expires && <span>⏳ اعتبار تا {space.expires}</span>}
                        {space.state === 'soon' && space.starts && <span>🗓️ شروع از {space.starts}</span>}
                    </div>
                </div>

                {isHost ? <HostPanel space={space} live={live} username={username} />
                    : isGuest ? <GuestIn space={space} me={me} live={live} usable={usable} />
                        : (
                            <>
                                <div className="sp-tabs" role="tablist">
                                    <button type="button" role="tab" aria-selected={tab === 'guest'} className={tab === 'guest' ? 'on' : ''} onClick={() => setTab('guest')}>🎒 دانش‌آموزم</button>
                                    <button type="button" role="tab" aria-selected={tab === 'host'} className={tab === 'host' ? 'on' : ''} onClick={() => setTab('host')}>👩‍🏫 معلمِ کلاسم</button>
                                </div>
                                {me?.kind === 'other' && <p className="sp-small">شما با حسابِ «{me.name}» واردِ سایت هستید؛ ورود به این کلاس شما را از آن حساب خارج می‌کند.</p>}
                                {tab === 'guest' ? <GuestForm space={space} usable={usable} /> : <HostForm space={space} />}
                            </>
                        )}
            </div>

            {isHost && <Sessions sessions={sessions} code={space.code} />}
            {isHost && <PasswordCard space={space} />}
        </div>
    );
}

function GuestForm({ space, usable }) {
    const { data, setData, post, processing, errors } = useForm({ name: '' });
    const submit = (e) => { e.preventDefault(); post(route('space.guest', space.code)); };
    if (!usable) return <p className="sp-small">ورود به این کلاس فعلاً ممکن نیست.</p>;
    return (
        <form className="sp-f" onSubmit={submit}>
            <label htmlFor="sp-name">نام و نام خانوادگی</label>
            <input id="sp-name" value={data.name} onChange={(e) => setData('name', e.target.value)} placeholder="مثلاً: علی رضایی" autoComplete="name" maxLength={60} required />
            <small>نامت همان‌طور که می‌نویسی برای معلم و هم‌کلاسی‌ها نشان داده می‌شود.</small>
            {errors.name && <div className="sp-err">{errors.name}</div>}
            <button type="submit" className="sp-go" disabled={processing || !data.name.trim()}>{processing ? '…' : 'ورود به کلاس ←'}</button>
        </form>
    );
}

function HostForm({ space }) {
    const { data, setData, post, processing, errors } = useForm({ username: '', password: '' });
    const submit = (e) => { e.preventDefault(); post(route('space.host', space.code), { onError: () => setData('password', '') }); };
    return (
        <form className="sp-f" onSubmit={submit}>
            <label htmlFor="sp-user">نام کاربری</label>
            <input id="sp-user" value={data.username} onChange={(e) => setData('username', e.target.value)} placeholder="شماره‌ی همراهِ ثبت‌شده" inputMode="tel" dir="ltr" autoComplete="username" required />
            <label htmlFor="sp-pass">رمز</label>
            <input id="sp-pass" type="password" value={data.password} onChange={(e) => setData('password', e.target.value)} dir="ltr" autoComplete="current-password" required />
            {errors.password && <div className="sp-err">{errors.password}</div>}
            <button type="submit" className="sp-go" disabled={processing}>{processing ? '…' : 'ورودِ معلم'}</button>
        </form>
    );
}

function GuestIn({ space, me, live, usable }) {
    return (
        <div className="sp-f" style={{ marginTop: 16 }}>
            <p style={{ textAlign: 'center', margin: 0 }}>سلام <b>{me.name}</b> 👋</p>
            {live ? (
                <a className="sp-go green" href={route('online.room', live)} style={{ textAlign: 'center' }}>ورود به کلاس ←</a>
            ) : usable ? (
                <div className="sp-wait">
                    <div>معلم هنوز کلاس را شروع نکرده. همین صفحه را باز نگه دار؛ وقتی کلاس شروع شد خودکار واردش می‌شوی.</div>
                    <div className="sp-dots"><i /><i /><i /></div>
                </div>
            ) : <p className="sp-small">ورود به این کلاس فعلاً ممکن نیست.</p>}
            <button type="button" className="sp-link-btn" onClick={() => router.post(route('space.leave', space.code))}>من {me.name} نیستم / ورود با نامِ دیگر</button>
        </div>
    );
}

function HostPanel({ space, live, username }) {
    const [busy, setBusy] = useState(false);
    const usable = space.state === 'active';
    const copy = async (text, msg) => {
        try { await navigator.clipboard.writeText(text); toast(msg, 'success'); } catch { window.prompt('کپی کنید:', text); }
    };
    const invite = `🎥 کلاسِ آنلاینِ «${space.title}»\nبرای ورود روی لینک بزن و نام و نام خانوادگی‌ات را بنویس:\n${space.link}`;
    return (
        <div className="sp-f" style={{ marginTop: 16 }}>
            <button type="button" className="sp-go green" disabled={!usable || busy}
                onClick={() => { setBusy(true); router.post(route('space.start', space.code), {}, { onFinish: () => setBusy(false) }); }}>
                {live ? '▶ ادامه‌ی کلاس' : '▶ شروعِ کلاس'}
            </button>
            {!usable && <p className="sp-small">{STATE[space.state]?.[1]}</p>}
            <label>🔗 لینکِ کلاس برای دانش‌آموزان</label>
            <div className="sp-copy"><code>{space.link}</code><button type="button" onClick={() => copy(space.link, 'لینک کپی شد.')}>کپی</button></div>
            <button type="button" className="sp-link-btn" onClick={() => copy(invite, 'متنِ دعوت کپی شد؛ در پیام‌رسان بفرستید.')}>📋 کپیِ متنِ دعوت برای پیام‌رسان‌ها</button>
            <div className="sp-meta">
                <span>👥 ظرفیت: {fa(space.capacity)} نفر</span>
                {space.expires && <span>⏳ اعتبار تا {space.expires}</span>}
                <span>👤 نام کاربری: <b dir="ltr">{fa(username)}</b></span>
            </div>
            <button type="button" className="sp-link-btn" onClick={() => router.post(route('space.leave', space.code))}>خروج از حساب</button>
        </div>
    );
}

function Sessions({ sessions, code }) {
    return (
        <div className="sp-card">
            <div className="sp-row"><b>🗂️ جلسه‌های کلاس</b>{sessions.length > 0 && <a className="sp-mini" href={route('space.report', code)}>📊 گزارشِ کلِ کلاس و چاپ</a>}</div>
            {sessions.length ? (
                <ul className="sp-list" style={{ marginTop: 10 }}>
                    {sessions.map((s) => (
                        <li key={s.id}>
                            <span>{s.live ? '🟢 ' : ''}{s.date}<br /><small>{fa(s.minutes)} دقیقه، {fa(s.count)} دانش‌آموز</small></span>
                            {s.live && <a href={s.url}>ورود</a>}
                            <a href={s.print}>📋 گزارش</a>
                        </li>
                    ))}
                </ul>
            ) : <p className="sp-small">هنوز جلسه‌ای برگزار نشده است.</p>}
        </div>
    );
}

function PasswordCard({ space }) {
    const [open, setOpen] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({ current: '', password: '', password_confirmation: '' });
    if (!open) return <button type="button" className="sp-link-btn" style={{ marginTop: 10 }} onClick={() => setOpen(true)}>🔑 تغییرِ رمز</button>;
    return (
        <form className="sp-card sp-f" onSubmit={(e) => { e.preventDefault(); post(route('space.password', space.code), { onSuccess: () => { reset(); setOpen(false); } }); }}>
            <b>🔑 تغییرِ رمز</b>
            <input type="password" placeholder="رمزِ فعلی" value={data.current} onChange={(e) => setData('current', e.target.value)} dir="ltr" autoComplete="current-password" />
            {errors.current && <div className="sp-err">{errors.current}</div>}
            <input type="password" placeholder="رمزِ تازه (دستِ‌کم ۶ نویسه)" value={data.password} onChange={(e) => setData('password', e.target.value)} dir="ltr" autoComplete="new-password" />
            <input type="password" placeholder="تکرارِ رمزِ تازه" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} dir="ltr" autoComplete="new-password" />
            {errors.password && <div className="sp-err">{errors.password}</div>}
            <button type="submit" className="sp-go" disabled={processing}>ذخیره</button>
        </form>
    );
}
