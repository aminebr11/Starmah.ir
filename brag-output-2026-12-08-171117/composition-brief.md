# Hyperframes Composition Brief: کلاسِ آنلاینِ مستقلِ ستاره ماه — Reels ad

## Output
- Composition `composition/` (single `index.html`, one paused GSAP timeline `main`), render `brag.mp4`
- Vertical 1080×1920, 30 fps, 25.0 s

## Source material
- `resources/js/Pages/Public/OnlineClass.jsx` (request form: name, phone, title, capacity chips, duration chips, submit)
- `app/Support/OnlineSpaces.php` (credentials SMS text), `resources/js/Pages/Online/Space.jsx` (link page: «🎒 دانش‌آموزم» / «👩‍🏫 معلمِ کلاسم», «ورود به کلاس»)
- `resources/js/Pages/Online/Room.jsx`, `resources/css/online.css` (room: top bar #2e1a7a→#6d28d9, board, camera, bottom bar)
- `resources/js/Pages/Online/SpaceReport.jsx` (report cards + table + «🖨️ چاپ / ذخیره‌ی PDF»)
- `resources/js/Components/OnlineClassPromo.jsx` (home promo copy: «کلاسِ آنلاینِ خودت را داشته باش», «بدونِ نصبِ برنامه», «گوشی و لپ‌تاپ», «یک روز تا سه ماه»)
- Font Vazirmatn, emblem `public/brand/hero-emblem-560.webp`

## Creative direction
Tone app-store + cinematic hook; Persian RTL; readable muted. Persian words are never split into letters (typing = right-to-left clip reveal).
Avoid generic SaaS phrases, particles, waveform visuals.

## Storyboard
See `brag-plan.md` (8 scenes, beat-locked at 1.60 / 3.70 / 6.34 / 9.50 / 12.65 / 22.65, pills on beat grid 15.81–17.91).

## Audio
- Music `assets/music/bed.mp3` (vol-11, 114.8 BPM), vol ≈0.55, fade-out 1 s.
- Audio-reactive: per-frame RMS (ffmpeg-extracted, embedded) drives the glow behind the phone.
- SFX in `assets/sfx/` chosen per motion (keypress, clicks, drops, plate buzz, chips, bell).
