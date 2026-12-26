import { useState } from 'react';
import { usePage } from '@inertiajs/react';
import DashLayout, { teacherMenu } from '@/Layouts/DashLayout';
import InboxTabs from '@/Components/Inbox/Tabs';
import SmsComposer from '@/Components/SmsComposer';
import StudentSmsAccess from '@/Components/StudentSmsAccess';
import { LogTable } from '@/Pages/Admin/Sms';
import { QuotaCards } from '@/Pages/SchoolAdmin/Sms';

const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/** پیامکِ معلم — فقط دانش‌آموزانِ کلاس‌های خودش و اولیای آن‌ها. */
export default function Sms() {
    const { can = {}, classrooms = [], students = [], quota = {}, log = [], events = {}, schoolEvents = {}, flash, errors = {} } = usePage().props;
    const [tab, setTab] = useState('send');
    const banner = typeof flash?.flash === 'string' ? flash.flash : flash?.flash?.message;

    return (
        <DashLayout title="پیام‌ها" roleLabel="معلم" menu={teacherMenu} active="messages">
            <InboxTabs active="sms" />
            {banner && <div className="panel" style={{ borderColor: 'var(--gold)', background: '#fff8e8' }}><b>{banner}</b></div>}
            {errors.message && <div className="panel" style={{ borderColor: '#f5b5ba', background: '#fdecee' }}><b style={{ color: '#b0333f' }}>{errors.message}</b></div>}

            <QuotaCards quota={quota} can={can} />

            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', margin: '14px 0' }}>
                {[
                    { v: 'send', t: '📤 ارسالِ پیامک' },
                    { v: 'access', t: `🎚️ دسترسیِ دانش‌آموزان (${fa(students.length)})` },
                    { v: 'log', t: `📜 سابقه‌ی من (${fa(log.length)})` },
                ].map((t) => (
                    <button key={t.v} onClick={() => setTab(t.v)} className={`tag ${tab === t.v ? 'tag-warn' : 'tag-info'}`}
                        style={{ cursor: 'pointer', border: 0, fontFamily: 'inherit', padding: '9px 16px', fontSize: 13 }}>{t.t}</button>
                ))}
            </div>

            {tab === 'send' && (
                <SmsComposer sendRoute={route('teacher.sms.send')} classrooms={classrooms}
                    students={students} can={can} quota={quota} />
            )}
            {tab === 'access' && (
                <StudentSmsAccess students={students} events={events} schoolEvents={schoolEvents}
                    saveRoute={(id) => route('teacher.sms.student', id)} />
            )}
            {tab === 'log' && <LogTable log={log} />}
        </DashLayout>
    );
}
