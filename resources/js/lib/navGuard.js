/**
 * منوی پایینِ موبایل هیچ‌وقت جلوی «ذخیره»، «ثبت» و «تأیید» را نمی‌گیرد — یک‌جا برای همه‌ی صفحه‌ها:
 *   ۱) زیرِ منو دکمه‌ی ثبت یا یک پنجره‌ی بازشو باشد، یا کاربر در حالِ نوشتن باشد → منو کنار می‌رود.
 *   ۲) رو به پایین می‌روید → منو کنار می‌رود تا دکمه‌های فهرست هم آزاد باشند؛ کمی بالا بیایید یا به ته برسید → برمی‌گردد.
 *   ۳) فرمی باز شود که دکمه‌اش پایین‌تر از دید است → صفحه خودش تا دکمه‌ی همان فرم جلو می‌رود.
 * html.has-bn یعنی منو در این صفحه هست (فاصله‌ی نوارهای چسبان از --bn می‌آید)؛ html.bn-away یعنی فعلاً کنار رفته.
 */
const NAV = '.cd-bnav,.bottom-nav';
const FLOAT = '.cd-bnav,.bottom-nav,.assistant-fab,.assistant-panel,.mahoo-say,.mahoo-peek,.mh-timer';
const SAVE = /ذخیره|ثبت|تأیید|تایید|ارسال|بفرست|روزرسانی|اعمال|پرداخت|انتشار|منتشر|ساخت|بساز|ایجاد|افزودن|اضافه|انصراف|لغو|ادامه|بعدی|گامِ بعد|پایان|دادن/;
const TYPING = 'textarea,[contenteditable="true"],input:not([type=checkbox]):not([type=radio]):not([type=button]):not([type=submit]):not([type=range]):not([type=file]):not([type=color])';

const root = () => document.documentElement;
const shown = (e) => e.offsetWidth > 0 && e.offsetHeight > 0;
const findNav = () => [...document.querySelectorAll(NAV)].find(shown);
const label = (b) => b.innerText || b.value || b.getAttribute('aria-label') || b.title || '';
// دکمه‌ی بدونِ type هم «submit» خوانده می‌شود (مثلِ تب‌ها)؛ فقط وقتی داخلِ فرم باشد حساب است
const submits = (b) => b.type === 'submit' && !!b.form;
const isSave = (b) => submits(b) || SAVE.test(label(b));

/** چیزی که زیرِ جای همیشگیِ منو است (خودِ منو و ماهو حساب نمی‌شوند). */
function underNav(nav) {
    // offsetTop جابه‌جاییِ CSS را نمی‌بیند؛ پس جای همیشگی است، حتی وقتی منو کنار رفته
    const top = nav.offsetTop - 6; const left = nav.offsetLeft; const w = nav.offsetWidth; const h = Math.min(nav.offsetHeight + 12, window.innerHeight - top - 2);
    for (let i = 0; i < 9; i++) for (let j = 0; j < 3; j++) {
        const x = left + (w * (i + 0.5)) / 9; const y = top + (h * (j + 0.5)) / 3;
        const el = document.elementsFromPoint(x, y).find((e) => !e.closest(FLOAT));
        if (!el) continue;
        const b = el.closest('button,input[type=submit]');
        if (b && isSave(b)) return true;
        for (let p = el; p && p !== document.body; p = p.parentElement) {
            if (p.offsetHeight >= window.innerHeight * 0.8 && getComputedStyle(p).position === 'fixed') return true;   // پنجره‌ی بازشو
        }
    }
    return false;
}

function check() {
    const nav = findNav();
    const c = root().classList;
    c.toggle('has-bn', !!nav);
    if (!nav) { c.remove('bn-away'); return; }
    const a = document.activeElement;
    const typing = !!a && a.matches?.(TYPING) && !a.readOnly && !a.closest('.assistant-panel');
    const y = window.scrollY;
    if (Math.abs(y - y0) > 14) { down = y > y0; y0 = y; }
    const end = y < 60 || y + window.innerHeight > root().scrollHeight - 12;
    c.toggle('bn-away', typing || (down && !end) || underNav(nav));
}

let timer = 0; let last = 0;
let y0 = 0; let down = false;
const soon = (ms = 120) => { clearTimeout(timer); timer = setTimeout(() => { last = Date.now(); check(); }, ms); };
const moving = () => { if (Date.now() - last > 140) { last = Date.now(); check(); } soon(); };

/** دکمه‌های ثبتِ دیده‌شدنیِ صفحه، بیرون از پنجره‌های بازشو. */
const saves = () => [...document.querySelectorAll('main button, main input[type=submit]')].filter((b) => shown(b) && isSave(b));

function reveal(before) {
    const fresh = saves().filter((b) => !before.has(b) && (submits(b) || /ذخیره|ثبت|تأیید|ارسال/.test(label(b))));
    const btn = fresh[fresh.length - 1];
    if (!btn) return;
    const room = window.innerHeight - 180;
    const r = btn.getBoundingClientRect();
    if (r.bottom <= window.innerHeight - 104 && r.top >= 70) return;
    // از دکمه به بالا، بزرگ‌ترین جعبه‌ای که هنوز در صفحه جا می‌شود = همان فرم
    let box = btn;
    while (box.parentElement && box.parentElement.tagName !== 'MAIN' && box.parentElement.offsetHeight <= room && !box.matches('form')) box = box.parentElement;
    const form = btn.closest('form');
    if (form && form.offsetHeight > room) { form.scrollIntoView({ behavior: 'smooth', block: 'start' }); return; }
    box.scrollIntoView({ behavior: 'smooth', block: 'end' });
}

export function initNavGuard() {
    if (typeof window === 'undefined') return;
    window.addEventListener('scroll', moving, { passive: true, capture: true });
    window.addEventListener('resize', () => soon());
    document.addEventListener('focusin', () => soon(30));
    // منو با کمی مکث برمی‌گردد تا زیرِ انگشتی که همین الان «ذخیره» را می‌زند ننشیند
    document.addEventListener('focusout', () => soon(420));
    document.addEventListener('click', (e) => {
        soon(180);
        const b = e.target.closest?.('main button, main summary, main [role=button]');
        if (!b || submits(b) || !findNav()) return;
        const before = new Set(saves()); const path = window.location.href;
        setTimeout(() => { if (path === window.location.href) reveal(before); soon(420); }, 260);
    }, true);
    setInterval(() => { if (!document.hidden) check(); }, 1500);
    // صفحه‌ی تازه از بالا شروع می‌شود
    document.addEventListener('inertia:navigate', () => { y0 = 0; down = false; soon(300); });
    soon(400);
}
