import axios from 'axios';
import shrinkImage from '@/lib/shrinkImage';
import { netEvent } from '@/online/netstat';

/**
 * آوردنِ اسلاید روی تخته: عکس یا PDF.
 * PDF روی رایانه‌ی معلم به تصویر تبدیل می‌شود (pdf.js فقط همین‌جا بارگذاری
 * می‌شود)، پس گوشیِ بچه‌ها فقط تصویرِ سبک می‌گیرد و چیزی نصب یا اجرا نمی‌کند.
 * خروجی: فهرستِ نشانیِ تصویرها (هر کدام یک صفحه‌ی تخته).
 */
/** عکسِ تخته: ۱۶۰۰ پیکسل، JPEG ۰٫۸ (هر عکسِ بالای ۱۲۰ کیلوبایت). */
export const shrinkSlide = (file) => shrinkImage(file, { max: 1600, quality: 0.8, minBytes: 120 * 1024 });

export async function importSlides(file, uploadUrl, onProgress, onPage) {
    if (/pdf$/i.test(file.type) || /\.pdf$/i.test(file.name)) return importPdf(file, uploadUrl, onProgress, onPage);
    // همیشه کوچک شود (۱۶۰۰ پیکسل برای تخته کاملاً واضح است): عکسِ ۱ تا ۴ مگابایتیِ گوشی روی اینترنتِ ضعیف
    // نیمه‌کاره می‌ماند و گوشیِ بچه‌ها هم باید همان را دانلود کند
    const small = await shrinkSlide(file);
    onProgress?.(0, 1);
    const url = await upload(small, uploadUrl);
    await onPage?.(url, 0, 1);
    onProgress?.(1, 1);
    return [url];
}

/**
 * بارگذاری با مهلتِ ۶۰ ثانیه و دو بار تلاشِ دوباره (قبلاً بی‌مهلت بود: روی اینترنتِ ضعیف بی‌پایان معطل می‌ماند
 * و هیچ پیامی نمی‌داد). خطای نهایی پیامِ فارسیِ روشن دارد (e.friendly).
 */
export async function upload(blob, uploadUrl, name = 'slide.jpg') {
    const fd = new FormData();
    fd.append('file', blob instanceof File ? blob : new File([blob], name, { type: blob.type || 'image/jpeg' }));
    let last = null;
    for (let i = 0; i < 3; i += 1) {
        try {
            const { data } = await axios.post(uploadUrl, fd, { timeout: 60000 });
            return data.url;
        } catch (e) {
            last = e;
            const st = e?.response?.status;
            const why = st ? String(st) : e?.code === 'ECONNABORTED' ? 'timeout' : 'net';
            netEvent('upload_fail', `${why} ${Math.round((blob.size || 0) / 1024)}KB`);
            if (st && st < 500 && st !== 408 && st !== 429) break;   // خطای خودِ فایل: تلاشِ دوباره بی‌فایده است
            if (i < 2) await new Promise((r) => setTimeout(r, 1500 * (i + 1)));
        }
    }
    const st = last?.response?.status;
    last.friendly = last?.response?.data?.message && st && st < 500 ? last.response.data.message
        : st === 508 || st === 503 ? 'سرورِ سایت الان زیرِ بار است و فایل را نگرفت (مشکل از اینترنتِ شما نیست). چند ثانیه بعد دوباره بفرستید.'
            : `فایل پس از ۳ بار تلاش به سرور نرسید (${st ? `خطای ${st}` : last?.code === 'ECONNABORTED' ? 'اینترنت کند بود و زمان تمام شد' : 'اینترنت قطع شد'}). اینترنت را بررسی کنید و دوباره بفرستید.`;
    throw last;
}

let pdfjsP = null;
/** pdf.js فقط همین‌جا و فقط وقتی لازم است بارگذاری می‌شود. */
function pdfjs() {
    if (!pdfjsP) {
        pdfjsP = (async () => {
            const lib = await import('pdfjs-dist');
            // کارگرِ pdf.js به‌صورتِ فایلِ .js ساخته می‌شود (نه .mjs) تا روی هاستِ cPanel با نوعِ درست سرو شود
            const PdfWorker = (await import('pdfjs-dist/build/pdf.worker.min.mjs?worker')).default;
            lib.GlobalWorkerOptions.workerPort = new PdfWorker();
            return lib;
        })();
    }
    return pdfjsP;
}

/**
 * باز کردنِ PDF: از فایلِ محلی، یا از نشانیِ سرور. از سرور فقط تکه‌های لازم گرفته می‌شود
 * (کتابِ ۸۰ مگابایتی لازم نیست کامل دانلود شود تا صفحه‌ی ۳۵ نمایش داده شود).
 */
export async function openPdf(src) {
    const lib = await pdfjs();
    const opts = typeof src === 'string'
        ? { url: src, rangeChunkSize: 262144, disableAutoFetch: true, disableStream: true, withCredentials: true }
        : { data: src };
    return lib.getDocument(opts).promise;
}

/** یک صفحه → تصویرِ JPEG (حداکثر ۱۶۰۰ پیکسل؛ برای گوشیِ بچه‌ها سبک و برای خواندن واضح). */
export async function renderPdfPage(doc, i, max = 1600) {
    const page = await doc.getPage(i);
    const base = page.getViewport({ scale: 1 });
    const scale = Math.min(2.5, max / base.width, max / base.height);
    const vp = page.getViewport({ scale });
    const c = document.createElement('canvas');
    c.width = Math.round(vp.width); c.height = Math.round(vp.height);
    const g = c.getContext('2d');
    g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
    await page.render({ canvasContext: g, viewport: vp }).promise;
    const blob = await new Promise((res) => c.toBlob(res, 'image/jpeg', 0.82));
    page.cleanup();
    return blob;
}

/** هر صفحه همین‌که آماده شد با onPage خبر داده می‌شود (صفحه‌ی اول فوری روی تخته می‌آید؛ بقیه پشتِ صحنه). */
async function importPdf(file, uploadUrl, onProgress, onPage) {
    const doc = await openPdf(await file.arrayBuffer());
    const n = Math.min(doc.numPages, 60);
    const urls = [];
    for (let i = 1; i <= n; i += 1) {
        onProgress?.(i - 1, n);
        const url = await upload(await renderPdfPage(doc, i), uploadUrl, `page-${i}.jpg`);
        urls.push(url);
        await onPage?.(url, i - 1, n);
    }
    onProgress?.(n, n);
    return urls;
}
