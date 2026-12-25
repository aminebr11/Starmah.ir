/**
 * رسانه با سرورِ LiveKit (وقتی ادمینِ کل تنظیمش کرده باشد) — برای کلاس‌های بزرگ.
 * همان رابطِ mesh.js را دارد تا صفحه‌ی کلاس فرقی نبیند.
 * کتابخانه فقط همین‌جا و فقط در این حالت بارگذاری می‌شود (صفحه سبک می‌ماند).
 */
import * as netstat from './netstat';

export default async function createLk(opts) {
    const { url, token, isHost, hostId, onTrack, onData, onPeer, onSpeaking } = opts;
    const LK = await import('livekit-client');
    const { Room, RoomEvent, Track, ConnectionState, VideoQuality, AudioPresets } = LK;
    const enc = new TextEncoder();
    const dec = new TextDecoder();
    const pubs = { mic: null, cam: null, screen: null, saudio: null };
    let movie = false;   // فیلمِ معلم در حالِ پخش: گوشی‌ها لایه‌ی ۳۶۰ را بگیرند
    const remoteAudio = new Map();

    // adaptiveStream خاموش است: تصویرها را خودمان در <video> نشان می‌دهیم (نه با attach)،
    // و با آن روشن، برگشتن از برنامه‌ی دیگر تصویر را متوقف نگه می‌داشت. کیفیت را خودمان می‌گوییم.
    const room = new Room({
        adaptiveStream: false,
        dynacast: true,
        disconnectOnPageLeave: true,
        reconnectPolicy: { nextRetryDelayInMs: (ctx) => (ctx.retryCount > 30 ? null : Math.min(5000, 300 * (ctx.retryCount + 1))) },
        publishDefaults: {
            simulcast: true,
            videoSimulcastLayers: [LK.VideoPresets.h180, LK.VideoPresets.h360],
            screenShareEncoding: { maxBitrate: 2_500_000, maxFramerate: 15 },
            dtx: true,
            red: true,
            stopMicTrackOnMute: false,
        },
    });
    // گوشی: تصویرِ معلم ۳۶۰p (کم‌مصرف و روان)؛ رایانه: ۷۲۰p. تصویرِ کوچکِ بچه‌ها: ۱۸۰p.
    const wide = () => (typeof window !== 'undefined' ? Math.max(window.innerWidth, window.innerHeight) * (window.devicePixelRatio > 1.5 ? 1.2 : 1) : 1280) >= 1100;
    const qualityFor = (uid, source) => (source === Track.Source.ScreenShare ? (movie && !wide() ? VideoQuality.LOW : VideoQuality.HIGH)
        : uid === hostId ? (wide() ? VideoQuality.HIGH : VideoQuality.MEDIUM)
            : VideoQuality.LOW);

    /**
     * دانش‌آموز فقط دوربین‌هایی را می‌گیرد که الان روی صفحه‌اش دیده می‌شوند (کم‌مصرف‌تر و روان‌تر روی اینترنتِ ضعیف).
     * null = همه (معلم و ناظر).
     */
    let wanted = null;
    const wantPub = (pub, uid) => {
        if (pub.source !== Track.Source.Camera) return;
        const yes = !wanted || wanted.has(uid);
        if (pub.isDesired !== yes) { try { pub.setSubscribed(yes); } catch { /* */ } }
    };
    const applyWanted = () => {
        for (const p of room.remoteParticipants.values()) for (const pub of p.videoTrackPublications.values()) wantPub(pub, Number(p.identity));
    };
    room.on(RoomEvent.TrackPublished, (pub, participant) => wantPub(pub, Number(participant.identity)));
    // دوربین‌هایی که پیش از رسیدنِ این گوشی روشن بوده‌اند خبرِ جدا ندارند
    room.on(RoomEvent.Connected, applyWanted);
    room.on(RoomEvent.Reconnected, applyWanted);
    room.on(RoomEvent.ParticipantConnected, () => setTimeout(applyWanted, 0));

    const slot = (source) => (source === Track.Source.Camera ? 'cam'
        : source === Track.Source.ScreenShare ? 'screen'
            : source === Track.Source.ScreenShareAudio ? 'saudio'
                : 'audio');

    room.on(RoomEvent.TrackSubscribed, (track, pub, participant) => {
        const uid = Number(participant.identity);
        const s = slot(pub.source);
        if (s === 'cam' || s === 'screen') { try { pub.setVideoQuality(qualityFor(uid, pub.source)); } catch { /* */ } }
        if (s === 'audio' || s === 'saudio') remoteAudio.set(`${uid}:${pub.trackSid}`, track.mediaStreamTrack);
        onTrack?.(uid, s, track.mediaStreamTrack, pub.trackSid);
    });
    room.on(RoomEvent.TrackUnsubscribed, (track, pub, participant) => {
        const uid = Number(participant.identity);
        remoteAudio.delete(`${uid}:${pub.trackSid}`);
        // track قدیمی هم فرستاده می‌شود تا اگر تازه‌اش زودتر رسیده، پاک نشود
        onTrack?.(uid, slot(pub.source), null, pub.trackSid, track?.mediaStreamTrack);
    });
    room.on(RoomEvent.DataReceived, (payload, participant) => {
        try { onData?.(Number(participant?.identity), JSON.parse(dec.decode(payload))); } catch { /* */ }
    });
    let closed = false;
    room.on(RoomEvent.ConnectionStateChanged, (s) => {
        if (closed) return;   // اتصالِ قدیمی که بسته شده، وضعیتِ اتصالِ تازه را «قطع» نشان ندهد
        const state = s === ConnectionState.Connected ? 'connected' : s === ConnectionState.Reconnecting ? 'connecting' : s === ConnectionState.Disconnected ? 'failed' : 'connecting';
        onPeer?.(hostId, state, state === 'connected');
    });
    room.on(RoomEvent.ParticipantConnected, () => onPeer?.(hostId, 'connected', true));
    // «📶 وضعیتِ اتصال»: هر قطع/وصلِ رسانه با مدتش، و کیفیتِ اتصالِ خودِ این دستگاه
    room.on(RoomEvent.Reconnecting, () => { if (!closed) netstat.mediaState('reconnecting'); });
    room.on(RoomEvent.Reconnected, () => { if (!closed) netstat.mediaState('connected'); });
    room.on(RoomEvent.Disconnected, (reason) => { if (!closed) netstat.mediaState('lost', reason != null ? String(reason) : ''); });
    room.on(RoomEvent.ConnectionQualityChanged, (q, participant) => {
        if (!closed && participant?.isLocal) netstat.mediaQuality(String(q));
    });
    room.on(RoomEvent.ActiveSpeakersChanged, (speakers) => onSpeaking?.(speakers.map((s) => Number(s.identity)).filter(Boolean)));

    await room.connect(url, token, { autoSubscribe: true });
    onPeer?.(hostId, 'connected', true);
    netstat.mediaState('connected');

    // هر ۱۰ ثانیه: تأخیر، درصدِ بسته‌های گم‌شده و پهنای ارسال (از getStats)
    let prevLoss = null;
    const statTimer = setInterval(async () => {
        if (closed || room.state !== ConnectionState.Connected || (typeof document !== 'undefined' && document.hidden)) return;
        const acc = { lost: 0, recv: 0, seen: new Set() };
        const tracks = [];
        for (const pub of room.localParticipant.trackPublications.values()) if (pub.track) tracks.push(pub.track);
        // از رسانه‌ی دیگران فقط صدا (کم‌حجم) و حداکثر ۳ تا
        let n = 0;
        for (const p of room.remoteParticipants.values()) {
            for (const pub of p.audioTrackPublications.values()) if (pub.track && n < 3) { tracks.push(pub.track); n += 1; }
        }
        for (const t of tracks.slice(0, 6)) {
            try { netstat.readReport(await t.getRTCStatsReport(), acc); } catch { /* */ }
        }
        let loss = acc.fl;
        if (prevLoss && acc.recv >= prevLoss.recv) {
            const dl = acc.lost - prevLoss.lost; const dr = acc.recv - prevLoss.recv;
            if (dl + dr > 20) loss = Math.max(loss ?? 0, (100 * Math.max(0, dl)) / (dl + dr));
        }
        prevLoss = { lost: acc.lost, recv: acc.recv };
        netstat.mediaStats({ rtt: acc.rtt, loss, up: acc.up });
    }, 10000);

    async function publish(key, track, source, extra = {}) {
        // تعویضِ میکروفون: همان انتشار، فقط track عوض می‌شود (بی‌وقفه). دوربین دوباره منتشر می‌شود
        // تا simulcast با اندازه‌ی دوربینِ تازه از نو ساخته شود.
        if (pubs[key] && track && source === Track.Source.Microphone) {
            const lp = room.localParticipant.getTrackPublication(source);
            if (lp?.track?.replaceTrack) {
                try {
                    await lp.track.replaceTrack(track, true);
                    // اگر میکروفونِ قبلی زودتر بسته شده بود، LiveKit آن را «بی‌صدا» علامت زده است
                    if (lp.isMuted) await lp.unmute();
                    setTimeout(() => { if (lp.isMuted && pubs[key] === track) lp.unmute().catch(() => {}); }, 800);
                    pubs[key] = track;
                    return;
                } catch (e) { console.warn('[online] replace', e); }
            }
        }
        if (pubs[key]) { await room.localParticipant.unpublishTrack(pubs[key], false).catch(() => {}); pubs[key] = null; }
        if (track) {
            const o = { source, ...extra };
            if (source === Track.Source.Microphone) o.audioPreset = isHost ? AudioPresets.music : AudioPresets.speech;
            // صدای فیلم/آهنگ: استریو با کیفیتِ بالا، بدونِ قطع‌کردنِ سکوت
            if (source === Track.Source.ScreenShareAudio) { o.audioPreset = AudioPresets.musicHighQualityStereo; o.dtx = false; o.red = false; o.forceStereo = true; }
            if (source === Track.Source.Camera) {
                o.videoEncoding = isHost ? { maxBitrate: 1_500_000, maxFramerate: 24 } : { maxBitrate: 500_000, maxFramerate: 20 };
                o.videoSimulcastLayers = isHost ? [LK.VideoPresets.h180, LK.VideoPresets.h360] : [LK.VideoPresets.h180];
            }
            // خطا دیگر بی‌صدا خورده نمی‌شود: false برمی‌گردد تا صفحه به معلم بگوید (مثلاً «صدای صفحه فرستاده نشد»)
            const ok = await room.localParticipant.publishTrack(track, o).then(() => true, (e) => { console.warn('[online] publish', key, e); return false; });
            pubs[key] = track;
            return ok;
        }
        return true;
    }

    const send = (msg, identities) => {
        const lossy = msg.t === 'ptr' || msg.t === 'stroke';
        room.localParticipant.publishData(enc.encode(JSON.stringify(msg)), { reliable: !lossy, destinationIdentities: identities }).catch(() => {});
    };

    return {
        mode: 'livekit',
        handleSignal() {},
        ensure() {},
        hello() {},
        connected() { return room.state === ConnectionState.Connected; },
        /** LiveKit دیگر خودش تلاش نمی‌کند (اینترنت مدتِ زیادی قطع بود) → باید از نو وصل شد. */
        dead() { return room.state === ConnectionState.Disconnected; },
        dataOpen() { return room.state === ConnectionState.Connected; },
        stats() { return { total: room.numParticipants - 1, connected: room.numParticipants - 1 }; },
        setMic: (t) => publish('mic', t, Track.Source.Microphone),
        setCam: (t) => publish('cam', t, Track.Source.Camera),
        setScreen: (t, isMotion = false) => (isHost ? publish('screen', t, Track.Source.ScreenShare, isMotion
            // فیلم: ۳۰ فریم و یک لایه‌ی سبکِ ۳۶۰ برای گوشی‌ها
            ? { screenShareEncoding: { maxBitrate: 2_500_000, maxFramerate: 30 }, screenShareSimulcastLayers: [new LK.VideoPreset(640, 360, 650_000, 24)] }
            : {}) : Promise.resolve()),
        setMediaAudio: (t) => (isHost ? publish('saudio', t, Track.Source.ScreenShareAudio) : Promise.resolve()),
        /** فیلمِ معلم در حالِ پخش است: گوشی‌ها نسخه‌ی سبک‌تر را بگیرند (کم‌مصرف و روان). */
        setMovie(on) {
            movie = !!on;
            for (const p of room.remoteParticipants.values()) {
                if (Number(p.identity) !== hostId) continue;
                for (const pub of p.videoTrackPublications.values()) {
                    if (pub.source === Track.Source.ScreenShare) { try { pub.setVideoQuality(qualityFor(hostId, pub.source)); } catch { /* */ } }
                }
            }
        },
        setSpeakers() {},
        /** شناسه‌ی کسانی که دوربینشان لازم است؛ null = همه. */
        setWanted(ids) { wanted = ids ? new Set(ids.map(Number)) : null; applyWanted(); },
        relayCam() {},
        broadcast(msg) { send(msg, isHost ? undefined : [String(hostId)]); },
        sendTo(uid, msg) { send(msg, [String(uid)]); },
        /** یک پیام برای چند نفر (یک بار فرستاده می‌شود؛ سرور پخشش می‌کند). */
        sendMany(uids, msg) { if (uids.length) send(msg, uids.map(String)); },
        /** معلم تصویرِ یک نفر را بزرگ کرده: بهترین کیفیتِ دوربینِ او؛ بسته شد → حالتِ عادی. */
        setBig(uid, on) {
            const p = room.remoteParticipants.get(String(uid));
            if (!p) return;
            for (const pub of p.videoTrackPublications.values()) {
                if (pub.source === Track.Source.Camera) { try { pub.setVideoQuality(on ? VideoQuality.HIGH : qualityFor(Number(uid), pub.source)); } catch { /* */ } }
            }
        },
        remoteAudioTracks() { return [...remoteAudio.values()]; },
        resumeAudio() { room.startAudio?.().catch(() => {}); },
        /** «فقط دوربین»: تصویرِ معلم با بیشترین کیفیت؛ برگشت به حالتِ عادی. */
        setFocus(camBig) {
            for (const p of room.remoteParticipants.values()) {
                if (Number(p.identity) !== hostId) continue;
                for (const pub of p.videoTrackPublications.values()) {
                    if (pub.source === Track.Source.Camera) { try { pub.setVideoQuality(camBig ? VideoQuality.HIGH : qualityFor(hostId, pub.source)); } catch { /* */ } }
                }
            }
        },
        close() { closed = true; clearInterval(statTimer); room.disconnect().catch(() => {}); },
    };
}
