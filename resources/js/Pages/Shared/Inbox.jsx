import { usePage } from '@inertiajs/react';
import DashLayout, { teacherMenu, schoolMenu, parentMenu, adminMenu } from '@/Layouts/DashLayout';
import ThemedDash from '@/Layouts/ThemedDash';
import InboxTabs from '@/Components/Inbox/Tabs';
import InboxBox from '@/Components/Inbox/Box';
import Group from '@/Components/Inbox/Group';
import Stats from '@/Components/Inbox/Stats';

/** «پیام‌ها» — همه‌ی گفت‌وگوها، پیامِ گروهی و آمار؛ اطلاعیه و پیامک در زبانه‌های کناری. */
export default function Inbox() {
    const page = usePage();
    const { auth, flash } = page.props;
    const roles = auth?.roles ?? [];
    const teacher = roles.includes('teacher');
    const manager = !teacher && roles.includes('school_admin');
    const want = new URLSearchParams(page.url.split('?')[1] || '').get('tab');
    const tab = (want === 'group' && (teacher || manager)) || (want === 'stats' && manager) ? want : 'chat';
    const banner = typeof flash?.flash === 'string' ? flash.flash : flash?.flash?.message;
    const body = (
        <>
            <InboxTabs active={tab} />
            {banner && <div className="ib-ok" role="status">{banner}</div>}
            {tab === 'group' ? <Group /> : tab === 'stats' ? <Stats /> : <InboxBox />}
        </>
    );
    const [role, menu] = teacher ? ['معلم', teacherMenu] : manager ? ['مدیر مدرسه', schoolMenu] : roles.includes('super_admin') ? ['ادمین کل', adminMenu] : roles.includes('parent') ? ['والد', parentMenu] : [];

    return menu ? <DashLayout title="پیام‌ها" roleLabel={role} menu={menu} active="messages">{body}</DashLayout>
        : <ThemedDash title="پیام به معلم" active="messages">{body}</ThemedDash>;
}
