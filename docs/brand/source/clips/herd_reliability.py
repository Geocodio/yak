"""Reliability and cost: a yak in a lifebuoy swings it round like a hoop."""
import math

import accessories
import cursor_yak as yak
from clips import herd_props as herd
from mascot_clips import keys, material, rotation, translate

FRAMES, CAMERA = herd.FRAMES, herd.CAMERA
RINGS, STRIPES = 96, 8


def setup(rig):
    rings, colours = [], []
    for index in range(RINGS):
        angle = 2 * math.pi * index / RINGS
        out = (math.cos(angle), math.sin(angle))
        rings.append([((27.5 + 5.6 * math.cos(b)) * out[0], (26.5 + 5.6 * math.cos(b)) * out[1], 5.6 * math.sin(b)) for b in (2 * math.pi * k / 40 for k in range(40))])
        colours.append((index * STRIPES // RINGS) % 2)
    rig.buoy = herd.tube("buoy", rings, colours, closed=True)
    for name, colour in (("buoy_rust", yak.COLOURS["rust"]), ("buoy_white", accessories.COLOURS["white"])):
        rig.buoy.data.materials.append(material(name, colour, roughness=0.45))


def animate(rig, frame):
    t = frame / 24
    amount = keys(t, [(0.05, 0), (0.4, 1), (1.6, 1), (2.05, 0)])
    # Two whole turns, so the stripes end where they began.
    turn = 720 * keys(t, [(0, 0), (0.3, 0.06), (1.75, 0.95), (2.1, 1)])
    swing = math.radians(turn)
    hip = (math.cos(swing), math.sin(swing))
    up = keys(t, [(0, 0), (0.35, 1), (1.7, 1), (2.05, 0)])
    rig.pose(x=1.8 * amount * hip[0], y=1.2 * amount * hip[1], side_bend=-5 * amount * hip[0], bend=4 * amount * hip[1],
             nod=-3 * amount * hip[1], horn_droop=4 * amount * hip[0], arm_l=(0, 48 + 60 * up), arm_r=(0, 48 + 60 * up))
    herd.place([rig.buoy], translate(-3.4 * amount * hip[0], -2.6 * amount * hip[1] - 1.0, 14 + 1.5 * amount * math.sin(2 * swing))
               @ rotation("Y", 9 * amount * hip[0]) @ rotation("X", -9 * amount * hip[1]) @ rotation("Z", 11 + turn))
