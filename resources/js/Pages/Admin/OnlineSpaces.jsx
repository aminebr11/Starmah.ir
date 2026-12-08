import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import DashLayout, { adminMenu } from '@/Layouts/DashLayout';
import JalaliDatePicker from '@/Components/JalaliDatePicker';
import { toast } from '@/lib/toast';
import '@/../css/space.css';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const TABS = [
    ['pending', '📥 در انتظار', (s) => s.state === 'pending'],
    ['active', '🟢 فعال', (s) => s.state === 'active' || s.state === 'soon'],
    ['off', '⏸️ منقضی و غیرفعال', (s) => s.state === 'expired' || s.state === 'disabled'],
    ['rejected', '✕ رد شده', (s) => s.state === 'rejected'],
];
const STATE = {
    pending: ['در انتظارِ بررسی', 'wait'], active: ['فعال', 'ok'], soon: ['فعال (هنوز شروع نشده)', 'ok'],
    expired: ['منقضی شده', 'bad'], disabled: ['غیرفعال', 'bad'], rejected: ['رد شده', 'bad'],
};
const opts = { preserveScroll: true };

/** ادمینِ کل: درخواست‌ها و کلاس‌های «کلاسِ آنلاینِ مستقل». */
export default function OnlineSpaces({ ready, cred, maxCapacity, smsInfo = {}, durations = {}, spaces = [], examSchools = null }) {
    const [tab, setTab] = useState(() => (spaces.some((s) => s.state === 'pending') ? 'pending' : 'active'));
    const cur = TABS.find((t) => t[0] === tab) || TABS[0];
    const list = spaces.filter(cur[2]);
    const setting = useForm({ max: maxCapacity });

    return (
        <DashLayout title="کلاس‌های آنلاینِ مستقل" roleLabel="مدیر کل" menu={adminMenu} active="spaces">
            {!ready && <div className="panel">جدولِ کلاس‌های مستقل هنوز ساخته نشده است (migration).</div>}
            {cred && <CredBox cred={cred} />}

            <div className="panel spa-head">
                <div>
                    <b>🔗 کلاسِ آنلاین برای کسانی که عضوِ مدرسه نیستند</b>
                    <small>فرمِ درخواست: <a href="/online-class" target="_blank" rel="noreferrer">/online-class</a></small>
                    <SmsStatus info={smsInfo} />
                </div>
                <form className="spa-inline" onSubmit={(e) => { e.preventDefault(); setting.put(route('admin.spaces.settings'), opts); }}>
                    <label>سقفِ ظرفیتِ فرم <input className="input" type="number" min={5} max={500} value={setting.data.max} onChange={(e) => setting.setData('max', e.target.value)} /> نفر</label>
                    <button className="btn ghost" disabled={setting.processing}>ذخیره</button>
                </form>
            </div>

            <div className="spa-tabs" role="tablist">
                {TABS.map(([k, label, f]) => {
                    const n = spaces.filter(f).length;
                    return <button key={k} type="button" role="tab" aria-selected={tab === k} className={tab === k ? 'on' : ''} onClick={() => setTab(k)}>{label}{n > 0 && <i>{fa(n)}</i>}</button>;
                })}
            </div>

            {list.length ? list.map((s) => <SpaceCard key={s.id} s={s} durations={durations} schools={examSchools} />)
                : <div className="panel spa-empty">چیزی در این بخش نیست.</div>}
        </DashLayout>
    );
}

function SmsStatus({ info }) {
    const bad = !info.enabled || !info.alert || !info.adminPhones;
    return (
        <small className={bad ? 'spa-bad' : 'spa-ok'}>
            📩 پیامک: {info.enabled ? 'سامانه روشن است' : 'سامانه‌ی پیامک خاموش است'}
            {' · '}{info.alert ? 'خبرِ درخواستِ تازه به ادمین روشن است' : 'خبرِ درخواستِ تازه به ادمین خاموش است'}
            {' · '}{info.adminPhones ? `${fa(info.adminPhones)} شماره‌ی ادمین` : 'ادمینِ کل شماره‌ی همراه ندارد'}
            {bad && <> — <a href="/admin/sms">تنظیمِ سامانه‌ی پیامک</a></>}
        </small>
    );
}

