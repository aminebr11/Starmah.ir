/*
 * حجم‌ها از رویِ «گسترده» ساخته می‌شوند: هر وجه یک چندضلعیِ تخت است که از یک لبه به وجهِ
 * قبلی لولا شده. t = ۰ یعنی گسترده‌ی باز و t = ۱ یعنی حجمِ بسته. هیچ مدلِ آماده‌ای دانلود نمی‌شود.
 */
const { sin, cos, acos, atan2, sqrt, PI, max, hypot } = Math;
const rect = (x, y, w, h) => [[x, y], [x + w, y], [x + w, y + h], [x, y + h]];
/** چندضلعیِ منتظم که یک ضلعش از p به q است و خودش سمتِ چپِ آن می‌افتد. */
const ngonOn = (p, q, n) => {
    const out = [p, q]; let [x, y] = q; let a = atan2(q[1] - p[1], q[0] - p[0]); const l = hypot(q[0] - p[0], q[1] - p[1]);
    for (let i = 2; i < n; i++) { a += (2 * PI) / n; x += l * cos(a); y += l * sin(a); out.push([x, y]); }
    return out;
};
const box = (a, b, c) => [
    { p: rect(0, 0, a, b), g: 0 },
    { p: rect(a, 0, c, b), g: 1, on: 0, e: [[a, 0], [a, b]], r: PI / 2 },
    { p: rect(-c, 0, c, b), g: 2, on: 0, e: [[0, 0], [0, b]], r: PI / 2 },
    { p: rect(0, b, a, c), g: 3, on: 0, e: [[0, b], [a, b]], r: PI / 2 },
    { p: rect(0, -c, a, c), g: 4, on: 0, e: [[0, 0], [a, 0]], r: PI / 2 },
    { p: rect(a + c, 0, a, b), g: 5, on: 1, e: [[a + c, 0], [a + c, b]], r: PI / 2 },
];
const N = 24;
const MAKE = {
    cube: () => box(1, 1, 1),
    cuboid: () => box(1.7, 1, 0.8),
    prism: () => {
        const s = 1; const l = 1.6; const h = sqrt(3) / 2;
        return [
            { p: rect(0, 0, s, l), g: 0 },
            { p: rect(s, 0, s, l), g: 1, on: 0, e: [[s, 0], [s, l]], r: (2 * PI) / 3 },
            { p: rect(-s, 0, s, l), g: 2, on: 0, e: [[0, 0], [0, l]], r: (2 * PI) / 3 },
            { p: [[0, l], [s, l], [s / 2, l + h]], g: 3, on: 0, e: [[0, l], [s, l]], r: PI / 2 },
            { p: [[0, 0], [s, 0], [s / 2, -h]], g: 4, on: 0, e: [[0, 0], [s, 0]], r: PI / 2 },
        ];
    },
    pyramid: () => {
        const a = 1.2; const s = 1.25; const r = acos(-a / (2 * s)); const m = a / 2;
        return [
            { p: rect(0, 0, a, a), g: 0 },
            { p: [[a, 0], [a, a], [a + s, m]], g: 1, on: 0, e: [[a, 0], [a, a]], r },
            { p: [[0, 0], [0, a], [-s, m]], g: 2, on: 0, e: [[0, 0], [0, a]], r },
            { p: [[0, a], [a, a], [m, a + s]], g: 3, on: 0, e: [[0, a], [a, a]], r },
            { p: [[0, 0], [a, 0], [m, -s]], g: 4, on: 0, e: [[0, 0], [a, 0]], r },
        ];
    },
    cylinder: () => {
        const w = 2 * 0.55 * sin(PI / N); const h = 1.4; const out = []; const mid = N / 2;
        const strip = (i) => ({ p: rect((i - mid) * w, 0, w, h), g: 0, o: [0, 2, ...(i === 0 ? [3] : i === N - 1 ? [1] : [])] });
        out.push(strip(mid));
        let prev = 0;
        for (let i = mid + 1; i < N; i++) { const x = (i - mid) * w; out.push({ ...strip(i), on: prev, e: [[x, 0], [x, h]], r: (2 * PI) / N }); prev = out.length - 1; }
        prev = 0;
        for (let i = mid - 1; i >= 0; i--) { const x = (i - mid + 1) * w; out.push({ ...strip(i), on: prev, e: [[x, 0], [x, h]], r: (2 * PI) / N }); prev = out.length - 1; }
        out.push({ p: ngonOn([0, h], [w, h], N), g: 1, on: 0, e: [[0, h], [w, h]], r: PI / 2 });
        out.push({ p: ngonOn([w, 0], [0, 0], N), g: 2, on: 0, e: [[0, 0], [w, 0]], r: PI / 2 });
        return out;
    },
    cone: () => {
        const R = 0.6; const h = 1.3; const l = sqrt(R * R + h * h); const ri = R * cos(PI / N); const b = 2 * R * sin(PI / N);
        const a = 2 * Math.asin(b / (2 * l)); const y = atan2(ri, h);
        const fold = acos(cos(y) ** 2 * cos((2 * PI) / N) + sin(y) ** 2); const mid = N / 2; const base = -PI / 2;
        const at = (i) => [l * cos(base + (i - mid - 0.5) * a), l * sin(base + (i - mid - 0.5) * a)];
        const tri = (i) => ({ p: [[0, 0], at(i), at(i + 1)], g: 0, o: [1, ...(i === 0 ? [0] : i === N - 1 ? [2] : [])] });
        const out = [tri(mid)];
        let prev = 0;
        for (let i = mid + 1; i < N; i++) { out.push({ ...tri(i), on: prev, e: [[0, 0], at(i)], r: fold }); prev = out.length - 1; }
        prev = 0;
        for (let i = mid - 1; i >= 0; i--) { out.push({ ...tri(i), on: prev, e: [[0, 0], at(i + 1)], r: fold }); prev = out.length - 1; }
        out.push({ p: ngonOn(at(mid + 1), at(mid), N), g: 1, on: 0, e: [at(mid), at(mid + 1)], r: PI - atan2(h, ri) });
        return out;
    },
};
const cache = {};
export const mesh = (k) => (cache[k] ||= MAKE[k]());

