import { useForm, Link, usePage } from '@inertiajs/react';
import WebLayout from '@/Layouts/WebLayout';
import JalaliDatePicker from '@/Components/JalaliDatePicker';
import '@/../css/space.css';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const CAPS = [5, 10, 15, 20, 30, 50];

/** صفحه‌ی عمومیِ «کلاسِ آنلاینِ مستقل»: معرفی + فرمِ درخواست (بدونِ عضویت). */
export default function OnlineClass() {
    const { durations = [], maxCapacity = 100, ready = true, done } = usePage().props;
    const { data, setData, post, processing, errors } = useForm({
        name: '', phone: '', email: '', title: '', org: '', capacity: 10, days: 30, starts_on: '', note: '', website: '',
    });
    const submit = (e) => { e.preventDefault(); post(route('space.request'), { preserveScroll: true }); };

    return (
        <WebLayout title="کلاسِ آنلاینِ مستقل" active="online">
            <div className="sp-page">
                <div className="section-head" style={{ marginBottom: 8, textAlign: 'center' }}>
                    <span className="eyebrow">🎥 بدونِ عضویت در مدرسه</span>
                    <h2>کلاسِ آنلاینِ اختصاصیِ خودتان</h2>
                    <p>برای معلمِ خصوصی، آموزشگاه، دوره‌ی کوتاه یا جلسه‌ی آموزشی؛ با همان کلاسِ آنلاینی که مدرسه‌های ستاره ماه با آن درس می‌دهند.</p>
                </div>

                <ol className="sp-steps" id="how">
                    <li><b>درخواست</b> — فرمِ پایین را پر کنید: ظرفیت و مدتِ کلاس.</li>
                    <li><b>تأیید و لینک</b> — پس از بررسی، لینکِ ثابتِ کلاس و نام کاربری و رمز برایتان پیامک می‌شود.</li>
                    <li><b>برگزاری</b> — شما با رمز وارد می‌شوید؛ شاگردان فقط با لینک و نام و نام خانوادگی.</li>
                </ol>

                {done ? (
                    <div className="card sp-done" style={{ maxWidth: 560, margin: '0 auto' }}>
                        <div style={{ fontSize: 60 }}>🎉</div>
                        <h2 style={{ color: 'var(--navy-800)', margin: '6px 0' }}>درخواستِ شما ثبت شد</h2>
                        <p style={{ color: 'var(--muted)' }}>
                            درخواستِ کلاسِ «{done.title}» برای بررسی فرستاده شد. پس از تأیید، لینکِ کلاس و نام کاربری و رمز
                            به شماره‌ی همراهتان پیامک می‌شود.
                        </p>
                        <div className="sp-code">کدِ پیگیری: {done.track}</div>
                        <div style={{ marginTop: 18, display: 'flex', gap: 10, justifyContent: 'center', flexWrap: 'wrap' }}>
                            <Link href="/" className="btn">صفحه‌ی اصلی</Link>
                            <Link href={route('space.landing')} className="btn btn-ghost">درخواستِ دیگر</Link>
                        </div>
                    </div>
                ) : !ready ? (
                    <div className="card" style={{ maxWidth: 560, margin: '0 auto', textAlign: 'center' }}>این بخش به‌زودی فعال می‌شود.</div>
                ) : (
                    <form onSubmit={submit} className="card" style={{ maxWidth: 620, margin: '0 auto', position: 'relative' }}>
                        <h3 style={{ marginTop: 0, color: 'var(--navy-800)' }}>📝 فرمِ درخواستِ کلاس</h3>
                        <div className="grid grid-2-form">
                            <Field label="نام و نام خانوادگی" error={errors.name}>
                                <input className="input" value={data.name} onChange={(e) => setData('name', e.target.value)} autoComplete="name" />
                            </Field>
                            <Field label="شماره‌ی همراه" error={errors.phone}>
                                <input className="input" value={data.phone} onChange={(e) => setData('phone', e.target.value)} placeholder="09xxxxxxxxx" inputMode="tel" autoComplete="tel" dir="ltr" />
                            </Field>
                        </div>
                        <div className="grid grid-2-form">
                            <Field label="عنوانِ کلاس یا درس" error={errors.title}>
                                <input className="input" value={data.title} onChange={(e) => setData('title', e.target.value)} placeholder="مثلاً: ریاضیِ پایه‌ی ششم" />
                            </Field>
                            <Field label="آموزشگاه یا سازمان (اختیاری)" error={errors.org}>
                                <input className="input" value={data.org} onChange={(e) => setData('org', e.target.value)} />
                            </Field>
                        </div>
                        <Field label="ظرفیت (تعدادِ شاگردانِ هم‌زمان)" error={errors.capacity}>
                            <div className="sp-chips">
                                {CAPS.filter((c) => c <= maxCapacity).map((c) => (
                                    <button key={c} type="button" className={Number(data.capacity) === c ? 'on' : ''} onClick={() => setData('capacity', c)}>{fa(c)} نفر</button>
                                ))}
                                <input className="input" type="number" min="2" max={maxCapacity} style={{ width: 120 }} aria-label="ظرفیتِ دلخواه"
                                    value={data.capacity} onChange={(e) => setData('capacity', e.target.value)} />
                            </div>
                            <small style={{ color: 'var(--muted)' }}>حداکثر {fa(maxCapacity)} نفر</small>
                        </Field>
                        <Field label="مدتِ اعتبارِ کلاس" error={errors.days}>
                            <div className="sp-chips">
                                {durations.map((d) => (
                                    <button key={d.days} type="button" className={Number(data.days) === d.days ? 'on' : ''} onClick={() => setData('days', d.days)}>{d.label}</button>
                                ))}
                            </div>
                        </Field>
                        <div className="grid grid-2-form">
                            <Field label="تاریخِ شروعِ دلخواه (اختیاری)" error={errors.starts_on}>
                                <JalaliDatePicker value={data.starts_on} onChange={(v) => setData('starts_on', v)} placeholder="مثلاً از امروز" minDate={new Date()} />
                            </Field>
                            <Field label="ایمیل (اختیاری)" error={errors.email}>
                                <input className="input" value={data.email} onChange={(e) => setData('email', e.target.value)} dir="ltr" />
                            </Field>
                        </div>
                        <Field label="توضیح (اختیاری)" error={errors.note}>
                            <textarea className="input" rows="3" value={data.note} onChange={(e) => setData('note', e.target.value)} placeholder="مثلاً: کلاس‌ها هفته‌ای دو جلسه، عصرها" />
                        </Field>
                        {/* فیلدِ تله برای ربات‌ها (آدم‌ها نمی‌بینند) */}
                        <div className="sp-hp" aria-hidden="true">
                            <label>وب‌سایت<input tabIndex={-1} autoComplete="off" value={data.website} onChange={(e) => setData('website', e.target.value)} /></label>
                        </div>
                        <button type="submit" disabled={processing} className="btn" style={{ width: '100%', marginTop: 6 }}>{processing ? '…' : 'ارسالِ درخواست'}</button>
                        <p style={{ textAlign: 'center', marginTop: 10, color: 'var(--muted)', fontSize: 13 }}>
                            ضبطِ کلاس در این نوع کلاس فعال نیست. مدرسه هستید؟ <Link href="/register/school" style={{ color: 'var(--gold-2)', fontWeight: 700 }}>ثبت‌نامِ مدرسه</Link>
                        </p>
                    </form>
                )}
            </div>
        </WebLayout>
    );
}

function Field({ label, error, children }) {
    return (
        <div className="field">
            <label>{label}</label>
            {children}
            {error && <div style={{ color: '#e8505b', fontSize: 12, marginTop: 4 }}>{error}</div>}
        </div>
    );
}
