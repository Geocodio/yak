"""Keep the code healthy: a yak in a hard hat hops, and the hat lands a moment after the head does."""
import accessories
from clips import herd_props as herd
from mascot_clips import keys, rotation, translate

FRAMES, CAMERA = herd.FRAMES, herd.CAMERA


def setup(rig):
    parts, _, _ = accessories.build_hard_hat()
    rig.hat = [herd.paint(obj, accessories.COLOURS[colour]) for obj, colour in parts]


def animate(rig, frame):
    t = frame / 24
    crouch = keys(t, [(0, 0), (0.25, 1), (0.42, 0)]) + 0.8 * keys(t, [(0.74, 0), (0.84, 1), (1.1, 0)])
    hop = keys(t, [(0.36, 0), (0.56, 11), (0.76, 0)])
    hat = keys(t, [(0.42, 0), (0.7, 17), (0.98, 0), (1.07, 2.2), (1.17, 0)])
    nod = keys(t, [(1.0, 0), (1.1, 6), (1.35, -2), (1.6, 0)])
    cheer = keys(t, [(0.3, 0), (0.55, 1), (0.85, 0.2), (1.3, 0)])
    rig.pose(z=hop, squash=-0.09 * crouch, hip_drop=1.2 * crouch, nod=nod, horn_droop=-5 * cheer,
             arm_l=(0, 6 + 62 * cheer), arm_r=(0, 6 + 62 * cheer))
    herd.place(rig.hat, rig.cap @ translate(z=hat) @ rotation("Y", 0.5 * hat))