function CredBox({ cred }) {
    const copy = async () => {
        try { await navigator.clipboard.writeText(cred.text); toast('متن کپی شد.', 'success'); } catch { window.prompt('کپی کنید:', cred.text); }
    };
    return (
        <div className="panel spa-cred">
            <b>🔑 مشخصاتِ ورودِ برگزارکننده (فقط همین یک بار نشان داده می‌شود)</b>
            <div className="spa-cred-g">
                <span>لینک</span><code dir="ltr">{cred.link}</code>
                <span>نام کاربری</span><code dir="ltr">{cred.username}</code>
                <span>رمز</span><code dir="ltr">{cred.password}</code>
            </div>
            <small className={cred.sms ? 'spa-ok' : 'spa-bad'}>{cred.sms ? '✅ نام کاربری و رمز برایش پیامک شد.' : `⚠️ پیامک فرستاده نشد${cred.sms_error ? ` (${cred.sms_error})` : ''}؛ متن را خودتان بفرستید.`}</small>
            <button type="button" className="btn" onClick={copy}>📋 کپیِ متنِ پیام</button>
        </div>
    );
}

function SpaceCard({ s, durations, schools }) {
    const [lbl, tone] = STATE[s.state] || [s.state, ''];
    const [open, setOpen] = useState(null);
    const act = (name, data = {}, method = 'post') => router[method](route(`admin.spaces.${name}`, s.id), data, opts);

    return (
        <div className="panel spa-card">
            <div className="spa-top">
                <div>
                    <b className="spa-title">{s.title}</b>
                    <small>👤 {s.name} · <span dir="ltr">{s.phone}</span>{s.org ? ` · 🏫 ${s.org}` : ''}{s.email ? ` · ${s.email}` : ''}</small>
                </div>
                <span className={`spa-st ${tone}`}>{s.live ? `🔴 زنده، ${fa(s.present)} نفر حاضر` : lbl}</span>
            </div>
            <div className="spa-meta">
                <span>👥 درخواستی: {fa(s.capacity_req)} نفر{s.capacity ? ` · تأییدشده: ${fa(s.capacity)}` : ''}</span>
                <span>⏳ مدت: {durations[s.days_req] || `${fa(s.days_req)} روز`}</span>
                {s.starts && <span>🗓️ شروع: {s.starts}</span>}
                {s.expires && <span>⌛ تا {s.expires}{s.left_days ? ` (${fa(s.left_days)} روزِ دیگر)` : ''}</span>}
                {s.code && <span>🎬 {fa(s.sessions)} جلسه</span>}
                <span>📨 {s.at} · کد {s.track}</span>
            </div>
            {s.note && <p className="spa-note">💬 {s.note}</p>}
            {s.sms_last && (
                <small className={s.sms_last.ok ? 'spa-ok' : 'spa-bad'}>
                    📩 آخرین پیامک ({s.sms_last.kind}، {s.sms_last.at}): {s.sms_last.ok ? 'ارسال شد' : `ارسال نشد — ${s.sms_last.error || 'علتِ نامشخص'}`}
                </small>
            )}
            {s.admin_note && <p className="spa-note">🛡️ {s.admin_note}</p>}
            {s.code && schools && (
                <small className={s.exam_school_id ? 'spa-ok' : 'spa-muted'}>
                    📝 آزمونِ کلاسی: {s.exam_school_id ? `باز — بانکِ سؤالاتِ «${s.exam_school}»` : 'بسته (برگزارکننده به بانکِ سؤالات دسترسی ندارد)'}
                </small>
            )}
            {s.code && (
                <div className="sp-copy spa-link"><code>{s.link}</code>
                    <button type="button" onClick={() => navigator.clipboard?.writeText(s.link).then(() => toast('لینک کپی شد.', 'success'))}>کپی</button>
                </div>
            )}

            <div className="spa-acts">
                {(s.state === 'pending' || s.state === 'rejected') && (
                    <button type="button" className="btn" onClick={() => setOpen(open === 'approve' ? null : 'approve')}>✅ تأیید و ساختِ لینک</button>
                )}
                {s.state === 'pending' && <button type="button" className="btn ghost" onClick={() => setOpen(open === 'reject' ? null : 'reject')}>✕ رد</button>}
                {s.code && s.state !== 'rejected' && s.state !== 'pending' && (
                    <>
                        <button type="button" role="switch" aria-checked={s.state !== 'disabled'} className={`spa-sw ${s.state === 'disabled' ? 'off' : 'on'}`}
                            onClick={() => act('toggle')} title="برای تغییر بزنید">
                            <i />{s.state === 'disabled' ? 'کلاس غیرفعال است' : 'کلاس فعال است'}
                        </button>
                        {[7, 30, 90].map((d) => <button key={d} type="button" className="btn ghost" onClick={() => act('extend', { days: d })}>+{fa(d)} روز</button>)}
                        <button type="button" className="btn ghost" onClick={() => setOpen(open === 'cap' ? null : 'cap')}>👥 ظرفیت</button>
                        {schools && <button type="button" className="btn ghost" onClick={() => setOpen(open === 'exam' ? null : 'exam')}>📝 بانکِ سؤالات و آزمون</button>}
                        <button type="button" className="btn ghost" onClick={() => window.confirm('رمزِ تازه ساخته شود؟ رمزِ قبلی دیگر کار نمی‌کند.') && act('password')}>🔑 رمزِ تازه</button>
                        {s.live && <a className="btn ghost" href={route('online.room', s.live)}>👁️ ورود به کلاس</a>}
                        {s.state === 'active' && <button type="button" className="btn ghost" onClick={() => window.confirm(s.live ? 'کلاس را در دست بگیرید؟ شما معلمِ کلاس می‌شوید.' : 'خودتان به‌عنوانِ معلم جلسه را شروع کنید؟') && act('start')}>👩‍🏫 {s.live ? 'در دست گرفتنِ کلاس' : 'شروعِ جلسه به‌عنوانِ معلم'}</button>}
                        <a className="btn ghost" href={route('admin.spaces.report', s.id)}>📊 گزارش ({fa(s.sessions)} جلسه)</a>
                    </>
                )}
                <button type="button" className="btn ghost spa-del"
                    onClick={() => window.confirm(`«${s.title}» و همه‌ی جلسه‌ها و حساب‌هایش حذف شود؟ برگشت‌پذیر نیست.`) && act('destroy', {}, 'delete')}>🗑️ حذف</button>
            </div>

            {open === 'approve' && <ApproveForm s={s} durations={durations} done={() => setOpen(null)} />}
            {open === 'reject' && <RejectForm s={s} done={() => setOpen(null)} />}
            {open === 'cap' && <CapForm s={s} done={() => setOpen(null)} />}
            {open === 'exam' && <ExamForm s={s} schools={schools || []} done={() => setOpen(null)} />}
        </div>
    );
}

