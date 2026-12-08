/**
 * آیکون‌های خطیِ یکدستِ کلاسِ آنلاین (۲۴×۲۴، خطِ ۲px، گوشه‌ی گرد). رنگ از دکمه می‌آید (currentColor):
 * سبز یعنی باز/روشن، قرمز یعنی بسته/خاموش. نسخه‌ی «Off» همان آیکون با یک خطِ مورب است.
 */
const P = {
    lock: <><rect x="4.5" y="10.5" width="15" height="10" rx="2.5" /><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3" /><path d="M12 14.5v2.5" /></>,
    unlock: <><rect x="4.5" y="10.5" width="15" height="10" rx="2.5" /><path d="M8 10.5V7.5a4 4 0 0 1 7.6-1.7" /><path d="M12 14.5v2.5" /></>,
    door: <><path d="M5 21V4.5A1.5 1.5 0 0 1 6.5 3h8A1.5 1.5 0 0 1 16 4.5V21" /><path d="M3 21h18" /><path d="M16 7h2.5A1.5 1.5 0 0 1 20 8.5V21" /><circle cx="12.5" cy="12.5" r=".9" fill="currentColor" /></>,
    chat: <><path d="M20 12.5a7.5 7.5 0 0 1-11 6.6L4 20.5l1.4-4.6A7.5 7.5 0 1 1 20 12.5Z" /><path d="M9 11h6M9 14h4" /></>,
    mic: <><rect x="9" y="3" width="6" height="11" rx="3" /><path d="M5.5 11a6.5 6.5 0 0 0 13 0" /><path d="M12 17.5V21M9 21h6" /></>,
    cam: <><rect x="3" y="6.5" width="13" height="11" rx="2.5" /><path d="m16 10.5 5-3v9l-5-3" /></>,
    hand: <><path d="M8 12.5V5.5a1.5 1.5 0 0 1 3 0v6" /><path d="M11 11V4a1.5 1.5 0 0 1 3 0v7" /><path d="M14 11V5.5a1.5 1.5 0 0 1 3 0V13" /><path d="M8 12.5 6.6 11a1.6 1.6 0 0 0-2.4 2.1L7.5 18A6 6 0 0 0 12.4 21h.6a5 5 0 0 0 5-5v-3" /></>,
    smile: <><circle cx="12" cy="12" r="8.5" /><path d="M8.5 14a4.2 4.2 0 0 0 7 0" /><path d="M9 9.5h.01M15 9.5h.01" strokeWidth="2.6" /></>,
    speaker: <><path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4z" /><path d="M15.5 9a4 4 0 0 1 0 6M18 6.5a7.5 7.5 0 0 1 0 11" /></>,
    speakerOff: <><path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4z" /><path d="m16 9.5 5 5M21 9.5l-5 5" /></>,
    screen: <><rect x="2.5" y="4" width="19" height="12.5" rx="2" /><path d="M8 20.5h8M12 16.5v4" /></>,
    rec: <><circle cx="12" cy="12" r="8.5" /><circle cx="12" cy="12" r="4" fill="currentColor" /></>,
    film: <><rect x="3" y="4" width="18" height="16" rx="2.5" /><path d="M7.5 4v16M16.5 4v16M3 9h4.5M3 15h4.5M16.5 9H21M16.5 15H21" /></>,
    users: <><circle cx="9" cy="8" r="3.5" /><path d="M2.5 20a6.5 6.5 0 0 1 13 0" /><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.2a6.5 6.5 0 0 1 3.5 5.8" /></>,
    down: <><path d="M12 4v15M6 13l6 6 6-6" /></>,
    ban: <><circle cx="12" cy="12" r="8.5" /><path d="m6 6 12 12" /></>,
};
const SLASH = <path d="M3.5 3.5 20.5 20.5" />;

/** <Ic n="mic" off />: آیکونِ خطی؛ off=خطِ مورب روی آن (مگر نسخه‌ی خاموشِ جدا داشته باشد). */
export function Ic({ n, off = false, size = 22, className = '' }) {
    const own = off && P[`${n}Off`];
    return (
        <svg className={`oc-ic ${className}`} width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor"
            strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false">
            {own || P[n]}
            {off && !own && SLASH}
        </svg>
    );
}
