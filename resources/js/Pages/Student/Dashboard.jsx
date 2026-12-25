import { Link, router, usePage } from '@inertiajs/react';
import ThemedDash from '@/Layouts/ThemedDash';
import TeamHeader from '@/Components/TeamHeader';
import TodayCard from '@/Components/TodayCard';
import IslandMap from '@/Components/IslandMap';
import openNotice from '@/lib/openNotice';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/** مرحله‌بندی: امتیازِ هر مرحله را معلم تنظیم می‌کند (پیش‌فرض ۱۵۰) */
const levelOf = (xp, step) => Math.floor((xp ?? 0) / step) + 1;
const levelProgress = (xp, step) => ((xp ?? 0) % step) / step;

export default function Dashboard() {
    const { auth, theme, me = {}, groups = [], today = null, islands = [], cheers = [], dashNotices = [], unreadNotices = 0, levelXp = 150, levelNames = [], a11y = null } = usePage().props;
    const w = (k, d = '') => theme?.narrative?.[k] ?? d;
    const skin = theme?.skin ?? {};

    const LEVEL_XP = Number(levelXp) > 0 ? Number(levelXp) : 150;
    const xp = Number(me.xp) || 0;
    const level = levelOf(xp, LEVEL_XP);
    const prog = levelProgress(xp, LEVEL_XP);
    const ringProg = Math.max(0, Math.min(1, prog || 0)); // کلمپ‌شده و بدون NaN
    const toNext = LEVEL_XP - (xp % LEVEL_XP);
    const levelName = levelNames[level - 1] || `${w('level', 'مرحله')} ${fa(level)}`;

    const maxTotal = Math.max(1, ...groups.map((g) => g.total));
    const top3 = groups.slice(0, 3);
    // چیدمان سکو: دوم | اول | سوم
    const podiumOrder = [top3[1], top3[0], top3[2]].filter(Boolean);
    const podiumClass = { 0: 'p2', 1: 'p1', 2: 'p3' };
    const myTeam = groups.find((g) => g.mine);

    // کاشی‌های اکشن — رنگ اختصاصی هر کاشی
    const smartLab = usePage().props.smartLab;
    const tiles = [
        { href: '/missions', em: '🎯', label: 'مأموریت روزانه', t1: skin.p1, t2: skin.p2 },
        { href: '/game-world', em: '🎮', label: 'دنیای بازی‌ها', t1: '#e8505b', t2: '#b0333f' },
        ...(smartLab ? [{ href: '/student/smart-exams', em: '🧠', label: 'آزمون هوشمند', t1: '#7c5cf0', t2: '#4c2fb0' }] : []),
        { href: '/review', em: '🔁', label: 'مرورِ اشتباه‌ها', t1: '#ff7a45', t2: '#c8432c' },
        { href: '/report', em: '📊', label: 'کارنامه‌ی من', t1: '#18a97c', t2: '#0d6b4e' },
    ];

    // کارت‌های کلاس من (موارد انضباطی، فعالیت‌ها، محتوا، تکالیف، گزارش‌ها)
    const cards = [
        { href: '/my-discipline', em: '⭐', label: 'موارد انضباطی', sub: 'تشویق‌ها و تذکرها', t1: '#f5b53f', t2: '#d98f0f' },
        { href: '/my-activities', em: '🎁', label: 'فعالیت‌ها و امتیازها', sub: 'تاریخچه‌ی امتیازها', t1: '#2bb673', t2: '#1a8a52' },
        { href: '/class-content', em: '📚', label: 'محتوای کلاس', sub: 'جزوه، پادکست، گالری', t1: '#3d7bf0', t2: '#2555c0' },
        { href: '/class-content?tab=homework', em: '📝', label: 'تکالیف و کاربرگ', sub: 'کارهای در پیش', t1: '#a24cf0', t2: '#6f2fb0' },
    ];

    return (
        <ThemedDash title="خانه" active="home">
            <div className="kd-hi">
                <div className="kd-face" aria-hidden="true">{skin.character ?? skin.mascot ?? theme?.emoji}</div>
                <div className="kd-hi-t">
                    <b>سلام {String(auth?.user?.name ?? '').split(' ')[0]} 👋</b>
                    <span>{levelName} · {fa(xp)} {w('xp_unit', 'امتیاز')}</span>
                    <div className="kd-lv" title={`${fa(toNext)} تا ${w('level', 'مرحله')} ${fa(level + 1)}`}><i style={{ '--v': `${Math.round(ringProg * 100)}%` }} />{fa(toNext)} تا بعدی</div>
                </div>
            </div>

            {cheers.length > 0 && (
                <div className="cheer" role="status">
                    <span className="em" aria-hidden="true">{cheers[0].emoji}</span>
                    <div><small>آفرینِ خانواده 💛</small>{cheers.map((c) => <span key={c.id} style={{ display: 'block' }}>{c.text}</span>)}</div>
                    <button type="button" onClick={() => router.post(route('family.cheer.seen'), {}, { preserveScroll: true })}>دیدم 😍</button>
                </div>
            )}

            <TodayCard today={today} readAloud={a11y?.readAloud !== false} />

            <IslandMap list={islands} celebrate={cheers.length} />

            {/* ===== کاشی‌های اکشن ===== */}
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(150px,1fr))', gap: 12, marginTop: 16 }}>
                {tiles.map((t) => (
                    <Link key={t.href} href={t.href} className="k3-tile" style={{ '--tile': t.t1, '--tile2': t.t2 }}>
                        <span className="shine" />
                        <span className="em">{t.em}</span>
                        {t.label}
                    </Link>
                ))}
            </div>

            {/* ===== کارت‌های کلاس من ===== */}
            <div style={{ marginTop: 20 }}>
                <SectionTitle>🧩 کارت‌های کلاس من</SectionTitle>
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit,minmax(160px,1fr))', gap: 12 }}>
                    {cards.map((c) => (
                        <Link key={c.href} href={c.href} className="k3-homecard" style={{ '--c1': c.t1, '--c2': c.t2 }}>
                            <span className="hc-em">{c.em}</span>
                            <span className="hc-lbl">{c.label}</span>
                            <span className="hc-sub">{c.sub}</span>
                        </Link>
                    ))}
                </div>
            </div>

            {/* ===== اعلان‌ها (قالب‌های رنگیِ متنوع + لیبل چشمک‌زنِ جدید) ===== */}
            {dashNotices.length > 0 && (
                <div className="k3-card notice-blink" style={{ marginTop: 16 }}>
                    <div style={{ display: 'flex', alignItems: 'center', marginBottom: 12 }}>
                        <div style={{ fontWeight: 900, fontSize: 16 }}>🔔 اعلان‌ها و پیام‌های تازه
                            {unreadNotices > 0 && <span className="new-badge" style={{ marginInlineStart: 8 }}>{fa(unreadNotices)} جدید ✨</span>}
                        </div>
                        <Link href="/notices" style={{ marginInlineStart: 'auto', color: 'var(--acc)', fontWeight: 800, fontSize: 13 }}>همه ←</Link>
                    </div>
                    <div style={{ display: 'grid', gap: 10 }}>
                        {dashNotices.map((n, i) => (
                            <a key={n.id} href={n.href} onClick={(e) => openNotice(n, e)} className={`notice-tpl nt-c${i % 6}`} style={{ display: 'block' }}>
                                <div className="nt-title">
                                    <span style={{ marginInlineEnd: 6 }}>{n.icon}</span>{n.title}
                                    <span className="new-badge" style={{ marginInlineStart: 8, background: 'rgba(255,255,255,.28)' }}>جدید</span>
                                </div>
                                {n.body && <div className="nt-body" style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{n.body}</div>}
                                <div className="nt-meta">🕐 {n.date}</div>
                            </a>
                        ))}
                    </div>
                </div>
            )}

            {/* ===== تیمِ من ===== */}
            <div style={{ marginTop: 20 }}><TeamHeader /></div>
            <div style={{ marginTop: 14 }}>
                {/* رقابت تیم‌ها + سکو */}
                <div className="k3-card">
                    <SectionTitle>🏆 {w('leaderboard', 'رقابت تیم‌ها')}</SectionTitle>
                    {top3.length > 0 && (
                        <div className="podium">
                            {podiumOrder.map((g, i) => {
                                const rank = groups.indexOf(g) + 1;
                                return (
                                    <div key={g.name} className={`pcol ${podiumClass[i]}`}>
                                        <span className="pchar" style={{ animationDelay: `${-i}s` }}>{g.emoji}</span>
                                        <span className="pname">{g.name}</span>
                                        <span className="pxp">{fa(g.total)} {w('xp_unit', '')}</span>
                                        <div className="pblock" style={{ '--pc': g.color }}>
                                            <span className="prank">{rank === 1 ? '👑' : fa(rank)}</span>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                    <div style={{ display: 'grid', gap: 8, marginTop: 14 }}>
                        {groups.map((g, i) => (
                            <div key={i} className={`k3-teambar ${g.mine ? 'mine' : ''}`}>
                                <div className="tico" style={{ background: g.color }}>{g.emoji}</div>
                                <div style={{ flex: 1, minWidth: 0 }}>
                                    <div style={{ fontWeight: 800, fontSize: 13.5, display: 'flex', gap: 6, alignItems: 'center' }}>
                                        <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{g.name}</span>
                                        {g.mine && <span style={{ fontSize: 12, color: 'var(--acc)', flex: 'none' }}>★ تیم تو</span>}
                                    </div>
                                    <div className="tbar"><i style={{ width: `${(g.total / maxTotal) * 100}%`, background: g.color }} /></div>
                                </div>
                                <div style={{ textAlign: 'center', flex: 'none' }}>
                                    <div style={{ fontWeight: 800, color: 'var(--acc)', fontSize: 14 }}>{fa(g.total)}</div>
                                    <div style={{ fontSize: 12, opacity: .75 }}>{fa(g.count)} نفر</div>
                                </div>
                            </div>
                        ))}
                        {groups.length === 0 && <span style={{ opacity: .7, fontSize: 13 }}>هنوز رقابتی شکل نگرفته.</span>}
                    </div>

                    {/* نفرات برتر تیم من */}
                    {myTeam && (
                        <>
                            <SectionTitle style={{ marginTop: 18 }}>⭐ ستاره‌های تیم تو</SectionTitle>
                            <div style={{ display: 'grid', gap: 6 }}>
                                {myTeam.top.map((m, i) => (
                                    <div key={i} style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '7px 10px', borderRadius: 13, background: m.me ? 'rgba(255,255,255,.09)' : 'transparent', border: m.me ? '1px solid var(--acc)' : '1px solid transparent' }}>
                                        <span className={`k3-medal ${i < 3 ? `m${i + 1}` : ''}`}>{fa(i + 1)}</span>
                                        <span style={{ flex: 1, fontWeight: m.me ? 900 : 600, fontSize: 14 }}>{m.me ? `تو (${m.name})` : m.name}</span>
                                        <b style={{ color: 'var(--acc)' }}>{fa(m.xp)}</b>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </div>

            </div>
        </ThemedDash>
    );
}

function SectionTitle({ children, style = {} }) {
    return (
        <div style={{ display: 'flex', alignItems: 'center', gap: 8, margin: '2px 2px 12px', fontWeight: 900, fontSize: 16, color: '#fff', ...style }}>
            <span style={{ width: 5, height: 18, borderRadius: 6, background: 'linear-gradient(var(--p1),var(--acc))', boxShadow: '0 0 8px var(--acc)' }} />
            {children}
        </div>
    );
}
