import { useEffect, useRef } from 'react';

export const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
export const DATA = ['thread', 'inbox', 'unreadMessages', 'unreadNotices', 'notifications', 'flash', 'errors'];
export const plain = (s) => String(s || '').toLowerCase().replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/آ/g, 'ا').replace(/[\s\u200c]+/g, ' ').trim();

const TOPIC_ICON = { study: '📘', behavior: '🌱', absence: '🗓️', praise: '🌟', office: '🗂️', other: '💬' };

/** متن‌های آماده: شروعِ سریع، بعد هر طور بخواهند عوضش می‌کنند. */
const READY = {
    study: [['پیگیریِ تکلیف', 'سلام و وقت‌به‌خیر. لطفاً تکلیفِ این هفته را با فرزندتان مرور کنید و اگر جایی سخت بود همین‌جا بنویسید تا کمک کنم.']],
    praise: [['تشویق', 'سلام. این هفته تلاشِ فرزندتان در کلاس خیلی خوب بود. لطفاً شما هم در خانه تشویقش کنید 🌟']],
    absence: [['پیگیریِ غیبت', 'سلام. امروز فرزندتان در کلاس حاضر نبود. امیدواریم حالش خوب باشد؛ اگر لازم است، علت را همین‌جا بنویسید.']],
    office: [['دعوت به جلسه', 'سلام. لطفاً برای گفت‌وگو درباره‌ی وضعیتِ درسیِ فرزندتان یک روز به مدرسه تشریف بیاورید. چه روز و ساعتی برایتان مناسب است؟']],
    behavior: [['گفت‌وگو درباره‌ی رفتار', 'سلام. دوست دارم درباره‌ی رفتارِ این روزهای فرزندتان در کلاس با شما هم‌فکری کنم. چه زمانی فرصت دارید؟']],
};

export function Topic({ k, topics }) {
    return k && topics?.[k] ? <span className={`ib-topic t-${k}`}>{TOPIC_ICON[k]} {topics[k]}</span> : null;
}

export function TopicPick({ value, onChange, topics, all = false }) {
    return (
        <div className="ib-topics" role="group" aria-label="موضوع">
            {all && <button type="button" className={!value ? 'on' : ''} onClick={() => onChange('')}>همه‌ی موضوع‌ها</button>}
            {Object.entries(topics || {}).map(([k, t]) => (
                <button type="button" key={k} aria-pressed={value === k} className={value === k ? `on t-${k}` : ''} onClick={() => onChange(value === k ? '' : k)}>{TOPIC_ICON[k]} {t}</button>
            ))}
        </div>
    );
}

export function ReadyTexts({ onPick, topic }) {
    const list = Object.entries(READY).filter(([k]) => !topic || k === topic).flatMap(([k, v]) => v.map(([t, b]) => [k, t, b]));
    return list.length === 0 ? null : (
        <div className="ib-ready">
            <span>متنِ آماده:</span>
            {list.map(([k, t, b]) => <button type="button" key={t} onClick={() => onPick(b, k)}>{t}</button>)}
        </div>
    );
}

/** جعبه‌ی نوشتن که با متن قد می‌کشد. */
export function GrowText({ value, onChange, max = 160, ...rest }) {
    const ref = useRef(null);
    useEffect(() => {
        const e = ref.current;
        if (!e) return;
        e.style.height = 'auto';
        e.style.height = `${Math.min(max, e.scrollHeight + 2)}px`;
    }, [value, max]);
    return <textarea ref={ref} rows={1} value={value} onChange={(e) => onChange(e.target.value)} maxLength={3000} {...rest} />;
}
