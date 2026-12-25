export const fa = (n) => String(n ?? '').replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
export const clamp = (v, a, b) => Math.max(a, Math.min(b, v));
