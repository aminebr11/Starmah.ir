import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import Mascot from '@/Components/Mascot';
import { toast } from '@/lib/toast';
import Board, { preloadImg, W as BW, H as BH } from '@/online/Board';
import RoomSync from '@/online/sync';
import createMesh from '@/online/mesh';
import ClassRecorder from '@/online/recorder';
import * as netstat from '@/online/netstat';
import { NetPanel } from '@/online/net';
import { importSlides, openPdf, renderPdfPage, shrinkSlide, upload as uploadAsset } from '@/online/slides';
import BookPanel from '@/online/books';
import { createPortal } from 'react-dom';
import { fa, Avatar, Vid, DragBox, AudioSink, Clock, Countdown, Chat, People, PollPanel, PollCard, ReportModal, HandCards, CamViewer, CoverEditor, KNOCK_MS, StateToggle, ActBtn } from '@/online/parts';
import { Ic } from '@/online/icons';
import { ExamStage, ExamChip } from '@/online/exam';
import ErrorBoundary from '@/Components/ErrorBoundary';
import '@/../css/online.css';

// بخشِ معلمِ «آزمونِ کلاسی» (سازنده و نظارت) فقط وقتی لازم شد بارگذاری می‌شود
const ExamHost = lazy(() => import('@/online/examHost'));
const ActivityModal = lazy(() => import('@/online/activity'));

/**
 * «🎥 کلاسِ آنلاین» — یک صفحه برای معلم، دانش‌آموز و ناظر (شبیهِ اسکای‌روم، با فضای کودکانه).
 *
 * داده‌ها دو راه دارند:
 *  - همگام‌سازی با سرور (حضور، دست، گفت‌وگو، نظرسنجی، تایمر، صفحه‌ی تخته) — همیشه کار می‌کند؛
 *  - اتصالِ مستقیم (WebRTC یا LiveKit) برای صدا، تصویر، اشتراکِ صفحه و تخته‌ی بی‌درنگ.
 * اگر اتصالِ مستقیمِ یک دانش‌آموز برقرار نشود، تخته و گفت‌وگو و سؤال‌ها از راهِ سرور
 * همچنان به او می‌رسد؛ فقط صدا/تصویر را ندارد و دکمه‌ی «تلاشِ دوباره» می‌بیند.
 */

const REACTIONS = ['👏', '❤️', '😂', '🌟', '👍', '😮'];

/**
 * منوی شناورِ نوارِ پایین (واکنش‌ها، چیدمان، دوربین/میکروفون، ابزارها): بیرون از نوار، مستقیم در body
 * تا روی گوشی (به‌خصوص Safariِ آیفون که نوارِ اسکرول‌شونده لایه‌ی جدا می‌سازد) زیرِ پنلِ گفت‌وگو نیفتد.
 * لمسِ بیرونِ منو آن را می‌بندد.
 */
function Pop({ onClose, children }) {
    if (typeof document === 'undefined') return null;
    return createPortal(
        <div className="oc-pop" dir="rtl">
            <div className="oc-pop-back" onClick={onClose} aria-hidden="true" />
            {children}
        </div>,
        document.body,
    );
}
const OFFICE = /\.(pptx?|ppsx?|odp|docx?|odt|rtf)$/i;
const LAYOUTS = [
    ['board_cam', '📝🎥', 'تخته + دوربین', 'تخته بزرگ، تصویرِ معلم کوچک و جابه‌جاشدنی'],
    ['board', '📝', 'فقط تخته / فایل', 'بچه‌ها فقط تخته و فایلِ درس را تمام‌صفحه می‌بینند'],
    ['cam', '🎥', 'فقط دوربین', 'تصویرِ معلم (یا دانش‌آموزی که سنجاق کرده‌اید) بزرگ وسطِ صفحه'],
    ['gallery', '🧑‍🤝‍🧑', 'همه‌ی دوربین‌ها', 'تصویرِ همه کنارِ هم؛ معلم بزرگ‌تر، هر کس حرف بزند کادرش سبز می‌شود'],
    ['screen', '🖥️', 'اشتراکِ صفحه', 'نمایشِ صفحه‌ی رایانه‌ی معلم'],
];
const BACK = /back|rear|environment|پشت/i;
const FRONT = /front|user|facetime|integrated|webcam|hd camera|جلو/i;
const pref = (k) => { try { return localStorage.getItem(k) || ''; } catch { return ''; } };
const savePref = (k, v) => { try { if (v) localStorage.setItem(k, v); else localStorage.removeItem(k); } catch { /* حالتِ خصوصی */ } };
/** گرفتنِ دوربین/میک: اول دستگاهِ انتخاب‌شده؛ اگر نبود (جدا شده)، پیش‌فرض. */
async function grab(kind, base, id) {
    const want = (extra) => navigator.mediaDevices.getUserMedia({ [kind]: { ...base, ...extra } });
    if (id) {
        try { return await want({ deviceId: { exact: id } }); } catch (e) { if (e?.name === 'NotAllowedError') throw e; }
    }
    return want(kind === 'video' ? { facingMode: 'user' } : {});
}
const BGS = [['blank', '⬜ ساده'], ['lines', '📒 خط‌دار'], ['grid', '🔲 شطرنجی'], ['dots', '⠿ نقطه‌ای'], ['chalk', '🟩 تخته‌سیاه']];

/** این دستگاه چه چیزهایی را پشتیبانی می‌کند؟ (روی گوشی اشتراکِ صفحه/پخشِ فیلم/ضبط معمولاً نیست → دکمه‌اش نشان داده نمی‌شود) */
const CAN = (() => {
    if (typeof navigator === 'undefined' || typeof document === 'undefined') return { share: false, film: false, rec: false };
    const v = document.createElement('video');
    return { share: !!navigator.mediaDevices?.getDisplayMedia, film: !!(v.captureStream || v.mozCaptureStream), rec: ClassRecorder.supported() };
})();

const xsrf = () => decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) || [])[1] || '');

