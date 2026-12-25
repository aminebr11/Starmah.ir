import { useEffect, useState } from 'react';

const BUSY = 'a,button,input,textarea,select,label,summary,[role="button"],[role="tab"],img,video,canvas,table,.lb-bar,.lb-weeks,[role="progressbar"]';

/** آیا زیرِ این مستطیل نوشته، دکمه یا تصویری هست؟ خودِ دکمه‌ی شناور نادیده گرفته می‌شود. */
export function covers(box, skip) {
    const xs = [0.12, 0.5, 0.88]; const seen = new Set();
    for (const fx of xs) for (const fy of xs) {
        const x = box.left + box.width * fx; const y = box.top + box.height * fy;
        const el = document.elementsFromPoint(x, y).find((e) => !skip.contains(e) && !e.closest('.mahoo-say,.mahoo-peek,.mh-timer'));
        if (!el || seen.has(el)) continue;
        seen.add(el);
        const hit = el.closest(BUSY);
        // کارتِ بزرگِ قابلِ لمس هم حساب است، ولی کلِ صفحه نه
        if (hit && hit.offsetHeight < window.innerHeight * 0.7) return true;
        for (const n of el.childNodes) {
            if (n.nodeType !== 3 || !n.data.trim()) continue;
            const r = document.createRange(); r.selectNodeContents(n);
            for (const q of r.getClientRects()) {
                if (q.left < box.right && q.right > box.left && q.top < box.bottom && q.bottom > box.top) return true;
            }
        }
    }
    return false;
}

/**
 * ماهو کنار می‌رود (فقط گوشه‌اش پیداست) وقتی صفحه حرکت می‌کند، کاربر می‌نویسد یا زیرش
 * نوشته و دکمه هست؛ جای خالی که باشد، کامل بیرون می‌آید.
 */
export default function useTuck(ref, off, deps = []) {
    const [tuck, setTuck] = useState(false);
    useEffect(() => {
        if (off) { setTuck(false); return undefined; }
        let t = 0;
        const check = () => {
            const el = ref.current;
            if (!el || document.hidden) return;
            const a = document.activeElement;
            if (a && a.matches?.('input:not([type=checkbox]):not([type=radio]),textarea,select,[contenteditable="true"]')) { setTuck(true); return; }
            // جای کاملِ دکمه بدونِ جابه‌جاییِ CSS
            const w = el.offsetWidth; const h = el.offsetHeight;
            setTuck(covers({ left: el.offsetLeft, top: el.offsetTop, width: w, height: h, right: el.offsetLeft + w, bottom: el.offsetTop + h }, el));
        };
        const later = (ms = 260) => { clearTimeout(t); t = setTimeout(check, ms); };
        const moving = () => { setTuck(true); later(420); };
        const soon = () => later();
        later(700);
        const beat = setInterval(check, 2500);
        window.addEventListener('scroll', moving, { passive: true, capture: true });
        window.addEventListener('resize', soon);
        document.addEventListener('focusin', soon);
        document.addEventListener('focusout', soon);
        return () => {
            clearTimeout(t); clearInterval(beat);
            window.removeEventListener('scroll', moving, { capture: true });
            window.removeEventListener('resize', soon);
            document.removeEventListener('focusin', soon);
            document.removeEventListener('focusout', soon);
        };
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [off, ...deps]);
    return tuck;
}
