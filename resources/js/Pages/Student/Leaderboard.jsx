import { Link, usePage } from '@inertiajs/react';
import ThemedDash from '@/Layouts/ThemedDash';
import { Podium } from '@/Components/Prizes';
import MahooBuddy from '@/Components/MahooBuddy';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/** جمله‌ی مقایسه فقط با هفته‌ی قبلِ خودِ بچه. */
const praise = (now, prev) => {
    if (now > prev && now > 0) return prev > 0 ? `${fa(now - prev)} امتیاز بیشتر از هفته‌ی پیشِ خودت! 👏` : 'هفته‌ات را عالی شروع کردی! 👏';
    if (now > 0) return `تا رسیدن به هفته‌ی پیشِ خودت ${fa(prev - now)} امتیاز مانده؛ می‌توانی! 💪`;
    return 'با یک مأموریتِ کوچک، این هفته را شروع کن 🌱';
};

/** رقابتِ کلاس: سه نفرِ اول روی سکو، و بعد پیشرفتِ خودِ من. */
export default function Leaderboard() {
    const { theme, classroom, leaderboard = [], me = {} } = usePage().props;
    const weeks = (me.weeks || []).map((n) => Math.max(0, n));
    const max = Math.max(1, ...weeks);
    const now = weeks.at(-1) ?? 0; const prev = weeks.at(-2) ?? 0;
    const pct = Math.round(((me.per - me.to_next) / (me.per || 1)) * 100);

    return (
        <ThemedDash title={theme?.narrative?.leaderboard ?? 'رقابتِ کلاس'} active="board">
            <div className="k3-card">
                <div style={{ fontWeight: 900, fontSize: 17, textAlign: 'center', marginBottom: 8 }}>🏆 سه نفرِ اولِ {classroom ? `کلاسِ ${classroom}` : 'کلاس'}</div>
                {leaderboard.length > 0
                    ? <Podium items={leaderboard.map((r) => ({ name: r.name, xp: r.xp, me: r.is_me }))} />
                    : <div style={{ padding: 14, opacity: .85, textAlign: 'center', fontSize: 14 }}>سکو هنوز خالی است؛ با اولین مأموریت شروع می‌شود.</div>}
            </div>

            <div className="k3-card" style={{ marginTop: 14 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
                    <MahooBuddy size={72} mood={now > prev ? 'happy' : 'wave'} celebrate={me.in_top ? 1 : 0} />
                    <div style={{ flex: 1, minWidth: 0 }}>
                        <div style={{ fontWeight: 900, fontSize: 17 }}>پیشرفتِ من</div>
                        <div style={{ fontSize: 14, lineHeight: 1.9 }}>{praise(now, prev)}</div>
                    </div>
                </div>

                <div className="lb-weeks" role="img" aria-label={`امتیازِ شش هفته‌ی اخیر: ${weeks.join('، ')}`}>
                    {weeks.map((v, i) => (
                        <div key={i} className={i === weeks.length - 1 ? 'on' : ''}>
                            <b>{fa(v)}</b><i style={{ height: `${Math.max(6, (v / max) * 74)}px` }} />
                            <span>{i === weeks.length - 1 ? 'این هفته' : i === weeks.length - 2 ? 'هفته‌ی پیش' : `${fa(weeks.length - 1 - i)} هفته پیش`}</span>
                        </div>
                    ))}
                </div>

                <div className="lb-row"><span>⭐ سطحِ {fa(me.level)}</span><span>{fa(me.to_next)} امتیاز تا سطحِ بعد</span></div>
                <div className="lb-bar"><i style={{ width: `${pct}%` }} /></div>

                <div className="lb-row" style={{ marginTop: 14 }}>{me.streak > 0 ? <span>🔥 {fa(me.streak)} روزِ تمرین پشتِ سرِ هم</span> : <span>🔥 امروز می‌تواند روزِ اولِ زنجیره‌ات باشد</span>}{me.best_streak > 0 && <span>رکوردِ خودت: {fa(me.best_streak)}</span>}</div>
                <div style={{ fontSize: 13, opacity: .88, lineHeight: 1.9 }}>جمعه و یک روزِ استراحت در هفته، زنجیره‌ات را نمی‌شکند. 😌</div>
            </div>

            <div style={{ marginTop: 14, textAlign: 'center' }}>
                <Link href="/missions" className="k3-btn" style={{ fontSize: 14.5 }}>🎯 مأموریتِ امروز</Link>
            </div>
        </ThemedDash>
    );
}
