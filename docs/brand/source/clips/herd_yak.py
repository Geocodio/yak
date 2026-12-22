"""Help Yak work better: a half-shaved yak gives its cheek one more stroke, and winks."""
from mathutils import Matrix, Vector

import cursor_yak as yak
from clips import herd_props as herd
from clips import shaving
from mascot_clips import about, keys, rotation, translate

FRAMES, CAMERA = herd.FRAMES, herd.CAMERA


def setup(rig):
    razor, band = shaving.build_razor()
    rig.razor = [herd.paint(razor, "ink"), herd.paint(band, "peach")]
    rig.eye = herd.paint(yak.cylinder("eye", shaving.EYE_RADIUS, 1.4, shaving.EYE, axis="Y"), "ink")
    half = yak.rounded_box("shaved_half", (80, 80, 90), (40.5, 0, 59), 0.01, segments=1)
    yak.boolean(rig.fringe, half, "DIFFERENCE")
    yak.remove(half)


def animate(rig, frame):
    t = frame / 24
    stroke = keys(t, [(0.15, 0), (0.6, 1), (0.8, 1), (1.15, 0.12), (1.55, 1), (1.7, 1), (2.05, 0)])
    wink = keys(t, [(1.5, 1), (1.62, 0.12), (1.85, 0.12), (2.0, 1)])
    body = dict(side_bend=-4 * stroke, head_turn=-5 * stroke, horn_droop=-6 * (1 - wink), arm_l=(0, 6))
    rig.pose(**body)
    hand = Vector((25.5, -20 + 1.0 * stroke, 40 - 13 * stroke))
    rig.pose(arm_r=shaving.reach(1, hand), **body)
    herd.place(rig.razor, translate(*rig.hand(1)) @ rotation("Y", -24 + 10 * stroke) @ rotation("X", -12))
    rig.eye.matrix_world = rig.upper @ about(shaving.EYE, Matrix.Diagonal((1, 1, wink, 1)))
    rig.horns[1].matrix_world = rig.cap @ translate(z=-1.5) @ rig.cap.inverted() @ rig.horns[1].matrix_world
