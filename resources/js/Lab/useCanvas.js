import { useCallback, useEffect, useRef } from 'react';
import useOnScreen from '@/lib/useOnScreen';

/**
 * بومِ تیز با حلقه‌ی انیمیشنِ کم‌مصرف: وقتی چیزی نمی‌جنبد، صفحه پنهان است یا بوم بیرون از دید است، هیچ کاری نمی‌کند.
 * draw(ctx, w, h, dt) اگر true برگرداند یعنی حرکت ادامه دارد.
 */
export default function useCanvas(draw, ratio = 1) {
    const cv = useRef(null); const raf = useRef(0); const last = useRef(0);
    const fn = useRef(draw); fn.current = draw;
    const [box, seen] = useOnScreen('0px'); const see = useRef(seen); see.current = seen;

    const paint = useCallback((ts) => {
        raf.current = 0;
        const c = cv.current;
        if (!c) return;
        const w = c.clientWidth; const h = Math.round(w * ratio); const d = Math.min(2, window.devicePixelRatio || 1);
        if (!w) return;
        if (c.width !== Math.round(w * d) || c.height !== Math.round(h * d)) { c.width = Math.round(w * d); c.height = Math.round(h * d); c.style.height = `${h}px`; }
        const x = c.getContext('2d'); x.setTransform(d, 0, 0, d, 0, 0); x.clearRect(0, 0, w, h);
        const dt = last.current ? Math.min(60, ts - last.current) : 16; last.current = ts;
        const more = fn.current(x, w, h, dt);
        if (more && see.current && !document.hidden) raf.current = requestAnimationFrame(paint); else last.current = 0;
    }, [ratio]);
    const redraw = useCallback(() => { if (!raf.current) raf.current = requestAnimationFrame(paint); }, [paint]);

    useEffect(() => { redraw(); });
    useEffect(() => {
        const vis = () => { if (!document.hidden) redraw(); };
        window.addEventListener('resize', redraw); document.addEventListener('visibilitychange', vis);
        return () => { cancelAnimationFrame(raf.current); raf.current = 0; window.removeEventListener('resize', redraw); document.removeEventListener('visibilitychange', vis); };
    }, [redraw]);
    return { cv, box, redraw };
}
