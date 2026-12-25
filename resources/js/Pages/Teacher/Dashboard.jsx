import { usePage, Link, router } from '@inertiajs/react';
import DashLayout, { teacherMenu } from '@/Layouts/DashLayout';
import Icon from '@/Components/Icon';
import openNotice from '@/lib/openNotice';
const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
const ALARM_C = [['#3d7bf0', '#2555c0'], ['#a24cf0', '#6f2fb0'], ['#2bb673', '#1a8a52'], ['#e8862e', '#c06712'], ['#e8505b', '#b0333f']];

export default function Dashboard() {
    const { auth, classrooms = [], totals = {}, announcements = [], alarms = [], smartLab = false, unreadNotices = 0, ui = 'classic', birthdaysToday = [], supervises = 0 } = usePage().props;
    const clay = ui === 'clay';
    // «امروز چه بسازیم؟» — چهار کارِ اصلیِ معلم، فقط در طرحِ خمیرماه
    const makers = [
        { href: route('teacher.studio'), ic: 'game', t: 'بازیِ آموزشی', c: 'gold' },
        { href: '/teacher/missions', ic: 'target', t: 'مأموریتِ روزانه', c: 'sky' },
        ...(smartLab ? [{ href: '/teacher/smart-exams', ic: 'spark', t: 'آزمونِ هوشمند', c: 'pink' }] : []),
        { href: '/teacher/worksheets/create', ic: 'file', t: 'کاربرگ', c: 'mint' },
    ];
    const name = auth?.user?.name || 'معلم عزیز';
    const dismiss = (id) => router.post(route('teacher.dismiss-alarm'), { id }, { preserveScroll: true });

    const cards = [
        { ic: '🏛️', lbl: 'کلاس‌ها', val: totals.classrooms, c: '#fff3d6', href: '/teacher/students' },
        { ic: '🎓', lbl: 'دانش‌آموزان', val: totals.students, c: '#dcebff', href: '/teacher/students' },
        { ic: '📝', lbl: 'تکالیف', val: totals.assignments, c: '#e9e4ff', href: route('teacher.materials') },
        { ic: '⭐', lbl: 'ستاره‌های داده‌شده', val: totals.stars, c: '#d4f5ef', href: route('teacher.discipline') },
    ];

    // ابزارهای معلم — مطابق امکانات وبسایت قبلی + امکانات فعلی
    const tools = [
        { href: route('teacher.points'), ic: '⚡', t: 'مرکزِ امتیاز', d: 'امتیاز به یک نفر، چند نفر، تیم‌ها یا کلِ کلاس', c: '#fff3d6' },
        { href: route('teacher.studio'), ic: '🎮', t: 'استودیوی بازی', d: 'ساخت بازی آموزشی با AI و بانک سؤال', c: '#e9e4ff' },
        { href: route('teacher.gradebook'), ic: '📔', t: 'دفتر نمره', d: 'نمرات و تسلط دانش‌آموزان', c: '#dcebff' },
        { href: route('teacher.discipline'), ic: '⭐', t: 'انضباط', d: 'ثبت ستاره‌ی تشویقی و تذکر', c: '#d4f5ef' },
        { href: route('teacher.schedule'), ic: '🗓️', t: 'برنامه‌ی کلاسی', d: 'تنظیم برنامه‌ی هفتگی درس‌ها', c: '#ffe0ec' },
        { href: route('teacher.materials'), ic: '📚', t: 'محتوای کلاس', d: 'جزوه، پادکست، گالری و تکلیف', c: '#e6f0ff' },
        { href: route('teacher.reports'), ic: '📈', t: 'گزارش‌ها و تحلیل', d: 'عملکرد کلاس و پیشرفت', c: '#e9e4ff' },
        { href: `${route('teacher.materials')}?tab=homework`, ic: '➕', t: 'تکلیفِ جدید', d: 'شرح یا عکس بگذارید؛ بچه‌ها «انجام دادم» می‌زنند', c: '#fff3d6' },
    ];

    return (
        <DashLayout title="پیشخوان معلم" roleLabel="معلم" menu={teacherMenu} active="home"
            actions={<>
                <Link href="/teacher/students?new=1" className="btn btn-sm">➕ دانش‌آموز جدید</Link>
                <Link href={route('teacher.materials')} className="btn btn-ghost btn-sm">➕ مطالب و محتوی</Link>
            </>}>

            {clay && (
                <div className="clay-hello">
                    <img src="/brand/hero-emblem-560.webp" alt="" width="560" height="560" />
                    <div>
                        <h2>سلام {name}!</h2>
                        <p>به پیشخوانِ کلاس خوش آمدی. امروز چه چیزی برای بچه‌ها بسازیم؟</p>
                        <div className="clay-make">
                            {makers.map((m) => (
                                <Link key={m.t} href={m.href} className={`clay-maker ${m.c}`}><Icon name={m.ic} size={30} /><span>{m.t}</span></Link>
                            ))}
                        </div>
                    </div>
                </div>
            )}

            {birthdaysToday.length > 0 && (
                <div className="bd-today-card">
                    <span className="bd-cake" aria-hidden="true">🎂</span>
                    <div>
                        <b>امروز تولدِ {birthdaysToday.map((b) => b.name).join('، ')} است!</b>
                        <div style={{ fontSize: 13, color: 'var(--muted)' }}>با یک لمس از قالب‌های آماده برایش تبریک بفرست.</div>
                    </div>
                    <Link href={route('teacher.birthdays')} className="btn btn-sm">🎁 تبریک بفرست</Link>
                </div>
            )}

            {/* خوش‌آمد */}
            {!clay && <div className="panel" style={{ background: 'linear-gradient(135deg,#16264f,#0a1836)', border: 0, color: '#fff' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 14, flexWrap: 'wrap' }}>
                    <div style={{ fontSize: 40, flex: 'none' }}>👋</div>
                    <div style={{ flex: '1 1 190px', minWidth: 0 }}>
                        <div style={{ fontWeight: 800, fontSize: 20 }}>سلام {name}!</div>
                        <div style={{ color: '#c4d2f0', fontSize: 14 }}>به پیشخوان کلاس خوش آمدی — همه‌ی ابزارهای تدریس این‌جاست.</div>
                    </div>
                </div>
            </div>}

            {supervises > 0 && (
                <Link href={route('teacher.supervise')} className="panel" style={{ display: 'flex', alignItems: 'center', gap: 14, marginTop: 20, borderColor: '#9db4ff', background: 'linear-gradient(135deg,#f2f6ff,#fff)', color: 'var(--ink)' }}>
                    <span style={{ fontSize: 34 }}>🛡️</span>
                    <div style={{ flex: 1 }}>
                        <div style={{ fontWeight: 900 }}>نظارتِ کلاس‌ها — {fa(supervises)} کلاس به شما سپرده شده</div>
                        <div style={{ color: 'var(--muted)', fontSize: 13, marginTop: 2 }}>کلاسِ آنلاینِ زنده، حضور و غیاب، هشدارها و دانش‌آموزانِ همان کلاس‌ها</div>
                    </div>
                    <span className="btn btn-sm">ورود ←</span>
                </Link>
            )}

            {/* آلارمِ پیام‌های ۲۴ ساعت اخیر — با دیدن/حذف از پیشخوان می‌رود */}
            {alarms.length > 0 && (
                <div style={{ marginTop: 20 }}>
                    <div style={{ fontWeight: 800, fontSize: 15, marginBottom: 10, display: 'flex', alignItems: 'center', gap: 8 }}>
                        🔔 اعلان‌ها و پیام‌های تازه (۲۴ ساعتِ اخیر)
                        <span className="tag" style={{ background: '#e8505b', color: '#fff' }}>{fa(alarms.length)}</span>
                    </div>
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill,minmax(280px,1fr))', gap: 12 }}>
                        {alarms.map((a, i) => {
                            const [c1, c2] = ALARM_C[i % ALARM_C.length];
                            return (
                                <div key={a.id} style={{ position: 'relative', borderRadius: 16, padding: '14px 40px 14px 16px', color: '#fff', background: `linear-gradient(135deg,${c1},${c2})`, boxShadow: '0 8px 20px -12px rgba(0,0,0,.5)' }}>
                                    <button onClick={() => dismiss(a.id)} title="دیدم" style={{ position: 'absolute', top: 8, insetInlineEnd: 8, width: 26, height: 26, borderRadius: 8, border: 0, background: 'rgba(255,255,255,.25)', color: '#fff', cursor: 'pointer', fontWeight: 900 }}>✓</button>
                                    <a href={a.href} onClick={(e) => openNotice(a, e)} style={{ color: '#fff', display: 'block' }}>
                                        <div style={{ fontWeight: 800, fontSize: 14.5 }}>{a.icon} {a.title}</div>
                                        {a.body && <div style={{ fontSize: 12.5, opacity: .92, marginTop: 4, lineHeight: 1.9, display: '-webkit-box', WebkitLineClamp: 2, WebkitBoxOrient: 'vertical', overflow: 'hidden' }}>{a.body}</div>}
                                        <div style={{ fontSize: 11, opacity: .8, marginTop: 6 }}>{a.sender ? `از ${a.sender} · ` : ''}{a.date}</div>
                                    </a>
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}

            {/* آمار */}
            <div className="dash-cards" style={{ marginTop: 20 }}>
                {/* هر کارت به صفحه‌ی خودش می‌رود — پیش از این «دانش‌آموزان» فقط عدد بود و لمسش کاری نمی‌کرد */}
                {cards.map((c) => (
                    <Link key={c.lbl} href={c.href} className="dcard dcard-link"><div className="ic" style={{ background: c.c }}>{c.ic}</div>
                        <div className="lbl">{c.lbl}</div><div className="val">{fa(c.val ?? 0)}</div></Link>
                ))}
            </div>

            {/* اعلان‌های دیده‌نشده‌ی قدیمی‌تر — با دیدن یا حذف، از این‌جا هم می‌روند */}
            {announcements.length > 0 && (
                <div className="panel notice-blink" style={{ marginTop: 20, borderColor: 'var(--gold)' }}>
                    <h3>📢 اعلان‌ها و پیام‌های دیده‌نشده
                        {unreadNotices > 0 && <span className="tag" style={{ background: '#e8505b', color: '#fff', marginInlineStart: 8 }}>{fa(unreadNotices)} نخوانده</span>}
                        <Link href="/notices" className="btn btn-ghost btn-sm" style={{ marginInlineStart: 'auto' }}>همه ←</Link>
                    </h3>
                    {announcements.map((a) => (
                        <a key={a.id} href={a.href} onClick={(e) => openNotice(a, e)} style={{ display: 'block', padding: '10px 0', borderBottom: '1px solid var(--line)', color: 'var(--ink)' }}>
                            <div style={{ fontWeight: 800 }}>
                                {a.icon} {a.title}
                                {a.group === 'personal' && <span className="tag" style={{ marginInlineStart: 6, background: '#efe9ff', color: '#4c2fb0', fontSize: 11 }}>شخصی</span>}
                                <span style={{ color: 'var(--muted-2)', fontWeight: 400, fontSize: 12, marginInlineStart: 6 }}>· {a.date}</span>
                            </div>
                            {a.body && <div style={{ color: 'var(--muted)', fontSize: 13.5, whiteSpace: 'pre-wrap', marginTop: 2, overflow: 'hidden', textOverflow: 'ellipsis', display: '-webkit-box', WebkitLineClamp: 2, WebkitBoxOrient: 'vertical' }}>{a.body}</div>}
                        </a>
                    ))}
                </div>
            )}

            {/* ابزارها */}
            <div className="panel" style={{ marginTop: 20 }}>
                <h3>🧰 ابزارهای من</h3>
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(4,1fr)', gap: 14 }} className="tools-grid">
                    {tools.map((t) => (
                        <Link key={t.t} href={t.href} className="tool-card">
                            <div className="tool-ic" style={{ background: t.c }}>{t.ic}</div>
                            <div style={{ fontWeight: 800, color: 'var(--navy-800)' }}>{t.t}</div>
                            <div style={{ color: 'var(--muted)', fontSize: 12.5, marginTop: 2 }}>{t.d}</div>
                        </Link>
                    ))}
                </div>
            </div>

            {/* کلاس‌های من */}
            <div id="class" className="panel" style={{ marginTop: 20 }}>
                <h3>🏫 کلاس‌های من</h3>
                {classrooms.length === 0 && <p style={{ color: 'var(--muted)' }}>هنوز کلاسی نداری.</p>}
                {classrooms.map((c) => (
                    <Link key={c.id} href={route('teacher.classroom', c.id)} style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '14px 0', borderBottom: '1px solid var(--line)', color: 'var(--ink)' }}>
                        <div><div style={{ fontWeight: 800 }}>{c.name}</div><div style={{ color: 'var(--muted)', fontSize: 13 }}>کد: {c.join_code} · {fa(c.students)} دانش‌آموز</div></div>
                        <span style={{ fontSize: 20 }}>‹</span>
                    </Link>
                ))}
            </div>
        </DashLayout>
    );
}
