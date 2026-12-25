/** رقم‌های فارسی و عربی → لاتین (بقیه‌ی متن دست نمی‌خورد). */
export const enDigits = (s) => String(s ?? '').replace(/[۰-۹٠-٩]/g, (d) => String(d.charCodeAt(0) & 0xf));

/** فقط رقم‌ها، با هر صفحه‌کلیدی که تایپ شده باشد؛ برای رمزِ عددی، کدِ پیامکی، موبایل و کدِ ملی. */
export const onlyDigits = (s, max = Infinity) => enDigits(s).replace(/\D/g, '').slice(0, max);
