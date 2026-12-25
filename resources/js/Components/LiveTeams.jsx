const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/** «آرام»: سهمِ تیم‌ها، بدونِ رتبه و مدال. */
export default function LiveTeams({ rows, big }) {
    if (!rows?.length) return null;
    return (
        <div className={`lv-teams ${big ? 'big' : ''}`}>
            {rows.map((t) => (
                <div key={t.id} className={t.mine ? 'mine' : ''}>
                    <span>{t.emoji} {t.name}{t.mine ? ' (تیمِ تو)' : ''}</span>
                    <i><em style={{ width: `${t.percent}%` }} /></i>
                    <b>{fa(t.percent)}٪</b>
                </div>
            ))}
        </div>
    );
}
