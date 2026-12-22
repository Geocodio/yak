"""An automation that fits none of the six kinds of work: the yak as it is, waving."""
import math

from clips import herd_props as herd
from mascot_clips import keys

FRAMES, CAMERA = herd.FRAMES, herd.CAMERA


def animate(rig, frame):
    t = frame / 24
    up = keys(t, [(0.05, 0), (0.2, -0.1), (0.5, 1.05), (0.62, 1), (1.6, 1), (2.0, 0)])
    wave = keys(t, [(0.5, 0), (0.65, 1), (1.5, 1), (1.65, 0)]) * math.sin(2 * math.pi * 2.2 * (t - 0.5))
    rig.pose(side_bend=-4 * up - 1.5 * wave, squash=-0.04 * herd.pulse(t, 0.05, 0.3), lift=2.0 * max(0, up), horn_droop=-4 * wave,
             arm_r=(8 * up, 6 + 138 * up + 16 * wave, 0, 1 + 0.35 * max(0, up)), arm_l=(0, 6 + 8 * up))
