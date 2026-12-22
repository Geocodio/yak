"""Long campaigns: a hiker with a pack, a bedroll and a flag marches on the spot."""
import math

import cursor_yak as yak
from clips import herd_props as herd
from mascot_clips import keys, translate

FRAMES, CAMERA = herd.FRAMES, herd.CAMERA


def setup(rig):
    pack = herd.paint(yak.rounded_box("pack", (45, 17, 38), (0, 23, 34), 5.0), "sage")
    roll = herd.paint(yak.capsule("roll", 7.0, (-21, 23, 60), (21, 23, 60)), "peach")
    straps = [herd.paint(yak.cylinder(f"strap{x}", 7.5, 3.2, (x, 23, 60), axis="X"), "ink") for x in (-12, 12)]
    rig.pack = [pack, roll, *straps]
    pole = herd.paint(yak.cylinder("pole", 1.25, 70, (0, 0, 22)), "ink")
    flag = herd.paint(yak.prism("flag", [(1.0, 56), (1.0, 41), (19, 48.5)], "Y", -0.7, 0.7), "rust")
    rig.pole = [pole, flag]


def animate(rig, frame):
    t = frame / 24
    march = keys(t, [(0.05, 0), (0.3, 1), (1.75, 1), (2.05, 0)])
    phase = 2 * math.pi * 2 * t
    step = march * math.sin(phase)
    bounce = march * abs(math.sin(phase))
    rig.pose(z=1.5 * bounce, roll=3.5 * step, side_bend=-2.5 * step, nod=2.0 * march * math.sin(2 * phase - 0.6),
             horn_droop=4 * march * math.sin(2 * phase - 1.0),
             arm_l=(-26 * step, 8), arm_r=(16 + 7 * step, 50),
             leg_l=(24 * step, 0, 6 * max(0, step)), leg_r=(-24 * step, 0, 6 * max(0, -step)))
    herd.place(rig.pack, rig.upper @ translate(z=1.4 * march * abs(math.sin(phase - 0.5))))
    hand = rig.hand(1)
    herd.place(rig.pole, translate(hand.x, hand.y - 1.0, 13.0 + 5 * max(0, step)))