export default function Room({ room, me, config, back }) {
    const isHost = me.role === 'host';
    const isMod = me.role !== 'student';
    const R = (name, ...a) => route(`online.${name}`, [room.id, ...a]);

    const [phase, setPhase] = useState('lobby');          // lobby | waiting | in | ended | kicked
    const [joining, setJoining] = useState(false);
    const [joinErr, setJoinErr] = useState(null);
    const [st, setSt] = useState(null);                    // آخرین وضعیتِ کاملِ کلاس
    const [mine, setMine] = useState(null);                // دسترسی‌های من
    const [msgs, setMsgs] = useState([]);
    const [panel, setPanel] = useState(isMod ? 'people' : 'chat');
    const [sheet, setSheet] = useState(false);             // پنلِ کناری روی گوشی
    const [unread, setUnread] = useState(0);
    const [tiles, setTiles] = useState({});                 // uid → { audio, cam, screen }
    const [local, setLocal] = useState({ mic: null, cam: null, screen: null });
    const [link, setLink] = useState({ state: 'new', open: false, total: 0, connected: 0 });
    const [reacts, setReacts] = useState([]);
    const [mute, setMute] = useState(false);
    const [audioBlocked, setAudioBlocked] = useState(false);
    const [pollHidden, setPollHidden] = useState(null);
    const [report, setReport] = useState(false);
    const [actOpen, setActOpen] = useState(false);   // «📊 گزارشِ فعالیت» (معلم/ناظر)
    const [nudge, setNudge] = useState(null);        // پیامِ معلم به همین دانش‌آموز
    const nudgeSeen = useRef(null);
    const [more, setMore] = useState(false);
    const [reactOpen, setReactOpen] = useState(false);
    const [speakingRaw, setSpeakingRaw] = useState([]);   // گوینده‌ها، همان‌طور که از تشخیصِ صدا رسیده
    const spkAt = useRef(0);                                 // آخرین خبرِ گوینده‌ها از معلم (حالتِ داخلی)
    /** گوینده‌ها را ثبت کن (یکسان‌سازی، بدونِ رندرِ بی‌جا). */
    const setSpeaking = (uids) => {
        spkAt.current = Date.now();
        const next = [...new Set((Array.isArray(uids) ? uids : []).map(Number).filter(Boolean))].sort((a, b) => a - b);
        setSpeakingRaw((cur) => (cur.length === next.length && cur.every((v, i) => v === next[i]) ? cur : next));
    };
    const spkRef = useRef([]);
    spkRef.current = speakingRaw;
    // چیدمانِ تصویرها روی همین دستگاه: «شناور» (تصویر در تصویر) یا «نوارِ کنار»
    const [camView, setCamView] = useState(() => (pref('oc-camview') === 'side' ? 'side' : 'float'));
    const lastSpoke = useRef({});                   // آخرین باری که هر کس حرف زد (برای ترتیبِ تصویرها)
    const galRef = useRef(null);
    const [galBox, setGalBox] = useState({ w: 800, h: 450 });
    const [fs, setFs] = useState(false);           // تمام‌صفحه‌ی تخته (معلم)
    const [liveMs, setLiveMs] = useState({});      // uid → { ms, at }: وضعیتِ میک/دوربینِ تازه از کانالِ داده
    const [layoutOpen, setLayoutOpen] = useState(false);
    const [linkErr, setLinkErr] = useState(null);
    const [netOpen, setNetOpen] = useState(false);   // «📶 وضعیتِ اتصالِ من»
    const [nets, setNets] = useState(null);          // معلم/ناظر: کیفیتِ اتصالِ هر نفر {uid: {q, srt, mrt, loss}}
    const netsKey = useRef('');
    const [netWarn, setNetWarn] = useState(false);   // نشانِ 📶 روی دکمه‌ی اتصال وقتی چیزی ضعیف است
    useEffect(() => {
        const up = () => { const v = netstat.verdict(); setNetWarn(!!(v.offline || v.site !== 'ok' || v.media === 'bad' || v.media === 'warn')); };
        const off = netstat.subscribe(up);
        const t = setInterval(up, 5000);
        return () => { off(); clearInterval(t); };
    }, []);
    const [devs, setDevs] = useState({ cams: [], mics: [] });   // دوربین‌ها و میکروفون‌های این دستگاه
    const [devOpen, setDevOpen] = useState(false);   // دلیلِ وصل نشدنِ صدا/تصویر (برای عیب‌یابی)
    const [busy, setBusy] = useState(null);
    const [job, setJob] = useState(null);   // کارِ پشتِ صحنه (بقیه‌ی صفحه‌های فایل) — جلوی کارِ معلم را نمی‌گیرد
    const [booksOpen, setBooksOpen] = useState(false);
    const [play, setPlay] = useState(null);         // فیلم/آهنگی که معلم برای همه پخش می‌کند: { name, kind, url }
    const [bookGo, setBookGo] = useState('');
    const [rec, setRec] = useState(null);
    const [recLag, setRecLag] = useState(false);   // آپلودِ تکه‌های ضبط از ضبط عقب افتاده (اینترنتِ ضعیف)
    const [skew, setSkew] = useState(0);
    const [exam, setExam] = useState(null);         // آزمونِ کلاسیِ در جریان (از همگام‌سازی)
    const [examOk, setExamOk] = useState(config.exam ?? !config.space);   // آزمونِ کلاسی (کلاسِ مستقل: فقط با اجازه‌ی ادمین)
    const [examHidden, setExamHidden] = useState(null);
    const [endOpen, setEndOpen] = useState(false);
    const [leaveOpen, setLeaveOpen] = useState(false);
    const [viewer, setViewer] = useState(null);
    const [cover, setCover] = useState({ url: room.cover || null, welcome: room.welcome || null, edit: false });   // معلم: شناسه‌ی کسی که تصویرش تمام‌صفحه باز است
    const [wait, setWait] = useState(null);

    const tr = useRef(null);          // ابزارِ رسانه (mesh یا livekit)
    const sync = useRef(null);
    const board = useRef(null);
    const stRef = useRef(null);
    const knockSeen = useRef({});         // آخرین «در زدنِ» هر بیرون‌گذاشته که به معلم خبر داده شد
    const [knock, setKnock] = useState(null); // دانش‌آموزِ بیرون‌گذاشته: null | 'wait' (منتظرِ اجازه‌ی معلم) | پیامِ خطا
    const mineRef = useRef(null);
    const loaded = useRef({ page: -1, version: -1 });
    const saveT = useRef(null);
    const bgFile = useRef(null);
    // ── رساندنِ مطمئنِ تخته ──
    const lastHb = useRef(0);                 // آخرین «ضربانِ تخته» از معلم (نشانه‌ی سالم بودنِ کانالِ زنده)
    const loadingPg = useRef(null);           // صفحه‌ای که همین حالا از سرور خوانده می‌شود
    const loadSeq = useRef(0);
    const pendMsgs = useRef([]);              // پیام‌های تخته که پیش از آماده شدنِ صفحه رسیده‌اند
    const ownOps = useRef([]);                // نوشته‌های تازه‌ی خودم (تا هنگامِ ترمیم گم نشوند)
    const ownOpAt = useRef(0);
    const ownViewAt = useRef(0);
    const repair = useRef({ at: 0, n: 0, t: null });
    const snapBuf = useRef(null);
    const needers = useRef(new Map());        // معلم: چه کسانی نسخه‌ی کاملِ تخته می‌خواهند
    const needT = useRef(null);
    const savedIds = useRef(new Set());       // معلم: خط‌هایی که روی سرور ذخیره شده‌اند
    const saveChain = useRef(Promise.resolve());
    const recRef = useRef(null);
    const screenEl = useRef(null);
    const screenAudio = useRef(null);   // صدای «اشتراکِ صفحه» (اگر معلم تیکِ «اشتراکِ صدا» را زده باشد)
    // نشانگرِ صدای صفحه برای معلم: track (برای سنجش)، بلندی (۰ تا ۱)، سکوتِ طولانی، و پنجره‌ی راهنما
    const [screenAud, setScreenAud] = useState(null);
    const [saLevel, setSaLevel] = useState(0);
    const [saQuiet, setSaQuiet] = useState(false);
    const [saHelp, setSaHelp] = useState(false);
    const camEl = useRef(null);
    const lastReact = useRef(0);
    const helloAt = useRef(0);
    const joinedAt = useRef(0);
    const joiningRef = useRef(false);   // یک ورود در جریان است (دوباره نفرستد)
    const joinHold = useRef(0);         // کلاس بسته/پر بود: تا این زمان ورودِ خودکار تکرار نشود
    const mediaBusy = useRef(false);    // اتصالِ صدا و تصویر در حالِ ساخته شدن است
    const restartAt = useRef(0);
    const playEl = useRef(null);
    const playTracks = useRef({ video: null, audio: null, stream: null });
    const playRef = useRef(null);
    playRef.current = play;
    const bookDoc = useRef(null);            // { id, doc } — PDFِ کتابِ باز روی رایانه‌ی معلم
    const bookRendering = useRef(new Set()); // صفحه‌هایی که در حالِ ساختنِ تصویرشان هستیم
    const localRef = useRef(local);
    localRef.current = local;
    const closing = useRef({ mic: false, cam: false });
    const heardRef = useRef([]);

    const page = st?.settings?.page ?? 0;
    const media = st?.media || room.media;
    const people = st?.people ?? [];
    const pages = st?.pages ?? [];
    // کتابِ باز: صفحه‌های ۱۰۰۰ به بعد صفحه‌های کتاب‌اند (۱۰۰۰ = صفحه‌ی ۱)
    const book = st?.settings?.book || null;
    const inBook = !!book && page >= 1000;
    const bookNo = inBook ? page - 999 : 0;
    const bookPending = inBook && (pages.find((x) => x.page === page)?.bg ?? 'blank') === 'blank';
    const boardPages = pages.filter((x) => x.page < 1000);
    const pageCount = Math.max(boardPages.length, page < 1000 ? page + 1 : 1, 1);
    const stage = st?.settings?.stage ?? 'board';
    const hostTiles = tiles[room.teacher_id] || {};
    const canDraw = isHost || !!mine?.can_draw;
    const kidBoard = !isMod && st?.settings?.kid_view === 'board' && stage === 'board';   // بچه‌ها فقط تخته را می‌بینند
    // «فقط دوربین» یا «اشتراکِ صفحه/فیلم» هم برای بچه‌ها کلِ صفحه‌ی گوشی را می‌گیرد
    const kidMedia = !isMod && (stage === 'cam' || stage === 'screen');
    const kidFull = kidBoard || kidMedia;
    /** تمام‌صفحه‌ی واقعی (آیفون فقط برای ویدیو اجازه می‌دهد). */
    const kidGoFull = () => {
        const v = document.querySelector('.oc-screen video');
        try {
            if (document.fullscreenElement) { document.exitFullscreen?.(); return; }
            if (document.documentElement.requestFullscreen) { document.documentElement.requestFullscreen().catch(() => v?.webkitEnterFullscreen?.()); return; }
            if (v?.webkitEnterFullscreen) { v.webkitEnterFullscreen(); return; }
        } catch { /* */ }
        toast('گوشی را افقی کن تا بزرگ‌تر ببینی.', 'info');
    };
    const gallery = stage === 'cam' && st?.settings?.kid_view === 'gallery';
    const layout = stage === 'screen' ? 'screen' : stage === 'cam' ? (gallery ? 'gallery' : 'cam') : st?.settings?.kid_view === 'board' ? 'board' : 'board_cam';
    /** وضعیتِ رسانه‌ی هر نفر: ready+mic+cam+scr (تازه‌ترین: کانالِ داده؛ وگرنه سرور). */
    const msOf = (uid) => {
        const l = liveMs[uid];
        if (l && Date.now() - l.at < 15000) return l.ms;
        return String(people.find((p) => p.id === uid)?.ms || '');
    };
    const camOn = (uid) => (uid === me.id ? !!local.cam : msOf(uid).includes('+cam'));
    const spotId = st?.settings?.spotlight || null;
    /** دوربینِ دانش‌آموز فقط با اجازه‌ی دوربین دیده شود (معلم/ناظر همیشه). */
    const camAllowed = (uid) => { const p = people.find((x) => x.id === uid); return !p || p.role !== 'student' || !!p.can_video; };
    // تصویرِ اصلیِ کلاس برای دانش‌آموز: دوربینِ معلم (یا دانش‌آموزی که معلم نمایش داده)
    const mainCam = isHost
        ? (spotId && media === 'livekit' ? tiles[spotId]?.cam : local.cam) || null
        : (media === 'livekit' && spotId && tiles[spotId]?.cam && camOn(spotId)) ? tiles[spotId].cam
            : (hostTiles.cam && media !== 'livekit' && (spotId ? camOn(spotId) : camOn(room.teacher_id))) ? hostTiles.cam
                : (hostTiles.cam && media === 'livekit' && camOn(room.teacher_id)) ? hostTiles.cam : null;
    const mainCamLabel = spotId ? `👁️ ${people.find((p) => p.id === spotId)?.name || ''}` : isHost ? 'من' : `👩‍🏫 ${room.teacher}`;
    /**
     * «کی صحبت می‌کند»: فقط کسی که همین حالا در کلاس است و اجازه‌ی صحبت دارد (معلم و ناظر همیشه).
     * پس وقتی معلم میکروفونِ یک دانش‌آموز را می‌بندد، نامش همان لحظه از همه‌ی صفحه‌ها پاک می‌شود،
     * حتی اگر خبرِ «ساکت شد» هنوز نرسیده باشد.
     */
    const speaking = speakingRaw.filter((uid) => {
        if (uid === me.id) return isMod || !!mine?.can_speak;
        const p = people.find((x) => x.id === uid);
        return !!p && p.online && (p.role !== 'student' || p.can_speak);
    });
    const speakingNames = speaking.map((uid) => (uid === me.id ? 'من' : people.find((p) => p.id === uid)?.name)).filter(Boolean);
    // ── تصویرها برای «تصویر در تصویر»، نوارِ کنار و «همه‌ی دوربین‌ها» ──
    // اول معلم (یا کسی که معلم برای همه سنجاق کرده)، بعد کسانی که تازه حرف زده‌اند، بعد بقیه
    speaking.forEach((u) => { lastSpoke.current[u] = Date.now(); });
    const nameOf = (uid) => (uid === me.id ? 'من' : people.find((p) => p.id === uid)?.name || (uid === room.teacher_id ? room.teacher : ''));
    const camTiles = (() => {
        const out = [];
        const seen = new Set();
        const add = (t) => { if (t && !seen.has(t.id)) { seen.add(t.id); out.push(t); } };
        if (isHost) {
            if (spotId && media === 'livekit' && tiles[spotId]?.cam && camOn(spotId)) add({ id: spotId, track: tiles[spotId].cam, main: true, pinned: true });
            add({ id: me.id, track: local.cam || null, mirror: true, main: !spotId, label: 'من' });
        } else {
            const mid = spotId && (media === 'livekit' ? tiles[spotId]?.cam && camOn(spotId) : camOn(spotId)) ? spotId : room.teacher_id;
            add({ id: mid, track: mainCam || null, main: true, pinned: mid === spotId && !!spotId, label: mid === spotId ? undefined : mainCamLabel });
            if (mid !== room.teacher_id) add({ id: room.teacher_id, track: media === 'livekit' && camOn(room.teacher_id) ? hostTiles.cam || null : null });
            if (local.cam) add({ id: me.id, track: local.cam, mirror: true, label: 'من' });
        }
        const others = (media === 'livekit' || isHost) ? Object.entries(tiles)
            .map(([uid, t]) => ({ id: Number(uid), track: t.cam }))
            .filter((c) => c.track && camOn(c.id) && !seen.has(c.id) && camAllowed(c.id)) : [];
        others.sort((a, b) => ((lastSpoke.current[b.id] || 0) - (lastSpoke.current[a.id] || 0)) || String(nameOf(a.id)).localeCompare(String(nameOf(b.id)), 'fa'));
        others.forEach((c) => add({ ...c, pinned: c.id === spotId }));
        return out.map((t) => ({ ...t, name: t.label || nameOf(t.id), spk: speaking.includes(t.id) }));
    })();
    // دانش‌آموز: فقط دوربین‌هایی گرفته می‌شود که همین حالا جایشان روی صفحه هست (معلم، سنجاق‌شده، و آخرین گوینده‌ها)
    const camsOn = media === 'livekit' && !isMod
        ? people.filter((p) => p.id !== me.id && p.id !== room.teacher_id && p.id !== spotId && p.online && camOn(p.id) && camAllowed(p.id)).map((p) => p.id)
            .sort((a, b) => ((lastSpoke.current[b] || 0) - (lastSpoke.current[a] || 0)) || a - b)
        : [];
    const camCap = gallery ? (window.innerWidth < 600 ? 9 : 24) : kidFull ? 0 : camView === 'side' ? (window.innerWidth < 600 ? 6 : 12) : (window.innerWidth < 600 ? 3 : 6);
    const camWant = media !== 'livekit' || isMod ? null
        : [...(kidFull && stage !== 'cam' ? [] : [room.teacher_id, spotId].filter(Boolean)), ...camsOn.slice(0, camCap)];
    const camHidden = Math.max(0, camsOn.length - camCap);
    const camWantSent = useRef({ tr: null, key: '' });
    useEffect(() => {
        const key = camWant ? camWant.join(',') : 'all';
        if (!tr.current?.setWanted || (camWantSent.current.tr === tr.current && camWantSent.current.key === key)) return;
        camWantSent.current = { tr: tr.current, key };
        tr.current.setWanted(camWant);
    });
    const setCamPref = (v) => { setCamView(v); savePref('oc-camview', v === 'side' ? 'side' : ''); };
    /** یک کاشیِ تصویر: کادرِ سبز برای کسی که حرف می‌زند، 📌 برای «تصویرِ اصلیِ همه» (فقط معلم). */
    const camTile = (t, { cls = '', click = true, avatar = 56 } = {}) => (
        <div key={t.id} className={`oc-tile ${t.main ? 'main' : ''} ${t.spk ? 'spk' : ''} ${t.pinned ? 'pinned' : ''} ${t.track ? '' : 'noc'} ${cls}`}
            data-cam={isMod ? t.id : undefined} onClick={isMod && click ? () => setViewer(t.id) : undefined}
            role={isMod && click ? 'button' : undefined} aria-label={isMod && click ? `بزرگ دیدنِ تصویرِ ${t.name}` : undefined}>
            {t.track ? <Vid track={t.track} mirror={t.mirror} /> : <span className="oc-tile-av"><Avatar id={t.id} name={t.name} size={avatar} /></span>}
            <span className="oc-tile-l">{t.spk && <i aria-hidden="true">🎙️</i>}{t.name}{t.pinned && <i title="همه این تصویر را بزرگ می‌بینند"> · 📌</i>}</span>
            {isHost && t.id !== me.id && (
                <button type="button" className={`oc-pin ${t.pinned ? 'on' : ''}`} onClick={(e) => { e.stopPropagation(); spot(t.pinned ? null : t.id); }}
                    title={t.pinned ? 'برداشتن از تصویرِ اصلی' : 'تصویرِ اصلیِ همه شود'} aria-label={t.pinned ? 'برداشتن از تصویرِ اصلی' : 'تصویرِ اصلیِ همه شود'}>📌</button>
            )}
        </div>
    );
    const narrow = typeof window !== 'undefined' && window.innerWidth < 600;
    const floatTiles = camTiles.filter((t) => t.track && !(stage === 'cam' && t.main)).slice(0, narrow ? 4 : 7);
    const sideOn = camView === 'side' && !kidFull && !gallery && camTiles.some((t) => t.track);
    // «همه‌ی دوربین‌ها»: بی‌دوربین‌هایی که الان حرف می‌زنند هم با عکسِ نام دیده شوند
    const galTiles = [
        ...camTiles.filter((t) => t.track || t.main),
        ...speaking.filter((u) => !camTiles.some((t) => t.id === u) && people.some((p) => p.id === u)).map((u) => ({ id: u, track: null, name: nameOf(u), spk: true })),
    ];
    /**
     * «همه‌ی دوربین‌ها»: بزرگ‌ترین اندازه‌ای که همه بدونِ پیمایش جا شوند (نسبتِ ۴:۳).
     * از ۳ نفر به بالا تصویرِ اول (معلم یا کسی که سنجاق شده) دو برابر است.
     */
    const galGrid = (() => {
        const n = galTiles.length; const gap = 8;
        const Wc = Math.max(100, galBox.w - 20); const Hc = Math.max(80, galBox.h - 20);
        const big = n >= 3; const cells = n + (big ? 3 : 0);
        let best = { c: 1, w: 0 };
        for (let c = big ? 2 : 1; c <= Math.max(1, cells); c += 1) {
            const r = Math.ceil(cells / c) + (big && c === 2 ? 0 : 0);
            const w = Math.min((Wc - gap * (c - 1)) / c, ((Hc - gap * (r - 1)) / r) * (4 / 3));
            if (w > best.w) best = { c, w };
        }
        const w = Math.max(60, Math.floor(best.w)); const h = Math.floor(w * 0.75);
        return { big, style: { gridTemplateColumns: `repeat(${best.c}, ${w}px)`, gridAutoRows: `${h}px` } };
    })();
    // همه‌ی دوربین‌های روشن (برای «سینمای دوربین»ِ معلم)
    const camList = [
        ...(local.cam ? [{ id: me.id, name: 'من', track: local.cam, mirror: true }] : []),
        ...Object.entries(tiles).map(([uid, t]) => ({ id: Number(uid), track: t.cam })).filter((c) => c.id !== me.id && c.track && camOn(c.id))
            .map((c) => ({ ...c, name: people.find((p) => p.id === c.id)?.name || (c.id === room.teacher_id ? room.teacher : '') }))
            .sort((a, b) => (a.id === room.teacher_id ? -1 : b.id === room.teacher_id ? 1 : String(a.name).localeCompare(String(b.name), 'fa'))),
    ];
    const toggleFs = () => {
        const next = !fs;
        setFs(next);
        try {
            if (next) document.documentElement.requestFullscreen?.()?.catch?.(() => {});
            else if (document.fullscreenElement) document.exitFullscreen?.();
        } catch { /* مرورگر اجازه نداد؛ حالتِ تمام‌صفحه‌ی خودِ صفحه کافی است */ }
    };

    // ── تخته ─────────────────────────────────────────────────────────
    const saveRef = useRef(null);
    const kidOut = useRef([]);
    const kidBusy = useRef(false);
    /** کانالِ زنده‌ی تخته سالم است؟ (معلم همیشه؛ دانش‌آموز فقط وقتی ضربانِ تخته‌ی معلم می‌رسد) */
    const chanLive = useCallback(() => !!tr.current?.dataOpen() && (isHost || Date.now() - lastHb.current < 9000), [isHost]);

    /** پیامِ تخته را روی تخته اعمال کن. */
    const applyBoardMsg = useCallback((msg) => {
        if (msg.t === 'op' && msg.op) board.current?.add(msg.op);
        else if (msg.t === 'undo') board.current?.undo(msg.id);
        else if (msg.t === 'bg') { board.current?.setBg(msg.bg); loaded.current.bg = msg.bg; }
    }, []);

    /**
     * صفحه‌هایی که معلم از رویشان ورق زد ولی ذخیره‌شان نرسید (اینترنتِ ضعیف): page → { bg, ops, known }.
     * known: خط‌هایی که قبلاً روی سرور بود؛ اگر حالا نیست یعنی دانش‌آموز پاکش کرده و برنمی‌گردد.
     */
    const outbox = useRef(new Map());
    const outT = useRef(null);
    const mergeUnsaved = (serverOps, e) => {
        const have = new Set(serverOps.map((o) => o.id));
        const mine = new Set(e.ops.map((o) => o.id));
        return [...serverOps.filter((o) => mine.has(o.id) || !e.known.has(o.id)), ...e.ops.filter((o) => !have.has(o.id) && !e.known.has(o.id))];
    };
    const outBusy = useRef(false);
    const keepForLater = (p, bg, ops, known, at = Date.now()) => {
        const old = outbox.current.get(p);
        if (old && old.at > at) return;
        outbox.current.set(p, { bg, ops, known, at });
        if (!outT.current) outT.current = setTimeout(() => flushOutbox(), 3000);
    };
    const flushOutbox = useCallback(async () => {
        clearTimeout(outT.current); outT.current = null;
        if (outBusy.current) return;
        outBusy.current = true;
        for (const [p, e] of [...outbox.current]) {
            if (loaded.current.page === p) { saveRef.current?.(true); continue; }   // همین صفحه باز است؛ ذخیره‌ی عادی انجامش می‌دهد
            try {
                const { data } = await axios.get(R('board'), { params: { page: p }, timeout: 15000 });
                await axios.post(R('board.save'), { page: p, bg: e.bg, ops: JSON.stringify(mergeUnsaved(Array.isArray(data.ops) ? data.ops : [], e)), base: data.version }, { timeout: 20000 });
                if (outbox.current.get(p) === e) outbox.current.delete(p);
            } catch (err) {
                if ([403, 404, 422].includes(err?.response?.status)) outbox.current.delete(p);   // صفحه دیگر نیست
            }
        }
        outBusy.current = false;
        if (outbox.current.size && !outT.current) outT.current = setTimeout(() => flushOutbox(), 3000);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const loadPage = useCallback(async (p, merge = false, tries = 0) => {
        // همان صفحه همین حالا در راه است → درخواستِ تکراری نفرست
        if (loadingPg.current && loadingPg.current.page === p && Date.now() - loadingPg.current.at < 8000 && !tries) return;
        const my = ++loadSeq.current;
        loadingPg.current = { page: p, at: Date.now() };
        try {
            const { data } = await axios.get(R('board'), { params: { page: p }, timeout: 15000 });
            if (my !== loadSeq.current) return;   // درخواستِ تازه‌تری جایش را گرفته
            loadingPg.current = null;
            let ops = Array.isArray(data.ops) ? data.ops : [];
            let resave = false;
            const have = new Set(ops.map((o) => o.id));
            if (merge && board.current) {
                // معلم: کارهای هنوز ذخیره‌نشده را نگه می‌دارد تا با نوشته‌ی بچه پاک نشوند؛
                // ولی خطی که قبلاً ذخیره بود و حالا روی سرور نیست یعنی دانش‌آموز پاکش کرده → برداشته می‌شود.
                const before = board.current.ops();
                const mine = new Set(before.map((o) => o.id));
                const keep = before.filter((o) => !have.has(o.id) && !savedIds.current.has(o.id));
                const gone = before.filter((o) => !have.has(o.id) && savedIds.current.has(o.id));
                const fresh = ops.filter((o) => !mine.has(o.id));
                ops = [...ops, ...keep];
                // آنچه از راهِ سرور آمده برای بچه‌هایی که کانالِ زنده دارند هم پخش شود
                fresh.slice(-200).forEach((op) => tr.current?.broadcast({ t: 'op', page: p, op }));
                gone.slice(-200).forEach((op) => tr.current?.broadcast({ t: 'undo', page: p, id: op.id }));
            } else if (isHost && outbox.current.has(p)) {
                // برگشت به صفحه‌ای که هنوز ذخیره‌اش نرسیده: نوشته‌های خودش هم باشد و دوباره ذخیره شود
                ops = mergeUnsaved(ops, outbox.current.get(p));
                resave = true;
            } else if (!isHost && board.current && loaded.current.page === p) {
                // دانش‌آموز: نوشته‌ی چند ثانیه‌ی اخیرِ خودش که هنوز به سرور نرسیده، نپرد
                const now = Date.now();
                ops = [...ops, ...ownOps.current.filter((x) => x.page === p && (now - x.at < 6000 || kidOut.current.some((b) => b.op?.id === x.op.id)) && !have.has(x.op.id)).map((x) => x.op)];
            }
            // خطی که معلم درست وسطِ ورق‌زدن کشیده و هنوز ذخیره نشده بود، در صفحه‌ی خودش می‌ماند
            const from = loaded.current.page;
            if (isHost && board.current && from >= 0 && from !== p) {
                const was = board.current.ops().slice();
                const ids = new Set(was.map((o) => o.id));
                if (was.some((o) => !savedIds.current.has(o.id)) || [...savedIds.current].some((id) => !ids.has(id))) {
                    keepForLater(from, board.current.bg(), was, savedIds.current);
                    setTimeout(() => flushOutbox(), 0);
                }
            }
            savedIds.current = have;
            loaded.current = { page: p, version: data.version, bg: data.bg };
            board.current?.load(ops, data.bg);
            if (resave) saveRef.current?.(true);
            // پیام‌هایی که وسطِ بارگذاری رسیده بودند (معلم همان لحظه شروع به نوشتن کرده)
            if (!isHost) {
                const now = Date.now();
                const mineNow = pendMsgs.current.filter((x) => x.msg.page === p && now - x.at < 20000);
                pendMsgs.current = pendMsgs.current.filter((x) => x.msg.page !== p && now - x.at < 20000);
                mineNow.forEach((x) => applyBoardMsg(x.msg));
            }
            // بزرگ‌نماییِ ذخیره‌شده‌ی همین صفحه (برای کسی که تازه آمده)؛ صفحه‌ی دیگر از اندازه‌ی کامل
            const v = stRef.current?.settings?.view;
            board.current?.setView(v && v.page === p ? v : null);
            viewApplied.current = v && v.page === p ? JSON.stringify(v) : '';
        } catch {
            if (my !== loadSeq.current) return;
            loadingPg.current = null;
            // سرور جواب نداد: خودش دوباره تلاش می‌کند (قبلاً تا تغییرِ بعدیِ کلاس، تخته خالی می‌ماند)
            const want = stRef.current?.settings?.page;
            if (tries < 6 && (want === undefined || want === p)) setTimeout(() => { if (loadSeq.current === my) loadPage(p, merge, tries + 1); }, Math.min(6000, 900 * (tries + 1)));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const saveBoard = useCallback((now = false) => {
        if (!isHost) return null;
        const run = async (retry = false) => {
            const p = loaded.current.page;
            if (p < 0 || !board.current) return;
            const ops = board.current.ops().slice();
            const bg = board.current.bg();
            const known = savedIds.current;
            const at = Date.now();
            try {
                const { data } = await axios.post(R('board.save'), { page: p, bg, ops: JSON.stringify(ops), base: loaded.current.version }, { timeout: 20000 });
                if ((outbox.current.get(p)?.at ?? 0) <= at) outbox.current.delete(p);
                if (loaded.current.page === p) { loaded.current.version = data.version; savedIds.current = new Set(ops.map((o) => o.id)); }
            } catch (e) {
                // یک دانش‌آموز همین‌وقت چیزی نوشته: اول نسخه‌ی تازه، بعد ذخیره‌ی دوباره
                if (e?.response?.status === 409 && !retry && loaded.current.page === p) { await loadPage(p, true, 1); return run(true); }
                // سرور جواب نداد → کمی بعد دوباره (تخته از کانالِ زنده به بچه‌ها رسیده است)
                if (!retry && loaded.current.page === p && !saveT.current) saveT.current = setTimeout(() => { saveT.current = null; queue(); }, 3000);
                // اگر همین حالا ورق زده شود این نوشته‌ها نباید از دست بروند: نگه داشته و پشتِ صحنه ذخیره می‌شوند
                if (![403, 404, 422].includes(e?.response?.status)) keepForLater(p, bg, ops, known, at);
            }
        };
        // ذخیره‌ها پشتِ سرِ هم (نه هم‌زمان) تا با خودشان تداخل نکنند
        const queue = () => { saveChain.current = saveChain.current.then(() => run()).catch(() => {}); return saveChain.current; };
        if (now) { clearTimeout(saveT.current); saveT.current = null; return queue(); }
        // هنگامِ نوشتنِ پیوسته هم هر ~۱ ثانیه ذخیره می‌شود (قبلاً تا مکثِ معلم صبر می‌کرد و بچه‌های بدونِ کانالِ زنده عقب می‌ماندند)
        if (!saveT.current) saveT.current = setTimeout(() => { saveT.current = null; queue(); }, 900);
        return null;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [loadPage]);

    saveRef.current = saveBoard;

    /** نوشته‌ی دانش‌آموز از راهِ سرور، وقتی اتصالِ مستقیم برقرار نیست — به‌ترتیب و با تلاشِ دوباره تا برسد. */
    const boardOpSend = useCallback(async (body) => {
        if (body) kidOut.current.push(body);
        if (kidBusy.current) return;
        kidBusy.current = true;
        try {
            for (let fails = 0; kidOut.current.length && fails < 10;) {
                try {
                    await axios.post(R('board.op'), kidOut.current[0], { timeout: 12000 });
                    kidOut.current.shift(); fails = 0;
                    sync.current?.fast(4000);
                } catch (e) {
                    const s = e?.response?.status;
                    if (s && s < 500 && s !== 429) { kidOut.current.shift(); continue; }   // معلم اجازه را بسته یا صفحه پر است
                    fails += 1;
                    await new Promise((r) => setTimeout(r, Math.min(5000, 800 * fails)));
                }
            }
        } finally { kidBusy.current = false; }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const send = useCallback((msg, except) => tr.current?.broadcast(msg, except), []);

    const onOp = useCallback((op) => {
        const p = loaded.current.page;
        const direct = chanLive();
        if (!isHost) {
            const now = Date.now();
            ownOps.current = [...ownOps.current.filter((x) => now - x.at < 8000 && x.op.id !== op.id), ...(op.k === '__undo' ? [] : [{ page: p, op, at: now }])];
            ownOpAt.current = now;
        }
        if (op.k === '__undo') {
            send({ t: 'undo', page: p, id: op.id });
            if (!isHost && !direct) boardOpSend({ page: p, kind: 'undo', id: op.id });
        } else {
            send({ t: 'op', page: p, op });
            if (!isHost && !direct) boardOpSend({ page: p, kind: 'op', op });
        }
        saveBoard();
    }, [send, saveBoard, boardOpSend, chanLive]);
    const onStroke = useCallback((s) => send({ t: 'stroke', page: loaded.current.page, ...s }), [send]);
    const onPtr = useCallback((x, y) => send({ t: 'ptr', x, y }), [send]);
    /** بزرگ‌نمایی/جابه‌جاییِ تخته (معلم یا دانش‌آموزِ مجاز) → برای همه. معلم آن را ذخیره هم می‌کند. */
    const viewApplied = useRef('');
    const observersSeen = useRef(new Set());
    const viewSaveT = useRef(null);
    const saveView = useCallback((v) => {
        clearTimeout(viewSaveT.current);
        viewSaveT.current = setTimeout(() => { axios.post(R('control'), { action: 'view', value: v }).catch(() => {}); }, 700);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    const onView = useCallback((v) => {
        const msg = { t: 'view', page: loaded.current.page, z: v.z, x: v.x, y: v.y };
        ownViewAt.current = Date.now();
        viewApplied.current = JSON.stringify({ page: msg.page, z: v.z, x: v.x, y: v.y });
        send(msg);
        if (isHost) saveView({ page: msg.page, z: v.z, x: v.x, y: v.y });
    }, [send, isHost, saveView]);

    /**
     * «ضربانِ تخته»: معلم هر ~۲٫۵ ثانیه امضای کوتاهِ تخته‌اش را می‌فرستد. پیام‌های مطمئن به‌ترتیب می‌رسند،
     * پس اگر امضای دانش‌آموز فرق داشت یعنی واقعاً چیزی جا مانده (قطعیِ کوتاه، ورودِ دیرهنگام…) و همان لحظه ترمیم می‌شود.
     */
    const onHeartbeat = (msg) => {
        lastHb.current = Date.now();
        const b = board.current;
        if (!b || phaseRef.current !== 'in') return;
        if (msg.page !== loaded.current.page) {
            if (msg.page !== stRef.current?.settings?.page) sync.current?.now();   // معلم ورق زده و من هنوز خبر ندارم
            return;
        }
        if (loadingPg.current) return;
        if (msg.bg && msg.bg !== b.bg()) { b.setBg(msg.bg); loaded.current.bg = msg.bg; }
        if (Date.now() - ownViewAt.current > 3000) {
            const v = msg.v ? { z: msg.v[0], x: msg.v[1], y: msg.v[2] } : { z: 1, x: 0, y: 0 };
            const cur = b.view();
            if (Math.abs(cur.z - v.z) > 0.01 || Math.abs(cur.x - v.x) > 2 || Math.abs(cur.y - v.y) > 2) b.setView(v);
        }
        if (Date.now() - ownOpAt.current < 3500) return;   // نوشته‌ی خودم هنوز در راهِ معلم است
        if (b.sig() === msg.sig) { repair.current.n = 0; clearTimeout(repair.current.t); return; }
        const r = repair.current; const now = Date.now();
        if (now - r.at < [0, 3500, 7000, 14000, 30000][Math.min(r.n, 4)]) return;
        r.at = now; r.n += 1;
        const pg = msg.page;
        tr.current?.sendTo(room.teacher_id, { t: 'need', page: pg });
        // اگر نسخه‌ی کامل از کانالِ زنده نرسید، از سرور بخوان
        clearTimeout(r.t);
        r.t = setTimeout(() => { if (loaded.current.page === pg) loadPage(pg, false, 1); }, 3200);
    };

    /** نسخه‌ی کاملِ تخته از معلم (چند تکه). */
    const onSnap = (msg) => {
        if (msg.via === 'server') { clearTimeout(repair.current.t); if (msg.page === loaded.current.page) loadPage(msg.page, false, 1); return; }
        let buf = snapBuf.current;
        if (!buf || buf.sid !== msg.sid) buf = snapBuf.current = { sid: msg.sid, parts: [], got: 0 };
        if (buf.parts[msg.i] === undefined) { buf.parts[msg.i] = msg.ops || []; buf.got += 1; }
        if (buf.got < msg.of) return;
        snapBuf.current = null;
        clearTimeout(repair.current.t);
        if (msg.page !== loaded.current.page || !board.current) return;
        let ops = buf.parts.flat();
        const have = new Set(ops.map((o) => o.id));
        const now = Date.now();
        ops = [...ops, ...ownOps.current.filter((x) => x.page === msg.page && now - x.at < 6000 && !have.has(x.op.id)).map((x) => x.op)];
        board.current.load(ops, msg.bg || board.current.bg());
        loaded.current.bg = msg.bg || loaded.current.bg;
    };

    /** معلم: نسخه‌ی کاملِ تخته برای کسانی که خواسته‌اند — تکه‌تکه تا هر پیام سبک بماند. */
    const sendSnap = () => {
        const b = board.current; const t = tr.current;
        const now = Date.now();
        const ids = [...needers.current.entries()].filter(([, at]) => now - at < 2000).map(([uid]) => uid);
        for (const [uid, at] of needers.current) if (now - at > 60000) needers.current.delete(uid);
        const p = loaded.current.page;
        if (!b || !t || !ids.length || p < 0) return;
        const many = (m) => (t.sendMany ? t.sendMany(ids, m) : ids.forEach((u) => t.sendTo(u, m)));
        const chunks = [[]]; let size = 0; let big = false;
        for (const o of b.ops()) {
            const l = JSON.stringify(o).length;
            if (l > 12000) big = true;
            if (size + l > 7000 && chunks[chunks.length - 1].length) { chunks.push([]); size = 0; }
            chunks[chunks.length - 1].push(o); size += l;
        }
        if (big || chunks.length > 80) {
            // تخته‌ی خیلی سنگین: از سرور خوانده شود (اول ذخیره، بعد خبر)
            Promise.resolve(saveBoard(true)).then(() => many({ t: 'snap', page: p, via: 'server' }));
            return;
        }
        const sid = Math.random().toString(36).slice(2, 8);
        chunks.forEach((ops, i) => many({ t: 'snap', page: p, sid, i, of: chunks.length, bg: b.bg(), ops }));
    };

    /** پیام از کانالِ داده. */
    const onData = useCallback((from, msg) => {
        if (!msg || typeof msg !== 'object') return;
        const curPage = loaded.current.page;
        const sender = stRef.current?.people?.find((p) => p.id === from);
        const fromHost = from === room.teacher_id;
        // ── ترمیمِ تخته ──
        if (msg.t === 'need') {
            // دانش‌آموزی فهمیده تخته‌اش با معلم یکی نیست → نسخه‌ی کامل را برایش بفرست (چند نفر با هم، یک‌جا)
            if (!isHost || msg.page !== curPage || !sender) return;
            const last = needers.current.get(from) || 0;
            if (Date.now() - last < 2500) return;
            needers.current.set(from, Date.now());
            clearTimeout(needT.current);
            needT.current = setTimeout(sendSnap, 250);
            return;
        }
        if (msg.t === 'hb') { if (!isHost && fromHost) { if (Array.isArray(msg.spk)) setSpeaking(msg.spk); onHeartbeat(msg); } return; }
        if (msg.t === 'snap') { if (!isHost && fromHost) onSnap(msg); return; }
        // معلم: نوشته‌ی دانش‌آموزی که اجازه‌ی تخته دارد را ثبت و برای بقیه پخش کن
        if (isHost && ['op', 'stroke', 'undo', 'view'].includes(msg.t)) {
            if (!sender?.can_draw || msg.page !== curPage) return;
            if (msg.t === 'view') {
                board.current?.setView(msg);
                send(msg, from);
                saveView({ page: msg.page, z: msg.z, x: msg.x, y: msg.y });
                return;
            }
            if (msg.t === 'op' && msg.op) { board.current?.add({ ...msg.op, by: from }); saveBoard(); }
            if (msg.t === 'undo') { board.current?.undo(msg.id); saveBoard(); }
            if (msg.t === 'stroke') board.current?.stroke(msg);
            send(msg, from);
            return;
        }
        if (msg.t === 'ms' && typeof msg.ms === 'string') {
            setLiveMs((m) => ({ ...m, [from]: { ms: msg.ms.slice(0, 40), at: Date.now() } }));
            return;
        }
        if (msg.t === 'speak') { if (!isHost && fromHost) setSpeaking(msg.uids); return; }
        if (msg.t === 'react') {
            // معلم شکلک‌های بچه‌ها را خاموش کرده: نه نمایش، نه پخش برای بقیه
            if (!fromHost && sender?.role === 'student' && stRef.current?.settings?.reactions === false) return;
            showReact(msg.e, msg.name || sender?.name);
            if (isHost) send({ t: 'react', e: msg.e, name: sender?.name }, from);
            return;
        }
        if (!fromHost && !isHost) return;
        if (msg.t === 'op' || msg.t === 'undo' || msg.t === 'bg') {
            if (msg.page === curPage && !(loadingPg.current && loadingPg.current.page === msg.page)) applyBoardMsg(msg);
            else if (!isHost) {
                // صفحه هنوز آماده نیست (معلم تازه ورق زده یا من تازه آمده‌ام) → نگه دار و بعد از آماده شدن اعمال کن؛
                // قبلاً این پیام‌ها دور ریخته می‌شد و تخته‌ی دانش‌آموز «سفید» می‌ماند.
                pendMsgs.current.push({ at: Date.now(), msg });
                if (pendMsgs.current.length > 400) pendMsgs.current.splice(0, pendMsgs.current.length - 400);
                if (msg.page !== stRef.current?.settings?.page) sync.current?.now();
            }
        } else if (msg.t === 'stroke' && msg.page === curPage) board.current?.stroke(msg);
        else if (msg.t === 'ptr') board.current?.pointer(msg.x, msg.y);
        else if (msg.t === 'view' && msg.page === curPage) { board.current?.setView(msg); viewApplied.current = JSON.stringify({ page: msg.page, z: msg.z, x: msg.x, y: msg.y }); }
        else if (msg.t === 'sync') sync.current?.now();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const showReact = (e, name) => {
        const id = Math.random();
        setReacts((r) => [...r.slice(-14), { id, e, name, x: 10 + Math.random() * 70 }]);
        setTimeout(() => setReacts((r) => r.filter((x) => x.id !== id)), 2600);
    };

    // ── ادمینِ کل در کلاسِ مستقل: معلم شدن / بازگرداندن ──
    const takeover = async (back) => {
        if (!window.confirm(back ? 'کلاس به معلمِ خودش برگردانده شود؟' : 'کلاس را در دست بگیرید؟ شما معلمِ کلاس می‌شوید و معلمِ فعلی کنترل‌های ناظر را خواهد داشت.')) return;
        try {
            await axios.post(R('takeover'), { back });
            try { sessionStorage.setItem('oc-host-changed', String(room.id)); } catch { /* */ }
            window.location.reload();
        } catch (e) { toast(e?.response?.data?.message || 'انجام نشد.', 'error'); }
    };
    useEffect(() => {
        try {
            if (sessionStorage.getItem('oc-host-changed') === String(room.id)) {
                sessionStorage.removeItem('oc-host-changed');
                toast(me.role === 'host' ? '👩‍🏫 حالا شما معلمِ کلاس هستید؛ «ورود به کلاس» را بزنید.' : '🔄 معلمِ کلاس عوض شد؛ دوباره «ورود به کلاس» را بزنید.', 'info');
            }
        } catch { /* */ }
    }, []); // eslint-disable-line react-hooks/exhaustive-deps

    // ── داده‌ی همگام‌سازی ────────────────────────────────────────────
    const onSync = useCallback((d) => {
        if (d.now) setSkew(d.now - Date.now());
        if (d.kicked) { setPhase('kicked'); cleanup(); return; }
        if (d.status === 'ended') { setPhase('ended'); cleanup(); return; }
        if (d.rejoin || (d.status === 'live' && !mineRef.current && phaseRef.current === 'waiting')) { join(true); return; }
        // کلاسِ مستقل: معلمِ کلاس عوض شد (ادمین در دست گرفت/برگرداند) → صفحه یک بار تازه شود تا نقش‌ها و اتصال‌ها
        // (دوربینِ معلم، همگام‌سازیِ تخته) با معلمِ تازه درست شوند
        if (config.space && d.tid && d.tid !== room.teacher_id) {
            try { sessionStorage.setItem('oc-host-changed', String(room.id)); } catch { /* */ }
            window.location.reload();
            return;
        }
        if (d.status !== 'live') { setWait(d.starts_ms || null); return; }
        if (d.nets !== undefined) {
            const k = JSON.stringify(d.nets || null);
            if (k !== netsKey.current) { netsKey.current = k; setNets(d.nets || null); }
        }
        if ('exok' in d) setExamOk(!!d.exok);
        if ('exam' in d) {
            setExam(d.exam || null);
            // معلم: در طولِ آزمون نظارت تندتر به‌روز شود
            if (isMod && d.exam && d.exam.phase !== 'end') sync.current?.fast(3000);
        }
        if (d.me) {
            const prev = mineRef.current;
            mineRef.current = d.me;
            setMine(d.me);
            // بی‌اجازه = میکروفون/دوربین خاموش، در «هر» همگام‌سازی (نه فقط لحظه‌ی بستنِ اجازه).
            // قبلاً اگر آن لحظه دیده نمی‌شد (برگشت از برنامه‌ی دیگر، ورودِ دوباره، پاسخِ کند)، میکروفون باز می‌ماند.
            if (!isMod && !d.me.can_speak && localRef.current.mic && !closing.current.mic) {
                closing.current.mic = true;
                toggleMic(false).finally(() => { closing.current.mic = false; });
                toast(prev?.can_speak ? '🎤 معلم میکروفونت را بست.' : stRef.current?.settings?.hands === false ? '🎤 میکروفون بسته شد.' : '🎤 میکروفون بسته شد؛ برای صحبت دست بالا کن.', 'info');
            }
            if (!isMod && !d.me.can_video && localRef.current.cam && !closing.current.cam) {
                closing.current.cam = true;
                toggleCam(false).finally(() => { closing.current.cam = false; });
            }
            if (prev && !prev.can_speak && d.me.can_speak && !isMod) toast('🎤 معلم اجازه‌ی صحبت داد! دکمه‌ی میکروفون را بزن.', 'success');
            if (prev && !prev.can_video && d.me.can_video && !isMod) toast('🎥 معلم اجازه‌ی دوربین داد! دکمه‌ی «دوربین» پایینِ صفحه را بزن تا روشن شود.', 'success');
            if (prev && !prev.can_draw && d.me.can_draw && !isMod) toast('✏️ حالا می‌توانی روی تخته بنویسی!', 'success');
            if (prev && d.me.stars > prev.stars) { showReact('⭐', 'معلم'); toast('⭐ آفرین! از معلم ستاره گرفتی.', 'success'); }
            if (!isMod && d.me.nudge && nudgeSeen.current !== d.me.nudge.id) { nudgeSeen.current = d.me.nudge.id; setNudge(d.me.nudge); }
        }
        for (const s of d.signals || []) tr.current?.handleSignal(s);
        if (d.state) {
            const s = d.state;
            const prevS = stRef.current;
            // معلم/ناظر: دانش‌آموزِ بیرون‌گذاشته‌ای که تازه «در زده»
            if (isMod) {
                for (const r of s.removed || []) {
                    if (r.knock && Date.now() - r.knock < KNOCK_MS && knockSeen.current[r.id] !== r.knock) {
                        const first = !knockSeen.current[r.id];
                        knockSeen.current[r.id] = r.knock;
                        if (first) toast(`🙋 «${r.name}» که بیرون گذاشته شده، می‌خواهد برگردد. در «👥 نفرات» با «🚪 اجازه‌ی برگشت» راهش بدهید.`, 'info');
                    }
                }
            }
            if (!isMod && prevS && (prevS.settings?.hands !== false) !== (s.settings?.hands !== false)) {
                toast(s.settings?.hands === false ? '🔒 معلم فعلاً «دست بالا» را بسته است.' : '✋ حالا دوباره می‌توانی دست بالا کنی.', 'info');
            }
            stRef.current = s;
            setSt(s);
            if (s.messages?.length) {
                setMsgs((old) => {
                    const ids = new Set(old.map((m) => m.id));
                    const add = s.messages.filter((m) => !ids.has(m.id));
                    if (add.length && add.some((m) => m.uid !== me.id)) setUnread((u) => u + add.filter((m) => m.uid !== me.id).length);
                    if (!add.length) return (s.hidden || []).some((h) => old.some((m) => m.id === h)) ? old.filter((m) => !s.hidden.includes(m.id)) : old;
                    return [...old, ...add].filter((m) => !(s.hidden || []).includes(m.id)).sort((a, b) => a.id - b.id).slice(-200);
                });
            } else if (s.hidden?.length) {
                setMsgs((old) => old.filter((m) => !s.hidden.includes(m.id)));
            }
            // تخته: صفحه عوض شده یا (بدونِ کانالِ داده) نسخه‌ی تازه آمده
            const pg = s.settings.page;
            const ver = s.pages.find((x) => x.page === pg)?.version ?? 0;
            // تصویرِ دو صفحه‌ی بعد از پیش بارگذاری شود تا ورقِ فایلِ درس فوری عوض شود
            for (const x of s.pages) {
                if (x.page > pg && x.page <= pg + 2 && typeof x.bg === 'string' && x.bg.startsWith('/')) preloadImg(x.bg);
            }
            const live = chanLive();
            if (loaded.current.page !== pg) loadPage(pg);
            else if (isHost && ver > loaded.current.version) loadPage(pg, true);
            // بدونِ کانالِ زنده (یا وقتی ضربانِ تخته‌ی معلم نمی‌رسد): تخته از سرور می‌آید و همگام‌سازی تندتر می‌شود
            else if (!isHost && ver > loaded.current.version && !live) { loadPage(pg); sync.current?.fast(5000); }
            if (!isHost && loaded.current.page === pg && !loadingPg.current) {
                // بزرگ‌نمایی از راهِ سرور (برای کسی که اتصالِ مستقیم ندارد)
                if (!live && s.settings.view && s.settings.view.page === pg) {
                    const vs = JSON.stringify(s.settings.view);
                    if (vs !== viewApplied.current) { viewApplied.current = vs; board.current?.setView(s.settings.view); }
                }
                // زمینه‌ی صفحه (اسلاید/صفحه‌ی کتاب) — همیشه بررسی می‌شود؛ قبلاً اگر معلم یک بار بزرگ‌نمایی کرده بود
                // این بررسی از کار می‌افتاد و تصویرِ صفحه‌ی تازه‌آماده‌شده به دانش‌آموز نمی‌رسید.
                const nbg = s.pages.find((x) => x.page === pg)?.bg;
                const cur = board.current?.bg();
                if (nbg && cur && nbg !== cur && (!live || cur === 'blank')) { board.current?.setBg(nbg); loaded.current.bg = nbg; }
            }
            // معلم: ورودِ ناظم/مدیر به کلاس اطلاع داده شود
            if (isHost) {
                const obs = s.people.filter((p) => p.role === 'observer' && p.online);
                for (const o of obs) if (!observersSeen.current.has(o.id)) toast(`🛡️ ${o.name} (ناظر) وارد کلاس شد.`, 'info');
                observersSeen.current = new Set(obs.map((o) => o.id));
            }
            if (isHost) {
                // ناظر هم (مثلِ دانش‌آموزِ دارای اجازه) برای بچه‌ها پخش شود
                tr.current?.setSpeakers(s.people.filter((p) => p.id !== me.id && (p.role !== 'student' || p.can_speak)).map((p) => p.id));
            }
        }
        if (isHost && stRef.current) tr.current?.ensure(stRef.current.people);
        if (!isHost && tr.current && !tr.current.connected() && Date.now() - helloAt.current > 14000) {
            helloAt.current = Date.now();
            tr.current.hello();
        }
        // آمار همین‌جا خوانده شود: restartMedia() ممکن است پیش از اجرای setLink مقدارِ tr.current را null کند
        const stats = tr.current?.stats?.();
        if (stats) setLink((l) => ({ ...l, ...stats }));
        // LiveKit دیگر تلاش نمی‌کند (یا اولِ کار وصل نشد): هر ۳۰ ثانیه خودکار از نو
        if (phaseRef.current === 'in' && joinedAt.current && Date.now() - joinedAt.current > 15000 && lkDown() && Date.now() - restartAt.current > 30000) restartMedia();
        // دانش‌آموزی که پس از ۲۵ ثانیه هنوز صدا ندارد: پیامِ روشن + دکمه‌ی تلاشِ دوباره
        if (!isHost && joinedAt.current && Date.now() - joinedAt.current > 25000 && !tr.current?.connected()) {
            setLink((l) => (l.state === 'nortc' || l.state === 'failed' ? l : { ...l, state: 'failed' }));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const phaseRef = useRef(phase);
    phaseRef.current = phase;

    // ── ورود ─────────────────────────────────────────────────────────
    const startMedia = async () => {
        if (tr.current || mediaBusy.current) return;
        mediaBusy.current = true;
        const common = {
            me: me.id, isHost, hostId: room.teacher_id,
            onTrack: (uid, slot, track, sid, old) => setTiles((t) => {
                // پایانِ track قدیمی، track تازه‌ای را که زودتر رسیده پاک نکند
                if (!track && old && t[uid]?.[slot] && t[uid][slot] !== old) return t;
                return { ...t, [uid]: { ...(t[uid] || {}), [slot]: track } };
            }),
            onData,
            onSpeaking: (uids) => {
                setSpeaking(uids);
                // معلم در حالت داخلی گوینده‌ها را برای همه پخش می‌کند (در LiveKit خودش همه را می‌فهمد)
                if (isHost && media !== 'livekit') {
                    const ok = (uids || []).filter((u) => { const p = stRef.current?.people?.find((x) => x.id === u); return u === me.id || (p && (p.role !== 'student' || p.can_speak)); });
                    tr.current?.broadcast({ t: 'speak', uids: ok });
                }
            },
            onPeer: (uid, state, open) => { if (!isHost || media === 'livekit') setLink((l) => ({ ...l, state, open })); const st = tr.current?.stats?.(); if (st) setLink((l) => ({ ...l, ...st })); },
        };
        try {
            if (media === 'livekit') {
                // توکن و کتابخانه هم‌زمان (کتابخانه از لابی پیش‌بارگذاری شده است)
                const [{ data }, lk] = await Promise.all([axios.get(R('token')), import('@/online/lk')]);
                const createLk = lk.default;
                const t = await createLk({ ...common, url: data.url, token: data.token });
                tr.current = t;
                // میکروفون/دوربینی که در حینِ اتصال (یا پیش از اتصالِ دوباره) روشن شده، منتشر شود
                const L = localRef.current;
                if (L.mic) await t.setMic(L.mic);
                if (L.cam) await t.setCam(L.cam);
                if (L.screen && isHost) await t.setScreen(L.screen);
                const ma = playTracks.current.audio || screenAudio.current;
                if (ma && isHost) await t.setMediaAudio(ma);
            } else {
                tr.current = createMesh({ ...common, ice: config.ice, budget: config.budget, signal: (to, kind, payload) => { sync.current?.fast(); return axios.post(R('signal'), { to, kind, payload }); } });
                if (!isHost) { helloAt.current = Date.now(); tr.current.hello(); }
            }
        } catch (e) {
            console.warn('[online] media', e);
            setLinkErr(String(e?.response?.data?.message || e?.message || e).slice(0, 160));
            netstat.netEvent('media_fail', String(e?.response?.status || e?.message || e).slice(0, 120));
            setLink((l) => ({ ...l, state: 'failed', open: false }));
            toast('اتصالِ صدا و تصویر برقرار نشد؛ تخته و گفت‌وگو کار می‌کند.', 'error');
        } finally { mediaBusy.current = false; }
    };
    /** LiveKit: وقتی اتصال کاملاً از دست رفته (یا اصلاً برقرار نشده)، از نو وصل شو. */
    const restartMedia = async () => {
        if (media !== 'livekit' || mediaBusy.current || phaseRef.current !== 'in') return;
        restartAt.current = Date.now();
        try { tr.current?.close(); } catch { /* */ }
        tr.current = null;
        setTiles({});
        setLinkErr(null);
        setLink((l) => ({ ...l, state: 'connecting', open: false }));
        await startMedia();
    };
    const lkDown = () => media === 'livekit' && (!tr.current || tr.current.dead?.());

    const join = async (silent = false) => {
        if (joiningRef.current || (silent && Date.now() < joinHold.current)) return;
        joiningRef.current = true;
        setJoining(true); setJoinErr(null);
        unlockAudio();
        try {
            const { data } = await axios.post(R('join'));
            if (!sync.current) {
                sync.current = new RoomSync(R('sync'), (d) => onSync(d), (e, n) => { if (n === 3) toast('اتصال به سرور ضعیف است…', 'error'); });
            }
            if (data.waiting) {
                setPhase('waiting'); setWait(data.starts_ms || null);
                sync.current.start();
                return;
            }
            setPhase('in');
            joinedAt.current = Date.now();
            // نوعِ شبکه و دستگاه (برای گزارش: «همه‌ی قطعی‌ها روی اینترنتِ همراه بود؟»)
            try {
                const c = navigator.connection;
                const dev = /iPhone|iPad|iPod/.test(navigator.userAgent) ? 'iOS' : /Android/.test(navigator.userAgent) ? 'Android' : /Mac/.test(navigator.platform || '') ? 'Mac' : 'PC';
                netstat.netEvent('join', [dev, c?.type, c?.effectiveType, c?.downlink ? `${c.downlink}Mb` : null].filter(Boolean).join(' '));
            } catch { /* */ }
            // مرورگری که WebRTC ندارد: فقط تخته/گفت‌وگو/سؤال (معلم بیهوده تلاشِ اتصال نکند)
            const rtc = media === 'livekit' || typeof window.RTCPeerConnection === 'function';
            sync.current.ms = rtc ? 'ready' : 'nortc';
            if (!rtc) setLink((l) => ({ ...l, state: 'nortc' }));
            if (data.v) sync.current.v = 0;  // وضعیتِ کامل را دوباره بگیر
            onSync(data);
            sync.current.start();
            sync.current.fast(8000);
            await startMedia();
        } catch (e) {
            // بیرون‌گذاشته: سرور «در زدن» را برای معلم ثبت کرد؛ منتظرِ اجازه بمان
            if (e?.response?.data?.kicked) { cleanup(); setPhase('kicked'); setKnock('wait'); return; }
            const msg = e?.response?.data?.error || e?.response?.data?.message || 'ورود انجام نشد. دوباره امتحان کن.';
            // کلاس بسته یا پر است: هر دو ثانیه دوباره نفرستد (فقط هر ۳۰ ثانیه یک بار)
            if ([403, 423].includes(e?.response?.status)) joinHold.current = Date.now() + 30000;
            if (!silent) setJoinErr(msg);
            else toast(msg);
        } finally { joiningRef.current = false; setJoining(false); }
    };

    const unlockAudio = () => {
        try {
            const AC = window.AudioContext || window.webkitAudioContext;
            const c = new AC(); const b = c.createBuffer(1, 1, 22050); const s = c.createBufferSource();
            s.buffer = b; s.connect(c.destination); s.start(0); setTimeout(() => c.close().catch(() => {}), 500);
        } catch { /* */ }
        tr.current?.resumeAudio?.();
        document.querySelectorAll('audio[data-oc-audio]').forEach((a) => a.play().catch(() => {}));
        setAudioBlocked(false);
    };

    function cleanup() {
        sync.current?.stop();
        if (recRef.current) { recRef.current.stop(); recRef.current = null; setRec(null); }
        tr.current?.close(); tr.current = null;
        Object.values(localRef.current).forEach((t) => t?.stop());
        screenAudio.current?.stop(); screenAudio.current = null; setScreenAud(null);
        setLocal({ mic: null, cam: null, screen: null });
    }

    // ── سرعتِ ورود: تا بچه راهنمای لابی را می‌خواند، کتابخانه‌ی رسانه و اتصال به سرورِ رسانه آماده می‌شود
    useEffect(() => {
        if ((room.media || '') !== 'livekit') return;
        import('@/online/lk').catch(() => {});
        import('livekit-client').catch(() => {});
        if (config.lk_origin && !document.querySelector(`link[data-oc-pre="${config.lk_origin}"]`)) {
            const l = document.createElement('link');
            l.rel = 'preconnect'; l.href = config.lk_origin; l.crossOrigin = 'anonymous'; l.dataset.ocPre = config.lk_origin;
            document.head.appendChild(l);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // ── گوشی: صفحه وسطِ کلاس خاموش نشود (بچه‌ای که فقط تخته را نگاه می‌کند دست به صفحه نمی‌زند)
    useEffect(() => {
        if (phase !== 'in' || !navigator.wakeLock?.request) return undefined;
        let lock = null;
        let gone = false;
        const get = () => { if (document.visibilityState === 'visible') navigator.wakeLock.request('screen').then((l) => { if (gone) l.release().catch(() => {}); else lock = l; }).catch(() => {}); };
        get();
        document.addEventListener('visibilitychange', get);
        return () => { gone = true; document.removeEventListener('visibilitychange', get); lock?.release?.().catch(() => {}); };
    }, [phase]);

    // ── برگشتن از برنامه‌ی دیگر (تماس، پیام): همان لحظه همگام شو و صدا را دوباره راه بینداز
    useEffect(() => {
        if (phase !== 'in') return undefined;
        const back = () => {
            if (document.visibilityState !== 'visible') return;
            sync.current?.now();
            tr.current?.resumeAudio?.();
            document.querySelectorAll('audio[data-oc-audio]').forEach((a) => a.play().catch(() => setAudioBlocked(true)));
            if (lkDown() && Date.now() - restartAt.current > 4000) restartMedia();
            else if (!isHost && tr.current && !tr.current.connected() && Date.now() - helloAt.current > 4000) { helloAt.current = Date.now(); tr.current.hello(); }
        };
        const online = () => { netstat.setOffline(false); toast('🌐 اینترنت برگشت؛ در حالِ اتصالِ دوباره…', 'info'); back(); };
        const offline = () => netstat.setOffline(true);
        document.addEventListener('visibilitychange', back);
        window.addEventListener('online', online);
        window.addEventListener('offline', offline);
        return () => { document.removeEventListener('visibilitychange', back); window.removeEventListener('online', online); window.removeEventListener('offline', offline); };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [phase]);

    // ── آزمونِ کلاسی: سرِ پایانِ هر مرحله وضعیتِ تازه گرفته شود (نه تا دو ثانیه بعد) ──
    const examLive = !!exam && exam.phase !== 'end' && !exam.paused;
    const examRef = useRef(null);
    examRef.current = exam;
    useEffect(() => {
        if (!examLive || !exam.ends) return undefined;
        const ms = exam.ends - (Date.now() + skew) + 150;
        const t = setTimeout(() => sync.current?.now(), Math.max(100, Math.min(ms, 600000)));
        return () => clearTimeout(t);
    }, [examLive, exam?.ends, exam?.k, skew]); // eslint-disable-line react-hooks/exhaustive-deps
    // دانش‌آموز: بیرون رفتن از صفحه در طولِ آزمون شمرده می‌شود (معلم در نظارت می‌بیند)
    useEffect(() => {
        if (isMod || !examLive) return undefined;
        const away = () => { if (document.visibilityState === 'hidden' && examRef.current?.phase === 'question') axios.post(R('exam.answer'), { away: true }).catch(() => {}); };
        document.addEventListener('visibilitychange', away);
        return () => document.removeEventListener('visibilitychange', away);
    }, [examLive, exam?.id]); // eslint-disable-line react-hooks/exhaustive-deps

    // ── گوشی: وقتی صفحه‌کلید باز می‌شود، کلاس به اندازه‌ی فضای دیدنی جمع شود (کادرِ پیام زیرِ صفحه‌کلید نماند)
    useEffect(() => {
        const vv = window.visualViewport;
        if (phase !== 'in' || !vv) return undefined;
        const root = document.documentElement;
        const fit = () => {
            const kb = window.innerHeight - vv.height > 120;   // صفحه‌کلید باز است
            if (kb) { root.style.setProperty('--oc-vvh', `${Math.round(vv.height)}px`); root.style.setProperty('--oc-vvt', `${Math.round(vv.offsetTop)}px`); root.classList.add('oc-kb'); }
            else { root.style.removeProperty('--oc-vvh'); root.style.removeProperty('--oc-vvt'); root.classList.remove('oc-kb'); }
        };
        vv.addEventListener('resize', fit);
        vv.addEventListener('scroll', fit);
        return () => { vv.removeEventListener('resize', fit); vv.removeEventListener('scroll', fit); root.style.removeProperty('--oc-vvh'); root.style.removeProperty('--oc-vvt'); root.classList.remove('oc-kb'); };
    }, [phase]);

    // با Esc یا دکمه‌ی برگشتِ گوشی از تمام‌صفحه‌ی مرورگر بیرون آمد → حالتِ تمام‌صفحه‌ی تخته هم بسته شود
    useEffect(() => {
        const ch = () => { if (!document.fullscreenElement) setFs(false); };
        document.addEventListener('fullscreenchange', ch);
        return () => document.removeEventListener('fullscreenchange', ch);
    }, []);

    // خروج با بستنِ صفحه
    useEffect(() => {
        const bye = () => {
            if (phaseRef.current !== 'in') return;
            try { fetch(R('leave'), { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } }); } catch { /* */ }
        };
        window.addEventListener('pagehide', bye);
        return () => { window.removeEventListener('pagehide', bye); bye(); cleanup(); };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // وضعیتِ میک/دوربین/صفحه را فوری به بقیه بگو (کانالِ داده) و در سرور هم ثبت کن؛
    // با خاموش شدنِ دوربین، آخرین تصویر روی صفحه‌ی بچه‌ها نمی‌ماند.
    useEffect(() => {
        if (phase !== 'in' || !sync.current) return;
        const base = String(sync.current.ms || 'ready').startsWith('nortc') ? 'nortc' : 'ready';
        const ms = base + (local.mic ? '+mic' : '') + (local.cam ? '+cam' : '') + (local.screen ? '+scr' : '');
        if (sync.current.ms === ms) return;
        sync.current.ms = ms;
        sync.current.now();
        send({ t: 'ms', ms });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [local, phase]);
    // «فقط دوربین» با سرورِ رسانه: تصویرِ معلم با بالاترین کیفیت
    useEffect(() => { if (!isHost) tr.current?.setFocus?.(stage === 'cam' && !gallery); }, [stage, gallery, isHost, tiles]);
    // هر چند ثانیه یک بار: وضعیتِ خودم برای کسی که تازه وصل شده
    useEffect(() => {
        if (phase !== 'in') return undefined;
        const t = setInterval(() => { if (sync.current?.ms) send({ t: 'ms', ms: sync.current.ms }); }, 10000);
        return () => clearInterval(t);
    }, [phase, send]);

    // ── میکروفون، دوربین، اشتراکِ صفحه ────────────────────────────────
    /**
     * روشن/خاموش بدونِ تداخل: تا دستگاه باز می‌شود، زدنِ دوباره یک بازکردنِ دوم نمی‌سازد (قبلاً میکروفونِ اولی باز می‌ماند).
     * زدنِ خیلی سریع یک بار حساب می‌شود؛ زدنِ دیرتر یعنی «خاموش».
     */
    const [waking, setWaking] = useState({});
    const sw = useRef({ mic: { want: false, busy: null, at: 0 }, cam: { want: false, busy: null, at: 0 } });
    const flip = (kind, on, open, close) => {
        const s = sw.current[kind];
        if (on === undefined) {
            if (Date.now() - s.at < 400) return s.busy || Promise.resolve();
            s.at = Date.now();
            on = !(s.busy ? s.want : !!localRef.current[kind]);
        }
        s.want = on;
        if (s.busy) {
            if (!on) s.track?.stop();   // هنوز در حالِ وصل شدن است: صدا/تصویر همین لحظه بسته شود
            setWaking((w) => ({ ...w, [kind]: on }));
            return s.busy;
        }
        if (on) setWaking((w) => ({ ...w, [kind]: true }));
        const put = (t) => { localRef.current = { ...localRef.current, [kind]: t }; setLocal((l) => ({ ...l, [kind]: t })); };
        s.busy = (async () => {
            while (s.want !== !!localRef.current[kind]) {
                if (!s.want) { await close(put); continue; }
                const t = await open();
                if (!t) { s.want = false; break; }
                if (!s.want) { t.stop(); break; }   // وسطِ بازشدن خاموش شد
                s.track = t;
                try { await tr.current?.[kind === 'mic' ? 'setMic' : 'setCam'](t); } catch {
                    t.stop(); s.want = false;
                    toast(kind === 'mic' ? 'میکروفون وصل نشد؛ دوباره بزن.' : 'دوربین وصل نشد؛ دوباره بزن.');
                    break;
                }
                put(t);
                if (s.want && t.readyState === 'ended') await close(put);   // خاموش و دوباره روشن شد: از نو باز شود
            }
        })().finally(() => { s.busy = null; s.track = null; setWaking((w) => ({ ...w, [kind]: false })); });
        return s.busy;
    };
    const toggleMic = (on) => flip('mic', on, async () => {
        if (!isMod && !mineRef.current?.can_speak) { toast('✋ اول دست بالا کن تا معلم اجازه‌ی صحبت بدهد.', 'info'); return null; }
        try {
            const s = await grab('audio', { echoCancellation: true, noiseSuppression: true, autoGainControl: true }, pref('oc-mic'));
            listDevices();
            return s.getAudioTracks()[0];
        } catch { toast('اجازه‌ی میکروفون داده نشد. از تنظیماتِ مرورگر اجازه بده.'); return null; }
    }, async (put) => {
        localRef.current.mic?.stop();
        put(null);
        try { await tr.current?.setMic(null); } catch { /* خودِ میکروفون بسته شده است */ }
    });
    const toggleCam = (on) => flip('cam', on, async () => {
        if (!isMod && !mineRef.current?.can_video) { toast('معلم هنوز اجازه‌ی دوربین نداده.', 'info'); return null; }
        try {
            // با سرورِ رسانه، تصویرِ معلم HD گرفته می‌شود (سرور برای هر دستگاه کیفیتِ مناسب را می‌فرستد)
            const hd = media === 'livekit' && isHost;
            const base = { width: { ideal: hd ? 1280 : 640 }, height: { ideal: hd ? 720 : 360 }, frameRate: { ideal: hd ? 24 : 20, max: 24 } };
            let t = (await grab('video', base, pref('oc-cam'))).getVideoTracks()[0];
            // لپ‌تاپ/تبلت‌هایی که پیش‌فرضشان دوربینِ پشت است: بارِ اول خودکار دوربینِ جلو
            if (!pref('oc-cam') && BACK.test(t.label)) {
                const list = (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput');
                const front = list.find((d) => FRONT.test(d.label) && !BACK.test(d.label)) || list.find((d) => d.deviceId !== t.getSettings().deviceId && !BACK.test(d.label));
                if (front) {
                    try { const n = (await grab('video', base, front.deviceId)).getVideoTracks()[0]; t.stop(); t = n; } catch { /* همان قبلی */ }
                }
            }
            listDevices();
            return t;
        } catch { toast('اجازه‌ی دوربین داده نشد.'); return null; }
    }, async (put) => {
        localRef.current.cam?.stop();
        put(null);
        try { await tr.current?.setCam(null); } catch { /* خودِ دوربین بسته شده است */ }
    });
    /** فهرستِ دوربین‌ها و میکروفون‌ها (نام‌ها فقط پس از اجازه معلوم است). */
    const listDevices = async () => {
        try {
            const l = await navigator.mediaDevices.enumerateDevices();
            setDevs({ cams: l.filter((d) => d.kind === 'videoinput' && d.deviceId), mics: l.filter((d) => d.kind === 'audioinput' && d.deviceId && d.deviceId !== 'communications') });
        } catch { /* */ }
    };
    useEffect(() => {
        const md = navigator.mediaDevices;
        if (!md?.addEventListener) return undefined;
        md.addEventListener('devicechange', listDevices);
        return () => md.removeEventListener('devicechange', listDevices);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    /** تعویضِ دوربین یا میکروفون وسطِ کلاس (انتخاب روی همین دستگاه می‌ماند). */
    const switchDevice = async (kind, id) => {
        setDevOpen(false);
        if (kind === 'video') {
            savePref('oc-cam', id);
            const old = localRef.current.cam;
            if (!old) return;
            const hd = media === 'livekit' && isHost;
            const base = { width: { ideal: hd ? 1280 : 640 }, height: { ideal: hd ? 720 : 360 }, frameRate: { ideal: hd ? 24 : 20, max: 24 } };
            try {
                let t;
                // اول دوربینِ تازه، بعد بستنِ قبلی (بی‌وقفه)؛ اگر دستگاه دو دوربین را با هم باز نکرد، اول قبلی را می‌بندیم
                try { t = (await grab('video', base, id)).getVideoTracks()[0]; } catch { old.stop(); t = (await grab('video', base, id)).getVideoTracks()[0]; }
                await tr.current?.setCam(t);
                old.stop();
                setLocal((l) => ({ ...l, cam: t }));
            } catch {
                toast('این دوربین باز نشد؛ دوربینِ دیگری را انتخاب کنید.');
                await tr.current?.setCam(null);
                setLocal((l) => ({ ...l, cam: null }));
            }
        } else {
            savePref('oc-mic', id);
            const old = localRef.current.mic;
            if (!old) return;
            try {
                const t = (await grab('audio', { echoCancellation: true, noiseSuppression: true, autoGainControl: true }, id)).getAudioTracks()[0];
                await tr.current?.setMic(t);
                old.stop();
                setLocal((l) => ({ ...l, mic: t }));
            } catch { toast('این میکروفون باز نشد.'); }
        }
    };

    // ── 🎬 پخشِ فیلم/آهنگ برای همه ─────────────────────────────────────
    // فایل روی رایانه‌ی معلم پخش می‌شود و تصویر و صدایش زنده برای همه فرستاده می‌شود (هم‌زمان، بدونِ بارگذاری)
    const startPlay = async (file) => {
        if (!file) return;
        const probe = document.createElement('video');
        if (!probe.captureStream && !probe.mozCaptureStream) { toast('پخشِ فیلم برای همه روی این مرورگر ممکن نیست؛ از کروم یا اج روی رایانه استفاده کنید.'); return; }
        await stopPlay(true);
        if (localRef.current.screen) await stopScreen();
        const kind = /^audio\//.test(file.type) || /\.(mp3|m4a|aac|ogg|oga|wav|flac|opus|wma)$/i.test(file.name) ? 'audio' : 'video';
        setPlay({ name: file.name.replace(/\.[^.]+$/, '').slice(0, 100), kind, url: URL.createObjectURL(file) });
    };
    /** با شروعِ پخش: تصویر و صدای همان پخش‌کننده برای همه فرستاده می‌شود. */
    const capturePlay = async () => {
        const el = playEl.current;
        if (!el || playTracks.current.stream) return;
        let stream;
        try { stream = el.captureStream ? el.captureStream() : el.mozCaptureStream(); } catch (e) { console.warn('[online] capture', e); toast('پخش برای همه آغاز نشد.'); return; }
        playTracks.current.stream = stream;
        const hook = async () => {
            const vt = stream.getVideoTracks()[0] || null;
            const at = stream.getAudioTracks()[0] || null;
            if (vt && vt !== playTracks.current.video) {
                vt.contentHint = 'motion';
                playTracks.current.video = vt;
                await tr.current?.setScreen(vt, true);
                setLocal((l) => ({ ...l, screen: vt }));
            }
            if (at && at !== playTracks.current.audio) {
                playTracks.current.audio = at;
                await tr.current?.setMediaAudio?.(at);
            }
        };
        stream.addEventListener('addtrack', hook);
        await hook();
        const p = playRef.current;
        if (p) await control('playing', { name: p.name, kind: p.kind });
        if (playTracks.current.video) control('layout', 'screen');
    };
    const stopPlay = async (silent = false) => {
        const pt = playTracks.current;
        if (pt.video) { await tr.current?.setScreen(null); setLocal((l) => ({ ...l, screen: null })); }
        if (pt.audio) await tr.current?.setMediaAudio?.(null);
        pt.stream?.getTracks().forEach((t) => t.stop());
        playTracks.current = { video: null, audio: null, stream: null };
        try { playEl.current?.pause(); } catch { /* */ }
        const had = playRef.current;
        if (had?.url) URL.revokeObjectURL(had.url);
        setPlay(null);
        if (had && !silent) {
            await control('playing', null);
            if (stRef.current?.settings?.stage === 'screen') control('layout', 'board_cam');
        }
    };

    /** پایانِ اشتراکِ صفحه: تصویر و صدایش (صدای فیلمِ در حالِ پخش دست نمی‌خورد). */
    const stopScreen = async () => {
        const v = localRef.current.screen;
        const a = screenAudio.current;
        screenAudio.current = null;
        setScreenAud(null);
        setSaHelp(false);
        try { v?.stop(); } catch { /* */ }
        try { a?.stop(); } catch { /* */ }
        await tr.current?.setScreen(null);
        if (a) await tr.current?.setMediaAudio?.(null);
        setLocal((l) => ({ ...l, screen: null }));
    };

    /**
     * شروعِ اشتراکِ صفحه (یا «دوباره با صدا»: اشتراکِ فعلی با انتخابِ تازه عوض می‌شود).
     * پنجره‌ی کروم از «زبانه‌ها» باز می‌شود: آنجا تیکِ «اشتراکِ صدای زبانه» خودبه‌خود روشن است.
     */
    const startScreen = async () => {
        if (!navigator.mediaDevices?.getDisplayMedia) { toast('اشتراکِ صفحه روی این دستگاه پشتیبانی نمی‌شود (از رایانه استفاده کنید).'); return; }
        const video = { displaySurface: 'browser', frameRate: { ideal: media === 'livekit' ? 15 : 10, max: 15 } };
        let s;
        try {
            // صدای صفحه هم؛ بدونِ پردازشِ صدای گفتار و بدونِ صدای خودِ صفحه‌ی کلاس (وگرنه بچه‌ها صدای خودشان را با تأخیر می‌شنیدند)
            s = await navigator.mediaDevices.getDisplayMedia({
                video,
                audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false, suppressLocalAudioPlayback: false, restrictOwnAudio: true },
                systemAudio: 'include', selfBrowserSurface: 'exclude', surfaceSwitching: 'include', monitorTypeSurfaces: 'include',
            });
        } catch (e) {
            // مرورگری که گرفتنِ صدای صفحه را نمی‌پذیرد (Safari/Firefox): همان اشتراکِ تصویر مثلِ قبل
            if (!['TypeError', 'NotSupportedError', 'OverconstrainedError'].includes(e?.name)) return;   // لغو شد
            try { s = await navigator.mediaDevices.getDisplayMedia({ video: { frameRate: video.frameRate }, audio: false }); } catch { return; }
        }
        const t = s.getVideoTracks()[0];
        const at = s.getAudioTracks()[0] || null;
        if (!t) { s.getTracks().forEach((x) => x.stop()); return; }
        // اشتراکِ قبلی (دکمه‌ی «دوباره با صدا»): تصویر جایگزین می‌شود، صدای قبلی بسته می‌شود
        const oldV = localRef.current.screen;
        const oldA = screenAudio.current;
        screenAudio.current = null;
        try { oldV?.stop(); } catch { /* */ }
        try { oldA?.stop(); } catch { /* */ }
        t.contentHint = 'detail';
        t.addEventListener('ended', () => { if (localRef.current.screen === t) { stopScreen(); control('stage', 'board'); } });
        localRef.current = { ...localRef.current, screen: t };
        await tr.current?.setScreen(t);
        setLocal((l) => ({ ...l, screen: t }));
        setSaQuiet(false);
        setSaLevel(0);
        const surface = t.getSettings?.().displaySurface;
        if (at) {
            screenAudio.current = at;
            setScreenAud(at);
            at.addEventListener('ended', () => { if (screenAudio.current === at) { screenAudio.current = null; setScreenAud(null); tr.current?.setMediaAudio?.(null); } });
            const ok = await tr.current?.setMediaAudio?.(at);
            setSaHelp(false);
            if (ok === false) toast('⚠️ تصویرِ صفحه رفت ولی صدایش به سرورِ کلاس فرستاده نشد. یک بار «توقفِ اشتراک» و دوباره «اشتراکِ صفحه» را بزنید؛ اگر باز نشد از دکمه‌ی «🎬 فیلم/آهنگ» استفاده کنید.', 'error');
            else toast('🔊 صدای صفحه هم برای بچه‌ها پخش می‌شود (نوارِ سبزِ «صدای صفحه» باید با صدا بالا و پایین برود).', 'success');
        } else {
            if (oldA) await tr.current?.setMediaAudio?.(null);
            setScreenAud(null);
            setSaHelp(surface || true);
        }
        control('stage', 'screen');
    };

    const toggleScreen = async () => {
        if (playRef.current) { await stopPlay(); return; }
        if (localRef.current.screen) {
            await stopScreen();
            setSaHelp(false);
            control('stage', 'board');
            return;
        }
        await startScreen();
    };

    // نشانگرِ بلندیِ صدای صفحه (فقط معلم): نشان می‌دهد صدایی واقعاً گرفته می‌شود یا نه
    useEffect(() => {
        if (!screenAud) { setSaLevel(0); setSaQuiet(false); return undefined; }
        let ac;
        try { ac = new (window.AudioContext || window.webkitAudioContext)(); } catch { return undefined; }
        const an = ac.createAnalyser();
        an.fftSize = 1024;
        try { ac.createMediaStreamSource(new MediaStream([screenAud])).connect(an); } catch { ac.close().catch(() => {}); return undefined; }
        ac.resume?.().catch(() => {});
        const d = new Float32Array(an.fftSize);
        let heard = Date.now();
        let warned = false;
        const iv = setInterval(() => {
            an.getFloatTimeDomainData(d);
            let sum = 0;
            for (let k = 0; k < d.length; k += 1) sum += d[k] * d[k];
            const rms = Math.sqrt(sum / d.length);
            setSaLevel(Math.min(1, rms * 4));
            if (rms > 0.003) { heard = Date.now(); setSaQuiet(false); } else if (Date.now() - heard > 8000) {
                setSaQuiet(true);
                if (!warned) { warned = true; toast('🔈 از صفحه‌ای که نشان می‌دهید صدایی نمی‌آید. فیلم پخش می‌شود؟ صدای خودِ آن زبانه/برنامه بسته نیست؟', 'info'); }
            }
        }, 200);
        return () => { clearInterval(iv); ac.close().catch(() => {}); };
    }, [screenAud]);

    // ── فرمان‌ها ──────────────────────────────────────────────────────
    const control = async (action, value, user, perm, extra) => {
        try {
            const { data } = await axios.post(R('control'), { action, value, user, perm, ...(extra || {}) });
            sync.current?.now();
            send({ t: 'sync' });
            return data;
        } catch (e) { toast(e?.response?.data?.message || 'انجام نشد.'); return null; }
    };

    /** پیش از ورق‌زدن ذخیره می‌کند، ولی روی اینترنتِ کند معلم را بیش از ۲ ثانیه منتظر نمی‌گذارد (بقیه‌اش پشتِ صحنه). */
    const saveSoon = () => Promise.race([saveBoard(true), new Promise((r) => setTimeout(r, 2000))]);
    const goPage = async (p) => {
        if (!isHost || p < 0) return;
        await saveSoon();
        await control('page', p);
    };
    const addPage = async (bg = 'blank') => {
        if (job) { toast('کمی صبر کنید تا همه‌ی صفحه‌های فایل اضافه شود.', 'info'); return; }
        await saveSoon();
        const p = pageCount;
        await axios.post(R('board.save'), { page: p, bg, ops: '[]' });
        await control('page', p);
    };
    const setBg = (bg) => {
        board.current?.setBg(bg);
        send({ t: 'bg', page: loaded.current.page, bg });
        saveBoard(true);
    };
    /** «🖼️ عکسِ دلخواه» به‌عنوانِ زمینه‌ی همین صفحه (مثلاً تصویرِ خوش‌آمد پیش از شروعِ درس). */
    const bgImage = async (file) => {
        if (!file) return;
        if (!/^image\//.test(file.type)) { toast('یک عکس انتخاب کنید (JPG، PNG یا WEBP).'); return; }
        setBusy('در حالِ گذاشتنِ عکس روی تخته…');
        try {
            const small = await shrinkSlide(file);
            setBg(await uploadAsset(small, R('asset.upload'), 'bg.jpg'));
            toast('🖼️ عکس زمینه‌ی این صفحه شد؛ می‌توانید رویش بنویسید.', 'success');
        } catch (e) {
            toast(e?.friendly || e?.response?.data?.message || 'عکس بارگذاری نشد.');
        } finally { setBusy(null); }
    };
    const removePage = async () => {
        if (pageCount <= 1 || !confirm('این صفحه‌ی تخته حذف شود؟')) return;
        const p = loaded.current.page;
        await axios.post(R('board.save'), { page: p, remove: true });
        // شماره‌ی صفحه‌های بعدی یکی کم شد
        outbox.current = new Map([...outbox.current].filter(([n]) => n !== p).map(([n, e]) => [n > p && n < 1000 ? n - 1 : n, e]));
        loaded.current = { page: -1, version: -1 };
        await control('page', Math.max(0, p - 1));
    };
    // ── 📚 کتابِ درسی ─────────────────────────────────────────────────
    const bookDocFor = async (b) => {
        if (bookDoc.current?.id === b.id) return bookDoc.current.doc;
        const doc = await openPdf(R('book.file', b.id));
        bookDoc.current = { id: b.id, doc };
        return doc;
    };
    const openBook = async (b) => {
        setBooksOpen(false);
        setBusy(`📖 در حالِ باز کردنِ «${b.title}»…`);
        try {
            await saveBoard(true);
            const doc = await bookDocFor(b);
            await axios.post(R('book.open', b.id), { pages: doc.numPages });
            loaded.current = { page: -1, version: -1 };
            sync.current?.now();
            send({ t: 'sync' });
        } catch (e) {
            console.warn('[online] book', e);
            toast(e?.response?.data?.message || 'کتاب باز نشد؛ دوباره امتحان کنید.');
        } finally { setBusy(null); }
    };
    const closeBook = async () => {
        await saveBoard(true);
        loaded.current = { page: -1, version: -1 };
        await control('book_close');
    };
    const goBookPage = (n) => {
        if (!book || !Number.isFinite(n)) return;
        goPage(999 + Math.max(1, Math.min(book.pages || 9999, Math.round(n))));
    };
    /** ذخیره‌ی صفحه‌ی فعلیِ تخته (با زمینه و نوشته‌ها) به‌صورتِ عکس روی رایانه. */
    const savePng = () => {
        // کلِ صفحه با اندازه‌ی واقعی (حتی وقتی بزرگ‌نمایی شده)
        let c = board.current?.snapshot?.();
        if (!c) {
            c = document.createElement('canvas'); c.width = BW; c.height = BH;
            const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, BW, BH);
            for (const cv of board.current?.canvases() || []) if (cv?.width) g.drawImage(cv, 0, 0, BW, BH);
        }
        c.toBlob((blob) => {
            if (!blob) { toast('عکس ساخته نشد.'); return; }
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            const name = inBook ? `${book.title}-صفحه-${bookNo}` : `${room.title}-تخته-${page + 1}`;
            a.download = `${name.replace(/[\\/:*?"<>|]+/g, ' ').trim()}.png`;
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(() => URL.revokeObjectURL(a.href), 4000);
        }, 'image/png');
    };

    const uploadSlides = async (file) => {
        if (!file) return;
        if (job) { toast('فایلِ قبلی هنوز در حالِ اضافه شدن است؛ کمی صبر کنید.', 'info'); return; }
        setBusy('در حالِ آماده کردنِ اسلایدها…');
        try {
            await saveBoard(true);
            // پاورپوینت/ورد: سرور آن را PDF می‌کند؛ بعد مثلِ PDF صفحه‌به‌صفحه تصویرِ سبک می‌شود
            if (OFFICE.test(file.name)) {
                setBusy('در حالِ تبدیلِ فایل به PDF… (چند ثانیه)');
                const fd = new FormData();
                fd.append('file', file);
                let pdf;
                try {
                    const res = await axios.post(R('convert'), fd, {
                        responseType: 'blob', timeout: 200000,
                        onUploadProgress: (e) => e.total && setBusy(`ارسالِ فایل… ${fa(Math.round((e.loaded / e.total) * 100))}٪`),
                    });
                    pdf = res.data;
                } catch (e) {
                    let m = null;
                    try { m = JSON.parse(await e?.response?.data?.text?.())?.message; } catch { /* */ }
                    toast(m || 'فایل تبدیل نشد. در پاورپوینت از «File ← Save As ← PDF» آن را PDF کنید و همان را بفرستید.');
                    return;
                }
                file = new File([pdf], file.name.replace(/\.[^.]+$/, '') + '.pdf', { type: 'application/pdf' });
            }
            const start = pageCount;
            // صفحه‌ی اول همین‌که آماده شد برای همه نمایش داده می‌شود؛ بقیه پشتِ صحنه اضافه می‌شوند
            const urls = await importSlides(file, R('asset.upload'), (i, n) => (i < 1 ? setBusy(`آماده کردنِ صفحه‌ی اول از ${fa(n)}…`) : setJob(`صفحه‌ی ${fa(Math.min(i + 1, n))} از ${fa(n)} در حالِ آماده شدن…`)),
                async (url, i) => {
                    await axios.post(R('board.save'), { page: start + i, bg: url, ops: '[]' });
                    if (i === 0) {
                        await control('page', start);
                        setBusy(null);
                    }
                });
            toast(`🖼️ ${fa(urls.length)} صفحه به تخته اضافه شد.`, 'success');
        } catch (e) {
            console.warn(e);
            toast(e?.friendly || e?.response?.data?.message || 'فایل آماده نشد. عکس (JPG/PNG)، PDF یا پاورپوینت بفرستید.');
        } finally { setBusy(null); setJob(null); }
    };

    const reactOn = isMod || st?.settings?.reactions !== false;
    const react = (e) => {
        if (!isMod && stRef.current?.settings?.reactions === false) return;
        if (Date.now() - lastReact.current < 1200) return;
        lastReact.current = Date.now();
        showReact(e, 'من');
        send({ t: 'react', e, name: me.name });
    };

    const chat = (body) => axios.post(R('chat'), { body }).then(({ data }) => {
        const m = data?.message;
        if (m) setMsgs((old) => (old.some((x) => x.id === m.id) ? old : [...old, m].sort((a, b) => a.id - b.id).slice(-200)));
        sync.current?.now();
    }).catch((e) => toast(e?.response?.data?.message || 'پیام فرستاده نشد.'));
    const hideMsg = (id) => axios.delete(R('chat.hide', id)).then(() => { setMsgs((m) => m.filter((x) => x.id !== id)); sync.current?.now(); }).catch(() => {});
    const handsOn = st?.settings?.hands !== false;
    const hand = () => {
        if (!handsOn && !mine?.hand) { toast('🔒 معلم فعلاً «دست بالا» را بسته است.', 'info'); return; }
        axios.post(R('hand'), { up: !mine?.hand }).then(() => { setMine((m) => ({ ...m, hand: !m?.hand })); sync.current?.now(); })
            .catch((e) => { if (e?.response?.data?.message) toast(e.response.data.message, 'info'); sync.current?.now(); });
    };
    const answer = (pollId, choice) => axios.post(R('poll.answer', pollId), { choice }).then(() => sync.current?.now()).catch((e) => toast(e?.response?.data?.message || 'ثبت نشد.'));
    const newPoll = (d) => axios.post(R('poll'), d).then(() => { sync.current?.now(); send({ t: 'sync' }); }).catch(() => toast('سؤال فرستاده نشد.'));
    const closePoll = (id) => axios.post(R('poll.close', id)).then(() => { sync.current?.now(); send({ t: 'sync' }); }).catch(() => {});
    const examChanged = () => { sync.current?.now(); send({ t: 'sync' }); };
    // «×» روی نشانِ پایانِ آزمون (معلم): کارتِ نتیجه برای همه بسته شود
    const examCloseCard = async () => {
        const id = exam?.id;
        try {
            await axios.post(R('exam.control'), { action: 'close' }, { timeout: 20000 });
            setExam((x) => (x && x.id === id ? null : x));
        } catch (e) {
            if (e?.response?.status === 404 || e?.code === 'ECONNABORTED') setExam((x) => (x && x.id === id ? null : x));
            else toast(e?.response?.data?.message || 'انجام نشد.', 'error');
        } finally { examChanged(); }
    };
    /** خطا در بخشِ آزمون فقط همان کارت را از کار می‌اندازد، نه کلِ کلاس را. */
    const examOops = (e, retry) => (
        <div className="oc-exh-oops">
            <b>⚠️ بخشِ آزمون درست نمایش داده نشد.</b>
            <small dir="ltr">{String(e?.message ?? e).slice(0, 140)}</small>
            <button type="button" className="oc-go" onClick={() => { sync.current?.now(); retry(); }}>↻ تلاشِ دوباره</button>
        </div>
    );
    const examAnswer = async (k, value, skip = false) => {
        for (let i = 0; ; i += 1) {
            try {
                await axios.post(R('exam.answer'), { k, value, skip }, { timeout: 8000 });
                sync.current?.now();
                return true;
            } catch (e) {
                // جوابی از سرور نرسید (اینترنتِ ضعیف): همان جواب دوباره فرستاده می‌شود؛ سرور جوابِ تکراری را یک بار حساب می‌کند
                if (!e?.response && i < 2) { await new Promise((r) => setTimeout(r, 600 * (i + 1))); continue; }
                sync.current?.now();
                if (i > 0 && e?.response?.status === 409) return true;   // بارِ اول رسیده بود و سؤال جلو رفته
                toast(e?.response?.data?.message || 'اینترنت ضعیف است؛ جوابت ثبت نشد. دوباره بزن.', 'error');
                return false;
            }
        }
    };
    const deletePoll = (id) => axios.delete(R('poll.destroy', id)).then(() => { setPollHidden(null); sync.current?.now(); send({ t: 'sync' }); }).catch(() => toast('پاک نشد.'));

    /** تغییرِ فوری روی صفحه (پیش از پاسخِ سرور) تا دکمه‌ها بی‌درنگ واکنش نشان دهند. */
    const patchPerson = (uid, patch) => {
        const upd = (st0) => (st0 ? { ...st0, people: st0.people.map((x) => (uid === null ? (x.role === 'student' ? { ...x, ...patch } : x) : x.id === uid ? { ...x, ...patch } : x)) } : st0);
        stRef.current = upd(stRef.current);
        setSt(upd);
    };
    /** دسترسیِ یک دانش‌آموز. keep: دستش بالا بماند (از کارتِ «دستِ بالا» چند دسترسی پشتِ هم داده می‌شود). */
    const perm = (uid, p, v, keep = false) => {
        patchPerson(uid, p === 'all' ? { can_speak: v, can_video: v, can_draw: v } : { [p]: v, ...(p === 'can_speak' && v && !keep ? { hand: null } : {}) });
        return control('perm', v, uid, p, keep ? { keep_hand: true } : null);
    };
    // فقط یک منوی پایین در هر لحظه باز است
    const closeMenus = () => { setReactOpen(false); setLayoutOpen(false); setDevOpen(false); setMore(false); };
    const lowerHand = (uid) => { patchPerson(uid, { hand: null }); return control('lower_hands', null, uid); };
    /** کلیدِ وضعیت: صفحه همان لحظه حالِ تازه را نشان دهد (همگام‌سازیِ بعدی تأییدش می‌کند یا برش می‌گرداند). */
    const patchOpts = (patch) => {
        const upd = (st0) => (st0 ? { ...st0, settings: { ...(st0.settings || {}), ...patch } } : st0);
        stRef.current = upd(stRef.current);
        setSt(upd);
    };
    const setOpt = (action, key, v) => { patchOpts({ [key]: v }); return control(action, v); };
    const allAct = (a, v) => {
        if (a === 'revoke_all') { patchPerson(null, { can_speak: false, can_video: false, can_draw: false }); patchOpts({ open_mics: false }); }
        if (a === 'open_mics') { patchPerson(null, { can_speak: !!v }); patchOpts({ open_mics: !!v }); }
        if (a === 'hands') patchOpts({ hands: !!v });
        if (a === 'lower_hands' || (a === 'hands' && !v)) patchPerson(null, { hand: null });
        return control(a, v);
    };
    const star = async (uid) => { const d = await control('star', null, uid); if (d) { showReact('⭐'); toast(d.xp ? `⭐ ستاره داده شد (+${fa(d.xp)} امتیاز)` : '⭐ ستاره داده شد', 'success'); } };
    const kick = (p) => { if (confirm(`«${p.name}» از کلاس بیرون گذاشته شود؟\n(بعداً از پایینِ فهرستِ «👥 نفرات»، بخشِ «بیرون‌گذاشته‌ها»، با 🚪 می‌توانید اجازه‌ی برگشت بدهید.)`)) control('kick', null, p.id); };
    const readmit = (p) => {
        if (!confirm(`«${p.name}» دوباره اجازه‌ی ورود به کلاس داشته باشد؟`)) return;
        control('readmit', null, p.id).then(() => toast(`🚪 «${p.name}» می‌تواند برگردد.`, 'success')).catch(() => {});
    };
    const spot = async (uid) => {
        await control('spotlight', null, uid);
    };
    // حالتِ داخلی: تصویرِ دانش‌آموزِ نمایش‌داده همیشه همان دوربینِ زنده‌ی او باشد
    // (اتصالِ دوباره‌ی او، خروجش، یا تازه‌سازیِ صفحه‌ی معلم قبلاً تصویرِ همه را سیاه/اشتباه می‌کرد)
    const spotCam = spotId && camOn(spotId) ? tiles[spotId]?.cam || null : null;
    useEffect(() => {
        if (!isHost || media === 'livekit' || phase !== 'in') return;
        tr.current?.relayCam(spotCam);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [spotCam, phase]);

    /** چیدمانِ صفحه‌ی کلاس برای همه: تخته+دوربین، فقط تخته/فایل، فقط دوربین، اشتراکِ صفحه. */
    const setLayout = async (v) => {
        setLayoutOpen(false);
        if (v === 'screen' && !localRef.current.screen) { await toggleScreen(); return; }
        // فیلمِ در حالِ پخش با عوض شدنِ چیدمان قطع نشود
        if (v !== 'screen' && localRef.current.screen && !playRef.current) await stopScreen();
        if (v === 'cam' && !localRef.current.cam) await toggleCam(true);
        await control('layout', v);
    };

    // ── ضبط ──────────────────────────────────────────────────────────
    const toggleRec = async () => {
        if (recRef.current) {
            setBusy('در حالِ ذخیره‌ی فیلم…');
            const res = await recRef.current.stop();
            recRef.current = null; setRec(null); setBusy(null); setRecLag(false);
            netstat.netEvent('rec_stop', res ? `${res.saved}/${res.saved + res.failed}` : '');
            control('recording', false);
            if (res?.saved) toast(res.failed ? '🎬 فیلم ذخیره شد، ولی بخشی از آن به‌خاطرِ اینترنت بارگذاری نشد.' : '🎬 فیلمِ کلاس ذخیره شد؛ در صفحه‌ی «کلاس‌های آنلاین» ← «فیلم‌های کلاس» هست.', res.failed ? 'info' : 'success');
            else toast('فیلم ذخیره نشد (بارگذاری به سرور انجام نشد). اینترنت را بررسی کنید و دوباره ضبط کنید.');
            return;
        }
        if (ClassRecorder.mobile()) { toast('ضبط فقط روی رایانه (کروم یا اج) انجام می‌شود؛ روی آیفون و آیپد ضبط، صدا و صفحه‌ی کلاس را قفل می‌کند.'); return; }
        if (!ClassRecorder.supported()) { toast('این مرورگر ضبط را پشتیبانی نمی‌کند (کروم یا اج روی رایانه).'); return; }
        const r = new ClassRecorder({
            uploadUrl: R('record'),
            finishUrl: R('record.finish'),
            getStage: () => ({ mode: localRef.current.screen && stRef.current?.settings?.stage === 'screen' ? 'screen' : stRef.current?.settings?.stage === 'cam' ? 'cam' : 'board',
                canvases: board.current?.canvases() || [], screen: screenEl.current, cam: camEl.current }),
            // فقط صداهایی که در کلاس شنیده می‌شوند (دانش‌آموزِ بی‌اجازه در فیلم هم نیست)
            getAudioTracks: () => [localRef.current.mic, playTracks.current.audio, screenAudio.current, ...heardRef.current].filter(Boolean),
            onState: (s, d) => {
                if (s === 'error') { toast('بخشی از ضبط بارگذاری نشد.'); netstat.netEvent('rec_error', d); }
                if (s === 'lag' || s === 'ok') setRecLag(s === 'lag');
                if (s === 'lag') netstat.netEvent('rec_lag', d);
            },
        });
        try { r.start(); } catch (e) {
            netstat.netEvent('rec_error', String(e?.message || e).slice(0, 100));
            toast('ضبط شروع نشد (' + String(e?.message || e).slice(0, 80) + ').');
            return;
        }
        netstat.netEvent('rec_start');
        recRef.current = r;
        setRec(Date.now());
        control('recording', true);
    };

    const endClass = async () => {
        setEndOpen(false);
        if (recRef.current) await toggleRec();
        await saveBoard(true);
        // اگر پایانِ کلاس به سرور نرسید، کلاس برای بچه‌ها باز می‌ماند؛ پس فقط بعد از تأیید بسته شود
        if (!(await control('end'))) return;
        setPhase('ended');
        cleanup();
    };
    const leave = async () => {
        sync.current?.stop();   // همگام‌سازیِ دیرتر، «خروج» را خنثی نکند
        try { await axios.post(R('leave')); } catch { /* */ }
        cleanup();
        window.location.href = back;
    };

    // اندازه‌ی قابِ «همه‌ی دوربین‌ها»
    useEffect(() => {
        const el = galRef.current?.parentElement;
        if (!el) return undefined;
        const fit = () => { const r = el.getBoundingClientRect(); setGalBox((b) => (Math.abs(b.w - r.width) > 2 || Math.abs(b.h - r.height) > 2 ? { w: r.width, h: r.height } : b)); };
        fit();
        const ro = new ResizeObserver(fit);
        ro.observe(el);
        return () => ro.disconnect();
    }, [gallery, phase]);

    // تصویرِ بزرگ‌شده با بهترین کیفیت گرفته شود؛ با بستن به حالتِ کم‌مصرف برگردد
    useEffect(() => {
        if (viewer === null || viewer === me.id) return undefined;
        tr.current?.setBig?.(viewer, true);
        return () => tr.current?.setBig?.(viewer, false);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [viewer]);

    // دسترسیِ آزمایشی برای عیب‌یابی (فقط با oc-debug در حافظه‌ی مرورگر)
    useEffect(() => {
        try { if (window.localStorage.getItem('oc-debug')) window.__ocDbg = { board, tr, loaded, lastHb, sync }; } catch { /* */ }
    }, []);

    // نامِ گوینده‌ای که خبرِ «ساکت شد»ش گم شده، روی صفحه نماند: بی‌خبری از معلم بیش از ۴ ثانیه = کسی صحبت نمی‌کند
    const speakingRef = useRef([]);
    speakingRef.current = speaking;
    useEffect(() => {
        if (isHost || media === 'livekit' || speakingRaw.length === 0) return undefined;
        const id = setInterval(() => { if (Date.now() - spkAt.current > 4000) setSpeakingRaw([]); }, 1000);
        return () => clearInterval(id);
    }, [isHost, media, speakingRaw.length]);

    // معلم: ضربانِ تخته (امضای محتوا + زمینه + بزرگ‌نمایی) برای ترمیمِ خودکارِ تخته‌ی بچه‌ها
    useEffect(() => {
        if (!isHost || phase !== 'in') return undefined;
        const id = setInterval(() => {
            const b = board.current; const p = loaded.current.page;
            if (!b || p < 0 || !tr.current || loadingPg.current) return;
            const v = b.view();
            tr.current.broadcast({ t: 'hb', page: p, sig: b.sig(), bg: b.bg(), v: v.z > 1.001 ? [v.z, v.x, v.y] : 0, ...(media !== 'livekit' ? { spk: speakingRef.current } : {}) });
        }, 2500);
        return () => clearInterval(id);
    }, [isHost, phase]);

    // تخته پس از نمایشِ صفحه‌ی کلاس بارگذاری شود (پیش از آن بوم وجود ندارد)
    useEffect(() => {
        if (phase === 'in' && stRef.current) { loaded.current = { page: -1, version: -1 }; loadPage(stRef.current.settings.page); }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [phase]);

    // معلم: تصویرِ صفحه‌ی فعلیِ کتاب (و دو صفحه‌ی بعد) را یک‌بار از PDF می‌سازد؛ بعد برای همه فوری است
    useEffect(() => {
        if (!isHost || !inBook || !book || phase !== 'in') return undefined;
        let stop = false;
        (async () => {
            const last = Math.min(bookNo + 2, book.pages || bookNo + 2);
            for (let i = bookNo; i <= last; i += 1) {
                if (stop && i !== bookNo) break;
                const entry = pages.find((x) => x.page === 999 + i);
                if (entry && entry.bg && entry.bg !== 'blank') continue;
                const key = `${book.id}:${i}`;
                if (bookRendering.current.has(key)) continue;
                bookRendering.current.add(key);
                try {
                    const doc = await bookDocFor(book);
                    const blob = await renderPdfPage(doc, i);
                    const fd = new FormData();
                    fd.append('page', String(i));
                    fd.append('file', new File([blob], `p${i}.jpg`, { type: 'image/jpeg' }));
                    const { data } = await axios.post(R('book.image', book.id), fd, { timeout: 120000 });
                    if (i === bookNo && data?.bg && loaded.current.page === 999 + i) {
                        // همه همین حالا تصویرِ صفحه را ببینند
                        board.current?.setBg(data.bg);
                        loaded.current.bg = data.bg;
                        send({ t: 'bg', page: 999 + i, bg: data.bg });
                    }
                    if (i === bookNo) sync.current?.now();
                } catch (e) {
                    bookRendering.current.delete(key);
                    console.warn('[online] book page', e);
                    if (i === bookNo) toast('صفحه‌ی کتاب آماده نشد؛ یک بار صفحه را عوض کنید و برگردید.');
                    break;
                }
            }
        })();
        return () => { stop = true; };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isHost, inBook, bookNo, book?.id, book?.pages, pages, phase]);

    // پنلِ گفت‌وگو باز شد → خوانده‌شده
    useEffect(() => { if (panel === 'chat' && (sheet || window.innerWidth > 900 || window.matchMedia('(orientation: portrait)').matches)) setUnread(0); }, [panel, sheet, msgs.length]);

    // «📊 فعالیت»: صفحه‌ی معلم هر ثانیه می‌شمارد چه کسی (با اجازه‌ی صحبت) واقعاً حرف می‌زند؛ با همگام‌سازی به سرور می‌رود
    useEffect(() => {
        if (!isHost || phase !== 'in') return undefined;
        const t = setInterval(() => {
            const s = sync.current;
            if (!s?.tk) return;
            for (const uid of spkRef.current) {
                if (uid === me.id) continue;
                const p = stRef.current?.people?.find((x) => x.id === uid);
                if (!p || (p.role === 'student' && !p.can_speak)) continue;
                s.tk[uid] = Math.min(30, (s.tk[uid] || 0) + 1);
            }
        }, 1000);
        return () => clearInterval(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isHost, phase]);

    // ── صداها ────────────────────────────────────────────────────────
    // صدای هر نفر + صدای فیلم/آهنگِ معلم (با LiveKit جدا می‌آید)
    const audioTracks = useMemo(() => Object.entries(tiles).flatMap(([uid, t]) => (Number(uid) === me.id ? []
        : [t.audio && [uid, t.audio], t.saudio && [`${uid}:s`, t.saudio]].filter(Boolean))), [tiles, me.id]);
    // صدای هر نفر فقط وقتی شنیده (و ضبط) می‌شود که اجازه‌ی صحبت دارد: معلم و ناظر همیشه، دانش‌آموز فقط با اجازه.
    // حتی اگر گوشیِ یک دانش‌آموز (نسخه‌ی قدیمیِ صفحه، اینترنتِ قطع‌ووصل) میکروفون را باز نگه دارد، صدایش به کسی نمی‌رسد.
    const canHear = (key) => {
        const uid = Number(String(key).split(':')[0]);
        if (uid === room.teacher_id) return true;
        const p = people.find((x) => x.id === uid);
        if (!p) return !!st?.settings?.open_mics;
        return p.role !== 'student' || !!p.can_speak;
    };
    heardRef.current = audioTracks.filter(([k]) => canHear(k)).map(([, t]) => t);
    // فیلمِ معلم: گوشی‌ها نسخه‌ی سبک‌تر (LiveKit)
    useEffect(() => { if (!isHost) tr.current?.setMovie?.(st?.settings?.playing?.kind === 'video'); }, [isHost, st?.settings?.playing?.kind, tiles]);

    const poll = st?.poll;
    // بیرون‌گذاشته‌ی منتظر: هر ۶ ثانیه «در می‌زند»؛ معلم که اجازه داد، خودکار وارد می‌شود
    useEffect(() => {
        if (phase !== 'kicked' || knock !== 'wait') return undefined;
        let stop = false;
        const tick = () => axios.post(R('join')).then(() => { if (!stop) { stop = true; setKnock(null); join(); } }).catch((e) => {
            if (stop || e?.response?.data?.kicked || !e?.response) return;
            stop = true;
            setKnock(e?.response?.data?.error || e?.response?.data?.message || 'ورود انجام نشد.');
        });
        tick();
        const t = setInterval(tick, 6000);
        return () => { stop = true; clearInterval(t); };
    }, [phase, knock]); // eslint-disable-line react-hooks/exhaustive-deps

    const showExam = !isMod && !!exam && !(exam.phase === 'end' && examHidden === exam.id);
    const showPollCard = !isMod && poll && pollHidden !== `${poll.id}:${poll.status}` && (poll.status === 'open' || (poll.status === 'shown' && poll.mine !== null));
    const hands = people.filter((p) => p.online && p.hand).length;
    const knocks = isMod ? (st?.removed || []).filter((r) => r.knock && Date.now() - r.knock < KNOCK_MS).length : 0;
    // ── کلیدهای «وضعیت‌نما»ی معلم: متن همیشه حالِ الان را می‌گوید، کلیک آن را برعکس می‌کند
    const S = st?.settings || {};
    const chatOpen = S.chat !== false;
    const micsOpen = people.filter((p) => p.role === 'student' && p.online && p.can_speak).length;
    const SW = isMod ? {
        chat: (c) => <StateToggle compact={c} on={chatOpen} icon={['chat', 'chat']} text={chatOpen ? 'گفت‌وگو باز است' : 'گفت‌وگو بسته است'}
            hint={chatOpen ? 'بچه‌ها می‌توانند پیام بفرستند' : 'فقط شما و ناظر پیام می‌فرستید'} onToggle={() => setOpt('chat', 'chat', !chatOpen)} />,
        lock: (c) => <StateToggle compact={c} on={!S.locked} icon={['door', 'lock']} text={S.locked ? 'کلاس بسته است' : 'کلاس باز است'}
            hint={S.locked ? 'کسی تازه وارد نمی‌شود؛ کسی که قبلاً آمده می‌تواند برگردد' : 'همه‌ی بچه‌ها می‌توانند وارد شوند'} onToggle={() => setOpt('lock', 'locked', !S.locked)} />,
        hands: (c) => <StateToggle compact={c} on={handsOn} icon={['hand', 'lock']} text={handsOn ? 'دست بالا باز است' : 'دست بالا بسته است'}
            hint={handsOn ? 'بچه‌ها می‌توانند دست بالا کنند' : 'کسی نمی‌تواند دست بالا کند'} onToggle={() => allAct('hands', !handsOn)} />,
        mics: (c) => (S.open_mics
            ? <StateToggle compact={c} on icon="mic" text="میکِ همه باز است" hint="همه‌ی بچه‌ها بدونِ دست بالا صحبت می‌کنند" onToggle={() => allAct('open_mics', false)} />
            : micsOpen
                ? <StateToggle compact={c} on="mid" icon="mic" text={`میکِ ${fa(micsOpen)} نفر باز است`} hint="بقیه فقط با اجازه‌ی شما صحبت می‌کنند؛ بزنید تا همه بسته شود" onToggle={() => allAct('open_mics', false)} />
                : <StateToggle compact={c} on={false} icon="mic" text="میکِ همه بسته است" hint="هر کس بخواهد دست بالا می‌کند" onToggle={() => allAct('open_mics', true)} />),
        reactions: (c) => <StateToggle compact={c} on={S.reactions !== false} icon="smile" text={S.reactions !== false ? 'شکلکِ بچه‌ها روشن است' : 'شکلکِ بچه‌ها خاموش است'}
            hint={S.reactions !== false ? 'بچه‌ها می‌توانند 👏❤️😂 بفرستند' : 'شکلکِ بچه‌ها نه دیده می‌شود نه پخش'} onToggle={() => setOpt('reactions', 'reactions', S.reactions === false)} />,
    } : null;
    // فهرستِ نفرات جلوی چشمِ معلم است؟ (آن‌وقت کارتِ شناورِ «دستِ بالا» تکراری است و جلوی فهرست را می‌گیرد)
    const peopleShown = panel === 'people' && (sheet || (typeof window !== 'undefined' && (window.innerWidth > 900 || window.matchMedia('(orientation: portrait)').matches)));

    // ═════════════════════════════ صفحه‌ها ═══════════════════════════════
    if (phase === 'lobby' || phase === 'waiting') {
        return (
            <div className="oc-lobby" dir="rtl">
                <Head title={room.title} />
                <div className={`oc-lobby-card ${cover.url ? 'has-cover' : ''}`}>
                    {cover.url ? <img className="oc-lobby-cover" src={cover.url} alt="تصویرِ خوش‌آمدِ کلاس" /> : <Mascot mood={phase === 'waiting' ? 'sleep' : 'wave'} size={120} />}
                    <h1>{room.title}</h1>
                    {cover.welcome && <p className="oc-lobby-wel">💬 {cover.welcome}</p>}
                    <p>👩‍🏫 {room.teacher}{room.classroom ? ` · ${room.classroom}` : ''}</p>
                    {phase === 'waiting' ? (
                        <>
                            <div className="oc-wait">⏳ کلاس هنوز شروع نشده؛ همین‌جا بمان، معلم که بیاید خودکار وارد می‌شوی.</div>
                            {room.starts_at && <div className="oc-when">🗓️ {room.starts_at}</div>}
                        </>
                    ) : (
                        <>
                            {room.starts_at && room.status === 'scheduled' && <div className="oc-when">🗓️ {room.starts_at}</div>}
                            <ul className="oc-tips">
                                <li>🎧 هدفون بگذار تا صدا بهتر باشد.</li>
                                <li>✋ برای صحبت دست بالا کن؛ معلم میکروفون را باز می‌کند.</li>
                                <li>⭐ پاسخِ درست به سؤال‌ها و ستاره‌ی معلم امتیاز دارد!</li>
                            </ul>
                            {joinErr && <div className="oc-err">{joinErr}</div>}
                            <button type="button" className="oc-go" onClick={() => join()} disabled={joining}>
                                {joining ? 'در حالِ ورود…' : isHost ? (room.status === 'live' ? '🎥 ورود به کلاس' : '▶️ شروعِ کلاس') : isMod ? '🛡️ ورود به‌عنوانِ ناظر' : '🚀 ورود به کلاس'}
                            </button>
                        </>
                    )}
                    {isHost && !config.space && <button type="button" className="oc-back" onClick={() => setCover((c) => ({ ...c, edit: true }))}>🖼️ {cover.url || cover.welcome ? 'تغییرِ تصویرِ خوش‌آمد' : 'گذاشتنِ تصویرِ خوش‌آمد برای بچه‌ها'}</button>}
                    <a href={back} className="oc-back">بازگشت</a>
                </div>
                {cover.edit && <CoverEditor url={route('teacher.online.cover', room.id)} cover={cover.url} welcome={cover.welcome}
                    onClose={() => setCover((c) => ({ ...c, edit: false }))} onDone={(d) => setCover({ url: d.cover, welcome: d.welcome, edit: false })} />}
            </div>
        );
    }

    if (phase === 'kicked' && !isMod) {
        return (
            <div className="oc-lobby" dir="rtl">
                <Head title={room.title} />
                <div className="oc-lobby-card">
                    <Mascot mood="idle" size={120} />
                    <h1>معلم تو را از کلاس بیرون گذاشت</h1>
                    {knock === 'wait' ? (
                        <div className="oc-wait">⏳ به معلم خبر دادیم که می‌خواهی برگردی. همین‌جا بمان؛ اگر اجازه بدهد، خودکار وارد کلاس می‌شوی.</div>
                    ) : (
                        <>
                            {knock && <div className="oc-err">{knock}</div>}
                            <p>اگر می‌خواهی برگردی، از معلم اجازه بگیر.</p>
                            <button type="button" className="oc-go" onClick={() => setKnock('wait')}>🙋 از معلم بخواه برگردم</button>
                        </>
                    )}
                    <a href={back} className="oc-back">بازگشت</a>
                </div>
            </div>
        );
    }
    if (phase === 'ended' || phase === 'kicked') {
        const myRow = people.find((p) => p.id === me.id);
        return (
            <div className="oc-lobby" dir="rtl">
                <Head title={room.title} />
                <div className="oc-lobby-card">
                    <Mascot mood={phase === 'ended' ? 'happy' : 'idle'} size={120} />
                    <h1>{phase === 'ended' ? 'کلاس تمام شد 🌟' : 'از کلاس بیرون آمدی'}</h1>
                    {phase === 'ended' && !isMod && <p>ممنون که آمدی! {myRow?.stars ? `امروز ${fa(myRow.stars)} ستاره گرفتی. ⭐` : 'تا کلاسِ بعد!'}</p>}
                    {phase === 'ended' && !isMod && <p className="oc-small">امتیازِ حضور بعد از پایانِ کلاس به حسابت اضافه می‌شود.</p>}
                    {isMod && <button type="button" className="oc-go" onClick={() => setReport(true)}>📋 گزارشِ حضور و گفت‌وگو</button>}
                    <a href={back} className="oc-back">بازگشت</a>
                </div>
                {report && <ReportModal url={R('report')} onClose={() => setReport(false)} />}
            </div>
        );
    }

    const linkBadge = isHost
        ? (media === 'livekit' ? (link.state === 'connected' ? '🟢 سرورِ رسانه' : link.state === 'failed' ? '🔴 سرورِ رسانه در دسترس نیست' : '🟡 اتصال به سرورِ رسانه…') : link.total ? `${link.connected === link.total ? '🟢' : '🟡'} ${fa(link.connected)}/${fa(link.total)} وصل` : '⚪ منتظرِ بچه‌ها')
        : link.state === 'connected' ? '🟢 وصل' : link.state === 'nortc' ? '🔇 این دستگاه صدا ندارد' : link.state === 'failed' ? '🔴 صدا وصل نیست' : '🟡 در حالِ اتصال…';

    const sidePanel = (
        <aside className={`oc-side ${sheet ? 'open' : ''}`}>
            <div className="oc-tabs" role="tablist">
                <button type="button" className={panel === 'chat' ? 'on' : ''} onClick={() => setPanel('chat')}>💬 گفت‌وگو{unread > 0 && panel !== 'chat' && <i>{fa(unread)}</i>}</button>
                <button type="button" className={panel === 'people' ? 'on' : ''} onClick={() => setPanel('people')}>👥 نفرات{hands > 0 && <i>✋{fa(hands)}</i>}{knocks > 0 && <i className="knock">🙋{fa(knocks)}</i>}</button>
                <button type="button" className={panel === 'poll' ? 'on' : ''} onClick={() => setPanel('poll')}>{isMod && examOk ? '📝 سؤال و آزمون' : '📊 سؤال'}{isMod && exam && exam.phase !== 'end' && <i>●</i>}</button>
                <button type="button" className="oc-side-x" onClick={() => setSheet(false)} aria-label="بستن">×</button>
            </div>
            <div className="oc-side-body">
                {panel === 'chat' && <Chat msgs={msgs} me={me.id} chatOn={st?.settings?.chat !== false} isMod={isMod} onSend={chat} onHide={hideMsg} toggle={SW?.chat(true)} />}
                {panel === 'people' && <People people={people} me={me.id} isMod={isMod} isHost={isHost} tiles={tiles} speaking={speaking} msOf={msOf} onPerm={perm} onStar={star} onKick={kick} onSpot={spot}
                    spotlight={st?.settings?.spotlight} onAll={allAct} openMics={!!st?.settings?.open_mics} toggles={SW && <>{SW.hands(true)}{SW.mics(true)}</>} removed={st?.removed || []} onReadmit={readmit} onLower={lowerHand} onCam={isMod ? setViewer : undefined} onActivity={isMod ? () => setActOpen(true) : undefined} nets={isMod ? nets : null} />}
                {panel === 'poll' && (
                    // یک اسکرولِ مشترک: نتیجه‌ی آزمونِ کلاسِ بزرگ، کنترل‌ها و سؤالِ سریع را از دسترس بیرون نمی‌برد
                    <div className="oc-pollwrap">
                        {isMod && examOk && (
                            <Suspense fallback={<div className="oc-empty">…</div>}>
                                <ErrorBoundary name="exam-host" fallback={examOops}>
                                    <ExamHost ex={exam} skew={skew} R={R} isHost={isHost} smartlab={!!config.smartlab} ready={!!config.exam_ready} onChanged={examChanged} />
                                </ErrorBoundary>
                            </Suspense>
                        )}
                        <PollPanel poll={poll} isMod={isMod} onCreate={newPoll} onClose={closePoll} onDelete={deletePoll} />
                    </div>
                )}
            </div>
        </aside>
    );

    return (
        <div className={`oc ${isHost ? 'is-host' : ''} ${canDraw && stage === 'board' ? 'has-tools' : ''} ${kidFull ? 'kid-board' : ''} ${kidMedia ? 'kid-media' : ''} ${fs ? 'oc-fs' : ''}`} dir="rtl">
            <Head title={room.title} />
            {audioTracks.map(([uid, t]) => <AudioSink key={`${uid}:${t.id}`} track={t} muted={mute || !canHear(uid)} onBlocked={() => setAudioBlocked(true)} />)}

            <header className="oc-top">
                <button type="button" className="oc-ib" onClick={() => setLeaveOpen(true)} title="خروج" aria-label="خروج از کلاس">→</button>
                <div className="oc-title">
                    <b>{st?.title || room.title}</b>
                    <span><i className="oc-live" />زنده · <Clock from={st?.started_at} skew={skew} /></span>
                </div>
                {speakingNames.length > 0 && (
                    <span className="oc-spk" role="status" aria-live="polite" title={`${speakingNames.join('، ')} صحبت می‌کند`}>
                        <i aria-hidden="true">🎙️</i><em>{speakingNames.slice(0, 2).join('، ')}</em>{speakingNames.length > 2 && <b>+{fa(speakingNames.length - 2)}</b>}
                    </span>
                )}
                <Countdown end={st?.settings?.timer_end} skew={skew} />
                {st?.settings?.recording && <span className={`oc-rec ${recLag && isHost ? 'oc-rec-lag' : ''}`} title={recLag && isHost ? 'اینترنت کند است؛ تکه‌های ضبط در صف‌اند و بعداً فرستاده می‌شوند' : undefined}>{recLag && isHost ? '⚠️ آپلودِ ضبط عقب است' : '⏺ ضبط'}</span>}
                <button type="button" className={`oc-link ${link.state === 'failed' && !isHost ? 'bad' : ''} ${netWarn ? 'warn' : ''}`} title={`${linkBadge} — برای دیدنِ وضعیتِ اتصال بزنید`} onClick={() => setNetOpen((o) => !o)} aria-expanded={netOpen}><i>{linkBadge.split(' ')[0]}</i><em>{linkBadge.slice(linkBadge.indexOf(' ') + 1)}</em>{netWarn && <b className="oc-link-w" aria-hidden="true">📶</b>}</button>
                {netOpen && <NetPanel onClose={() => setNetOpen(false)} checkUrl={route('online.check')} hasMedia={media === 'livekit'} />}
                {(!isHost || media === 'livekit') && link.state === 'failed' && <button type="button" className="oc-ib" onClick={() => {
                    if (media === 'livekit') { restartMedia(); return; }
                    helloAt.current = Date.now(); joinedAt.current = Date.now(); setLink((l) => ({ ...l, state: 'connecting' })); tr.current?.hello();
                }} title="تلاشِ دوباره">↻</button>}
                <span className="oc-count">👥 {fa(people.filter((p) => p.online).length)}</span>
                {config.takeover && (me.role === 'host'
                    ? (config.takeover.host !== me.id && <button type="button" className="oc-end oc-take" onClick={() => takeover(true)}>↩️ بازگرداندن به معلم</button>)
                    : <button type="button" className="oc-end oc-take" onClick={() => takeover(false)}>👩‍🏫 در دست گرفتنِ کلاس</button>)}
                {isMod && <button type="button" className="oc-end" onClick={() => setEndOpen(true)}>⏹ پایانِ کلاس</button>}
            </header>

            {st?.settings?.announce && <div className="oc-announce">📢 {st.settings.announce}</div>}
            {audioBlocked && <button type="button" className="oc-unmute" onClick={unlockAudio}>🔊 برای شنیدنِ صدای کلاس این‌جا را بزن</button>}
            {!isHost && (link.state === 'failed' || link.state === 'nortc') && (
                <div className="oc-announce oc-weak">
                    {link.state === 'nortc' ? 'این مرورگر صدا و تصویرِ کلاس را پشتیبانی نمی‌کند (کروم یا سافاریِ به‌روز را امتحان کن)؛ تخته، گفت‌وگو و سؤال‌ها کار می‌کند.' : 'صدا و تصویر وصل نشد؛ تخته، گفت‌وگو و سؤال‌ها کار می‌کند. دکمه‌ی ↻ را بزن یا اینترنت را عوض کن.'}
                    <a href={route('online.check')} target="_blank" rel="noreferrer">🔍 آزمایشِ اتصال</a>
                    {linkErr && <small>{media === 'livekit' ? 'LiveKit' : 'P2P'}: {linkErr}</small>}
                </div>
            )}

            <div className="oc-main">
                <section className="oc-stage-wrap">
                    <div className={`oc-stage stage-${stage} ${sideOn ? 'with-side' : ''}`}>
                        {sideOn && (
                            <aside className="oc-side-cams" aria-label="تصویرها">
                                <div className="oc-sc-h">
                                    <b>🎥 {fa(camTiles.filter((t) => t.track).length)}</b>
                                    <button type="button" onClick={() => setCamPref('float')} title="تصویر در تصویر (شناور)" aria-label="تصویرها شناور شوند">⧉</button>
                                </div>
                                <div className="oc-sc-b">{camTiles.filter((t) => t.track && !(stage === 'cam' && t.main)).map((t) => camTile(t))}</div>
                            </aside>
                        )}
                        <div className="oc-board" style={{ display: stage !== 'board' ? 'none' : undefined }}>
                            <Board ref={board} canDraw={canDraw} isHost={isHost} me={me.id} onOp={onOp} onStroke={onStroke} onPtr={onPtr} onView={onView} pageKey={page} />
                        </div>
                        {stage === 'screen' && (
                            <div className="oc-screen">
                                {isHost && local.screen && !play && (screenAud
                                    ? (
                                        <button type="button" className={`oc-sa ${saQuiet ? 'quiet' : ''}`} onClick={() => { if (saQuiet) setSaHelp(true); }} title="بلندیِ صدایی که از صفحه برای بچه‌ها می‌رود">
                                            <span>{saQuiet ? '🔈' : '🔊'}</span><b>{saQuiet ? 'صدایی نمی‌آید' : 'صدای صفحه'}</b>
                                            <i aria-hidden="true"><em style={{ width: `${Math.round(saLevel * 100)}%` }} /></i>
                                        </button>
                                    ) : (
                                        <button type="button" className="oc-sa off" onClick={() => setSaHelp(true)}>
                                            <span>🔇</span><b>بدونِ صدا · راهنما</b>
                                        </button>
                                    ))}
                                {isHost ? (local.screen ? <Vid track={local.screen} fit="contain" onEl={(el) => { screenEl.current = el; }} /> : <div className="oc-empty">اشتراکِ صفحه متوقف شد.</div>)
                                    : hostTiles.screen ? <Vid track={hostTiles.screen} fit="contain" /> : <div className="oc-empty">🖥️ معلم صفحه‌اش را نشان می‌دهد…</div>}
                            </div>
                        )}
                        {gallery && (
                            <div className="oc-screen oc-camstage oc-galwrap">
                                <div className="oc-gal" ref={galRef} style={galGrid.style}>
                                    {galTiles.map((t, i) => camTile(t, { cls: i === 0 && galGrid.big ? 'wide' : '', avatar: galTiles.length > 6 ? 48 : 72 }))}
                                </div>
                            </div>
                        )}
                        {stage === 'cam' && !gallery && (
                            <div className="oc-screen oc-camstage">
                                {mainCam
                                    ? <Vid key={mainCam.id} track={mainCam} fit="contain" mirror={isHost && !spotId} className={speaking.includes(room.teacher_id) ? 'spk' : ''} label={mainCamLabel} onEl={isHost ? (el) => { camEl.current = el; } : undefined} />
                                    : <div className="oc-empty">📷 {isHost ? 'دوربینِ شما خاموش است؛ دکمه‌ی دوربین را بزنید.' : 'دوربینِ معلم الان خاموش است…'}</div>}
                            </div>
                        )}
                        {/* دوربین‌ها: جابه‌جاشدنی با کشیدن، کوچک/بزرگ و جمع‌شدنی */}
                        {!gallery && !sideOn && (
                            <DragBox id="pips" className="oc-pips" onTap={isMod ? setViewer : undefined}
                                extra={!kidFull && floatTiles.length > 0 ? <button type="button" onClick={() => setCamPref('side')} title="تصویرها کنارِ صفحه، در یک نوار" aria-label="چسباندنِ تصویرها کنارِ صفحه">⇥</button> : null}>
                                {floatTiles.map((t, i) => camTile(t, { cls: `oc-pip ${i === 0 && t.main ? '' : 'small'}`, click: false }))}
                                {camTiles.filter((t) => t.track).length + camHidden > floatTiles.length + (stage === 'cam' ? 1 : 0) && (
                                    <button type="button" className="oc-more-cams" onClick={() => setCamPref('side')}>+{fa(camTiles.filter((t) => t.track).length + camHidden - floatTiles.length - (stage === 'cam' ? 1 : 0))} تصویرِ دیگر</button>
                                )}
                            </DragBox>
                        )}
                        {kidFull && <button type="button" className="oc-kid-fs" onClick={kidGoFull} aria-label="تمام‌صفحه">⛶</button>}
                        {kidMedia && <div className="oc-rotate-hint" aria-hidden="true">🔄 برای تصویرِ بزرگ‌تر گوشی را افقی کن</div>}
                        {st?.settings?.playing && (
                            <div className="oc-play-chip" aria-live="polite">{st.settings.playing.kind === 'audio' ? '🎵' : '🎬'} در حالِ پخش: {st.settings.playing.name}</div>
                        )}
                        <div className="oc-reacts" aria-hidden="true">
                            {reacts.map((r) => <span key={r.id} style={{ right: `${r.x}%` }}>{r.e}{r.name && <small>{r.name}</small>}</span>)}
                        </div>
                        {isMod && exam && <ErrorBoundary name="exam-chip" fallback={null}><ExamChip ex={exam} skew={skew} onOpen={() => { setPanel('poll'); setSheet(true); }} onClose={isHost ? examCloseCard : undefined} /></ErrorBoundary>}
                        {showPollCard && !showExam && <PollCard poll={poll} onAnswer={answer} onDismiss={() => setPollHidden(`${poll.id}:${poll.status}`)} />}
                        {busy && <div className="oc-busy"><Mascot mood="think" size={64} /><span>{busy}</span></div>}
                        {!busy && job && <div className="oc-job">⏳ {job}</div>}
                        {!busy && bookPending && stage === 'board' && <div className="oc-book-wait">📖 صفحه‌ی {fa(bookNo)} در حالِ آماده شدن…</div>}
                    </div>

                    {isHost && stage === 'board' && !inBook && (
                        <div className="oc-pages">
                            <button type="button" onClick={() => goPage(page - 1)} disabled={page <= 0} aria-label="صفحه‌ی قبل">◀</button>
                            <span>صفحه‌ی {fa(page + 1)} از {fa(pageCount)}</span>
                            <button type="button" onClick={() => goPage(page + 1)} disabled={page >= pageCount - 1} aria-label="صفحه‌ی بعد">▶</button>
                            <button type="button" onClick={() => addPage('blank')}>➕ صفحه</button>
                            <select aria-label="زمینه‌ی صفحه" onChange={(e) => { const v = e.target.value; e.target.value = ''; if (v === '__img') bgFile.current?.click(); else setBg(v); }} value="">
                                <option value="" disabled>🎨 زمینه</option>
                                {BGS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                                <option value="__img">🖼️ عکسِ دلخواه…</option>
                            </select>
                            <input ref={bgFile} type="file" accept="image/*" hidden onChange={(e) => { bgImage(e.target.files?.[0]); e.target.value = ''; }} />
                            <label className="oc-file" title="عکس، PDF، پاورپوینت یا ورد؛ بعد با قلم روی آن بنویسید">📂 فایلِ درس<input type="file" accept="image/*,application/pdf,.pdf,.ppt,.pptx,.pps,.ppsx,.odp,.doc,.docx,.odt,.rtf" onChange={(e) => { uploadSlides(e.target.files?.[0]); e.target.value = ''; }} /></label>
                            <button type="button" className="oc-book-btn" onClick={() => setBooksOpen(true)} title="کتاب‌های درسیِ من (روی سرور)">📚 کتاب{book ? `: ${book.title}` : ''}</button>
                            <button type="button" onClick={removePage} disabled={pageCount <= 1} aria-label="حذفِ صفحه">🗑️</button>
                            <button type="button" onClick={savePng} title="ذخیره‌ی این صفحه به‌صورتِ عکس روی رایانه">💾 عکس</button>
                            <button type="button" onClick={toggleFs} title="تخته را تمام‌صفحه کن">⛶ تمام‌صفحه</button>
                        </div>
                    )}
                    {isHost && stage === 'board' && inBook && (
                        <div className="oc-pages oc-pages-book">
                            <button type="button" onClick={() => goBookPage(bookNo - 1)} disabled={bookNo <= 1} aria-label="صفحه‌ی قبلِ کتاب">◀</button>
                            <span className="oc-book-t">📖 {book.title}</span>
                            <form className="oc-book-go-f" onSubmit={(e) => { e.preventDefault(); goBookPage(Number(String(bookGo).replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)))); setBookGo(''); }}>
                                صفحه‌ی <input inputMode="numeric" aria-label="رفتن به صفحه" value={bookGo} placeholder={fa(bookNo)} onChange={(e) => setBookGo(e.target.value)} />{book.pages ? ` از ${fa(book.pages)}` : ''}
                            </form>
                            <button type="button" onClick={() => goBookPage(bookNo + 1)} disabled={!!book.pages && bookNo >= book.pages} aria-label="صفحه‌ی بعدِ کتاب">▶</button>
                            <button type="button" onClick={() => setBooksOpen(true)}>📚 کتاب‌ها</button>
                            <button type="button" onClick={savePng} title="ذخیره‌ی این صفحه با نوشته‌ها به‌صورتِ عکس">💾 عکس</button>
                            <button type="button" onClick={toggleFs} title="تمام‌صفحه">⛶</button>
                            <button type="button" className="oc-book-close" onClick={closeBook}>📕 بستنِ کتاب</button>
                        </div>
                    )}
                    {!isHost && stage === 'board' && (
                        <div className="oc-pages ro">
                            {inBook ? `📖 ${book.title} · صفحه‌ی ${fa(bookNo)}${book.pages ? ` از ${fa(book.pages)}` : ''}` : `صفحه‌ی ${fa(page + 1)} از ${fa(pageCount)}`}
                            {canDraw && ' · ✏️ می‌توانی بنویسی'}
                        </div>
                    )}
                </section>
                {sidePanel}
            </div>

            <nav className="oc-bar">
                {(isMod || mine?.can_speak) && (
                    <button type="button" className={`oc-cb ${local.mic ? 'on' : 'off'}`} onClick={() => toggleMic()} role="switch" aria-checked={!!local.mic}>
                        <span><Ic n="mic" off={!local.mic} /></span><small>{waking.mic ? 'وصل می‌شود…' : local.mic ? 'میک روشن' : 'میک خاموش'}</small>
                    </button>
                )}
                {(isMod || mine?.can_video) && (
                    <button type="button" className={`oc-cb ${local.cam ? 'on' : 'off'}`} onClick={() => toggleCam()} role="switch" aria-checked={!!local.cam}>
                        <span><Ic n="cam" off={!local.cam} /></span><small>{waking.cam ? 'وصل می‌شود…' : local.cam ? 'دوربین روشن' : 'دوربین خاموش'}</small>
                    </button>
                )}
                {((local.cam && devs.cams.length > 1) || (local.mic && devs.mics.length > 1)) && (
                    <button type="button" className={`oc-cb ${devOpen ? 'on' : ''}`} onClick={() => { listDevices(); const o = !devOpen; closeMenus(); setDevOpen(o); }} title="انتخابِ دوربین و میکروفون">
                        <span>🔄</span><small>{local.cam && devs.cams.length > 1 ? 'تعویضِ دوربین' : 'میکروفون'}</small>
                    </button>
                )}
                {devOpen && (
                    <Pop onClose={() => setDevOpen(false)}>
                    <div className="oc-layouts oc-devs" role="menu" aria-label="دوربین و میکروفون">
                        {local.cam && devs.cams.length > 1 && (
                            <>
                                <b>📷 کدام دوربین؟</b>
                                {devs.cams.map((d, i) => {
                                    const on = local.cam?.getSettings?.().deviceId === d.deviceId;
                                    return (
                                        <button key={d.deviceId} type="button" role="menuitemradio" aria-checked={on} className={on ? 'on' : ''} onClick={() => switchDevice('video', d.deviceId)}>
                                            <span>{BACK.test(d.label) ? '🔙' : '🤳'}</span><span><b>{d.label || `دوربینِ ${fa(i + 1)}`}</b>{on && <small>الان روشن است</small>}</span>
                                        </button>
                                    );
                                })}
                            </>
                        )}
                        {local.mic && devs.mics.length > 1 && (
                            <>
                                <b>🎤 کدام میکروفون؟</b>
                                {devs.mics.map((d, i) => {
                                    const on = local.mic?.getSettings?.().deviceId === d.deviceId;
                                    return (
                                        <button key={d.deviceId} type="button" role="menuitemradio" aria-checked={on} className={on ? 'on' : ''} onClick={() => switchDevice('audio', d.deviceId)}>
                                            <span>🎙️</span><span><b>{d.label || `میکروفونِ ${fa(i + 1)}`}</b>{on && <small>الان روشن است</small>}</span>
                                        </button>
                                    );
                                })}
                            </>
                        )}
                    </div>
                    </Pop>
                )}
                {isHost && (CAN.share || (local.screen && !play)) && (
                    <button type="button" className={`oc-cb ${local.screen && !play ? 'on' : ''}`} onClick={toggleScreen} role="switch" aria-checked={!!(local.screen && !play)}>
                        <span><Ic n="screen" /></span><small>{local.screen && !play ? 'در حالِ اشتراک' : 'اشتراک خاموش'}</small>
                    </button>
                )}
                {isHost && (play
                    ? (
                        <button type="button" className="oc-cb on" onClick={() => stopPlay()} title="در حالِ پخش؛ برای پایانِ پخش بزنید">
                            <span><Ic n="film" /></span><small>در حالِ پخش</small>
                        </button>
                    ) : CAN.film && (
                        <label className="oc-cb oc-cb-file" title="پخشِ فیلم یا آهنگ از رایانه‌ی شما برای همه">
                            <span><Ic n="film" /></span><small>فیلم/آهنگ</small>
                            <input type="file" accept="video/*,audio/*,.mkv,.mp3,.m4a,.wav,.ogg" onChange={(e) => { startPlay(e.target.files?.[0]); e.target.value = ''; }} />
                        </label>
                    ))}
                {!isMod && (
                    <button type="button" className={`oc-cb hand ${mine?.hand ? 'on' : ''} ${!handsOn && !mine?.hand ? 'locked' : ''}`} onClick={hand}
                        aria-disabled={!handsOn && !mine?.hand} title={handsOn ? 'دست بالا' : 'معلم «دست بالا» را بسته است'}>
                        <span>{!handsOn && !mine?.hand ? <Ic n="lock" /> : <Ic n="hand" />}</span><small>{mine?.hand ? 'دستم بالاست' : handsOn ? 'دست بالا' : 'دست بسته است'}</small>
                    </button>
                )}
                {reactOn && (
                    <>
                        <div className="oc-reactbar">
                            {REACTIONS.map((e) => <button key={e} type="button" onClick={() => react(e)} aria-label={`واکنش ${e}`}>{e}</button>)}
                        </div>
                        {reactOpen && (
                            <Pop onClose={() => setReactOpen(false)}>
                                <div className="oc-reactbar oc-reactpop" role="menu" aria-label="واکنش‌ها">
                                    {REACTIONS.map((e) => <button key={e} type="button" onClick={() => { react(e); setReactOpen(false); }} aria-label={`واکنش ${e}`}>{e}</button>)}
                                </div>
                            </Pop>
                        )}
                        <button type="button" className={`oc-cb oc-only-n ${reactOpen ? 'on' : ''}`} onClick={() => { const o = !reactOpen; closeMenus(); setReactOpen(o); }}>
                            <span>😀</span><small>واکنش</small>
                        </button>
                    </>
                )}
                <button type="button" className={`oc-cb ${mute ? 'off' : ''}`} onClick={() => setMute((m) => !m)} role="switch" aria-checked={!mute} title={mute ? 'صدای کلاس را نمی‌شنوید' : 'صدای کلاس را می‌شنوید'}>
                    <span><Ic n="speaker" off={mute} /></span><small>{mute ? 'صدا بسته است' : 'صدا باز است'}</small>
                </button>
                {isHost && config.recording && (CAN.rec || rec) && (
                    <button type="button" className={`oc-cb ${rec ? 'rec' : ''}`} onClick={toggleRec} role="switch" aria-checked={!!rec} title={rec ? 'در حالِ ضبط؛ برای پایانِ ضبط بزنید' : 'ضبط خاموش است؛ برای شروعِ ضبط بزنید'}>
                        <span><Ic n="rec" /></span><small>{rec ? 'در حالِ ضبط' : 'ضبط خاموش'}</small>
                    </button>
                )}
                {isMod && (
                    <button type="button" className={`oc-cb ${more ? 'on' : ''}`} onClick={() => { const o = !more; closeMenus(); setMore(o); }}>
                        <span>⚙️</span><small>ابزارها</small>
                    </button>
                )}
                {isHost && (
                    <button type="button" className={`oc-cb oc-cb-layout ${layoutOpen ? 'on' : ''}`} onClick={() => { const o = !layoutOpen; closeMenus(); setLayoutOpen(o); }} title="بچه‌ها چه چیزی را ببینند">
                        <span>{LAYOUTS.find((l) => l[0] === layout)?.[1]}</span><small>چیدمان</small>
                    </button>
                )}
                {isHost && layoutOpen && (
                    <Pop onClose={() => setLayoutOpen(false)}>
                    <div className="oc-layouts" role="menu" aria-label="چیدمانِ صفحه">
                        <b>بچه‌ها چه ببینند؟</b>
                        {LAYOUTS.filter(([k]) => k !== 'screen' || CAN.share || layout === 'screen').map(([k, ic, t, d]) => (
                            <button key={k} type="button" role="menuitemradio" aria-checked={layout === k} className={layout === k ? 'on' : ''} onClick={() => setLayout(k)}>
                                <span>{ic}</span><span><b>{t}</b><small>{d}</small></span>
                            </button>
                        ))}
                    </div>
                    </Pop>
                )}
                <button type="button" className="oc-cb oc-only-m oc-only-land" onClick={() => setSheet(true)}>
                    <span>💬</span><small>گفت‌وگو{unread > 0 ? ` (${fa(unread)})` : ''}</small>
                </button>
            </nav>

            {more && isMod && (
                <Pop onClose={() => setMore(false)}>
                <div className="oc-more" role="dialog" aria-label="ابزارهای معلم">
                    <div className="oc-more-h"><b>⚙️ ابزارهای کلاس</b><button type="button" onClick={() => setMore(false)} aria-label="بستن">×</button></div>
                    <div className="oc-more-g">
                        <b>⏱️ تایمر</b>
                        <div className="oc-chips">
                            {[1, 2, 3, 5, 10].map((m) => <button key={m} type="button" onClick={() => control('timer', m * 60)}>{fa(m)} دقیقه</button>)}
                            <button type="button" onClick={() => control('timer', 0)} disabled={!S.timer_end}>✕ برداشتنِ تایمر</button>
                        </div>
                        <form className="oc-timer-f" onSubmit={(e) => {
                            e.preventDefault();
                            const num = (v) => Number(String(v || '0').replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g, (d) => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))) || 0;
                            const sec = num(e.target.elements.m.value) * 60 + num(e.target.elements.s.value);
                            if (sec <= 0) { toast('زمان را وارد کنید.'); return; }
                            control('timer', Math.min(sec, 3 * 3600));
                            e.target.reset();
                        }}>
                            <span>⌨️ دلخواه:</span>
                            <input name="m" inputMode="numeric" maxLength={3} placeholder="دقیقه" aria-label="دقیقه" />
                            <b>:</b>
                            <input name="s" inputMode="numeric" maxLength={2} placeholder="ثانیه" aria-label="ثانیه" />
                            <button type="submit">▶ شروع</button>
                        </form>
                    </div>
                    <div className="oc-more-g">
                        <b>🎛️ وضعیتِ کلاس</b>
                        <div className="oc-sws">
                            {SW.lock()}{SW.chat()}{SW.hands()}{SW.mics()}{SW.reactions()}
                        </div>
                        <div className="oc-acts">
                            <ActBtn icon="down" onClick={() => allAct('lower_hands')} disabled={!hands}>پایین آوردنِ دست‌ها{hands ? ` (${fa(hands)})` : ''}</ActBtn>
                            <ActBtn icon="ban" danger onClick={() => { if (window.confirm('دسترسیِ صحبت، دوربین و تخته‌ی همه‌ی دانش‌آموزان قطع شود؟')) allAct('revoke_all'); }}>قطعِ دسترسیِ همه</ActBtn>
                            <ActBtn icon="users" onClick={() => setReport(true)}>گزارشِ حضور</ActBtn>
                        </div>
                    </div>
                    <div className="oc-more-g">
                        <b>🧩 چیدمانِ صفحه برای بچه‌ها</b>
                        <div className="oc-chips">
                            {LAYOUTS.filter(([k]) => k !== 'screen' || CAN.share || layout === 'screen').map(([k, ic, t]) => <button key={k} type="button" className={layout === k ? 'on' : ''} onClick={() => setLayout(k)} disabled={!isHost}>{ic} {t}</button>)}
                        </div>
                    </div>
                    <div className="oc-more-g">
                        <b>📢 پیامِ بالای صفحه</b>
                        <form className="oc-send" onSubmit={(e) => { e.preventDefault(); control('announce', e.target.elements.a.value); e.target.reset(); }}>
                            <input name="a" maxLength={140} placeholder="مثلاً: کتاب‌ها را باز کنید، صفحه‌ی ۲۳" />
                            <button type="submit">➤</button>
                        </form>
                        {st?.settings?.announce && <button type="button" className="oc-link" onClick={() => control('announce', '')}>✕ برداشتنِ پیام</button>}
                    </div>
                    {isHost && !(CAN.share && CAN.film && CAN.rec) && <small className="oc-note">📱 روی این دستگاه {[!CAN.share && 'اشتراکِ صفحه', !CAN.film && 'پخشِ فیلم', !CAN.rec && 'ضبط'].filter(Boolean).join('، ')} پشتیبانی نمی‌شود؛ برای این‌ها از کروم یا اج روی رایانه واردِ کلاس شوید.</small>}
                    <small className="oc-note">{media === 'livekit' ? 'حالتِ سرورِ رسانه: مناسبِ کلاس‌های بزرگ.' : `حالتِ داخلی: صدای شما برای ${fa(link.connected)} نفر فرستاده می‌شود؛ کیفیتِ تصویر خودکار با تعدادِ نفرات تنظیم می‌شود.`}</small>
                </div>
                </Pop>
            )}

            {endOpen && (
                <div className="oc-modal" role="dialog" aria-label="پایانِ کلاس">
                    <div className="oc-modal-box small">
                        <Mascot mood="happy" size={80} />
                        <h3>کلاس تمام شود؟</h3>
                        <p>همه از کلاس خارج می‌شوند و امتیازِ حضور به بچه‌هایی که بیشترِ کلاس بودند داده می‌شود.</p>
                        <div className="oc-row"><button type="button" className="oc-go danger" onClick={endClass}>⏹ بله، تمام شود</button><button type="button" className="oc-back" onClick={() => setEndOpen(false)}>ادامه‌ی کلاس</button></div>
                    </div>
                </div>
            )}
            {/* بیرون از نوارِ پایین: آن نوار در تمام‌صفحه پنهان است و این دکمه هم با آن پنهان می‌شد */}
            {fs && <button type="button" className="oc-fs-x" onClick={toggleFs}>⤫ خروج از تمام‌صفحه</button>}
            {showExam && phase === 'in' && (
                <ErrorBoundary key={exam.id} name="exam-stage" fallback={null}>
                    <ExamStage key={exam.id} ex={exam} skew={skew} onAnswer={examAnswer} onTick={() => sync.current?.now()} onClose={() => setExamHidden(exam.id)} />
                </ErrorBoundary>
            )}
            {isMod && actOpen && (
                <Suspense fallback={null}>
                    <ActivityModal url={R('activity')} nudgeUrl={R('nudge')} onClose={() => setActOpen(false)} />
                </Suspense>
            )}
            {!isMod && nudge && phase === 'in' && (
                <div className="oc-modal" role="dialog" aria-label="پیامِ معلم">
                    <div className="oc-modal-box small oc-nudge">
                        <Mascot mood="idle" size={80} />
                        <h3>📣 پیامِ معلم</h3>
                        <p className="oc-nudge-body">{nudge.body}</p>
                        {nudge.xp > 0 && <p className="oc-nudge-cut">📉 {fa(nudge.xp)} امتیاز کم شد؛ با شرکت در کلاس دوباره جبرانش کن!</p>}
                        <div className="oc-row"><button type="button" className="oc-go" onClick={() => { setNudge(null); axios.post(R('nudge.seen')).catch(() => {}); }}>باشه، فعال‌تر می‌شوم 💪</button></div>
                    </div>
                </div>
            )}
            {isMod && phase === 'in' && viewer === null && !peopleShown && <HandCards people={people} onPerm={perm} onLower={lowerHand} onMore={() => { setPanel('people'); setSheet(true); }} />}
            {isMod && viewer !== null && (
                <CamViewer cams={camList} id={viewer} onChange={setViewer} onClose={() => setViewer(null)} people={people} isMod={isMod} isHost={isHost}
                    onPerm={perm} onStar={star} onSpot={spot} spotlight={st?.settings?.spotlight} speaking={speaking} msOf={msOf} />
            )}
            {leaveOpen && (
                <div className="oc-modal" role="dialog" aria-label="خروج از کلاس" onClick={(e) => { if (e.target === e.currentTarget) setLeaveOpen(false); }}>
                    <div className="oc-modal-box small">
                        <Mascot mood="idle" size={72} />
                        <h3>{isHost ? 'از کلاس بیرون می‌روید؟' : 'از کلاس بیرون می‌روی؟'}</h3>
                        <p>{isHost ? 'کلاس برای بچه‌ها باز می‌ماند و می‌توانید دوباره برگردید. برای تمام کردنِ کلاس «⏹ پایانِ کلاس» را بزنید.' : 'کلاس هنوز ادامه دارد؛ هر وقت خواستی می‌توانی دوباره برگردی.'}</p>
                        <div className="oc-row"><button type="button" className="oc-go" onClick={() => setLeaveOpen(false)}>🎥 می‌مانم</button><button type="button" className="oc-back" onClick={leave}>خروج</button></div>
                    </div>
                </div>
            )}
            {isHost && saHelp && (
                <div className="oc-modal" role="dialog" aria-label="صدای اشتراکِ صفحه" onClick={(e) => { if (e.target === e.currentTarget) setSaHelp(false); }}>
                    <div className="oc-modal-box small oc-sahelp">
                        <h3>🔇 تصویر رفت، ولی صدا نه</h3>
                        <p>{saHelp === 'window' ? 'شما یک «پنجره» را انتخاب کردید؛ کروم صدای پنجره را نمی‌فرستد.'
                            : saHelp === 'monitor' ? 'شما «کلِ صفحه» را انتخاب کردید ولی صدای سیستم همراهش نبود (تیکِ صدا خاموش بود، یا رایانه مک است).'
                                : 'در پنجره‌ی انتخاب، صدا همراهِ تصویر انتخاب نشد.'}</p>
                        <ol>
                            <li>فیلم یا سایتِ صدادار را در یک <b>زبانه‌ی کروم</b> باز کنید.</li>
                            <li>«🔁 دوباره با صدا» را بزنید؛ در پنجره‌ی کروم بخشِ <b>«زبانه‌ی Chrome / Chrome Tab»</b> را بزنید و همان زبانه را انتخاب کنید.</li>
                            <li>پایینِ پنجره تیکِ <b>«اشتراکِ صدای زبانه / Also share tab audio»</b> روشن باشد، بعد «اشتراک‌گذاری / Share».</li>
                        </ol>
                        <small>ویندوز: «کلِ صفحه» هم با تیکِ «اشتراکِ صدای سیستم» صدا دارد. «پنجره» هیچ‌وقت صدا ندارد.<br />فیلم یا آهنگی روی رایانه دارید؟ دکمه‌ی «🎬 فیلم/آهنگ» همیشه صدا را هم می‌فرستد.</small>
                        <div className="oc-row"><button type="button" className="oc-go" onClick={startScreen}>🔁 دوباره با صدا</button><button type="button" className="oc-back" onClick={() => setSaHelp(false)}>بدونِ صدا ادامه بده</button></div>
                    </div>
                </div>
            )}
            {report && <ReportModal url={R('report')} onClose={() => setReport(false)} />}
            {isHost && play && (
                <div className={`oc-player-mini ${play.kind}`}>
                    <div className="oc-player-mini-h">
                        <b>{play.kind === 'audio' ? '🎵' : '🎬'} {play.name}</b>
                        <button type="button" onClick={() => stopPlay()} aria-label="پایانِ پخش">⏹</button>
                    </div>
                    {play.kind === 'audio'
                        ? <audio ref={playEl} src={play.url} controls autoPlay onPlaying={capturePlay} />
                        : <video ref={playEl} src={play.url} controls autoPlay playsInline onPlaying={capturePlay} />}
                    <small>با دکمه‌های همین‌جا مکث، جلو و عقب کنید؛ برای همه هم‌زمان پخش می‌شود.</small>
                </div>
            )}
            {booksOpen && isHost && (
                <BookPanel listUrl={R('books')} uploadUrl={R('books.upload')} deleteUrl={(id) => R('book.destroy', id)} current={book?.id}
                    onOpen={openBook} onClose={() => setBooksOpen(false)} />
            )}
        </div>
    );
}
