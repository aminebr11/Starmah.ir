import '../css/app.css';
import '../css/site.css';
import '../css/theme-clay.css';
import './bootstrap';
// پیش از Inertia: «بازگشت» گوشی اول پنجره‌های باز را می‌بندد
import './lib/overlayBack';
import { initPwa } from './lib/pwa';
import { initUi, syncUi } from './lib/ui';
import { router } from '@inertiajs/react';
import { initToasts } from './lib/toast';
import { initPresence } from './lib/presence';
import { initPrefetch } from './lib/prefetch';
import { initNavGuard } from './lib/navGuard';

initUi();
// داخلِ اپِ اندروید window.print کاری نمی‌کند؛ همه‌ی دکمه‌های چاپ از پلِ اپ استفاده کنند
if (typeof window !== 'undefined' && window.StarmahApp?.print) {
    window.print = () => window.StarmahApp.print(document.title);
}
// استایلِ بخش‌های پس از ورود (استودیو، تصحیح، استراحتِ چشم…) در اولین بازدیدِ مهمان نمی‌آید
const hubCss = (props) => { if (props?.auth?.user) import('./lib/hubCss'); };
router.on('navigate', (e) => { syncUi(e.detail?.page?.props?.ui); hubCss(e.detail?.page?.props); });

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import ErrorBoundary from './Components/ErrorBoundary';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

const pages = import.meta.glob('./Pages/**/*.jsx');
const resolvePage = (name) => resolvePageComponent(`./Pages/${name}.jsx`, pages);

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: resolvePage,
    setup({ el, App, props }) {
        const root = createRoot(el);
        hubCss(props.initialPage?.props);
        initPresence(props.initialPage);

        // خطای نمایش دیگر صفحه را سفید نمی‌کند
        root.render(<ErrorBoundary><App {...props} /></ErrorBoundary>);
    },
    progress: {
        color: '#4B5563',
    },
});

// نصب‌پذیریِ اپ + به‌روزرسانیِ خودکار با هر انتشارِ تازه
initPwa();
initToasts();
initNavGuard();
initPrefetch(resolvePage);
