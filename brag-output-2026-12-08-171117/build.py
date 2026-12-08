# -*- coding: utf-8 -*-
"""Assembles composition/index.html from index.src.html: embeds per-frame music RMS and the SFX cue sheet."""
import os, subprocess
D = os.path.join(os.path.dirname(os.path.abspath(__file__)), "composition")
dur = lambda f: float(subprocess.check_output(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", os.path.join(D, f)]).decode().strip())
K = ["keypress-003", "keypress-011", "keypress-019", "keypress-007", "keypress-023", "keypress-015", "keypress-027"]
FX = [  # (time, file, volume) — matched to the animation in index.src.html
    (0.15, "impactSoft_medium_001.ogg", .8), (1.6, "drop_002.ogg", .6),
    (3.7, "impactSoft_medium_004.ogg", .75), (4.23, "drop_001.ogg", .55), (4.75, "drop_001.ogg", .55),
    (6.3, "card-slide-1.ogg", .6),
    *[(6.74 + i * .09, K[i % 7] + ".wav", .45) for i in range(6)],
    (7.38, "click2.ogg", .7), (7.91, "click2.ogg", .7), (8.44, "click_003.ogg", .8), (8.52, "switch_007.ogg", .55),
    (9.55, "impactPlate_light_001.ogg", .55), (9.8, "impactPlate_light_001.ogg", .45),
    (10.54, "impactGlass_light_001.ogg", .35),
    (12.62, "card-slide-1.ogg", .5),
    *[(13.02 + i * .08, K[(i + 3) % 7] + ".wav", .45) for i in range(6)],
    (13.7, "click2.ogg", .7), (13.95, "drop_002.ogg", .55),
    (15.26, "card-slide-1.ogg", .45), (15.81, "drop_001.ogg", .5), (16.86, "drop_001.ogg", .5), (17.39, "drop_001.ogg", .5),
    (17.91, "impactSoft_medium_004.ogg", .5), (18.96, "impactGlass_light_001.ogg", .5),
    (19.47, "card-slide-1.ogg", .45), (19.72, "chips-stack-1.ogg", .5), (21.07, "click_003.ogg", .8),
    (21.75, "drop_002.ogg", .55), (22.65, "impactBell_heavy_000.ogg", .6), (22.8, "switch_007.ogg", .4),
]
tags, ends = [], {}
for i, (t, f, v) in enumerate(FX):
    d = round(dur("assets/sfx/" + f), 3)
    track = next(k for k in range(30, 60) if ends.get(k, -1) <= t)
    ends[track] = t + d
    tags.append(f'      <audio id="fx-{i:02d}" data-start="{t:.2f}" data-duration="{d}" data-track-index="{track}" data-volume="{v}" src="assets/sfx/{f}"></audio>')
music = '      <audio id="music" data-start="0" data-duration="25" data-track-index="20" data-volume="0.55" data-fade-out="1.0" src="assets/music/bed.mp3"></audio>'
src = open(os.path.join(D, "..", "_keep", "index.src.html"), encoding="utf-8").read()
rms = open(os.path.join(D, "..", "_keep", "rms.json")).read().strip()
out = src.replace("<!--AUDIO-->", music + "\n" + "\n".join(tags)).replace("/*RMS*/[]", rms)
open(os.path.join(D, "index.html"), "w", encoding="utf-8").write(out)
print("ok", len(tags), "sfx")
