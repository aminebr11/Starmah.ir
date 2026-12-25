import { useEffect, useRef, useState } from 'react';

/** آیا این بخش در دیدِ کاربر است؟ حرکت‌ها بیرون از دید متوقف می‌شوند تا گوشی و باتری سبک بمانند. */
export default function useOnScreen(margin = '80px') {
    const ref = useRef(null);
    const [on, setOn] = useState(true);
    useEffect(() => {
        if (!ref.current || typeof IntersectionObserver === 'undefined') return undefined;
        const io = new IntersectionObserver(([e]) => setOn(e.isIntersecting), { rootMargin: margin });
        io.observe(ref.current);
        return () => io.disconnect();
    }, [margin]);
    return [ref, on];
}