function ApproveForm({ s, durations, done }) {
    const f = useForm({ capacity: s.capacity_req || 10, days: s.days_req || 30, starts_on: s.starts_on || '', admin_note: '' });
    return (
        <form className="spa-form" onSubmit={(e) => { e.preventDefault(); f.post(route('admin.spaces.approve', s.id), { ...opts, onSuccess: done }); }}>
            <label>ظرفیت<input className="input" type="number" min={1} max={500} value={f.data.capacity} onChange={(e) => f.setData('capacity', e.target.value)} /></label>
            <label>مدت
                <select className="input" value={f.data.days} onChange={(e) => f.setData('days', e.target.value)}>
                    {Object.entries(durations).map(([d, l]) => <option key={d} value={d}>{l}</option>)}
                    {!durations[f.data.days] && <option value={f.data.days}>{fa(f.data.days)} روز</option>}
                </select>
            </label>
            <label>تاریخِ شروع<JalaliDatePicker value={f.data.starts_on} onChange={(v) => f.setData('starts_on', v)} placeholder="از امروز" /></label>
            <label className="spa-wide">یادداشت (اختیاری)<input className="input" value={f.data.admin_note} onChange={(e) => f.setData('admin_note', e.target.value)} /></label>
            {Object.values(f.errors).map((er) => <div key={er} className="sp-err spa-wide">{er}</div>)}
            <button className="btn spa-wide" disabled={f.processing}>✅ تأیید، ساختِ لینک و حسابِ برگزارکننده</button>
        </form>
    );
}

