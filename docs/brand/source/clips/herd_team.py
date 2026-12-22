"""Keep the team in the loop: a yak with a megaphone calls out the news, three times."""
from mathutils import Matrix, Vector

import cursor_yak as yak
from clips import herd_props as herd
from clips.review_props import reach
from mascot_clips import keys

FRAMES, CAMERA = herd.FRAMES, herd.CAMERA
MOUTH = Vector((-5.5, -24.5, 21.0))
AIM = Vector((-0.62, -0.72, 0.3)).normalized()
SHOUTS = (0.42, 0.88, 1.34)


def setup(rig):
    horn = herd.paint(herd.tube("horn_body", [herd.circle(r, z) for r, z in ((3.0, 0), (3.2, 2), (3.4, 9), (6.2, 19), (11.5, 28), (12.4, 29), (12.4, 30.4), (11.0, 30.4), (3.0, 13))]), "rust", 0.4)
    ring = herd.paint(yak.cylinder("horn_ring", 4.2, 4.0, (0, 0, 2.0)), "ink")
    handle = herd.paint(yak.capsule("horn_handle", 1.9, (0, -4, 9.5), (0, -11, 9.5)), "ink")
    rig.megaphone = [horn, ring, handle]


def animate(rig, frame):
    t = frame / 24
    shout = sum(herd.pulse(t, start, 0.36) for start in SHOUTS)
    breath = keys(t, [(0, 0), (0.28, 1), (0.42, 0)])
    lean = keys(t, [(0.3, 0), (0.5, 1), (1.6, 1), (1.95, 0)])
    params = dict(squash=0.05 * breath - 0.045 * shout, bend=-5 * breath + 5 * lean, lift=4.5 * shout, horn_droop=-9 * shout,
                  nod=-3 * shout, z=1.8 * shout)
    rig.pose(**params)
    aim = Matrix.LocRotScale(MOUTH + AIM * (1.2 * shout), AIM.to_track_quat("Z", "Y"), Vector((1, 1, 1)) * (0.8 + 0.1 * shout))
    grip = aim @ Vector((0, -9.5, 9.5))
    rig.pose(arm_l=reach(-1, grip), arm_r=(0, 6 + 30 * lean + 10 * shout), **params)
    herd.place(rig.megaphone, rig.upper @ aim)