/* تبدیل = [ماتریسِ ۳×۳ ردیفی, جابه‌جایی] */
const I = [[1, 0, 0], [0, 1, 0], [0, 0, 1], [0, 0, 0]];
const apply = (m, v) => [0, 1, 2].map((i) => m[i][0] * v[0] + m[i][1] * v[1] + m[i][2] * v[2] + m[3][i]);
const mul = (a, b) => {
    const r = [0, 1, 2].map((i) => [0, 1, 2].map((j) => a[i][0] * b[0][j] + a[i][1] * b[1][j] + a[i][2] * b[2][j]));
    r.push(apply(a, b[3])); return r;
};
/** چرخش حولِ خطِ لبه، همیشه به سمتِ بالا (z+). */
const hinge = (f, ang) => {
    let [p, q] = f.e; const c = f.p.reduce((s, v) => [s[0] + v[0] / f.p.length, s[1] + v[1] / f.p.length], [0, 0]);
    if ((q[0] - p[0]) * (c[1] - p[1]) - (q[1] - p[1]) * (c[0] - p[0]) < 0) [p, q] = [q, p];
    const l = hypot(q[0] - p[0], q[1] - p[1]); const x = (q[0] - p[0]) / l; const y = (q[1] - p[1]) / l;
    const C = cos(ang); const S = sin(ang); const k = 1 - C;
    const m = [[C + x * x * k, x * y * k, y * S], [x * y * k, C + y * y * k, -x * S], [-y * S, x * S, C]];
    m.push([p[0] - m[0][0] * p[0] - m[0][1] * p[1], p[1] - m[1][0] * p[0] - m[1][1] * p[1], -(m[2][0] * p[0] + m[2][1] * p[1])]);
    return m;
};

/** وجه‌های سه‌بعدی برای درجه‌ی بسته‌بودنِ t. */
export function fold(kind, t) {
    const F = mesh(kind); const M = [];
    return F.map((f, i) => {
        M[i] = f.on == null ? I : mul(M[f.on], hinge(f, f.r * t));
        return { g: f.g, o: f.o || f.p.map((_, k) => k), v: f.p.map((q) => apply(M[i], [q[0], q[1], 0])) };
    });
}

/** چرخاندن، تصویر کردن روی صفحه و مرتب‌کردن از دور به نزدیک. */
export function project(faces, yaw, pitch, size) {
    const all = faces.flatMap((f) => f.v);
    const lo = [0, 1, 2].map((k) => Math.min(...all.map((v) => v[k]))); const hi = [0, 1, 2].map((k) => max(...all.map((v) => v[k])));
    const c = lo.map((x, k) => (x + hi[k]) / 2); const rad = max(...all.map((v) => hypot(v[0] - c[0], v[1] - c[1], v[2] - c[2])));
    const s = (size * 0.4) / rad; const cy = cos(yaw); const sy = sin(yaw); const cp = cos(pitch); const sp = sin(pitch);
    const cam = 5 * rad;
    return faces.map((f) => {
        const w = f.v.map(([x, y, z]) => {
            const a = x - c[0]; const b = y - c[1]; const d = z - c[2];
            const X = a * cy - b * sy; const Y = a * sy + b * cy;
            return [X, Y * cp - d * sp, Y * sp + d * cp]; // محورِ سوم: نزدیکی به چشم
        });
        const p = w.map(([X, Y, Z]) => { const k = (s * cam) / (cam - Z); return [size / 2 + X * k, size / 2 + Y * k]; });
        const u = w[1].map((x, i) => x - w[0][i]); const t = w[w.length - 1].map((x, i) => x - w[0][i]);
        const n = [u[1] * t[2] - u[2] * t[1], u[2] * t[0] - u[0] * t[2], u[0] * t[1] - u[1] * t[0]]; const nl = hypot(...n) || 1;
        // نور از بالا و چپ؛ دو روی هر وجه دیده می‌شود، پس جهتِ رو به چشم ملاک است
        const sg = n[2] < 0 ? -1 : 1; const light = max(0, (sg * (-0.35 * n[0] - 0.55 * n[1] + 0.76 * n[2])) / nl);
        return { g: f.g, o: f.o, p, z: w.reduce((a, v) => a + v[2], 0) / w.length, light };
    }).sort((a, b) => a.z - b.z);
}

export const inside = (p, x, y) => {
    let r = false;
    for (let i = 0, j = p.length - 1; i < p.length; j = i++) {
        if ((p[i][1] > y) !== (p[j][1] > y) && x < ((p[j][0] - p[i][0]) * (y - p[i][1])) / (p[j][1] - p[i][1]) + p[i][0]) r = !r;
    }
    return r;
};