function RejectForm({ s, done }) {
    const f = useForm({ admin_note: '', sms: true });
    return (
        <form className="spa-form" onSubmit={(e) => { e.preventDefault(); f.post(route('admin.spaces.reject', s.id), { ...opts, onSuccess: done }); }}>
            <label className="spa-wide">علت (اختیاری)<input className="input" value={f.data.admin_note} onChange={(e) => f.setData('admin_note', e.target.value)} /></label>
            <label className="spa-check"><input type="checkbox" checked={f.data.sms} onChange={(e) => f.setData('sms', e.target.checked)} /> به درخواست‌دهنده پیامک شود</label>
            <button className="btn ghost" disabled={f.processing}>✕ رد کردن</button>
        </form>
    );
}

/** «📝 بانکِ سؤالات»: ادمین تعیین می‌کند برگزارکننده بتواند سرِ کلاس آزمون بگیرد و از بانکِ کدام مدرسه سؤال بردارد. */
function ExamForm({ s, schools, done }) {
    const f = useForm({ school_id: s.exam_school_id || (schools[0]?.id ?? '') });
    const save = (sid) => router.post(route('admin.spaces.exam', s.id), { school_id: sid || null }, { ...opts, onSuccess: done });
    return (
        <form className="spa-form" onSubmit={(e) => { e.preventDefault(); save(f.data.school_id); }}>
            <label>بانکِ سؤالاتِ مدرسه
                <select className="input" value={f.data.school_id} onChange={(e) => f.setData('school_id', e.target.value)}>
                    {!schools.length && <option value="">بانکِ سؤالی ثبت نشده</option>}
                    {schools.map((x) => <option key={x.id} value={x.id}>{x.name} ({fa(x.n)} سؤال)</option>)}
                </select>
            </label>
            <button className="btn" disabled={!f.data.school_id}>✅ اجازه‌ی آزمونِ کلاسی</button>
            {s.exam_school_id && <button type="button" className="btn ghost" onClick={() => save(null)}>⛔ بستنِ دسترسی</button>}
            <small className="spa-muted">برگزارکننده سرِ کلاس دکمه‌ی «📝 آزمون» را می‌بیند؛ می‌تواند از همین بانک سؤال بردارد، با هوش مصنوعی سؤال بسازد یا خودش بنویسد. مهمان‌ها فقط نمره می‌گیرند (بی‌امتیاز).</small>
        </form>
    );
}

function CapForm({ s, done }) {
    const f = useForm({ capacity: s.capacity || 10 });
    return (
        <form className="spa-form" onSubmit={(e) => { e.preventDefault(); f.post(route('admin.spaces.capacity', s.id), { ...opts, onSuccess: done }); }}>
            <label>ظرفیتِ تازه<input className="input" type="number" min={1} max={500} value={f.data.capacity} onChange={(e) => f.setData('capacity', e.target.value)} /></label>
            <button className="btn" disabled={f.processing}>ذخیره</button>
        </form>
    );
}
