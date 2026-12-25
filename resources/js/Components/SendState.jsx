import { useEffect, useRef, useState } from 'react';
import axios from 'axios';

/**
 * فرستادنِ نتیجه‌ی بازی/آزمون: تا سرور تأیید نکرده «ثبت شد» گفته نمی‌شود.
 * اینترنتِ قطع → هر ۵ ثانیه خودش دوباره می‌فرستد؛ جواب‌ها در همین صفحه می‌مانند.
 */
export function useSendResult() {
    const [state, setState] = useState('idle');   // idle | sending | offline | failed | saved
    const alive = useRef(true);
    const timer = useRef(null);
    useEffect(() => { alive.current = true; return () => { alive.current = false; clearTimeout(timer.current); }; }, []);
    const send = (url, data, onOk) => {
        const go = () => {
            if (!alive.current) return;
            axios.post(url, data, { timeout: 25000 })
                .then((r) => { if (alive.current) { setState('saved'); onOk?.(r.data); } })
                .catch((e) => {
                    if (!alive.current) return;
                    const st = e.response?.status;
                    if (st && st < 500 && st !== 429 && st !== 408) { setState('failed'); return; }
                    setState('offline');
                    timer.current = setTimeout(go, 5000);
                });
        };
        setState('sending');
        go();
    };
    return { state, send };
}

/** پیامِ وضعیتِ ارسال (وقتی ثبت شد چیزی نشان نمی‌دهد). */
export default function SendState({ state, style }) {
    if (state === 'idle' || state === 'saved') return null;
    return (
        <div role="status" style={{ marginTop: 12, borderRadius: 14, padding: '12px 14px', fontSize: 14, fontWeight: 700, lineHeight: 2, background: 'rgba(0,0,0,.28)', color: '#fff', ...style }}>
            {state === 'sending' && '⏳ داریم نتیجه‌ات را ثبت می‌کنیم…'}
            {state === 'offline' && '📶 اینترنت قطع است. نگران نباش؛ جواب‌هایت مانده و تا وصل شود خودمان دوباره می‌فرستیم. این صفحه را نبند.'}
            {state === 'failed' && <>نتیجه ثبت نشد؛ شاید مدتِ زیادی صفحه باز مانده باشد. به معلمت بگو یا <a href={window.location.href} style={{ color: '#ffd27a' }}>از نو شروع کن</a>.</>}
        </div>
    );
}
