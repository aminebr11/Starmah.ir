import { Head, Link, useForm, usePage } from '@inertiajs/react';

/** «کدام فرزند؟» — وقتی خواهر و برادر یک شماره و یک رمز دارند. */
export default function ChooseAccount() {
    const { accounts = [], errors = {} } = usePage().props;
    const { post, processing, transform } = useForm({});
    const pick = (id) => { transform(() => ({ id })); post(route('login.which')); };

    return (
        <div dir="rtl" style={{ minHeight: '100vh', display: 'grid', placeItems: 'center', padding: 20, background: 'radial-gradient(circle at 80% 10%,#16264f,#0a1733)' }}>
            <Head title="کدام حساب؟" />
            <div className="card" style={{ width: '100%', maxWidth: 440, background: '#fff', padding: 26 }}>
                <h1 className="auth-h" style={{ margin: '0 0 6px' }}>سلام! کدام‌تان هستید؟ 👋</h1>
                <p className="auth-sub" style={{ margin: '0 0 18px' }}>این شماره چند حساب دارد؛ روی اسمِ خودت بزن.</p>
                {errors.id && <div style={{ color: '#c9353f', fontSize: 14, marginBottom: 10 }}>{errors.id}</div>}
                <div style={{ display: 'grid', gap: 10 }}>
                    {accounts.map((a) => (
                        <button key={a.id} type="button" disabled={processing} onClick={() => pick(a.id)}
                            style={{ display: 'flex', alignItems: 'center', gap: 14, width: '100%', minHeight: 72, padding: '10px 14px', borderRadius: 18, border: '2px solid #dfe5f3', background: '#f7f9ff', cursor: 'pointer', fontFamily: 'inherit', textAlign: 'start', color: '#16264f' }}>
                            {a.avatar
                                ? <img src={a.avatar} alt="" width="48" height="48" style={{ borderRadius: '50%', objectFit: 'cover', flex: 'none' }} />
                                : <span aria-hidden="true" style={{ width: 48, height: 48, borderRadius: '50%', background: '#ffe7a8', display: 'grid', placeItems: 'center', fontSize: 24, flex: 'none' }}>⭐</span>}
                            <span style={{ flex: 1, minWidth: 0 }}>
                                <b style={{ display: 'block', fontSize: 17 }}>{a.name}</b>
                                <small style={{ fontSize: 13, color: '#55607c' }}>{a.sub}</small>
                            </span>
                            <span aria-hidden="true" style={{ fontSize: 20 }}>←</span>
                        </button>
                    ))}
                </div>
                <div style={{ textAlign: 'center', marginTop: 18 }}><Link href={route('login')} className="link-gold">بازگشت به ورود</Link></div>
            </div>
        </div>
    );
}
