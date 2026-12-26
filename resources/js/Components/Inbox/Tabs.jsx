import { Link, usePage } from '@inertiajs/react';
import '@/../css/inbox.css';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/** زبانه‌های «پیام‌ها» — روی گفت‌وگوها، اطلاعیه‌ها و پیامک یکی است تا همه یک‌جا دیده شوند. */
export default function InboxTabs({ active = 'chat' }) {
    const { auth, unreadMessages = 0 } = usePage().props;
    const roles = auth?.roles ?? [];
    const teacher = roles.includes('teacher');
    const manager = !teacher && roles.includes('school_admin');
    if (!teacher && !manager) return null;
    const tabs = [
        ['chat', '💬 گفت‌وگوها', '/messages'],
        ['group', '📨 پیامِ گروهی', '/messages?tab=group'],
        manager && ['ann', '📢 اطلاعیه‌ها', '/school/announcements'],
        ['sms', '📩 پیامک', manager ? '/school/sms' : '/teacher/sms'],
        manager && ['stats', '📊 آمارِ معلم‌ها', '/messages?tab=stats'],
    ].filter(Boolean);

    return (
        <nav className="ib-tabs" aria-label="بخش‌های پیام">
            {tabs.map(([k, t, href]) => (
                <Link key={k} href={href} className={active === k ? 'on' : ''} aria-current={active === k ? 'page' : undefined}>
                    {t}{k === 'chat' && unreadMessages > 0 && <i>{fa(unreadMessages)}</i>}
                </Link>
            ))}
        </nav>
    );
}
