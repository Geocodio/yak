"""Act like a user: a yak in VR goggles looks around and taps things that only it can see."""
import accessories
from clips import herd_props as herd
from mascot_clips import keys

FRAMES, CAMERA = herd.FRAMES, herd.CAMERA


def setup(rig):
    parts, _, _ = accessories.build_goggles()
    rig.goggles = [herd.paint(obj, accessories.COLOURS[colour], roughness=0.3) for obj, colour in parts]


def animate(rig, frame):
    t = frame / 24
    look = keys(t, [(0, 0), (0.35, -24), (0.7, -22), (1.1, 20), (1.55, 18), (2.0, 0)])
    up = keys(t, [(0.2, 0), (0.5, -7), (0.9, 2), (1.3, -6), (1.9, 0)])
    left = keys(t, [(0.1, 0), (0.4, 1), (0.52, 0.72), (0.64, 1), (0.95, 0)])
    right = keys(t, [(0.8, 0), (1.15, 1), (1.28, 0.72), (1.41, 1), (1.8, 0)])
    # The whole upper body turns, because a head that turns alone lets the corners of the body through the fringe.
    rig.pose(twist=look, bend=up, lift=1.2 * (left + right), horn_droop=0.12 * look,
             arm_l=(80 * left, 6 + 14 * left, 0, 1 + 0.4 * left), arm_r=(80 * right, 6 + 14 * right, 0, 1 + 0.4 * right))
    herd.place(rig.goggles, rig.cap)
